# UA Cloud Agent API

UA Cloud Agent is built into UA Project Manager. It provides a protected task queue for the main WordPress site, registered WordPress sites, UA Project Manager data, supported SEO REST routes, email campaigns and GitHub repositories owned by `portallcomua`.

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
- `wp_rest_get` — read an allowlisted REST route. Params: `path`, optional `query`.
- `uapm_snapshot` — read the existing UA Project Manager mobile-sync snapshot, including projects, tasks, advertising, payment records/statuses, read-only Freemius license records, Pay Box/SMS preferences, contact lists, email templates and campaign data.
- `mailings_progress` — read the status of queued Web Finder email campaigns.
- `github_get` — GET a GitHub API path under `/repos/portallcomua/{repo}/...`.

Allowed WordPress REST namespaces for `wp_rest_get` / `wp_rest_write`: selected `wp/v2` content, taxonomy, media, comments and plugin routes; `uapm/v1`; and `yoast/v1`, `rankmath/v1`, `aioseo/v1` where the installed plugin exposes them. User and settings routes are not exposed.

## Actions requiring administrator approval

- `create_post`, `create_page` — params: `title` (required), optional `content`, `excerpt`, `slug`, `status`.
- `update_post`, `update_page` — params: `id`, plus fields to change.
- `delete_post`, `delete_page` — params: `id`; permanent deletion.
- `activate_plugin`, `deactivate_plugin` — params: `plugin` (exact plugin basename).
- `wp_rest_write` — params: `path`, `method` (POST, PUT, PATCH, DELETE), optional `body`; restricted to allowlisted WordPress/SEO routes. Plugin deletion is blocked.
- `uapm_sync` — params: `payload`; applies the existing UA Project Manager sync fields: projects, tasks, advertising, payment records, Pay Box defaults, SMS preferences and email templates. Freemius license records remain read-only; private SMS/API credentials are not accepted.
- `mailings_launch` — params: `campaigns` array matching the existing Web Finder mailing launch API. Campaigns are added to the existing background sending queue only after approval.
- `github_write` — params: `path`, `method` (POST, PATCH, PUT, DELETE), optional `body`; limited to repositories under `portallcomua`.

New WordPress content defaults to draft. Status is restricted to draft, pending, private, publish, or future. A publish status still requires administrator approval.

GitHub write access uses the existing Project Manager token and is approval-gated. Access to GitHub secrets, hooks, deploy keys, collaborators, environments and rulesets is blocked. Deleting a repository or the `main` branch is blocked.

## Security boundaries

- Only registered WordPress targets are accepted.
- Remote WordPress calls use HTTPS and WordPress safe HTTP requests.
- Credentials and tokens are never returned in task results.
- Unknown actions and non-allowlisted REST routes are rejected.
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
