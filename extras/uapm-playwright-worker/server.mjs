import http from 'node:http';
import dns from 'node:dns/promises';
import net from 'node:net';
import { chromium } from 'playwright';

const PORT = Number(process.env.PORT || 8080);
const WORKER_TOKEN = String(process.env.WORKER_TOKEN || '').trim();
const MAX_BODY = 65536;
if (!WORKER_TOKEN || WORKER_TOKEN.length < 32) {
  throw new Error('WORKER_TOKEN is required and must contain at least 32 characters');
}

function isPrivateIp(ip) {
  if (!ip) return true;
  const value = ip.toLowerCase().split('%')[0];
  if (net.isIPv4(value)) {
    const n = value.split('.').map(Number);
    return n[0] === 0 || n[0] === 10 || n[0] === 127 ||
      (n[0] === 100 && n[1] >= 64 && n[1] <= 127) ||
      (n[0] === 169 && n[1] === 254) ||
      (n[0] === 172 && n[1] >= 16 && n[1] <= 31) ||
      (n[0] === 192 && n[1] === 168) ||
      (n[0] === 192 && n[1] === 0) ||
      (n[0] === 198 && (n[1] === 18 || n[1] === 19)) ||
      n[0] >= 224;
  }
  if (net.isIPv6(value)) {
    if (value.startsWith('::ffff:')) return isPrivateIp(value.slice(7));
    return value === '::' || value === '::1' ||
      value.startsWith('fc') || value.startsWith('fd') ||
      value.startsWith('fe8') || value.startsWith('fe9') ||
      value.startsWith('fea') || value.startsWith('feb') ||
      value.startsWith('ff') || value.startsWith('2001:db8:');
  }
  return true;
}

async function assertPublicSameOrigin(rawUrl, allowedOrigin) {
  const u = new URL(rawUrl);
  const o = new URL(allowedOrigin);
  if (!['http:', 'https:'].includes(u.protocol) || u.origin !== o.origin ||
      u.username || u.password || u.hostname.endsWith('.localhost')) {
    throw new Error('Only same-origin HTTP(S) URLs without credentials are allowed');
  }
  if (u.hostname === 'localhost' || net.isIP(u.hostname)) {
    throw new Error('Localhost and IP literals are blocked');
  }
  const addrs = await dns.lookup(u.hostname, { all: true, verbatim: true });
  if (!addrs.length || addrs.some((a) => isPrivateIp(a.address))) {
    throw new Error('Target resolves to a private/reserved IP address');
  }
  return u;
}

function send(res, status, data) {
  res.statusCode = status;
  res.end(JSON.stringify(data));
}

async function readBody(req) {
  let raw = '';
  for await (const chunk of req) {
    raw += chunk;
    if (raw.length > MAX_BODY) throw new Error('Request body too large');
  }
  return JSON.parse(raw || '{}');
}

const server = http.createServer(async (req, res) => {
  res.setHeader('Content-Type', 'application/json; charset=utf-8');
  res.setHeader('Cache-Control', 'no-store');
  res.setHeader('X-Content-Type-Options', 'nosniff');
  if (req.method === 'GET' && req.url === '/health') {
    return send(res, 200, { ok: true, authenticated: false });
  }
  if (req.method !== 'POST' || req.url !== '/inspect') {
    return send(res, 404, { ok: false, error: 'Not found' });
  }
  if (String(req.headers.authorization || '') !== `Bearer ${WORKER_TOKEN}`) {
    return send(res, 401, { ok: false, error: 'Unauthorized' });
  }

  let browser;
  try {
    const body = await readBody(req);
    const target = await assertPublicSameOrigin(String(body.url || ''), String(body.allowed_origin || ''));
    const viewport = body.viewport === 'desktop' ? 'desktop' : 'mobile';
    browser = await chromium.launch({ headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    const isMobile = viewport === 'mobile';
    const context = await browser.newContext({
      viewport: isMobile ? { width: 390, height: 844 } : { width: 1366, height: 900 },
      isMobile,
      deviceScaleFactor: isMobile ? 2 : 1,
    });
    const page = await context.newPage();
    page.setDefaultNavigationTimeout(25000);
    page.setDefaultTimeout(10000);

    // Every browser request (including redirects, scripts, images and iframes)
    // is restricted to the registered origin and re-resolved to prevent DNS rebinding.
    await page.route('**/*', async (route) => {
      try {
        const requestUrl = route.request().url();
        await assertPublicSameOrigin(requestUrl, target.origin);
        await route.continue();
      } catch {
        await route.abort('blockedbyclient');
      }
    });

    const consoleErrors = [];
    const pageErrors = [];
    const failedAssets = [];
    page.on('console', (msg) => { if (msg.type() === 'error') consoleErrors.push(msg.text().slice(0, 240)); });
    page.on('pageerror', (err) => pageErrors.push(String(err.message || err).slice(0, 240)));
    page.on('response', (response) => {
      if (response.status() >= 400) failedAssets.push({ url: response.url().slice(0, 200), status: response.status() });
    });

    const nav = await page.goto(target.toString(), { waitUntil: 'domcontentloaded', timeout: 25000 });
    await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => {});
    const finalUrl = new URL(page.url());
    if (finalUrl.origin !== target.origin) throw new Error('Cross-origin redirect blocked');

    const metrics = await page.evaluate(() => {
      const doc = document.documentElement;
      const body = document.body;
      const overflow = Math.max(0, (doc.scrollWidth || 0) - window.innerWidth);
      const h1 = document.querySelector('h1');
      return {
        title: document.title || '',
        viewportWidth: window.innerWidth,
        scrollWidth: doc.scrollWidth || 0,
        horizontalOverflowPx: overflow,
        hasHorizontalOverflow: overflow > 2,
        scrollHeight: body ? body.scrollHeight : 0,
        h1Visible: Boolean(h1 && h1.getBoundingClientRect().height > 0),
        brokenImages: Array.from(document.querySelectorAll('img')).filter((img) => !img.complete || img.naturalWidth === 0).length,
      };
    });
    return send(res, 200, {
      ok: true, url: finalUrl.toString(), httpStatus: nav ? nav.status() : 0,
      viewport: isMobile ? 'mobile-390x844' : 'desktop-1366x900',
      metrics, consoleErrors: consoleErrors.slice(0, 15),
      pageErrors: pageErrors.slice(0, 10), failedAssets: failedAssets.slice(0, 15),
    });
  } catch (err) {
    return send(res, 400, { ok: false, error: err instanceof Error ? err.message : 'Inspect failed' });
  } finally {
    if (browser) await browser.close().catch(() => {});
  }
});

server.requestTimeout = 30000;
server.headersTimeout = 10000;
server.listen(PORT, '0.0.0.0', () => console.log(`Playwright worker listening on ${PORT}`));
