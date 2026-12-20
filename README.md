## 1.2.81
- Complete UA Cloud Agent for connected WordPress sites, UA Project Manager data, supported SEO REST routes, email campaigns and portallcomua GitHub repositories.
- Add approval-gated site/content, plugin, UAPM project/task/ad/payment/Pay Box/SMS/template sync, mailing and GitHub write actions, with task journal and API documentation.

## 1.2.75
- Add top and bottom bulk GitHub AI marketing analysis actions to the projects list, with visible queue progress and a link to detailed analysis.
- Add a dedicated mailing reports page showing saved list name, audience type (sites or email contacts), recipient count, sent and failed totals, status, and send completion date.
- Keep existing mailing recipient sources, campaign history, and queued delivery behavior.

## 1.2.63
- Automatically resume Web Finder contact campaigns after hourly, daily, or interval rate limits.
- Persist campaign sent/failed counts before pausing at a rate limit.
- Send Finder site emails one recipient at a time to protect recipient privacy and apply limits per message.
- Remove the mail-failure callback on all rate-limit and send paths.

## 1.2.62
- Retry project saves through admin-post.php if the admin-ajax.php request returns HTTP 404; both paths return JSON for AJAX saves.
- Detect AJAX saves using WordPress's AJAX context and an explicit request flag, not only the X-Requested-With header.
- Fix the public projects REST API to return the saved website_url field.

## 1.2.61
- Fix project form endpoint by passing the canonical WordPress admin-ajax.php URL directly to the admin script.
- Prevent project saves from silently falling back to admin-post.php when the AJAX endpoint is unavailable.

## 1.2.60
- Route project editor AJAX saves through WordPress admin-ajax.php while retaining admin-post.php as the non-JavaScript fallback.
- Disable automatic creation of repository logos and screenshot-folder guide files; only discover existing logos.
- Keep project screenshot uploads manual.

## 1.2.59
- Submit project editor AJAX saves through WordPress admin-ajax.php while retaining admin-post.php as the non-JavaScript fallback.
- Register a dedicated authenticated wp_ajax handler for project saves.

## 1.2.57
- Keep the inline project editor open after saving; refresh the list label without replacing the editor.
- Run GitHub AI marketing analysis in a background job with stage progress and a completion/error message.
- Update generated UA/EN copy fields in the editor when analysis completes.

## 1.2.47
- Synchronize project-generated mailing templates with the mailing campaign template library.
- Sort mailing templates alphabetically and load the selected template details through AJAX.
- Keep the template editor blank on first open and provide a clear action to create an independent custom template.
- Preserve manually edited mailing templates when project data is synchronized.

# UA Project Manager 1.2.29

Єдиний WordPress-плагін для керування проєктами, платіжними послугами, пошуком сайтів, контактами, email-розсилками та рекламними розміщеннями.

## Pay Box device registration — 1.2.17

- Public REST endpoint: `POST /wp-json/upb/v1/device/register`.
- Registers a stable installation UUID in a public network for a configured PRO service.
- FREE permits two active devices on the same public network; a third device is denied unless its email/domain has an active Freemius or Privat Konvert PRO entitlement.
- Device activity expires after 30 days without a heartbeat, so retired computers eventually release their slot.
- The server groups devices by a salted hash of the request's public IP address; the raw IP is not stored.
- No Freemius secret or Privat Konvert credentials are sent to the desktop application.

## Click Counter — виправлена навігація 1.2.11

- Адмін-сторінка реєструється після батьківського меню UA Project Manager.
- Єдина сторінка списку: `admin.php?page=uacc`.
- Редагування відкривається натисканням на назву кнопки: `admin.php?page=uacc&id=ID`.
- Окремого пункту меню «Редагувати кнопку» немає.
- Таблиці `uacc_emails` та `uacc_counters` і записи кнопок не видаляються під час оновлення.

## Розсилки через Web Finder — 1.2.29

- У модулі «Розсилки проєктів» можна вибрати збережений список сайтів Finder (cmsf_sites) або список зібраних email (cmsfc_contacts).
- Для списку сайтів беруться адреси з полів email та emails; кілька адрес в одному записі розділяються комами, крапками з комою або пробілами.
- Адреси дедуплікуються та перевіряються за глобальним блеклистом Finder.
- Для великих списків відправлення зупиняється на ліміті Finder зі збереженням останньої адреси; кнопку «Продовжити» можна натиснути пізніше без повторного надсилання вже обробленим адресатам.
- Використовується стандартний підпис Finder із налаштувань розсилки.
- Під час оновлення автоматично додається поле прогресу для продовження розсилки на вже встановлених сайтах.
- Для розсилок зі списку сайтів доступні мітки {domain}, {url}, {site_title} і {site} з даними конкретного сайту.
- Назви послуг Pay Box у таблиці відкривають редагування; у формі редагування пункт «Оплати» в навігаційному ланцюжку повертає до списку послуг. Список послуг відсортовано за назвою.

## Єдине джерело даних

- **Проєкти** — головний довідник. Проєкт має стабільний ID, назву, slug, тип і статус.
- **UA Pay Box** — окремі типи послуг: **PRO / ліцензія** та **Розміщення реклами**. Автоматична синхронізація проєктів створює або оновлює тільки PRO-послуги; рекламні послуги не змішуються з ліцензіями.
- **UA Web Finder — збір сайтів** — пошукові та імпортовані списки можна пов’язати з одним або кількома проєктами.
- **UA Web Finder — контакти / розсилки** — списки зібраних email також можна пов’язати з проєктами; кампанії та шаблони зберігаються в наявних таблицях Finder.
- **Синхронізація** — окрема сторінка показує кількість проєктів, послуг Pay Box, списків Finder, сайтів, email і кампаній. Звідти можна вручну повторити зв’язування проєктів з Pay Box.

Зв’язки Finder з проєктами зберігаються за ID, тому перейменування проєкту не руйнує їх. Старі таблиці й записи Pay Box та Finder не очищаються.

## Реклама

Оновлення 1.5.27 додає два незалежні місця для кожного проєкту:
- `footer` — горизонтальний банер у футері;
- `right` — вертикальний банер у правій колонці.

Той самий проєкт може одночасно мати окрему кампанію у футері та праворуч. Для одного місця допускається лише одна активна/очікувана кампанія на проєкт. Старі кампанії автоматично залишаються у футері. REST endpoint підтримує `/wp-json/uapm/v1/ad/{project}?placement=footer` або `?placement=right`.

Модуль «Реклама» дозволяє:

- створювати рекламодавців із сайтом, email, телефоном, Viber і Telegram;
- створювати кілька рекламних блоків для одного рекламодавця;
- обирати кілька проєктів, для яких дозволено рекламу;
- завантажувати банер або вставляти HTML-код, задавати цільове посилання;
- задавати ціну за місяць, валюту UAH/USD і період розміщення;
- створювати кампанії без автоматичного створення платежу;
- вручну вносити фактично отримані платежі в UAH/USD (Приват Конверт або готівка); внесення платежу активує кампанію;
- рахувати покази та кліки з обмеженням повторних показів з однієї IP-адреси протягом 24 годин;
- надсилати щомісячні звіти рекламодавцям;
- надсилати нагадування за 7 днів і в день завершення розміщення без checkout-посилань;
- позначати завершені кампанії як «Завершено» та показувати адміністратору попередження про терміни розміщення.

### Google AdSense

- Publisher ID налаштовується один раз у меню «Реклама → Налаштування реклами».
- Для кожного вебпроєкту / PWA Google AdSense вмикається окремим перемикачем у картці проєкту.
- Конфігурація AdSense передається через REST endpoint `/wp-json/uapm/v1/project-config/{project-slug}`.
- Site Kit by Google спрощує підключення AdSense та показує статистику. Якщо дозволити Site Kit вставляти код, Auto Ads працюватиме на всьому відповідному WordPress-сайті, без перемикача на рівні проєкту.
- Для окремого керування проєктами: підключи AdSense у Site Kit, але не дозволяй йому вставляти код; використовуй згенерований у картці проєкту WordPress/PWA snippet від UA Project Manager. Обери лише один спосіб вставлення коду, щоб уникнути дублювання.
- Кожен домен потрібно додати до AdSense та дочекатися окремого схвалення Google; Auto Ads потрібно ввімкнути в кабінеті AdSense.
- Для Android APK AdSense не вмикається; для них залишаються кампанії реальних рекламодавців.
- Автоматична оплата, renewal та Freemius checkout для рекламних кампаній вимкнені. Freemius для PRO/ліцензій інших сервісів не змінюється.

### Налаштування рекламного проєкту

У формі проєкту доступні:
- посилання «Всі проєкти» та перемикач відображення;
- HTML banner та перемикач відображення;
- прапорець «Доступний для розміщення реклами»;
- згенеровані shortcode, REST-адреси та окремий JavaScript-код для вебдодатків / PWA.

Рекламні платежі вносяться адміністратором вручну після фактичного отримання коштів. Автоматичні рекламні платежі через Freemius не використовуються. PRO-послуги та їхні Freemius-інтеграції залишаються окремими.

## Оновлення

Оновлення інтегроване у стандартний механізм WordPress через Update URI для GitHub (`update_plugins_github.com`). Коли виходить нова стабільна версія, у **Плагіни** WordPress показує звичайне повідомлення про оновлення та посилання **«Оновити зараз»**. Окремо шукати реліз на GitHub або запускати ручну перевірку не потрібно. Версія та ZIP беруться з останнього стабільного GitHub Release; updater використовує стабільний файл `ua-project-manager.zip`.

Файл .github/workflows/auto-release.yml читає Version з головного PHP-файлу, перевіряє наявність відповідного tag, збирає ZIP та публікує GitHub Release. WordPress updater бере останній опублікований release з цього репозиторію.

Публічне посилання на завантаження останньої версії:
https://github.com/portallcomua/ua-project-manager/releases/latest/download/ua-project-manager.zip

Версійні ZIP та нотатки релізу:
https://github.com/portallcomua/ua-project-manager/releases/latest

Ручне складання ZIP доступне через GitHub Actions → Manual plugin ZIP build.

## Безпечне оновлення

Не видаляйте окремі UA Pay Box та UA Web Finder, доки не перевірено перенесення всіх робочих сценаріїв на вбудовані модулі. Вбудований модуль використовує ті самі таблиці й опції, але остаточну поведінку треба перевіряти на робочому сайті.

## Перевірки перед публікацією

1. PHP syntax check для всіх PHP-файлів (PHP 7.4).
2. Перевірка складання ZIP та його структури.
3. Перевірка оновлення через GitHub Release.
4. Ручна перевірка на тестовому WordPress: проєкти, Pay Box, пошук, email-списки, кампанії, рекламні блоки, звіти та ручне внесення оплат рекламних кампаній.


## Виправлення навігації 1.2.1

- Усі шість сторінок Web Finder реєструються централізовано в одному меню.
- Посилання формуються через `admin.php?page=SLUG`; прямі адреси виду `/wp-admin/uapm-finder-...` не використовуються.
- «Списки email» відкриває сторінку контактів і збережених email-списків; «Списки сайтів» відкриває окремий список результатів пошуку.
- Окреме меню Pro не реєструється, оскільки Web Finder працює як вбудований модуль UA Project Manager і не має окремої сторінки активації.


## Робота з матеріалами проєктів

Усі інструменти підготовки контенту доступні безпосередньо в картці проєкту основного меню «UA Project Manager»:

- формування опису продукту, тексту для сайта, Facebook та email;
- збереження й редагування матеріалів у картці проєкту;
- використання вручну підготовленого логотипа та реальних скриншотів інтерфейсу (автоматичне створення графіки вимкнено);
- підготовка SEO-метаданих і чернетки WordPress;
- прив’язка створеного email-шаблону до проєкту.

Завдання, звіти, платежі, налаштування та інтеграції використовують відповідні наявні екрани менеджера. Окреме меню або сторінка PRO не створюються. Додаткові матеріали зберігаються окремо від основних записів проєктів, тому оновлення не перезаписує картки та платежі.


## Latest update — 1.2.46

- Automatically create or backfill Ukrainian and English project mailing templates for existing projects after update.
- Preserve manually edited mailing template content.
- Create a draft post in the «Проекти» category for each project and add it as a child item under an existing «Проекти» navigation item.


## UA Cloud Agent — ChatGPT MCP

UA Cloud Agent exposes a remote MCP endpoint with OAuth 2.1 Authorization Code + PKCE. It lets supported ChatGPT workspaces discover tools for connected WordPress sites, UA Project Manager, mailings and GitHub repositories owned by portallcomua. All write actions remain in the WordPress administrator approval queue. See [the connection and API guide](docs/ua-cloud-agent-api.md#connect-chatgpt-using-mcp).
