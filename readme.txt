= 1.5.67 =
* Automatically generate repository logos and illustrative screenshots for new projects in a separate background job; support WordPress, Joomla, Android, Windows and web project types.
* Use the repository logo as the generated project post's featured image, and backfill existing project posts without overwriting manually selected featured images.
* Keep project synchronization independent from image generation failures and preserve existing repository graphics.

= 1.5.66 =
* Generate a WordPress plugin icon and three illustrative interface screenshots from the GitHub source during project AI analysis; commit them to the repository assets/ folder.
* Automatically use generated assets/icon-*.png and assets/screenshot-*.png on the linked product page while keeping graphics generation failures separate from text analysis.

= 1.5.65 =
* Dispatch MCP child operations asynchronously through the dedicated legacy worker instead of executing them inline inside the AI worker request.
* Add regression coverage ensuring child task submission schedules the worker and never blocks on synchronous queue execution.

= 1.5.64 =
* Bound AI worker execution to the cPanel request budget and scan all approval-waiting tasks for completed child operations.
* Track unresolved tool failures by tool and arguments so unrelated successes cannot mask failures; matching successful retries resolve them.
* Return the MCP endpoint as the resource identifier in RFC 9728 path-scoped metadata.
* Persist OAuth access and refresh token records in wp_options and migrate valid legacy transient records on use.

= 1.5.63 =
* Fix AI worker scheduling so AI tasks run on the dedicated AI queue hook, not the legacy worker hook.
* Add structured worker results and optional independent legacy/AI queue execution for diagnostics.
* Stop legacy queue poison-pill loops after three interrupted or timed-out recoveries.
* Avoid synchronous execution of large legacy task backlogs.
* Prevent unresolved approvals from starving later completed approvals and preserve exact verification requirements across approval resumption.
* Restore RFC 9728 path-scoped OAuth resource discovery, HTTP 405 for GET /mcp, and compatibility with both site-root and MCP-endpoint resource identifiers.
* Restrict AI provider failover to the primary provider and the explicitly selected fallback.
* Make plugin release publication manual-only.

= 1.5.58 =
* Use UA Cloud Agent AI's configured provider order, fallback providers and per-provider daily token budgets for UA Multilang translation requests.

= 1.5.57 =
* Add a domain-license-checked central translation endpoint for UA Multilang. Translation requests use the centrally stored OpenAI key; no API key is sent to remote plugin installs.
* Extend the public project endpoint with configured Free/PRO plan details and the canonical product page URL.

= 1.5.51 =
* Extend the public project REST endpoint with the configured product description, Free/PRO plan features and limits, and canonical product page URL for connected plugins.
* Keep payment credentials private; expose only public plan data and the product-page destination.

= 1.5.41 =
* Fix Privat Konvert checkout initialization: print the modal and localized UPB data before footer JavaScript executes, so the purchase button opens its payment dialog.
* Validate the envelope URL before exposing Privat checkout controls.
* Remove the hard-coded «Оплата ПРО через Приват Конверт» heading from generated product pages; keep the price and payment action.
* Preserve the GitHub Releases updater and existing payment request workflow.

= 1.5.40 =
* Hide Privat Konvert-only Pay Box shortcodes unless the service is enabled, the Privat method is enabled, and a valid envelope URL is configured.
* Keep standard Freemius checkout buttons available independently of Privat Konvert settings.
* Apply the same availability rule to the generated 20% Privat discount payment block and reject invalid envelope URLs in the REST payment endpoint.

= 1.5.39 =
* Initialize the UAPM Buttons module so `[uapm_button id="..."]` shortcodes render instead of appearing as literal text.
* Preserve the existing button registry, click tracking, Pay Box purchase flow, and GitHub Releases updater.

= 1.5.36 =
* Populate an empty GitHub repository field with https://github.com/portallcomua/{system-slug} instead of the misleading owner placeholder.
* Preserve an existing saved repository URL and clarify the canonical owner in the project form.
* Preserve GitHub Releases updater compatibility.
* Fix product page URL persistence: validate the URL before saving project changes, accept the site's www alias, and show a clear error instead of silently ignoring an invalid host.
* Save the custom product-page slug and URL independently from the project slug, GitHub repository, and Pay Box alias.
* Clarify the project editor so it no longer claims the product URL is forced from the project slug.
* Preserve GitHub Releases updater compatibility.

= 1.5.34 =
* Make the product page URL field editable in the project form.
* Save custom product page URLs independently from project and Pay Box slugs.
* Keep generated product pages aligned with the saved custom page slug.
* Preserve GitHub Releases updater compatibility.

= 1.5.31 =
* Separate the legacy site-operation queue from the long-running AI conversation worker to prevent nested execution and request timeouts.
* Keep server-side queue processing alive after browser disconnects and extend the worker lock for long site audits.
* Preserve GitHub Releases updater compatibility.

= 1.5.30 =
* Convert project product pages into canonical Posts in the «Проекти» category; reuse existing records and preserve manual content.
* Synchronize project, post permalink, menu links and Pay Box aliases; redirect legacy ?page_id URLs to the canonical product URL.
* Add movable product shortcodes for descriptions, FREE/PRO plans, UAH pricing, latest GitHub downloads, Freemius checkout and the 20% Privat Konvert payment block.
* Keep the existing Pay Box identity and Crimea question workflow; show the original price and the discounted amount due.
* Preserve GitHub Releases updater compatibility.

= 1.5.28 =
* Fix the GitHub AI analysis model setting and make bulk analysis report product-page generation failures.
* Publish only complete, untouched AI-generated product pages; preserve manually edited drafts.
* Always show the Pay Box purchase action alongside FREE and PRO downloads, and disclose the 20% Privat Konvert discount.
* Apply the 20% Privat Konvert discount to the recorded amount and show the exact amount due before the buyer opens the envelope.
* Preserve the GitHub Releases updater unchanged.

= 1.5.27 =
* Fix the advertiser project selector so all active projects are listed, while projects with an existing active, pending-payment, or scheduled placement remain unavailable. Preserve the GitHub updater unchanged.

= 1.5.24 =
* Harden AI worker recovery: persist planned tool calls before side effects and each tool result immediately; interrupted calls are marked as unknown and must be checked before any retry.
* Shorten provider HTTP timeouts and bound automatic provider failover to the primary plus up to two configured fallbacks.
* Correct daily-budget exhaustion handling so a fully exhausted provider set does not cause pointless task retries.

= 1.5.23 =
* Fix critical email regex and blacklist-check bugs in Web Finder mailer (`preg_split`, subject sanitization, `cmsf_contact_is_blocked`) and UAPM Mailings (`repeat_id` newline join, unescaped subject placeholders, unsubscribe link, immediate cron scheduling).
* Add a quick "Check email sending" (test email + live SMTP status) panel directly inside Email Mailings before launching campaigns.
* Fix GitHub Updater on `update-core.php` (`force-check=1` now clears the cached release) and harden HTML release tag fallback regex.
* Fix double-escaped header sanitization in `UAPM_Settings::campaign_mail_headers()` and template hash newlines in Web Finder `db.php`.
* Add dedicated least-privilege `uapm_partner` role (`read` + `uapm_access_partner_portal`), auto-create the frontend Partner Cabinet page (`/partner/`, `[uapm_referral_portal]`) on activation/upgrade, show cabinet links upon login / in admin bar / dashboard, restrict automatic self-activation (new requests are `pending` until admin approval), fix external `/r{id}/{slug}` redirects, exact JSON license revocation matching, and timezone-consistent 30-day attribution.

= 1.5.22 =
* Publish a patch release to verify that installed sites detect GitHub Releases through WordPress Plugins → Update now.

= 1.5.21 =
* Package the referral partner enrollment update for distribution through the standard WordPress Plugins updater.
* Add an administrator workflow to activate an existing WordPress user as a referral partner by email, or create a new least-privilege Subscriber account and send the WordPress password setup email.
* Keep referral partner membership separate from WordPress roles; existing user roles are not changed.

= 1.5.19 =
* Keep reminder dates intact when older companion app versions omit the new field.
* Fix the Plugins-screen update row by forcing a fresh GitHub release check and injecting the standard Update now response for the installed plugin basename.
* Add a separate reminder date to call records, show only today's reminders above the call list, and jump to/highlight the matching domain record.
* Preserve reminder dates through CSV/XLSX import/export and mobile synchronization.

= 1.5.18 =
* Harden the GitHub updater fallback so WordPress can discover releases even when its checked-plugin transient is not populated yet; clear stale no-update entries when a newer release is found.

= 1.5.17 =
* Add the shared call list with CSV/XLSX import and export, duplicate approval, editable call outcomes, follow-up dates, and source-list merging.
* Add UUID/revision-based offline synchronization for call records between WordPress and the companion PWA, including soft-delete propagation and conflict protection.
* Sync advertiser phone, Viber and Telegram details with the companion app while preserving existing non-empty server contact data.

= 1.5.13 =
* Resume asynchronous Cloud Agent child operations reliably, route approval-required child tasks into the approval flow, and stop endless polling after 60 unsuccessful checks with an explicit failure instead of leaving tasks pending forever.
* Keep completion dependent on verified tool results and the explicit completion marker.

= 1.4.5 =
* Restore the complete project editor by using the full PHP-rendered edit page instead of extracting a partial inline form.
* Keep project descriptions, product-page links, advertising/footer settings, Pay Box, click counter, PRO panels and the Save button available.
* Preserve existing project data and the slug / URL / GitHub / Pay Box validation logic.

= 1.4.4 =
* Harden inline project editing so the full main form and its save handler are targeted consistently.
* Correct the saved product-page URL field refresh and generated link replacement after saving.
* Preserve project descriptions, automatic footer promotion banner, advertising toggles and existing project slug/URL/GitHub/Pay Box validation.

= 1.4.3 =
* Restore reliable inline project editor form targeting and refresh the saved product-page URL field.
* Keep the existing project descriptions, promotion banner/footer output, advertising settings and save controls available in the full editor.

= 1.4.2 =
* Enable authenticated Playwright browser checks from Cloud Agent for mobile, desktop or both viewports.
* Require a strong Worker Bearer token and enforce same-origin public DNS checks for every browser request, including redirects and subresources.
* Register the one-minute AI queue schedule explicitly and use an atomic database lease to prevent concurrent workers from claiming the same queue.
* Publish the standalone Cloud Agent Bridge and Playwright Worker ZIP packages with each release.

= 1.4.0 =
* Show the repeat action for completed tasks and add it to task details.
* Make task retries re-audit the live site and verify each requested change instead of trusting the previous report.

= 1.3.9 =
* Fix fatal errors in Telegram approval handling by explicitly referencing the global Cloud Agent classes from the UAPM\\PayBox namespace.

= 1.3.8 =
* Re-send existing pending Cloud Agent approval requests once so Telegram messages receive the new inline approve/reject buttons after upgrade.

= 1.3.7 =
* Restrict Telegram approval callbacks to the configured private administrator chat as an additional identity check.

= 1.3.6 =
* Add approve/reject controls to Cloud Agent AI task details and task list, resuming the exact queued operation.
* Add authenticated Cloud Agent AI task review and approval to the Android app.
* Add signed Telegram inline approval/rejection buttons and a secret-token webhook, with links to the matching AI task.

= 1.3.5 =
* Fix the Pay Box migration fatal error by calling the global UAPM_Project_Automation class from its namespaced bootstrap.
* Keep the one-time project and Pay Box migration safe so the WordPress admin can load.

= 1.3.4 =
* Enforce the canonical project slug for newly created projects, preventing project_key aliases from diverging at creation time.
* Make project slug the canonical identifier for project_key and Pay Box aliases, and reconcile existing projects.
* Separate product page URL, main website URL and optional demo URL in project editing and mobile synchronization.
* Move project ZIP backups out of public uploads and migrate legacy archives into private storage.
* Recover unsupported saved AI models using the selected provider's supported default; expand Cloud Agent security regression tests.

= 1.2.116 =
* Add authenticated remote-site capability diagnostics for the actual Application Password user; return WordPress/PHP versions and gated plugin/theme inventories, and use the diagnostic endpoint for remote plugin listing instead of the restricted core plugins REST route.

= 1.2.115 =
* Continue tasks automatically when the model returns a tool-backed report but omits the required completion marker; resume from saved evidence, avoid repeating completed actions, and stop after two verification continuations.

= 1.2.114 =
* Add an administrator-only Retry button for failed UA Cloud Agent AI tasks; create a new auditable task and instruct the agent to inspect current site state before making changes.
* Block retry for known unsafe legacy tasks #101 and #102 and matching unsafe prompt patterns.

= 1.2.113 =
* Require a real AI tool invocation before UA Cloud Agent can produce a completed report; continue in automatic tool-selection mode after the first successful tool result.
* Fail clearly when the AI tool registry is unavailable instead of silently accepting text-only model output.
* Correctly distinguish successful queued operations (`status=completed`, `error=null`) from failed or still-pending tasks; task-status/list lookups are counted as successful reads.

= 1.2.112 =
* Make the UA Cloud Agent AI administration page responsive on smartphones, including mobile-friendly task cards, forms, controls, and approval actions.

= 1.2.111 =
* Add a secure administrator-only Telegram test action in Pay Box settings, with synchronous Telegram API delivery verification and visible error feedback.

= 1.2.110 =
* Fire the Telegram approval notification hook for write tasks submitted through the authenticated REST task endpoint, matching the MCP task-creation path.
* Wait for Telegram's API response, record delivery failures in the PHP error log, and allow failed notifications to be retried instead of marking them sent.
* Correct Telegram notification line breaks.

= 1.2.109 =
* Fix the GitHub Releases updater so opening the WordPress Plugins screen bypasses the core 12-hour update-check throttle after the five-minute refresh window.
* Clear the cached GitHub release response before the forced check so newly published releases are discovered.
* Preserve the native WordPress one-click Update now installation flow.

= 1.2.108 =
* Send Telegram and Firebase push alerts when UA Cloud Agent write operations are waiting for administrator approval.
* Include the task number, requested action, target site and admin approval link in notification messages.
* Keep Telegram and push delivery independent of the optional SMS gateway and deduplicate alerts per task.

= 1.2.98 =
* Fix scheduled UA Cloud Agent AI worker retries and continuation by registering the legacy cron hook used by queued retry events.
* Keep the Pay Box duplicate-service whitelist fix from 1.2.97.

= 1.2.97 =
* Fix Pay Box whitelist resolution when duplicate service records share the same plugin slug; explicit email/domain entries are honored across matching license records.
* Add PHP regression tests for duplicate-service whitelist resolution and run them on PHP 7.4 and 8.3.
* Keep UA Cloud Agent AI mobile approvals, server-side execution, task progress and offline PWA synchronization intact.

= 1.2.96 =
* Continue UA Cloud Agent AI server-side execution with multi-round tool calls, protected asynchronous worker dispatch, persisted progress and automatic continuation.
* Add authenticated REST task creation, status retrieval and administrator approval/rejection for pending write operations, including the companion PWA.
* Preserve OAuth 2.1 MCP access for ChatGPT and Codex with scoped permissions, administrator consent and token revocation.
* Keep revision-based task synchronization and delta updates for connected clients.
* Use the shared encrypted OpenAI API key from UA Project Manager settings, with an encrypted per-agent fallback.
* Centralize module schema upgrades through UAPM_Installer and keep schema installation out of ordinary request initialization.
* Preserve existing mailing behavior without changing the global WordPress wp_mail_from filter.

= 1.2.90 =
* Refresh the GitHub release update check when an administrator opens Plugins, throttled to once every five minutes, so the native Update now action is discoverable without waiting for WordPress's 12-hour check interval.

= 1.2.89 =
* Fix autonomous AI tool schema serialization: encode the empty `properties` map for `uapm_sites_list` as a JSON object, not an array, preventing OpenAI function-schema rejection.

= 1.2.88 =
* Fix the UA Cloud Agent AI task submission button so it remains clickable; enforce the API-key requirement server-side before queueing.

= 1.2.84 =
* Make UA Cloud Agent MCP OAuth compatible with Codex in the ChatGPT desktop app, including official Codex CIMD documents and ephemeral localhost callback ports.
* Return the standard HTTP 401 WWW-Authenticate resource-metadata challenge for unauthenticated MCP tool calls.
* Add regression tests for Codex stable/callback-specific metadata URLs, loopback callback validation and OAuth challenges.
* Document the Free-compatible Codex desktop connection workflow; preserve administrator approval for all write operations.

= 1.2.83 =
* Add a remote MCP server for ChatGPT with OAuth 2.1 Authorization Code + PKCE.
* Expose read and approval-gated write tools for connected WordPress sites, UA Project Manager, mailings and portallcomua GitHub repositories.
* Add administrator consent, short-lived access tokens, rotating refresh tokens and a revoke-all control.
* Document ChatGPT account requirements and one-time connection steps.

= 1.2.82 =
* Remove the manual GitHub update-check step; use the standard WordPress plugin update notice and one-click “Update now” action.
* Keep GitHub Releases as the update source and preserve the existing UA Cloud Agent and plugin modules.

= 1.2.81 =
* Complete UA Cloud Agent for connected WordPress sites, UA Project Manager data, supported SEO REST routes, email campaigns and portallcomua GitHub repositories.
* Add read operations for sites, posts, pages, plugins, project/task/ad/payment data, contacts, templates, campaign progress, SEO REST routes and GitHub repositories.
* Add approval-gated content/plugin changes, WordPress REST writes, UAPM project/task/ad/payment/Pay Box/SMS/template sync, mailing launches and GitHub writes.
* Preserve encrypted Application Password connections and use the existing UA Project Manager GitHub token; no additional provider API setup.
* Keep Freemius webhook license records read-only and block user/password management, GitHub secrets, arbitrary code and filesystem access.
* Add administrator approval/rejection, task parameters, results and error journal.

= 1.2.80 =
* Add independent Telegram enable/disable control and fix Chat ID line handling and message formatting.
* Add native Android push delivery through Firebase Cloud Messaging, with secure device registration and server-side service-account credentials.
* Add authenticated REST endpoints for Android push-token registration and removal.
* Preserve the existing SMS gateway settings and payment activation workflows.
* Keep UA Cloud Agent and all existing Project Manager modules in the same release.

= 1.2.79 =\n* Add free Telegram push alerts for new Privat Konvert payment requests and production Freemius payment events.\n* Add secure server-side bot token and up to three Telegram Chat ID fields to Pay Box settings; never expose credentials to the PWA.\n* Keep Telegram delivery non-blocking and independent from payment creation, Freemius activation, and optional SMS gateways.\n\n= 1.2.79 =
* Add UA Cloud Agent task queue execution for safe read-only WordPress operations.
* Add encrypted Application Password connections for other HTTPS WordPress sites.
* Add authenticated REST task submission, task results and API request example.
* Keep write, delete, publish, payment and email actions disabled until explicit approval controls are implemented.

= 1.2.78 =
* Add UA Cloud Agent foundation: authenticated task gateway, site registry and task log.
* Connect the installed companion PWA to WordPress REST sync: projects, tasks, advertising, payments, Pay Box preferences, SMS preferences, contact lists and email templates.
* Add CORS headers for the companion API and WordPress current-user endpoint.
* Add REST campaign launch/progress endpoints and WP-Cron background delivery with a live admin progress table.
* Add server-side TurboSMS and SMS-Fly alerts for verified Freemius payments and new Privat Konvert requests; keep API tokens out of the PWA.
* Preserve Freemius webhook activation and existing per-service payment credentials.

= 1.2.76 =
* Add a real Pay Box whitelist test against the public PRO status resolver, including legacy `site` parameter compatibility.
* Keep `domain` as the canonical parameter while accepting legacy `site` clients.
* Activate Privat Konvert PRO immediately on redirect while keeping payment pending for administrator verification and revocation.
* Add bulk GitHub AI analysis buttons above and below the projects list, with queue progress and a detailed report link.
* Add a dedicated mailing reports page with list name, audience type, recipient count, sent/failed results, status, and completion date.
* Preserve existing mailing sources and background sending.

=== UA Project Manager ===

= 1.2.118 =
* Fix the autonomous AI tool allowlist so remote site capability checks can execute.
* Fall back to the supported gpt-4.1-mini model when a stale saved model is rejected by the API.
* Use the configured administrator token owner as a safe fallback for legacy tasks.
* Show redacted tool arguments, tool responses, and AI messages in the full task journal.


= 1.2.74 =
* Fix Pay Box inline editor saves by registering an authenticated admin-ajax.php handler and routing the AJAX form to it, with admin-post.php fallback.

= 1.2.73 =
* Fix Pay Box service and whitelist saving through an explicit authenticated JSON response; verify whitelist email/domain values after database persistence and show actionable validation errors.

= 1.2.71 =
* Register the built-in submenu pages with administrator capability fallbacks so groups are not discarded when custom project/settings capabilities are missing.

= 1.2.70 =
* Rework only the UA Project Manager admin flyout: animate its panel, remove hoverIntent interference on that item, preserve accordion groups, and prevent the closed panel from covering other WordPress menu items.
* Apply consistent administrator capability fallback to category headings and mark child menu entries before rendering.

=== UA Project Manager ===

= 1.2.60 =
* Route project editor AJAX saves through WordPress admin-ajax.php while retaining admin-post.php for non-JavaScript submissions.
* Disable automatic creation of SVG logos and screenshot-folder guide files; use only existing repository logos and manually supplied screenshots.

= 1.2.58 =
* Fix project saving: preserve project_key on ordinary edits, make GitHub optional, save Ukrainian and English marketing fields, and close the inline editor after successful save.
* Repair inline project editor scripts, TinyMCE description modal, shortcode copy/drag-and-drop, and separate screenshot upload from the main save action.
* Use GPT-4o mini by default with a supported model selector; allow AI analysis to run from AJAX polling when WP-Cron is unavailable and show progress without accumulating old notices.
* Synchronize project UA/EN email templates with Finder immediately, auto-select the project's mailing template, sort mailing templates, and record mailing attachment metadata.
* Add AI Mass Article Creator release ZIP handling and improve GitHub updater folder preservation and update metadata.
* Remove the duplicate release workflow and move project admin JavaScript into a dedicated asset.

= 1.2.57 =
* Add background AI GitHub analysis with stage-based progress, a live progress bar and a completion/error message directly below it.
* Populate the generated Ukrainian/English product and mailing fields in the open project editor when analysis completes.
* Keep inline project editors open after successful saves; refresh the project name in the list without replacing the editor row.

= 1.2.56 =
* Make project saves return immediately after database persistence; queue GitHub asset checks, product page generation, menus, banners and email templates in WP-Cron to avoid remote API timeouts blocking saves.
* Display the queued synchronization status while keeping the editor open.
* Extend the throttled migration to regenerate every existing project product page, refresh download buttons and rebuild its Ukrainian/English mailing templates after GitHub assets are prepared.

* Prevent optional GitHub/page/marketing sync failures from masking a successful project database save; return clear nonce and validation errors to the editor.
* Refresh product page URL, logo preview and sync status without closing the project editor.
* Add screenshot selection, GitHub upload and gallery preview to the project editor; fix authenticated screenshot fetching.
* Run project assets before page generation so newly detected logos appear immediately; regenerate project templates after the final product page URL is known.
* Reconcile project navigation from the actual product page status: drafts/private pages are removed, published pages are added, including cleanup for legacy links.
* Rerun the existing-project automation migration for banners, project templates, and menu cleanup.
* Fix project form saves using an explicit JSON response for inline editing, with server validation errors shown directly.
* Show project product-page menu links only while the page is published; remove links when changed back to draft/private.

Contributors: uaserver
Tags: project management, licensing, freemius, payments, tasks, outreach
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.5.66
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Central management system for WordPress plugins, projects, releases, tasks, licensing, payments, advertising, and outreach.

AI analysis can read public GitHub repositories without a personal access token. A GitHub token is only needed for private repositories or when anonymous API rate limits are reached.

== Description ==

UA Project Manager unifies project tracking, task workflows, Pay Box licensing (Freemius + instant Privat Konvert activation with administrator payment verification/revocation and whitelists), Click Counter download buttons, advertising blocks, email template management, and mobile REST synchronization in one WordPress dashboard.

Main capabilities:
* Project catalog with sortable columns, CSV export/import templates, WordPress.org links, and Project Report.
* Accordion task manager grouped alphabetically by project, preserving completed task history and full task details.
* Pay Box licensing services synced 1:1 with projects, Freemius pricing with live NBU USD/UAH exchange rate, instant Privat Konvert activation followed by administrator payment verification/revocation, and whitelist gifting.
* Embedded Click Counter download buttons inside Project edit pages.
* Advertising blocks with live visual previews, project-based advertiser creation, and site tracking.
* Email template builder with WordPress Media Library and external URL image insertion, plus direct mailing template selection.
* Collection & Outreach tools (Web Finder resumable duplicate-free discovery, Cloudflare email decoding, and UA Promo Publisher).
* Authenticated `/uapm/v1/mobile/sync` REST endpoint for offline-first Android synchronization.

== Installation ==

1. Upload the `ua-project-manager` folder to `/wp-content/plugins/` or upload the ZIP file in WordPress Plugins -> Add New -> Upload Plugin.
2. Activate the plugin through the Plugins menu in WordPress.
3. Standalone Pay Box, Web Finder, Click Counter, and Promo Publisher plugins are safely deactivated on activation without losing existing tables or settings.

== Changelog ==

= 1.5.38 =
* Add a direct Delete button beside Archive for every project; permanently removes the project and linked content while preserving financial, customer, license and installation history.
* Require an explicit confirmation before permanent deletion.


= 1.5.37 =
* Add a recurring 15-minute background GitHub release check so plugin updates appear in WordPress without manually pressing “Check for updates”.
* Keep the existing GitHub Releases package and updater compatibility.


= 1.5.26 =
* Виправлено редагування проєкту в адмінці: усунуто синтаксичну помилку JS у транслітерації (`undefined` → `й`), прибрано зайвий закриваючий `</div>`, додано чітку верстку полів форми та вибору статусу (`Активний` / `У розробці` / `Призупинений` / `Архівний`).
* Змінено HTML-банер проєкту за замовчуванням на код HyperHost (заміна користувачем на власний HTML зберігається без перезапису).
* Шаблони розсилок на сайті та у REST API для додатка тепер показують лише шаблони активних проєктів і загальні шаблони; у «Списку шаблонів» всі шаблони залишаються доступними для редагування.
* Оновлено розсилки: живі прогрес-бари, лічильники «Всього», «В черзі», «Успішно», «Помилки», кнопки «Пауза» / «Продовжити» без повторного відправлення вже надісланим адресам, коректне завершення статусу та автооновлення таблиці.
* Покращено надійність `UAPM_Cloud_Agent_AI`: збільшено таймаут LLM до 40с, відновлення завислих задач за 4 хв, виправлено підтвердження верифікації для дочірніх задач, додано перевірку JSON аргументів та скасування задач на льоту, експоненційний backoff без марних повторів при помилках ключів.

= 1.5.25 =
* Fix settings-save nonce collision in UA Project Manager Settings (test-mail button used default `_wpnonce`, blocking saving settings).
* Harden GitHub Releases updater: add fast rate-limit-free `Location` redirect fallback before HTML parsing, add 5-minute negative caching, stop remote HTTP calls inside `site_transient_update_plugins` read filter, prevent triple GitHub requests on Plugins screen, bump download timeout to 60s, add `UAPM_BASENAME` fallback to `plugin_information`, and add manual «Перевірити оновлення» row link + diagnostics panel in Settings.
* Fix literal `\n` join and duplicate `extract_emails()` call in manual mailings recipient list.
* Fix single-backslash path traversal check in Cloud Agent REST path validation.
* Update GitHub Actions `auto-release.yml` so version bumps or missing release tags publish automatically without needing `[release]` in commit messages.

= 1.4.6 =
* Add live alias consistency checks for system slug, product page URL, GitHub repository, and Pay Box service.
* Keep GitHub repository renames manual; product page and Pay Box use the existing safe synchronization flow.


= 1.2.72 =
* Restore the stable WordPress admin submenu behavior and accordion initialization.
* Preserve current modules and the 1.2.71 submenu capability fallback.


= 1.2.52 =
* Fix project form validation: mark all invalid fields, focus the first error and move to the next after correction.
* Keep the inline project editor open after a successful save and show a success message.
* Accept GitHub URLs or owner/repository input and normalize repository links.
* Show the generated project-page URL separately from the optional main website/demo URL.
* Generate project pages before mailing templates and promotion blocks so their links are included on first save.
* Automatically create tracked FREE/PRO download buttons and embed them on project pages.
* Use an existing project logo from the repository when available; never generate or upload a replacement logo automatically.
* Keep product screenshots manual: the owner selects and uploads real screenshots from the actual product interface.
* Add a WordPress Media Library multi-select uploader that pushes real screenshots to each linked GitHub repository and shows screenshot previews in the project form.
* Refresh generated published product pages only when their content has not been manually edited; preserve manually edited pages.
* Keep auto-generated project promotion banners synchronized with the product page URL while preserving custom banners and visibility settings.
* Reconcile project navigation so menu items point to the generated product page, remove stale draft-post menu links and duplicate links, and preserve unrelated menu items.
* Remove only unedited duplicate product pages generated by UA Project Manager; manually edited pages are preserved.
* Backfill default project promotion banners and menu reconciliation for existing registered projects in a background queue.
* Use the shared GitHub API token for private repository reads and explicit screenshot uploads; project asset discovery is read-only.
* Automatically create a default project promotion banner and show its preview in the project form.
* Add permanent project deletion from the archive only, cleaning linked pages, menus, buttons and project-owned records while preserving payment/customer/license history.


= 1.2.51 =
* Add a visible one-click GitHub update check link directly to the UA Project Manager row on the WordPress Plugins page.
* Clear the plugin release cache and WordPress update transient before forcing a fresh release check.


= 1.2.50 =
* Protect manually edited product-page drafts from being overwritten by automatic regeneration.
* Keep generated product pages synchronized only while their content remains unchanged by an editor.


= 1.2.49 =
* Add a queued AI analysis action for every active project with a GitHub repository, including Android, Windows, Web/PWA and other project types.
* Preserve manually edited product descriptions, PRO benefits and mailing copy when AI analysis is rerun.
* Generate and migrate missing product pages for all project platforms while reusing existing aliases and avoiding duplicate pages.
* Add permanent, FREE and PRO download URL fields and platform-specific release asset links.
* Read current product logos and screenshot galleries directly from GitHub repository assets; add a responsive image lightbox.
* Apply the shared domain sender to WordPress mail, with configurable delivery intervals, hourly/daily limits, queue recovery and a real test email.
* Improve GitHub token reuse for private repository analysis, release metadata and self-updates.


= 1.2.48 =
* Add one global sender address and Reply-To for all UAPM and Web Finder mailings.
* Add a real test email with delivery diagnostics.
* Queue project mailings one recipient at a time with configurable delay and hourly/daily limits.
* Apply the global mailing sender and limits to embedded Web Finder mail.


= 1.2.43 =
* Hide the legacy manual payments and license admin screens from navigation; retain Freemius/Pay Box webhooks and internal PRO verification.
* Replace manual payment dashboard cards with a Pay Box services entry.


= 1.2.42 =
* Display the actual plugin header version on the global settings page and admin section footers.


= 1.2.41 =
* Read the plugin version from its main header in admin page headers.
* Show the latest GitHub release version in project lists instead of the placeholder 1.0.0.
* Keep the OpenAI key test result at its section and remove the redundant API billing explanation.
* Remove the Activity Feed page from the menu while retaining internal event logging.
* Handle GitHub bad-credential responses without allowing an invalid saved token to mask public repository access.


= 1.2.39 =
* Show clear success/error feedback after testing the saved OpenAI API key.
* Improve Ukrainian settings labels and project header version display.
* Default project listing link to https://uaserver.pp.ua/ and use compact checkbox controls for project advertising options.


= 1.2.31 =
* Add partial partner payouts with cash and card methods, detailed payment records, and remaining balance tracking.
* Show payout history to both administrators and partners.
* Add a configurable destination for the general partner link to the product collection.

= 1.2.30 =
* Add hierarchical partner commission rates: partner/project, partner default, project default, and system default.
* Connect confirmed Pay Box receipts to the shared referral payout ledger with duplicate protection.
* Improve Freemius commission idempotency and preserve existing partner history and legacy manager overrides.

= 1.2.29 =
* Add automatic migration for the resumable Finder mailing progress column on existing installations.


= 1.2.28 =
* Add Finder saved website lists as mailing sources alongside collected email lists.
* Extract and deduplicate all email addresses from both site email fields and exclude the global Finder blacklist.
* Use per-site Finder template variables and the configured Finder email footer.
* Save sending progress and resume after hourly/daily Finder rate limits without repeating already processed addresses.
* Make Pay Box service names clickable, add a return link to the service list from the editor, and sort services alphabetically by name.


= 1.2.20 =
* Added automatic draft product-page creation for WordPress projects when a GitHub repository is saved.
* Product pages import the repository HTML template, latest release version, and permanent Free/PRO release asset links.
* Added project-form controls for previewing, editing, and refreshing the generated product page.
* Added the UA Pay Box checkout shortcode to generated product pages.
* Preserved GitHub repository settings during partial project updates and fixed GitHub defaults on new project creation.

= 1.2.19 =
* Preserve purchaser email on UA Admin Menu domain-bound Privat Konvert licenses so the same buyer can activate a localhost copy.
* Enforce the one-public-domain restriction for manually confirmed UA Admin Menu purchases.


= 1.2.18 =
* Restore backward-compatible authenticated task sync endpoints for previously installed Android app versions.
* Preserve the existing mobile/sync API and use UUID-based task upserts to prevent duplicate tasks during retries.

= 1.2.15 =
* Enforce a single production-domain activation for UA Admin Menu licenses, with the purchaser's localhost copy allowed.
* Allow all administrators on the licensed domain to use the same active PRO entitlement.
* Add a non-destructive Pay Box database migration for domain-bound Freemius licenses.

= 1.2.11 =
* Fixed Click Counter admin page registration order so its submenu is registered after the UA Project Manager parent menu.
* Added administrator fallback for the main menu when the custom capability is missing.
* Removed the separate Edit Button menu entry; clicking a button title opens its edit form in the Buttons list.
* Preserved existing button posts, click counters, and collected email tables.


= 1.2.9 =
* Export & Import: custom project CSV fields, fixed `wporg_url` export, template load/save/delete fixes, plus CSV export/import for payments and Pay Box services.
* Projects Form & Pay Box: collapsed creation form, sortable headers, removed GitHub Repository & GitHub Branch from Project edit UI (preserving DB values), default author `UAServer`, full Privat Konvert + anti-bot check + audio rejection + Whitelist + manual PRO confirmation + live NBU Freemius sync.
* Localization: automatic Ukrainian (`uk*`) / English switching across dashboard, projects, tasks, payments, and reports.
* Tasks: alphabetical vertical project FAQ accordion tabs, persistent completed tasks, expandable task details, fixed deleted task counting.
* Project Report: live GitHub version comparison, Freemius/Privat status, inline editing.
* Advertising: visual banner preview, create advertiser from project, attach block to project, active sites table.
* Email Templates & Mailings: WP Media Library & URL image insertion in templates and mailing composer.
* Web Finder & Promo Publisher: resumable duplicate-free zone/domain discovery, HTTPS/HTTP/www fallback, Cloudflare `cfemail` decoding, embedded & enhanced Promo Publisher.
* Mobile Sync: bidirectional `/uapm/v1/mobile/sync` endpoint and upgraded offline Android SQLite client (`v1.2.9`).
