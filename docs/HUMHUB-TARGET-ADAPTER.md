# UA Project Manager — HumHub target adapter

Repository: portallcomua/ua-project-manager
Implementation branch: feature/humhub-target-support

## Purpose
Extend the existing UA Cloud Agent queue with a first-class HumHub target type. Keep existing WordPress targets, OAuth/MCP, GitHub integration, cron, task queue, and updater behavior unchanged.

## Protocol
The HumHub installation runs the dedicated UAPM HumHub Bridge module and exposes a fixed HTTPS API. UAPM stores a site record with type=humhub, exact base URL, encrypted dedicated bridge token, label, granted scopes, and last health check. The token must never be displayed after save.

## Initial tool/action set
Read actions (automatic):
- humhub_health
- humhub_modules
- humhub_logs_read (bounded tail, redacted)
- humhub_files_list / humhub_file_read (allowlisted roots only)
- humhub_google_auth_status (no secret values)
- humhub_locale_report
- humhub_bonus_status / humhub_bonus_report

Write actions (always awaiting_approval):
- humhub_file_write (path allowlist + expected SHA-256 + automatic private backup)
- humhub_file_rollback (backup ID only)
- humhub_google_auth_configure (non-secret fields only; secret entered by site admin)
- humhub_locale_configure (preview required; no core/vendor edits)
- humhub_bonus_settings_update and humhub_bonus_reward_save (module service methods only)

## Non-negotiable safeguards
- Do not tunnel arbitrary SSH or shell commands through the bridge.
- Do not add PHP eval, arbitrary SQL, unrestricted filesystem paths, arbitrary HTTP proxying, or return credentials.
- HTTPS only; exact registered host; block redirects and private-network destinations.
- Hash/token authentication with constant-time compare; encrypt token at rest using the existing UAPM secret-storage approach.
- Verify operation against the declared target type; a HumHub target must never be routed through WordPress Application Password code.
- Every write queues for admin approval and records exact parameters; high-risk operations require a second confirmation.
- Limit request body, response body, file size, log lines, rate, and timeout.
- Add integration tests with mocked bridge responses; test current WordPress target flows unchanged.
- Preserve existing plugin updater files, metadata, release workflow, and GitHub update mechanism byte-for-byte unless separately approved.

## Acceptance
1. Existing WordPress site connections and task execution pass regression tests.
2. HumHub bridge health check succeeds against a staging install.
3. File read is limited to allowlisted roots; traversal, symlinks, core/vendor/config and secrets are rejected.
4. File write requires expected hash, produces private backup, syntax-checks PHP, and supports rollback.
5. Logs and auth status redact secrets.
6. Google OAuth, Ukrainian localization and UABonus actions are approval-gated and use their module APIs.
7. Mobile admin can see task parameters, approve/reject, and inspect results.
