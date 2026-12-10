# UA Cloud Agent API

UA Cloud Agent is included in UA Project Manager. Endpoint: `/wp-json/uapm-cloud-agent/v1/tasks`.

## Authentication
Generate the key in **UA Project Manager → UA Cloud Agent**. Send it as `Authorization: Bearer YOUR_KEY`. Only an HMAC hash is stored.

For the main site omit `target`. For another site pass its exact registered HTTPS URL. Remote sites require a WordPress username and Application Password, encrypted at rest.

## Submit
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

Read actions enter the queue. Every write action is stored as `awaiting_approval` and cannot run until an administrator approves it in the UA Cloud Agent screen.

## Read actions
- `site_info` — site details and versions.
- `list_sites` — registered sites, without credentials.
- `list_posts`, `list_pages` — params: `per_page` (1–50), `status`.
- `get_post`, `get_page` — params: `id`.
- `list_plugins` — installed plugin inventory and active state.

## Approval-gated actions
- `create_post`, `create_page` — params: `title` (required), optional `content`, `excerpt`, `slug`, `status`.
- `update_post`, `update_page` — params: `id`, plus fields to change.
- `delete_post`, `delete_page` — params: `id`; permanent deletion.
- `activate_plugin`, `deactivate_plugin` — params: `plugin` (exact plugin basename, e.g. `akismet/akismet.php`).

New content defaults to draft. Status is restricted to draft, pending, private, publish, or future. Even a requested publish operation requires approval.

## Read task results
- GET `/wp-json/uapm-cloud-agent/v1/tasks?limit=20`
- GET `/wp-json/uapm-cloud-agent/v1/tasks/123`

Statuses: `pending`, `awaiting_approval`, `processing`, `completed`, `failed`, `rejected`.

## Boundaries
Only registered targets are accepted. Remote calls use WordPress safe HTTP requests. Credentials are never returned. Unknown actions are rejected. No arbitrary PHP/code or filesystem access, user/password management, plugin install/delete, payments, licenses, or email campaign sending is exposed. Remote plugin inventory/control depends on the remote site's WordPress REST plugin controller and the Application Password user's capabilities.
