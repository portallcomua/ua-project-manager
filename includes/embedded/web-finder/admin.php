<?php
namespace UAPM\WebFinder;

if (!defined('ABSPATH')) exit;

add_action('admin_menu', function () {
    // Усі сторінки Web Finder реєструються в одному місці після
    // реєстрації батьківського меню UA Project Manager.
    $pages = array(
        array('Пошук сайтів', 'Пошук сайтів', 'uapm-finder-search', __NAMESPACE__ . '\\cmsf_page_search'),
        array('Імпорт доменів', 'Імпорт доменів', 'uapm-finder-import', __NAMESPACE__ . '\\cmsf_page_import'),
        array('Списки сайтів', 'Списки сайтів', 'uapm-finder-lists', __NAMESPACE__ . '\\cmsf_page_lists'),
        array('Збір email та контакти', 'Списки email', 'uapm-finder-contacts', __NAMESPACE__ . '\\cmsfc_admin_page'),
        array('Обзвон', 'Обзвон', 'uapm-finder-calls', __NAMESPACE__ . '\\cmsfc_call_page'),
        array('Шаблони листів Finder', 'Шаблони листів', 'uapm-finder-templates', __NAMESPACE__ . '\\cmsf_page_templates'),
        array('Налаштування Web Finder', 'Налаштування Finder', 'uapm-finder-settings', __NAMESPACE__ . '\\cmsf_page_settings'),
    );

    foreach ($pages as $page) {
        add_submenu_page(
            'uapm',
            $page[0],
            $page[1],
            'uapm_manage_projects',
            $page[2],
            $page[3]
        );
    }
}, 20);

add_action('admin_enqueue_scripts', function () {
    $page = $_GET['page'] ?? '';
    if (!in_array($page, ['uapm-finder-search', 'uapm-finder-import', 'uapm-finder-lists', 'uapm-finder-templates', 'uapm-finder-settings'], true)) return;
    wp_enqueue_style('cmsf-admin', CMSF_URL . 'assets/admin.css', [], CMSF_VERSION);
    if ($page === 'uapm-finder-templates') { wp_enqueue_media(); wp_enqueue_editor(); }
    $admin_deps = $page === 'uapm-finder-templates' ? ['wp-editor'] : [];
    wp_enqueue_script('cmsf-admin', CMSF_URL . 'assets/admin.js', $admin_deps, CMSF_VERSION, true);
    $s = cmsf_settings();
    wp_localize_script('cmsf-admin', 'CMSF', [
        'ajax' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('uapm_cmsf'),
        'exportUrl' => admin_url('admin-post.php'),
        'exportNonce' => wp_create_nonce('uapm_cmsf_export'),
        'page' => $page,
        'projects' => class_exists('UAPM_Projects') ? array_map(function($p){ return array('id'=>(int)$p->id,'name'=>$p->name); }, \UAPM_Projects::get_all(array('status'=>'active','limit'=>200,'orderby'=>'name','order'=>'ASC'))) : array(),
        'listsUrl' => admin_url('admin.php?page=uapm-finder-lists'),
        'concurrency' => (int)$s['concurrency'],
        'delay' => max(10, (int)$s['delay'], class_exists('\\UAPM_Settings') ? absint(\UAPM_Settings::get('mail_interval_seconds', 60)) : 10),
        'engines' => cmsf_engines(),
        'openList' => (int)($_GET['list'] ?? 0),
        'templatesUrl' => admin_url('admin.php?page=uapm-finder-templates'),
        'locale' => cmsf_is_english_locale() ? 'en' : 'uk',
        'translations' => cmsf_is_english_locale() ? cmsf_i18n_dictionary() : [],
    ]);
});

function cmsf_pills($name, $items, $checked = []) {
    foreach ($items as $val => $label) {
        printf('<label class="cmsf-pill"><input type="%s" name="%s" value="%s"%s><span>%s</span></label>',
            $name === 'site_type' ? 'radio' : 'checkbox', esc_attr($name), esc_attr($val), in_array($val, $checked, true) ? ' checked' : '', esc_html($label));
    }
}

function cmsf_target_list_picker() {
    $lists = cmsf_lists_all();
    echo '<label class="cmsf-wide"><span>Куди зберігати знайдені сайти (повторний запуск без дублів)</span><select name="target_list_id">';
    echo '<option value="0">+ Створити новий список</option>';
    foreach ($lists as $l) {
        $cnt = (int)($l['stats']['ok'] ?? 0) + (int)($l['stats']['queued'] ?? 0) + (int)($l['stats']['rejected'] ?? 0) + (int)($l['stats']['failed'] ?? 0);
        echo '<option value="' . (int)$l['id'] . '">' . esc_html('Додати до існуючого #' . (int)$l['id'] . ': ' . $l['name'] . ' (' . $cnt . ' сайтів)') . '</option>';
    }
    echo '</select><small class="description">Якщо обрати існуючий список, нові домени додадуться без дублювання вже зібраних, а сканування рейтингу зони продовжиться з останньої позиції.</small></label>';
}
function cmsf_project_picker() {
    if (!class_exists('UAPM_Projects')) return;
    $projects = \UAPM_Projects::get_all(array('status' => 'active', 'limit' => 200, 'orderby' => 'name', 'order' => 'ASC'));
    if (!$projects) return;
    echo '<label class="cmsf-wide"><span>Пов’язані проєкти з головного блоку (можна вибрати декілька)</span><select name="project_ids[]" multiple size="4">';
    foreach ($projects as $project) echo '<option value="' . (int)$project->id . '">' . esc_html($project->name) . '</option>';
    echo '</select></label>';
}

function cmsf_page_search() {
    if (!cmsf_can_manage()) return;
    $platforms = array_combine(cmsf_platforms(), cmsf_platforms());
    $s = cmsf_settings();
    $def_limit = max(50, (int)($s['search_max_domains'] ?? 500));
    ?>
    <div class="wrap cmsf" data-page="search">
        <?php if (class_exists('\\UAPM_Admin')) { \UAPM_Admin::render_breadcrumb('Збір і розсилка', 'Пошук сайтів'); } ?>
        <h1>Пошук сайтів</h1>
        <div class="cmsf-card">
            <div class="cmsf-presets">
                <label><span>Шаблон пошуку (збережені параметри)</span><select id="cmsf-preset"><option value="">— обрати збережений шаблон —</option></select></label>
                <button type="button" class="button" id="cmsf-preset-save">Зберегти поточні параметри як шаблон</button>
                <button type="button" class="button button-link-delete" id="cmsf-preset-del">Видалити шаблон</button>
                <span id="cmsf-preset-msg" class="cmsf-msg"></span>
            </div>
            <form id="cmsf-search-form" onsubmit="return false">
                <div class="cmsf-grid">
                    <label class="cmsf-wide"><span>Назва нового списку</span><input type="text" name="name" placeholder="Напр.: Joomla · Україна (залиште порожнім — назва буде автоматична)"></label><?php cmsf_target_list_picker(); ?>
                    <?php cmsf_project_picker(); ?>

                    <fieldset class="cmsf-wide"><legend>CMS / платформа / плагін (можна кілька; без вибору = будь-яка визначена CMS)</legend>
                        <div class="cmsf-pills"><?php cmsf_pills('cms', $platforms); ?></div>
                    </fieldset>
                    <fieldset><legend>Країна</legend>
                        <div class="cmsf-pills"><?php cmsf_pills('regions', ['ua' => 'Україна', 'eu' => 'Європа', 'us' => 'США', 'world' => 'Увесь світ'], ['ua']); ?></div>
                    </fieldset>
                    <fieldset><legend>Мова сайту</legend>
                        <div class="cmsf-pills"><?php cmsf_pills('languages', ['uk' => 'Українська', 'ru' => 'Російська', 'en' => 'Англійська', 'any' => 'Будь-яка'], ['uk']); ?></div>
                    </fieldset>
                    <label><span>Тип сайту</span>
                        <select name="site_type"><option value="any">Будь-який</option><option value="shop">Лише інтернет-магазини</option><option value="catalog">Лише каталоги / оголошення</option></select>
                    </label>
                    <label><span>Ліміт доменів для перевірки</span>
                        <select name="limit"><?php $opts = array_unique([100, 500, 1000, 5000, 20000, $def_limit]); sort($opts); foreach ($opts as $opt) { printf('<option value="%d"%s>%d</option>', $opt, selected($def_limit, $opt, false), $opt); } ?></select>
                    </label>
                    <label><span>Категорії (через кому)</span><input type="text" name="categories" placeholder="одяг, меблі, автозапчастини"></label>
                    <label><span>Теги / ключові слова</span><input type="text" name="tags" placeholder="опт, виробник"></label>
                    <label class="cmsf-wide"><span>Додатковий запит (для пошуковиків)</span><input type="text" name="query" placeholder="необов'язково"></label>

                    <label class="cmsf-wide cmsf-check"><input type="checkbox" name="require_terms" value="1"> Відсіювати сайти, на головній сторінці яких немає жодної з вказаних категорій / тегів</label>

                    <fieldset class="cmsf-wide"><legend>Де шукати кандидатів</legend>
                        <div class="cmsf-pills">
                            <label class="cmsf-pill"><input type="checkbox" name="sources" value="zone" checked><span>Список доменів зони (рекомендовано)</span></label>
                            <label class="cmsf-pill"><input type="checkbox" name="sources" value="engines" checked><span>Пошуковики (Bing, DuckDuckGo, Mojeek)</span></label>
                        </div>
                        <p class="description"><b>Список доменів зони</b> — безкоштовний рейтинг популярних сайтів (Majestic): потрібні зони беруться звідти, а кожен домен перевіряється по коду. Категорії/теги тут не використовуються. <b>Пошуковики</b> шукають за категоріями/тегами, але з сервера їх часто блокують; заблокований пошуковик плагін сам пропускає. Найкраще залишати обидва.</p>
                        <p id="cmsf-zone-note" class="description"></p>
                    </fieldset>
                </div>
                <div class="cmsf-actions">
                    <button type="button" class="button button-primary button-hero" id="cmsf-start">Почати пошук</button>
                    <button type="button" class="button" id="cmsf-stop" disabled>Зупинити</button>
                </div>
            </form>

            <div id="cmsf-progress" hidden>
                <div class="cmsf-stage" id="cmsf-stage"></div>
                <div class="cmsf-bar"><div id="cmsf-bar-fill"></div></div>
                <div class="cmsf-counters" id="cmsf-counters"></div>
                <details><summary>Журнал</summary><pre id="cmsf-log"></pre></details>
            </div>
        </div>
        <div id="cmsf-current" hidden>
            <h2>Знайдені сайти</h2>
            <div class="cmsf-listview" id="cmsf-listview"></div>
        </div>
    </div>
    <?php
}

function cmsf_page_import() {
    if (!cmsf_can_manage()) return;
    $platforms = array_combine(cmsf_platforms(), cmsf_platforms());
    ?>
    <div class="wrap cmsf" data-page="import">
        <?php if (class_exists('\\UAPM_Admin')) { \UAPM_Admin::render_breadcrumb('Збір і розсилка', 'Імпорт сайтів'); } ?>
        <h1>Свій список доменів</h1>
        <div class="cmsf-card">
            <p class="description">Вставте домени або завантажте файл TXT/CSV. Плагін відвідає кожен сайт і визначить CMS, версію, країну, мову та контакти. Результат зберігається як окремий список.</p>
            <form id="cmsf-search-form" onsubmit="return false">
                <div class="cmsf-grid">
                    <label class="cmsf-wide"><span>Назва нового списку</span><input type="text" name="name" placeholder="Напр.: Клієнти, База 2026 (порожньо — назва автоматична)"></label><?php cmsf_target_list_picker(); ?>
                    <?php cmsf_project_picker(); ?>
                    <label class="cmsf-wide"><span>Домени (по одному в рядок, через кому чи пробіл)</span>
                        <textarea name="domains" rows="8" placeholder="example.com.ua&#10;https://site2.com"></textarea>
                        <input type="file" id="cmsf-file" accept=".txt,.csv,text/plain">
                    </label>
                    <label class="cmsf-wide cmsf-check"><input type="checkbox" id="cmsf-use-filters"> Відсіяти за параметрами (інакше збережуться всі доступні сайти з визначеною CMS)</label>
                </div>
                <div id="cmsf-filters" hidden>
                    <div class="cmsf-grid">
                        <fieldset class="cmsf-wide"><legend>CMS / платформа / плагін (без вибору = будь-яка визначена CMS)</legend><div class="cmsf-pills"><?php cmsf_pills('cms', $platforms); ?></div></fieldset>
                        <fieldset><legend>Країна</legend><div class="cmsf-pills"><?php cmsf_pills('regions', ['ua' => 'Україна', 'eu' => 'Європа', 'us' => 'США', 'world' => 'Увесь світ'], ['world']); ?></div></fieldset>
                        <fieldset><legend>Мова сайту</legend><div class="cmsf-pills"><?php cmsf_pills('languages', ['uk' => 'Українська', 'ru' => 'Російська', 'en' => 'Англійська', 'any' => 'Будь-яка'], ['any']); ?></div></fieldset>
                        <label><span>Тип сайту</span><select name="site_type"><option value="any">Будь-який</option><option value="shop">Лише інтернет-магазини</option><option value="catalog">Лише каталоги / оголошення</option></select></label>
                    </div>
                </div>
                <div class="cmsf-actions">
                    <button type="button" class="button button-primary button-hero" id="cmsf-start">Перевірити домени</button>
                    <button type="button" class="button" id="cmsf-stop" disabled>Зупинити</button>
                </div>
            </form>
            <div id="cmsf-progress" hidden>
                <div class="cmsf-stage" id="cmsf-stage"></div>
                <div class="cmsf-bar"><div id="cmsf-bar-fill"></div></div>
                <div class="cmsf-counters" id="cmsf-counters"></div>
                <details><summary>Журнал</summary><pre id="cmsf-log"></pre></details>
            </div>
        </div>
        <div id="cmsf-current" hidden>
            <h2>Результат</h2>
            <div class="cmsf-listview" id="cmsf-listview"></div>
        </div>
    </div>
    <?php
}

function cmsf_page_lists() {
    if (!cmsf_can_manage()) return;
    ?>
    <div class="wrap cmsf" data-page="lists">
        <?php if (class_exists('\\UAPM_Admin')) { \UAPM_Admin::render_breadcrumb('Збір і розсилка', 'Списки сайтів'); } ?>
        <h1>Збережені списки</h1>
        <div id="cmsf-lists"></div>
        <div id="cmsf-open" hidden>
            <p><button class="button" id="cmsf-back">← До всіх списків</button></p>
            <h2 id="cmsf-open-title"></h2>
            <div class="cmsf-listview" id="cmsf-listview"></div>
        </div>
    </div>
    <?php
}

function cmsf_page_templates() {
    if (!cmsf_can_manage()) return;
    ?>
    <div class="wrap cmsf" data-page="templates">
        <?php if (class_exists('\\UAPM_Admin')) { \UAPM_Admin::render_breadcrumb('Збір і розсилка', 'Шаблони листів'); } ?>
        <h1>Шаблони листів</h1>
        <div class="cmsf-twocol" style="display:block">
            <div class="cmsf-card cmsf-tpl-list">
                <p><button class="button button-primary" id="cmsf-tpl-new">Створити шаблон</button></p>
                <div id="cmsf-tpl-groups"></div>
            </div>
            <div class="cmsf-card" id="cmsf-tpl-editor-card" hidden>
                <form id="cmsf-tpl-form" onsubmit="return false">
                    <input type="hidden" name="id" value="0">
                    <div class="cmsf-grid">
                        <label><span>Назва шаблону</span><input type="text" name="name" required></label>
                        <label><span>Тема (група)</span><input type="text" name="topic" list="cmsf-topics" placeholder="Joomla, WordPress, Плагіни…"><datalist id="cmsf-topics"></datalist></label>
                        <label class="cmsf-wide"><span>Тема листа (Subject)</span><input type="text" name="subject"></label>
                        <div class="cmsf-wide"><label for="cmsf_tpl_body">Текст листа</label><div style="margin:6px 0 8px;display:flex;gap:8px;flex-wrap:wrap;"><button type="button" class="button" id="cmsf-tpl-media">🖼️ Вставити фото з медіатеки</button><button type="button" class="button" id="cmsf-tpl-img-url">🔗 Додати картинку за URL</button></div><?php wp_editor('', 'cmsf_tpl_body', ['textarea_name' => 'body', 'textarea_rows' => 12, 'media_buttons' => true, 'teeny' => false, 'tinymce' => true, 'quicktags' => true]); ?></div>
                        <fieldset class="cmsf-wide"><legend>Формат листа</legend><label><input type="radio" name="is_html" value="0" checked> Звичайний текст</label><label><input type="radio" name="is_html" value="1"> HTML</label></fieldset>
                    </div>
                    <p class="description">Змінні: <code>{url}</code> <code>{domain}</code> <code>{site_title}</code> <code>{cms}</code> <code>{version}</code> <code>{latest_version}</code> <code>{email}</code></p>
                    <div class="cmsf-actions">
                        <button type="button" class="button button-primary" id="cmsf-tpl-save">Зберегти</button>
                        <button type="button" class="button" id="cmsf-tpl-saveas">Зберегти як новий</button>
                        <button type="button" class="button" id="cmsf-tpl-preview">Попередній перегляд</button>
                        <button type="button" class="button button-link-delete" id="cmsf-tpl-delete">Видалити</button>
                        <span id="cmsf-tpl-msg" class="cmsf-msg"></span>
                    </div>
                </form>
                <div id="cmsf-tpl-prev" class="cmsf-preview" hidden></div>
            </div>
        </div>
    </div>
    <?php
}

function cmsf_page_settings() {
    if (!cmsf_can_manage()) return;
    $s = cmsf_settings();
    $usage = function_exists(__NAMESPACE__ . '\\cmsf_rate_limit_stats') ? cmsf_rate_limit_stats() : ['hour_count' => 0, 'hour_limit' => 50, 'day_count' => 0, 'day_limit' => 200];
    ?>
    <div class="wrap cmsf" data-page="settings">
        <?php if (class_exists('\\UAPM_Admin')) { \UAPM_Admin::render_breadcrumb('Збір і розсилка', 'Налаштування пошуку'); } ?>
        <h1>Налаштування пошуку та збору</h1>
        <div class="cmsf-card">
            <form id="cmsf-settings-form" onsubmit="return false">
                <h2>Відправка листів</h2>
                <p class="description">Адреса відправника, Reply-To, інтервал і ліміти задаються централізовано: UA Project Manager → Налаштування. Web Finder та розсилки проєктів використовують ті самі значення.</p>
                <div class="cmsf-grid">
                    <label><span>Ім'я відправника (спільні налаштування UPM)</span><input type="text" name="from_name" value="<?php echo esc_attr($s['from_name']); ?>" readonly></label>
                    <label><span>Email відправника (спільні налаштування UPM)</span><input type="email" name="from_email" value="<?php echo esc_attr($s['from_email'] ?: 'support@uaserver.pp.ua'); ?>" readonly></label>
                    <label><span>Reply-To (спільні налаштування UPM)</span><input type="email" name="reply_to" value="<?php echo esc_attr($s['reply_to']); ?>" readonly></label>
                    <label><span>Інтервал між листами, сек. (UPM)</span><input type="number" name="delay" value="<?php echo (int)$s['delay']; ?>" readonly></label>
                    <label class="cmsf-wide"><span>Підпис / футер (додається до кожного листа)</span><textarea name="footer" rows="3"><?php echo esc_textarea($s['footer']); ?></textarea></label>
                </div>
                <h2>Ліміти пошуку, збору та розсилки</h2>
                <p class="description" id="cmsf-limit-usage">За цю годину надіслано: <b><?php echo (int)$usage['hour_count']; ?></b> / <?php echo (int)$usage['hour_limit'] ?: '∞'; ?> · Сьогодні: <b><?php echo (int)$usage['day_count']; ?></b> / <?php echo (int)$usage['day_limit'] ?: '∞'; ?>. <button type="button" class="button button-small" id="cmsf-reset-limits">Скинути лічильники</button> <span id="cmsf-limits-msg" class="cmsf-msg"></span></p>
                <div class="cmsf-grid">
                    <label><span>Ліміт листів на годину (UPM)</span><input type="number" name="hourly_email_limit" value="<?php echo (int)$s['hourly_email_limit']; ?>" readonly></label>
                    <label><span>Ліміт листів на добу (UPM)</span><input type="number" name="daily_email_limit" value="<?php echo (int)$s['daily_email_limit']; ?>" readonly></label>
                    <label><span>Типовий ліміт доменів у пошуку</span><input type="number" min="50" max="50000" name="search_max_domains" value="<?php echo (int)$s['search_max_domains']; ?>"></label>
                    <label><span>Типовий ліміт сторінок при зборі email</span><input type="number" min="1" max="5000" name="crawl_max_pages_limit" value="<?php echo (int)$s['crawl_max_pages_limit']; ?>"></label>
                </div>
                <h2>Перевірка сайтів</h2>
                <div class="cmsf-grid">
                    <label><span>Паралельних перевірок (1–8)</span><input type="number" min="1" max="8" name="concurrency" value="<?php echo (int)$s['concurrency']; ?>"></label>
                    <label><span>Роздільник у CSV</span><select name="delimiter"><option value=";"<?php selected($s['delimiter'], ';'); ?>>; (для українського Excel)</option><option value=","<?php selected($s['delimiter'], ','); ?>>, (кома)</option></select></label>
                </div>
                <h2>Остання версія CMS</h2>
                <p class="description">Визначається автоматично (WordPress API та GitHub). Якщо автоматика помиляється або недоступна — впишіть версію вручну, вона матиме пріоритет.</p>
                <div class="cmsf-grid">
                    <label><span>Joomla</span><input type="text" name="latest_joomla" value="<?php echo esc_attr($s['latest_joomla']); ?>" placeholder="авто"></label>
                    <label><span>WordPress</span><input type="text" name="latest_wordpress" value="<?php echo esc_attr($s['latest_wordpress']); ?>" placeholder="авто"></label>
                    <label><span>Drupal</span><input type="text" name="latest_drupal" value="<?php echo esc_attr($s['latest_drupal']); ?>" placeholder="авто"></label>
                </div>
                <p><button type="button" class="button" id="cmsf-refresh-latest">Визначити зараз автоматично</button> <span id="cmsf-latest-msg" class="cmsf-msg"></span></p>
                <div class="cmsf-actions">
                    <button type="button" class="button button-primary" id="cmsf-settings-save">Зберегти налаштування</button>
                    <span id="cmsf-settings-msg" class="cmsf-msg"></span>
                </div>
            </form>
            <hr>
            <h2>Тестовий лист</h2>
            <p class="description">Перевірте, що пошта сервера взагалі відправляє листи.</p>
            <div class="cmsf-actions">
                <input type="email" id="cmsf-test-to" value="<?php echo esc_attr(get_option('admin_email')); ?>">
                <button type="button" class="button" id="cmsf-test-send">Надіслати тестовий лист</button>
                <span id="cmsf-test-msg" class="cmsf-msg"></span>
            </div>
        </div>
    </div>
    <?php
}
