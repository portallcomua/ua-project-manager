import http from 'node:http';
import dns from 'node:dns/promises';
import net from 'node:net';
import { chromium } from 'playwright';

const PORT = Number(process.env.PORT || 8080);
const WORKER_TOKEN = String(process.env.WORKER_TOKEN || '').trim();

function isPrivateIp(ip) {
  if (!ip) return true;
  if (ip === '::1' || ip === '0.0.0.0') return true;
  if (net.isIPv4(ip)) {
    const [a, b] = ip.split('.').map(Number);
    if (a === 10 || a === 127 || a === 0) return true;
    if (a === 169 && b === 254) return true;
    if (a === 172 && b >= 16 && b <= 31) return true;
    if (a === 192 && b === 168) return true;
    if (a === 100 && b >= 64 && b <= 127) return true;
  }
  const low = ip.toLowerCase();
  if (low.startsWith('fc') || low.startsWith('fd') || low.startsWith('fe80')) return true;
  return false;
}

async function assertPublicSameOrigin(rawUrl, allowedOrigin) {
  const u = new URL(rawUrl);
  const o = new URL(allowedOrigin);
  if (!['http:', 'https:'].includes(u.protocol) || u.origin !== o.origin) {
    throw new Error('Only same-origin public URLs are allowed');
  }
  if (u.hostname === 'localhost' || net.isIP(u.hostname)) {
    throw new Error('Localhost and IP literals are blocked');
  }
  const addrs = await dns.lookup(u.hostname, { all: true });
  if (!addrs.length || addrs.some((a) => isPrivateIp(a.address))) {
    throw new Error('Target resolves to a private/blocked IP address');
  }
  return u;
}

const server = http.createServer(async (req, res) => {
  res.setHeader('Content-Type', 'application/json; charset=utf-8');
  if (req.method === 'GET' && req.url === '/health') {
    res.end(JSON.stringify({ ok: true }));
    return;
  }
  if (req.method !== 'POST' || req.url !== '/inspect') {
    res.statusCode = 404;
    res.end(JSON.stringify({ ok: false, error: 'Not found' }));
    return;
  }
  if (WORKER_TOKEN) {
    const auth = String(req.headers.authorization || '');
    if (auth !== `Bearer ${WORKER_TOKEN}`) {
      res.statusCode = 401;
      res.end(JSON.stringify({ ok: false, error: 'Unauthorized' }));
      return;
    }
  }
  let raw = '';
  for await (const chunk of req) {
    raw += chunk;
    if (raw.length > 65536) break;
  }
  let body;
  try { body = JSON.parse(raw || '{}'); } catch {
    res.statusCode = 400;
    res.end(JSON.stringify({ ok: false, error: 'Invalid JSON' }));
    return;
  }

  let browser;
  try {
    const target = await assertPublicSameOrigin(String(body.url || ''), String(body.allowed_origin || ''));
    const isMobile = body.viewport !== 'desktop';
    browser = await chromium.launch({ headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    const context = await browser.newContext({
      viewport: isMobile ? { width: 390, height: 844 } : { width: 1366, height: 900 },
      isMobile,
      deviceScaleFactor: isMobile ? 2 : 1,
    });
    const page = await context.newPage();
    await page.route('**/*', async (route) => {
      try {
        const reqUrl = new URL(route.request().url());
        if (['http:', 'https:'].includes(reqUrl.protocol)) {
          if (reqUrl.hostname === 'localhost' || net.isIP(reqUrl.hostname)) {
            await route.abort();
            return;
          }
        }
        await route.continue();
      } catch {
        await route.abort();
      }
    });
    const consoleErrors = [];
    const pageErrors = [];
    const failedAssets = [];
    page.on('console', (msg) => { if (msg.type() === 'error') consoleErrors.push(msg.text().slice(0, 240)); });
    page.on('pageerror', (err) => pageErrors.push(String(err.message || err).slice(0, 240)));
    page.on('response', (r) => { if (r.status() >= 400) failedAssets.push({ url: r.url().slice(0, 200), status: r.status() }); });

    const nav = await page.goto(target.toString(), { waitUntil: 'networkidle', timeout: 25000 });
    const finalUrl = new URL(page.url());
    if (finalUrl.origin !== target.origin) {
      throw new Error('Blocked cross-origin redirect');
    }
    const metrics = await page.evaluate(() => {
      const docEl = document.documentElement;
      const bodyEl = document.body;
      const overflowPx = Math.max(0, (docEl.scrollWidth || 0) - window.innerWidth);
      const h1 = document.querySelector('h1');
      return {
        title: document.title || '',
        viewportWidth: window.innerWidth,
        scrollWidth: docEl.scrollWidth || 0,
        horizontalOverflowPx: overflowPx,
        hasHorizontalOverflow: overflowPx > 2,
        scrollHeight: bodyEl ? bodyEl.scrollHeight : 0,
        h1Visible: Boolean(h1 && h1.getBoundingClientRect().height > 0),
        brokenImages: Array.from(document.querySelectorAll('img')).filter((img) => !img.complete || img.naturalWidth === 0).length,
      };
    });
    res.end(JSON.stringify({
      ok: true,
      url: finalUrl.toString(),
      httpStatus: nav ? nav.status() : 0,
      viewport: isMobile ? 'mobile-390x844' : 'desktop-1366x900',
      metrics,
      consoleErrors: consoleErrors.slice(0, 15),
      pageErrors: pageErrors.slice(0, 10),
      failedAssets: failedAssets.slice(0, 15),
    }));
  } catch (err) {
    res.statusCode = 400;
    res.end(JSON.stringify({ ok: false, error: err instanceof Error ? err.message : 'Inspect failed' }));
  } finally {
    if (browser) await browser.close();
  }
});

server.listen(PORT, '0.0.0.0', () => console.log(`Playwright worker listening on ${PORT}`));
