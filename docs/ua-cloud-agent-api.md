# UA Cloud Agent API

UA Cloud Agent is built into UA Project Manager. It provides a protected task queue for the main WordPress site, registered WordPress sites, UA Project Manager data, supported SEO REST routes, email campaigns and GitHub repositories owned by `portallcomua`.


## Connect Codex in the ChatGPT desktop app (Free-compatible)

UA Cloud Agent exposes a remote Streamable HTTP MCP server. The ChatGPT desktop app's Codex experience can connect to custom MCP servers using its local Codex configuration. This is separate from adding a custom connector to ChatGPT web, whose plan requirements are different.

- MCP endpoint: copy the full URL shown on **UA Project Manager → UA Cloud Agent** (usually `/wp-json/uapm-cloud-agent/v1/mcp`).
- OAuth authorization server metadata: `/.well-known/oauth-authorization-server`
- OAuth protected resource metadata: `/.well-known/oauth-protected-resource`
- Transport: Streamable HTTP over HTTPS.
- Authentication: OAuth 2.1 Authorization Code + PKCE (S256), using the administrator's existing WordPress login.
- Client registration: official ChatGPT/Codex Client ID Metadata Documents (CIMD), including Codex loopback callbacks on `127.0.0.1` or `localhost` with an ephemeral port.
- Scopes: `uapm:read` and `uapm:write`.
- Token lifetime: access token 1 hour; rotating refresh token 30 days. An administrator can revoke all sessions on the UA Cloud Agent settings page.
- No OpenAI API key, Claude API key, Auth0 account, or second GitHub token is required.

### One-time setup in the ChatGPT desktop app

1. Install or open the **ChatGPT desktop app for Windows** and sign in with the same Free account.
2. Open **Settings → MCP servers → Add server**.
3. Set the server name to `UA Cloud Agent`, choose **Streamable HTTP**, and paste the full MCP endpoint URL copied from UA Project Manager.
4. Save the server. If the app asks to restart, restart it.
5. Select **Authenticate** next to UA Cloud Agent. A browser window opens for WordPress authorization.
6. Sign in to `uaserver.pp.ua` as a WordPress administrator and approve access. Return to the desktop app.
7. Open the Codex experience and type `/mcp` to confirm UA Cloud Agent is connected. Start by asking it to list connected sites.

Codex stores this MCP connection in the local user configuration and shares it with the ChatGPT desktop app, Codex CLI and IDE extension on that computer. The desktop Codex client uses the ChatGPT account login; no separate OpenAI API key is needed. Free usage remains subject to the account's Codex limits. This does **not** add the MCP connection to ChatGPT web or the mobile app.

### ChatGPT web connector (separate option)

Adding a custom MCP connector directly to ChatGPT web is a separate feature with separate workspace plan requirements. The Free-compatible path documented above is the Codex experience in the ChatGPT desktop app, not the web connector flow.

### MCP tools

Read tools: uapm_sites_list, uapm_site_info, wordpress_list_content, wordpress_get_content, wordpress_list_plugins, wordpress_rest_discover, wordpress_rest_read, uapm_snapshot, uapm_mailings_progress, github_read, uapm_task_status, uapm_task_list.

Write tools: wordpress_create_content, wordpress_update_content, wordpress_delete_content, wordpress_set_plugin_status, wordpress_rest_write, uapm_sync, uapm_mailings_launch, github_write.

Every site-specific WordPress tool requires a site_id obtained from uapm_sites_list. Use main for the main WordPress site. Other sites use their stable ID from that list.

MCP writes are not executed immediately. They are stored as awaiting_approval in the existing UA Cloud Agent queue. An administrator must review the exact task parameters and approve the task in **UA Project Manager → UA Cloud Agent**. After approval, use uapm_task_status to confirm completion. ChatGPT's own tool confirmation is an additional layer and does not replace WordPress administrator approval.

### Security and limits

- OAuth authorization requires a logged-in WordPress administrator.
- The access token is bound to the approving WordPress administrator, resource URL, and granted scopes.
- The server does not expose arbitrary PHP, shell commands, filesystem access, WordPress user/password management, plugin installation/deletion, GitHub secrets, hooks, deploy keys, collaborators, environments, rulesets, repository deletion, or main-branch deletion.
- WordPress REST tools retain the existing allowlist. Remote sites must already be registered and have valid HTTPS Application Password credentials.
- GitHub access is limited to portallcomua repositories and uses the existing token stored in UA Project Manager settings.
- Administrators can revoke all MCP access tokens from the Cloud Agent settings page.
- MCP requires a publicly reachable HTTPS WordPress site and working WordPress REST routes. Hosting/WAF rules must not block /.well-known/ or /wp-json/.

## Endpoint and authentication

Task endpoint: `/wp-json/uapm-cloud-agent/v1/tasks`

Generate the Bearer key in **UA Project Manager → UA Cloud Agent**. Send it as `Authorization: Bearer YOUR_KEY`. Only an HMAC hash is stored. Local actions run under the administrator associated with the key; changes additionally record the administrator who approved them.

For the main site omit `target`. For another site pass its exact registered HTTPS URL. Remote sites require a WordPress username and Application Password, encrypted at rest. GitHub actions use the existing GitHub token in UA Project Manager settings; no second GitHub key is required.

## Submit and inspect tasks

POST JSON to `/wp-json/uapm-cloud-agent/v1/tasks`:

```json
{
  "target": "https://bookmarket.pp.ua",
  "task": {
    "action": "list_posts",
    "params": { "per_page": 10, "status": "publish" }
  }
}
```

- GET `/wp-json/uapm-cloud-agent/v1/tasks?limit=20`
- GET `/wp-json/uapm-cloud-agent/v1/tasks/123`

Statuses: `pending`, `awaiting_approval`, `processing`, `completed`, `failed`, `rejected`.

Read actions enter the queue. Every write action is stored as `awaiting_approval` and cannot execute until an administrator reviews the exact parameters and approves it in the UA Cloud Agent admin screen.

## WordPress read actions

- `site_info` — site name, URL, WordPress/PHP versions and timezone.
- `list_sites` — registered sites, without credentials.
- `list_posts`, `list_pages` — params: `per_page` (1–50), `status`.
- `get_post`, `get_page` — params: `id`.
- `list_plugins` — installed plugins and active state.
- `wp_rest_index` — discover registered WordPress and plugin REST routes and supported methods, hiding sensitive route names.
- `wp_rest_get` — read a registered REST route. Params: `path`, optional `query`.
- `uapm_snapshot` — read the existing UA Project Manager mobile-sync snapshot, including projects, tasks, advertising, payment records/statuses, read-only Freemius license records, Pay Box/SMS preferences, contact lists, email templates and campaign data.
- `mailings_progress` — read the status of queued Web Finder email campaigns.
- `github_get` — GET a GitHub API path under `/repos/portallcomua/{repo}/...`.

Allowed WordPress REST namespaces for `wp_rest_get` / `wp_rest_write`: selected `wp/v2` content, taxonomy, media, comments and plugin routes; `uapm/v1`; and `yoast/v1`, `rankmath/v1`, `aioseo/v1` where the installed plugin exposes them. User and settings routes are not exposed.

## Actions requiring administrator approval

- `create_post`, `create_page` — params: `title` (required), optional `content`, `excerpt`, `slug`, `status`.
- `update_post`, `update_page` — params: `id`, plus fields to change.
- `delete_post`, `delete_page` — params: `id`; permanent deletion.
- `activate_plugin`, `deactivate_plugin` — params: `plugin` (exact plugin basename).
- `wp_rest_write` — params: `path`, `method` (POST, PUT, PATCH, DELETE), optional `body`; core content and SEO writes use an explicit allowlist. Non-destructive custom plugin POST/PUT/PATCH calls require administrator approval. Generic plugin DELETE and sensitive credential/user endpoints are blocked.
- `uapm_sync` — params: `payload`; applies the existing UA Project Manager sync fields: projects, tasks, advertising, payment records, Pay Box defaults, SMS preferences and email templates. Freemius license records remain read-only; private SMS/API credentials are not accepted.
- `mailings_launch` — params: `campaigns` array matching the existing Web Finder mailing launch API. Campaigns are added to the existing background sending queue only after approval.
- `github_write` — params: `path`, `method` (POST, PATCH, PUT, DELETE), optional `body`; limited to repositories under `portallcomua`.

New WordPress content defaults to draft. Status is restricted to draft, pending, private, publish, or future. A publish status still requires administrator approval.

GitHub write access uses the existing Project Manager token and is approval-gated. Access to GitHub secrets, hooks, deploy keys, collaborators, environments and rulesets is blocked. Deleting a repository or the `main` branch is blocked.

## Security boundaries

- Only registered WordPress targets are accepted.
- Remote WordPress calls use HTTPS and WordPress safe HTTP requests.
- Read-only REST calls can use registered plugin namespaces, while user, application-password, authentication and global settings routes remain blocked.
- REST writes to core content and SEO routes use an explicit allowlist. Non-destructive POST/PUT/PATCH calls to custom plugin REST namespaces are also supported, but are always queued for administrator approval; DELETE and sensitive credential/user endpoints remain blocked.
- Credentials and tokens are never returned in task results.
- Unknown actions and blocked REST routes are rejected.
- Content changes, payment/Pay Box updates, mailing launches, UAPM sync writes and GitHub changes cannot run without administrator approval.
- Freemius webhook license records remain read-only.
- Arbitrary PHP/shell execution, server/file-system access, WordPress user/password management, plugin installation/deletion, GitHub secrets management and repository/main-branch deletion are not exposed.

## Examples

Create a draft post:

```json
{
  "target": "https://bookmarket.pp.ua",
  "task": {
    "action": "create_post",
    "params": { "title": "Нова стаття", "content": "<p>Текст статті.</p>", "status": "draft" }
  }
}
```

Read an SEO-capable WordPress REST route where the installed plugin exposes it:

```json
{
  "target": "https://bookmarket.pp.ua",
  "task": {
    "action": "wp_rest_get",
    "params": { "path": "wp/v2/posts/123", "query": { "context": "edit" } }
  }
}
```

Inspect a repository:

```json
{
  "task": {
    "action": "github_get",
    "params": { "path": "/repos/portallcomua/ua-project-manager" }
  }
}
```

Launch an existing mailing campaign after approval:

```json
{
  "task": {
    "action": "mailings_launch",
    "params": { "campaigns": [{ "list_id": 12, "template_id": 4, "name": "Кампанія" }] }
  }
}
```
