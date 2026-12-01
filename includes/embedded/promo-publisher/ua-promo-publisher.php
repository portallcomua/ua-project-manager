<?php
/**
 * Embedded Module: UA Promo Publisher (enhanced inside UA Project Manager)
 * Original author: UAServer — integrated & improved for UAPM Збір і розсилка
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('UAPP_VERSION')) {
    define('UAPP_VERSION', '1.3.3');
}
if (!defined('UAPP_REPO')) {
    define('UAPP_REPO', 'portallcomua/ua-promo-publisher');
}

if (!class_exists('UA_Promo_Publisher')) :

final class UA_Promo_Publisher {
    const SCHEMA = '1.3.3';
    const CRON_CHECK = 'uapp_daily_link_check';

    public static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'uapp_' . $name;
    }

    public static function can_manage() {
        return current_user_can('uapm_manage_projects') || current_user_can('manage_options');
    }

    public static function t($uk, $en) {
        $lang = get_option('uapp_language', 'auto');
        if ($lang === 'auto') {
            if (function_exists('uapm_is_ukrainian')) {
                $lang = uapm_is_ukrainian() ? 'uk' : 'en';
            } else {
                $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
                $lang = strpos((string) $locale, 'uk') === 0 ? 'uk' : 'en';
            }
        }
        return $lang === 'en' ? $en : $uk;
    }

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'menu'), 22);
        add_action('admin_init', array(__CLASS__, 'maybe_upgrade'));
        add_action('admin_init', array(__CLASS__, 'deactivate_standalone'), 5);
        add_action('admin_notices', array(__CLASS__, 'standalone_notice'));
        add_action('admin_init', array(__CLASS__, 'register_payment_service'), 30);
        add_action('admin_post_uapp_save_resource', array(__CLASS__, 'save_resource'));
        add_action('admin_post_uapp_bulk_import_resources', array(__CLASS__, 'bulk_import_resources'));
        add_action('admin_post_uapp_delete_resource', array(__CLASS__, 'delete_resource'));
        add_action('admin_post_uapp_check', array(__CLASS__, 'check'));
        add_action('admin_post_uapp_campaign', array(__CLASS__, 'campaign'));
        add_action('admin_post_uapp_delete_campaign', array(__CLASS__, 'delete_campaign'));
        add_action('admin_post_uapp_status', array(__CLASS__, 'status'));
        add_action('admin_post_uapp_publish_item', array(__CLASS__, 'publish_item'));
        add_action('admin_post_uapp_settings', array(__CLASS__, 'settings'));
        add_action(self::CRON_CHECK, array(__CLASS__, 'check_all'));
        add_shortcode('ua_promo_publisher_payment', array(__CLASS__, 'payment_shortcode'));
        if (!wp_next_scheduled(self::CRON_CHECK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_CHECK);
        }
    }

    public static function deactivate_standalone() {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $active = (array) get_option('active_plugins', array());
        $current = defined('UAPM_BASENAME') ? UAPM_BASENAME : 'ua-project-manager/ua-project-manager.php';
        $hit = array();
        foreach (get_plugins() as $file => $data) {
            if ($file === $current || !in_array($file, $active, true)) {
                continue;
            }
            $name = strtolower(wp_strip_all_tags($data['Name'] ?? ''));
            $path = strtolower($file);
            if (0 === strpos($path, 'ua-promo-publisher/') || false !== strpos($name, 'promo publisher')) {
                deactivate_plugins($file, true);
                $hit[] = $file;
            }
        }
        if ($hit) {
            set_transient('uapm_deactivated_promo_notice', implode(', ', $hit), 60);
        }
    }

    public static function standalone_notice() {
        $hit = get_transient('uapm_deactivated_promo_notice');
        if ($hit && current_user_can('activate_plugins')) {
            delete_transient('uapm_deactivated_promo_notice');
            echo '<div class="notice notice-success is-dismissible"><p><strong>UA Project Manager (Promo Publisher):</strong> ' . esc_html(self::t(
                'Автономний плагін ' . $hit . ' автоматично вимкнено без втрати даних (усі майданчики, кампанії та звіти збережено).',
                'Standalone plugin ' . $hit . ' was automatically deactivated without data loss (all destinations, listings, and reports are preserved).'
            )) . '</p></div>';
        }
    }

    public static function schema() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $resources = self::table('resources');
        $campaigns = self::table('campaigns');
        $items = self::table('items');

        dbDelta("CREATE TABLE $resources (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            title varchar(255) NOT NULL,
            category varchar(30) NOT NULL DEFAULT 'wordpress',
            kind varchar(30) NOT NULL DEFAULT 'directory',
            submit_url text NOT NULL,
            home_url text NULL,
            contact_email varchar(190) NOT NULL DEFAULT '',
            contact_name varchar(190) NOT NULL DEFAULT '',
            instructions text NULL,
            publish_method varchar(20) NOT NULL DEFAULT 'guided',
            api_token text NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            http_code smallint(5) unsigned NOT NULL DEFAULT 0,
            link_status varchar(20) NOT NULL DEFAULT 'unchecked',
            check_message text NULL,
            last_checked datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY category (category),
            KEY active (active),
            KEY link_status (link_status)
        ) $charset;");

        dbDelta("CREATE TABLE $campaigns (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            title varchar(255) NOT NULL,
            description longtext NULL,
            target_url text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id)
        ) $charset;");

        dbDelta("CREATE TABLE $items (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            campaign_id bigint(20) unsigned NOT NULL,
            resource_id bigint(20) unsigned NOT NULL,
            status varchar(24) NOT NULL DEFAULT 'needs_action',
            publication_url text NULL,
            moderator_reply text NULL,
            contact_email varchar(190) NOT NULL DEFAULT '',
            publish_message text NULL,
            last_checked datetime NULL,
            published_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY campaign_resource (campaign_id,resource_id),
            KEY status (status),
            KEY campaign_id (campaign_id)
        ) $charset;");
    }

    public static function maybe_upgrade() {
        global $wpdb;
        $table = self::table('resources');
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
        if (get_option('uapp_schema_version') !== self::SCHEMA || !$exists) {
            self::schema();
            self::seed_defaults();
            update_option('uapp_schema_version', self::SCHEMA);
        }
    }

    public static function seed_defaults() {
        global $wpdb;
        $table = self::table('resources');
        $rows = array(
            array('WordPress Plugin Directory', 'wordpress', 'directory', 'https://wordpress.org/plugins/developers/add/', 'https://wordpress.org/plugins/', 'Submit GPL plugin ZIP via WordPress.org review.'),
            array('Joomla Extensions Directory (JED)', 'joomla', 'directory', 'https://extensions.joomla.org/support/knowledgebase/item/submitting-an-extension/', 'https://extensions.joomla.org/', 'Follow JED submission checklist.'),
            array('WordPress.org Support Forums', 'wordpress', 'forum', 'https://wordpress.org/support/forums/', 'https://wordpress.org/support/', 'Follow community guidelines.'),
            array('Joomla Forum', 'joomla', 'forum', 'https://forum.joomla.org/', 'https://forum.joomla.org/', 'Choose relevant forum and follow its rules.'),
            array('Joomla Stack Exchange', 'joomla', 'community', 'https://joomla.stackexchange.com/questions/ask', 'https://joomla.stackexchange.com/', 'Technical Q&A only.'),
            array('Joomla Community Portal', 'joomla', 'community', 'https://community.joomla.org/', 'https://community.joomla.org/', 'Community resources and groups.'),
            array('SourceForge — Create Project', 'software', 'directory', 'https://sourceforge.net/create/', 'https://sourceforge.net/', 'Create a genuine software project listing.'),
            array('AlternativeTo', 'apps', 'directory', 'https://alternativeto.net/', 'https://alternativeto.net/', 'Suggest a genuine app alternative.'),
            array('GitHub — New Repository', 'software', 'directory', 'https://github.com/new', 'https://github.com/', 'Publish source and project documentation.'),
            array('Product Hunt — Submit Product', 'apps', 'directory', 'https://www.producthunt.com/posts/new', 'https://www.producthunt.com/', 'Product launch submission; account and rules apply.'),
            array('Hacker News — Submit', 'software', 'community', 'https://news.ycombinator.com/submit', 'https://news.ycombinator.com/', 'Submit useful technical projects; avoid repetitive promotion.'),
            array('Indie Hackers', 'apps', 'community', 'https://www.indiehackers.com/', 'https://www.indiehackers.com/', 'Founder community; follow self-promotion rules.'),
            array('Reddit — WordPress', 'wordpress', 'community', 'https://www.reddit.com/r/Wordpress/', 'https://www.reddit.com/r/Wordpress/', 'Read subreddit rules before sharing.'),
            array('Reddit — Joomla', 'joomla', 'community', 'https://www.reddit.com/r/joomla/', 'https://www.reddit.com/r/joomla/', 'Read subreddit rules before sharing.')
        );
        foreach ($rows as $row) {
            $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE submit_url=%s LIMIT 1", $row[3]));
            if ($exists) continue;
            $wpdb->insert($table, array(
                'title' => $row[0], 'category' => $row[1], 'kind' => $row[2],
                'submit_url' => $row[3], 'home_url' => $row[4], 'instructions' => $row[5],
                'publish_method' => 'guided', 'active' => 1,
                'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')
            ));
        }
    }

    private static function guard() {
        if (!self::can_manage()) {
            wp_die(esc_html(self::t('Недостатньо прав.', 'Insufficient permissions.')));
        }
        check_admin_referer('uapp');
    }

    public static function menu() {
        $cap = current_user_can('uapm_manage_projects') ? 'uapm_manage_projects' : 'manage_options';
        add_submenu_page('uapm', 'Promo Publisher', 'Promo Publisher: ' . self::t('Огляд', 'Overview'), $cap, 'uapp', array(__CLASS__, 'dashboard'));
        add_submenu_page('uapm', self::t('Майданчики Promo', 'Promo Destinations'), 'Promo: ' . self::t('Майданчики', 'Destinations'), $cap, 'uapp-resources', array(__CLASS__, 'resources'));
        add_submenu_page('uapm', self::t('Оголошення Promo', 'Promo Listings'), 'Promo: ' . self::t('Оголошення', 'Listings'), $cap, 'uapp-campaigns', array(__CLASS__, 'campaigns'));
        add_submenu_page('uapm', self::t('Налаштування Promo', 'Promo Settings'), 'Promo: ' . self::t('Налаштування', 'Settings'), $cap, 'uapp-settings', array(__CLASS__, 'settings_page'));
    }

    private static function header($title) {
        echo '<div class="wrap uapm-admin">';
        if (class_exists('UAPM_Admin')) {
            UAPM_Admin::render_breadcrumb(self::t('Збір і розсилка', 'Collection & Outreach'), 'UA Promo Publisher — ' . $title);
        }
        echo '<h1>UA Promo Publisher — ' . esc_html($title) . '</h1>';
        $page = sanitize_key($_GET['page'] ?? 'uapp');
        $tabs = array(
            'uapp' => self::t('Огляд', 'Overview'),
            'uapp-resources' => self::t('Майданчики', 'Destinations'),
            'uapp-campaigns' => self::t('Оголошення та звіти', 'Listings & reports'),
            'uapp-settings' => self::t('Налаштування', 'Settings'),
        );
        echo '<h2 class="nav-tab-wrapper" style="margin-bottom:14px;">';
        foreach ($tabs as $slug => $label) {
            $cls = 'nav-tab' . ($page === $slug ? ' nav-tab-active' : '');
            echo '<a class="' . esc_attr($cls) . '" href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '">' . esc_html($label) . '</a>';
        }
        echo '</h2>';
        if (!empty($_GET['msg'])) {
            echo '<div class="notice notice-info is-dismissible"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['msg']))) . '</p></div>';
        }
    }

    private static function footer() {
        echo '</div>';
    }

    public static function dashboard() {
        if (!self::can_manage()) return;
        global $wpdb;
        $r = self::table('resources');
        $c = self::table('campaigns');
        $i = self::table('items');
        $counts = array(
            self::t('Майданчики', 'Destinations') => (int) $wpdb->get_var("SELECT COUNT(*) FROM $r"),
            self::t('Оголошення', 'Listings') => (int) $wpdb->get_var("SELECT COUNT(*) FROM $c"),
            self::t('Опубліковано', 'Published') => (int) $wpdb->get_var("SELECT COUNT(*) FROM $i WHERE status='published'"),
            self::t('На модерації', 'Pending review') => (int) $wpdb->get_var("SELECT COUNT(*) FROM $i WHERE status IN ('submitted','pending')"),
            self::t('Потребують дії', 'Action needed') => (int) $wpdb->get_var("SELECT COUNT(*) FROM $i WHERE status IN ('needs_action','failed')")
        );
        self::header(self::t('Огляд', 'Overview'));
        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px;">';
        foreach ($counts as $label => $value) {
            echo '<div style="background:#fff;padding:16px 22px;border:1px solid #ccd0d4;border-radius:6px;min-width:140px"><strong style="font-size:26px;display:block;">' . esc_html($value) . '</strong><span>' . esc_html($label) . '</span></div>';
        }
        echo '</div>';
        echo '<p>' . esc_html(self::t(
            'Створюйте оголошення (в тому числі автоматично з даних проєкту UAPM) та готуйте їх до розміщення на каталогах, дошках оголошень і тематичних спільнотах.',
            'Create listings (including pre-filled from UAPM projects) and publish them across directories, classified boards, and communities.'
        )) . '</p>';
        echo '<p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=uapp-campaigns')) . '">' . esc_html(self::t('+ Створити оголошення', '+ Create listing')) . '</a> ';
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=uapp-resources')) . '">' . esc_html(self::t('Керувати майданчиками', 'Manage destinations')) . '</a></p>';
        self::footer();
    }

    public static function resources() {
        if (!self::can_manage()) return;
        global $wpdb;
        $table = self::table('resources');
        $id = absint($_GET['edit'] ?? 0);
        $item = $id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", $id)) : null;
        $filter_cat = sanitize_key($_GET['fcat'] ?? '');
        $filter_status = sanitize_key($_GET['fstatus'] ?? '');
        $filter_q = sanitize_text_field(wp_unslash($_GET['fq'] ?? ''));

        self::header(self::t('Майданчики для публікації', 'Publishing destinations'));
        echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start;">';
        echo '<div style="background:#fff;border:1px solid #ccd0d4;padding:16px;border-radius:6px;">';
        echo '<h2>' . esc_html($item ? self::t('Редагувати майданчик', 'Edit destination') : self::t('Додати майданчик', 'Add destination')) . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapp_save_resource"><input type="hidden" name="id" value="' . esc_attr($id) . '">';
        wp_nonce_field('uapp');
        $fields = array(
            'title' => array(self::t('Назва майданчика', 'Destination name'), 'text'),
            'submit_url' => array(self::t('Посилання на форму / API розміщення', 'Submission form / API URL'), 'url'),
            'home_url' => array(self::t('Головна сторінка', 'Homepage URL'), 'url')
        );
        foreach ($fields as $field => $meta) {
            $value = $item ? $item->$field : '';
            echo '<p><label><strong>' . esc_html($meta[0]) . '</strong><br><input class="large-text" type="' . esc_attr($meta[1]) . '" name="' . esc_attr($field) . '" value="' . esc_attr($value) . '" ' . ($field === 'title' || $field === 'submit_url' ? 'required' : '') . '></label></p>';
        }
        $method = $item ? $item->publish_method : 'guided';
        echo '<p><label><strong>' . esc_html(self::t('Спосіб публікації', 'Publishing method')) . '</strong><br><select name="publish_method">';
        echo '<option value="guided" ' . selected($method, 'guided', false) . '>' . esc_html(self::t('Ручне / підготовлене розміщення — відкрити форму і вставити текст', 'Guided — prepare listing and submit manually')) . '</option>';
        echo '<option value="api" ' . selected($method, 'api', false) . '>' . esc_html(self::t('API — автоматичне надсилання JSON', 'API — automatic JSON submission')) . '</option></select></label></p>';
        echo '<p><label><strong>API token (' . esc_html(self::t('необов’язково', 'optional')) . ')</strong><br><input class="large-text" type="password" name="api_token" value="" autocomplete="new-password" placeholder="' . esc_attr($item && !empty($item->api_token) ? self::t('Збережено — залиште порожнім без змін', 'Saved — leave blank to keep') : self::t('Токен авторизації API', 'API authorization token')) . '"></label></p>';
        $instructions = $item ? $item->instructions : '';
        echo '<p><label><strong>' . esc_html(self::t('Інструкція / правила майданчика', 'Destination instructions / rules')) . '</strong><br><textarea class="large-text" rows="2" name="instructions">' . esc_textarea($instructions) . '</textarea></label></p>';
        $category = $item ? $item->category : 'wordpress';
        echo '<p><label>' . esc_html(self::t('Категорія', 'Category')) . ' <select name="category">';
        $cats = array('wordpress' => 'WordPress', 'joomla' => 'Joomla', 'software' => self::t('Програми', 'Software'), 'apps' => self::t('Додатки', 'Apps'), 'classifieds' => self::t('Дошки оголошень', 'Classifieds'), 'other' => self::t('Інше', 'Other'));
        foreach ($cats as $key => $label) {
            echo '<option value="' . esc_attr($key) . '" ' . selected($category, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label> ';
        $kind = $item ? $item->kind : 'directory';
        echo '<label>' . esc_html(self::t('Тип', 'Type')) . ' <select name="kind">';
        foreach (array('directory' => self::t('Каталог', 'Directory'), 'classifieds' => self::t('Дошка оголошень', 'Classified board'), 'forum' => self::t('Форум', 'Forum'), 'community' => self::t('Спільнота', 'Community'), 'marketplace' => 'Marketplace', 'other' => self::t('Інше', 'Other')) as $key => $label) {
            echo '<option value="' . esc_attr($key) . '" ' . selected($kind, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></p><p><button class="button button-primary">' . esc_html(self::t('Зберегти майданчик', 'Save destination')) . '</button>';
        if ($item) {
            echo ' <a class="button" href="' . esc_url(admin_url('admin.php?page=uapp-resources')) . '">' . esc_html(self::t('Скасувати', 'Cancel')) . '</a>';
        }
        echo '</p></form></div>';

        // Bulk import card
        echo '<div style="background:#fff;border:1px solid #ccd0d4;padding:16px;border-radius:6px;">';
        echo '<h2>' . esc_html(self::t('Масовий імпорт майданчиків', 'Bulk import destinations')) . '</h2>';
        echo '<p class="description">' . esc_html(self::t('Один рядок — один майданчик: Назва | URL | Категорія (wordpress, joomla, software, apps, classifieds, other). Дублі за URL автоматично пропускаються.', 'One line per destination: Title | URL | Category. Duplicate URLs are skipped automatically.')) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapp_bulk_import_resources">';
        wp_nonce_field('uapp');
        echo '<textarea class="large-text" rows="8" name="bulk_lines" placeholder="DOU Community | https://dou.ua/ | community&#10;WP Directory | https://wordpress.org/plugins/developers/add/ | wordpress"></textarea>';
        echo '<p style="margin-top:8px;"><button class="button button-secondary">' . esc_html(self::t('Імпортувати список', 'Import destinations')) . '</button></p></form>';
        echo '<hr><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapp_check"><input type="hidden" name="all" value="1">';
        wp_nonce_field('uapp');
        echo '<button class="button">' . esc_html(self::t('Перевірити всі активні посилання', 'Check all active links')) . '</button></form>';
        echo '</div></div>';

        // Search & Filter bar
        echo '<form method="get" style="margin:16px 0 8px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;"><input type="hidden" name="page" value="uapp-resources">';
        echo '<input type="search" name="fq" value="' . esc_attr($filter_q) . '" placeholder="' . esc_attr(self::t('Пошук за назвою або URL...', 'Search by title or URL...')) . '">';
        echo '<select name="fcat"><option value="">' . esc_html(self::t('Усі категорії', 'All categories')) . '</option>';
        foreach ($cats as $key => $label) {
            echo '<option value="' . esc_attr($key) . '" ' . selected($filter_cat, $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        echo '<select name="fstatus"><option value="">' . esc_html(self::t('Усі статуси посилань', 'All link statuses')) . '</option>';
        foreach (array('ok' => self::t('Доступне', 'Available'), 'restricted' => self::t('Обмежено', 'Restricted'), 'error' => self::t('Помилка', 'Error'), 'unchecked' => self::t('Не перевірено', 'Not checked')) as $sk => $sl) {
            echo '<option value="' . esc_attr($sk) . '" ' . selected($filter_status, $sk, false) . '>' . esc_html($sl) . '</option>';
        }
        echo '</select>';
        echo '<button class="button">' . esc_html(self::t('Фільтрувати', 'Filter')) . '</button></form>';

        $where = array('1=1');
        $args = array();
        if ($filter_cat !== '') {
            $where[] = 'category = %s';
            $args[] = $filter_cat;
        }
        if ($filter_status !== '') {
            $where[] = 'link_status = %s';
            $args[] = $filter_status;
        }
        if ($filter_q !== '') {
            $like = '%' . $wpdb->esc_like($filter_q) . '%';
            $where[] = '(title LIKE %s OR submit_url LIKE %s)';
            $args[] = $like;
            $args[] = $like;
        }
        $sql = "SELECT * FROM $table WHERE " . implode(' AND ', $where) . " ORDER BY category, title";
        $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, $args)) : $wpdb->get_results($sql);

        echo '<table class="widefat striped" style="margin-top:8px"><thead><tr><th>' . esc_html(self::t('Майданчик', 'Destination')) . '</th><th>' . esc_html(self::t('Метод', 'Method')) . '</th><th>URL</th><th>' . esc_html(self::t('Перевірка', 'Check')) . '</th><th>' . esc_html(self::t('Дії', 'Actions')) . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $check = wp_nonce_url(admin_url('admin-post.php?action=uapp_check&id=' . $row->id), 'uapp');
            $del = wp_nonce_url(admin_url('admin-post.php?action=uapp_delete_resource&id=' . $row->id), 'uapp');
            $ok = $row->link_status === 'ok';
            $label = $ok ? self::t('Доступне', 'Available') : ($row->link_status === 'restricted' ? self::t('Обмежено', 'Restricted') : ($row->link_status === 'error' ? self::t('Помилка', 'Error') : self::t('Не перевірено', 'Not checked')));
            echo '<tr><td><strong>' . esc_html($row->title) . '</strong><br><small>' . esc_html($row->category) . ' / ' . esc_html($row->kind) . '</small></td>';
            echo '<td>' . esc_html($row->publish_method === 'api' ? 'API' : self::t('Ручне', 'Guided')) . '</td>';
            echo '<td><a href="' . esc_url($row->submit_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($row->submit_url) . '</a></td>';
            echo '<td><strong style="color:' . ($ok ? '#16803c' : '#b32d2e') . '">' . esc_html($label) . '</strong> ' . ($row->http_code ? 'HTTP ' . esc_html($row->http_code) : '') . '<br><small>' . esc_html($row->check_message ?: '') . '</small><br><small>' . esc_html($row->last_checked ?: '') . '</small></td>';
            echo '<td><a class="button button-small" href="' . esc_url(add_query_arg('edit', $row->id, admin_url('admin.php?page=uapp-resources'))) . '">' . esc_html(self::t('Редагувати', 'Edit')) . '</a> <a class="button button-small" href="' . esc_url($check) . '">' . esc_html(self::t('Перевірити', 'Check')) . '</a> <a class="button button-small" href="' . esc_url($del) . '" onclick="return confirm(' . esc_attr(wp_json_encode(self::t('Видалити майданчик?', 'Delete destination?'))) . ')">' . esc_html(self::t('Видалити', 'Delete')) . '</a></td></tr>';
        }
        if (!$rows) {
            echo '<tr><td colspan="5">' . esc_html(self::t('Майданчиків не знайдено.', 'No destinations found.')) . '</td></tr>';
        }
        echo '</tbody></table>';
        self::footer();
    }

    public static function bulk_import_resources() {
        self::guard();
        global $wpdb;
        $table = self::table('resources');
        $raw = (string) wp_unslash($_POST['bulk_lines'] ?? '');
        $lines = preg_split('/\r\n|\r|\n/', $raw);
        $added = 0;
        $skipped = 0;
        $allowed_cats = array('wordpress', 'joomla', 'software', 'apps', 'classifieds', 'other');
        foreach ((array) $lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) < 2) {
                if (wp_http_validate_url($line)) {
                    $url = esc_url_raw($line);
                    $title = wp_parse_url($url, PHP_URL_HOST) ?: $url;
                    $cat = 'other';
                } else {
                    continue;
                }
            } else {
                $title = sanitize_text_field($parts[0]);
                $url = esc_url_raw($parts[1]);
                $cat = isset($parts[2]) ? sanitize_key($parts[2]) : 'other';
                if (!in_array($cat, $allowed_cats, true)) $cat = 'other';
            }
            if (!$title || !wp_http_validate_url($url)) continue;
            $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE submit_url=%s LIMIT 1", $url));
            if ($exists) {
                $skipped++;
                continue;
            }
            $wpdb->insert($table, array(
                'title' => $title,
                'category' => $cat,
                'kind' => 'directory',
                'submit_url' => $url,
                'home_url' => '',
                'publish_method' => 'guided',
                'active' => 1,
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ));
            $added++;
        }
        self::redirect('uapp-resources', sprintf(self::t('Імпортовано: %d, пропущено дублів: %d.', 'Imported: %d, duplicates skipped: %d.'), $added, $skipped));
    }

    public static function save_resource() {
        self::guard();
        global $wpdb;
        $table = self::table('resources');
        $id = absint($_POST['id'] ?? 0);
        $title = sanitize_text_field(wp_unslash($_POST['title'] ?? ''));
        $url = esc_url_raw(wp_unslash($_POST['submit_url'] ?? ''));
        if (!$title || !wp_http_validate_url($url)) {
            self::redirect('uapp-resources', self::t('Перевірте назву та URL майданчика.', 'Check destination name and URL.'));
        }
        $method = sanitize_key($_POST['publish_method'] ?? 'guided');
        if (!in_array($method, array('guided', 'api'), true)) $method = 'guided';
        $data = array(
            'title' => $title, 'submit_url' => $url, 'home_url' => esc_url_raw(wp_unslash($_POST['home_url'] ?? '')),
            'publish_method' => $method, 'instructions' => sanitize_textarea_field(wp_unslash($_POST['instructions'] ?? '')),
            'category' => sanitize_key($_POST['category'] ?? 'other'), 'kind' => sanitize_key($_POST['kind'] ?? 'other'),
            'updated_at' => current_time('mysql')
        );
        $token = sanitize_text_field(wp_unslash($_POST['api_token'] ?? ''));
        if ($token !== '') $data['api_token'] = $token;
        if ($id) $wpdb->update($table, $data, array('id' => $id));
        else { $data['created_at'] = current_time('mysql'); $wpdb->insert($table, $data); }
        self::redirect('uapp-resources', self::t('Майданчик збережено.', 'Destination saved.'));
    }

    public static function delete_resource() {
        self::guard();
        global $wpdb;
        $id = absint($_GET['id'] ?? 0);
        $wpdb->delete(self::table('resources'), array('id' => $id));
        self::redirect('uapp-resources', self::t('Майданчик видалено.', 'Destination deleted.'));
    }

    public static function check() {
        self::guard();
        $id = absint($_GET['id'] ?? $_POST['id'] ?? 0);
        if ($id) self::check_one($id);
        elseif (!empty($_POST['all'])) self::check_all();
        self::redirect('uapp-resources', self::t('Перевірку посилань завершено.', 'Link check completed.'));
    }

    public static function check_all() {
        global $wpdb;
        $ids = $wpdb->get_col("SELECT id FROM " . self::table('resources') . " WHERE active=1 ORDER BY id");
        foreach ((array) $ids as $id) self::check_one((int) $id);
    }

    private static function check_one($id) {
        global $wpdb;
        $table = self::table('resources');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", $id));
        if (!$row) return;
        $url = wp_http_validate_url($row->submit_url);
        if (!$url) {
            $code = 0; $status = 'invalid'; $message = self::t('Некоректний URL', 'Invalid URL');
        } else {
            $response = wp_safe_remote_head($url, array('timeout' => 12, 'redirection' => 3, 'user-agent' => 'UA Promo Publisher/' . UAPP_VERSION));
            if (is_wp_error($response) || in_array((int) wp_remote_retrieve_response_code($response), array(0, 403, 405, 501), true)) {
                $response = wp_safe_remote_get($url, array('timeout' => 12, 'redirection' => 3, 'user-agent' => 'UA Promo Publisher/' . UAPP_VERSION, 'limit_response_size' => 2048));
            }
            if (is_wp_error($response)) {
                $code = 0; $status = 'error'; $message = $response->get_error_message();
            } else {
                $code = (int) wp_remote_retrieve_response_code($response);
                if ($code >= 200 && $code < 400) {
                    $status = 'ok';
                    $message = self::t('Сервер відповідає.', 'Server responds.');
                } elseif ($code === 401 || $code === 403 || $code === 429) {
                    $status = 'restricted';
                    $message = self::t('Доступ обмежений або потрібна авторизація.', 'Access restricted or auth required.');
                } else {
                    $status = 'error';
                    $message = 'HTTP ' . $code;
                }
            }
        }
        $wpdb->update($table, array('http_code' => $code, 'link_status' => $status, 'check_message' => $message, 'last_checked' => current_time('mysql'), 'updated_at' => current_time('mysql')), array('id' => $id));
    }

    public static function campaign() {
        self::guard();
        global $wpdb;
        $title = sanitize_text_field(wp_unslash($_POST['title'] ?? ''));
        $description = sanitize_textarea_field(wp_unslash($_POST['description'] ?? ''));
        $url = esc_url_raw(wp_unslash($_POST['target_url'] ?? ''));
        if (!$title || !$description) self::redirect('uapp-campaigns', self::t('Вкажіть назву та опис оголошення.', 'Enter a listing title and description.'));
        if ($url && !wp_http_validate_url($url)) self::redirect('uapp-campaigns', self::t('Некоректне посилання оголошення.', 'Invalid listing URL.'));
        $campaigns = self::table('campaigns');
        $items = self::table('items');
        $resources = self::table('resources');
        $now = current_time('mysql');
        $wpdb->insert($campaigns, array('title' => $title, 'description' => $description, 'target_url' => $url, 'created_at' => $now, 'updated_at' => $now));
        $cid = (int) $wpdb->insert_id;
        $email = sanitize_email(get_option('uapp_contact_email', ''));
        $ids = array_map('absint', (array) ($_POST['ids'] ?? array()));
        foreach (array_unique($ids) as $rid) {
            if (!$rid) continue;
            $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $resources WHERE id=%d AND active=1", $rid));
            if (!$exists) continue;
            $wpdb->insert($items, array('campaign_id' => $cid, 'resource_id' => $rid, 'status' => 'needs_action', 'contact_email' => $email, 'created_at' => $now, 'updated_at' => $now));
        }
        self::redirect('uapp-campaigns', self::t('Оголошення створено. Відкрийте кожен майданчик для розміщення.', 'Listing created. Open each destination to submit it.'));
    }

    public static function delete_campaign() {
        self::guard();
        global $wpdb;
        $id = absint($_GET['id'] ?? 0);
        if ($id) {
            $wpdb->delete(self::table('items'), array('campaign_id' => $id));
            $wpdb->delete(self::table('campaigns'), array('id' => $id));
        }
        self::redirect('uapp-campaigns', self::t('Оголошення видалено.', 'Listing deleted.'));
    }

    public static function publish_item() {
        self::guard();
        global $wpdb;
        $id = absint($_POST['item_id'] ?? 0);
        $items = self::table('items'); $campaigns = self::table('campaigns'); $resources = self::table('resources');
        $row = $wpdb->get_row($wpdb->prepare("SELECT i.*,c.title,c.description,c.target_url,r.title AS resource_title,r.submit_url,r.publish_method,r.api_token FROM $items i JOIN $campaigns c ON c.id=i.campaign_id JOIN $resources r ON r.id=i.resource_id WHERE i.id=%d", $id));
        if (!$row || $row->publish_method !== 'api') self::redirect('uapp-campaigns', self::t('Цей майданчик не налаштований для API.', 'This destination is not configured for API.'));
        $payload = array('title' => $row->title, 'description' => $row->description, 'url' => $row->target_url, 'contact_email' => $row->contact_email, 'site_name' => get_bloginfo('name'));
        $headers = array('Content-Type' => 'application/json; charset=utf-8', 'Accept' => 'application/json', 'User-Agent' => 'UA Promo Publisher/' . UAPP_VERSION);
        if (!empty($row->api_token)) $headers['Authorization'] = 'Bearer ' . $row->api_token;
        $response = wp_safe_remote_post($row->submit_url, array('timeout' => 25, 'redirection' => 0, 'headers' => $headers, 'body' => wp_json_encode($payload), 'data_format' => 'body'));
        $now = current_time('mysql');
        if (is_wp_error($response)) {
            $wpdb->update($items, array('status' => 'failed', 'publish_message' => $response->get_error_message(), 'moderator_reply' => $response->get_error_message(), 'updated_at' => $now), array('id' => $id));
        } else {
            $code = (int) wp_remote_retrieve_response_code($response);
            $body = wp_strip_all_tags(wp_remote_retrieve_body($response));
            $body = function_exists('mb_substr') ? mb_substr($body, 0, 1500) : substr($body, 0, 1500);
            if ($code >= 200 && $code < 300) {
                $message = self::t('API прийняв запит.', 'API accepted the request.');
                $wpdb->update($items, array('status' => 'submitted', 'publish_message' => $message . ' HTTP ' . $code . ' ' . $body, 'moderator_reply' => $message, 'updated_at' => $now), array('id' => $id));
            } else {
                $message = 'HTTP ' . $code . ' ' . $body;
                $wpdb->update($items, array('status' => 'failed', 'publish_message' => $message, 'moderator_reply' => $message, 'updated_at' => $now), array('id' => $id));
            }
        }
        self::redirect('uapp-campaigns', self::t('Запит оброблено.', 'Request processed.'));
    }

    public static function status() {
        self::guard();
        global $wpdb;
        $id = absint($_POST['id'] ?? 0);
        $allowed = array('needs_action', 'submitted', 'pending', 'published', 'rejected', 'failed');
        $status = sanitize_key($_POST['status'] ?? 'needs_action');
        if (!in_array($status, $allowed, true)) $status = 'needs_action';
        $url = esc_url_raw(wp_unslash($_POST['url'] ?? ''));
        $reply = sanitize_textarea_field(wp_unslash($_POST['reply'] ?? ''));
        $data = array('status' => $status, 'moderator_reply' => $reply, 'updated_at' => current_time('mysql'));
        if ($url !== '') $data['publication_url'] = $url;
        if ($status === 'published') $data['published_at'] = current_time('mysql');
        $wpdb->update(self::table('items'), $data, array('id' => $id));
        self::redirect('uapp-campaigns', self::t('Звіт оновлено.', 'Report updated.'));
    }

    public static function campaigns() {
        if (!self::can_manage()) return;
        global $wpdb;
        $resources = self::table('resources'); $campaigns = self::table('campaigns'); $items = self::table('items');
        $projects_map = array();
        if (class_exists('UAPM_Projects')) {
            foreach ((array) UAPM_Projects::get_all(array('limit' => 200, 'orderby' => 'name', 'order' => 'ASC')) as $p) {
                $projects_map[(int) $p->id] = array(
                    'title' => (string) $p->name,
                    'description' => (string) ($p->description ?: $p->name),
                    'url' => (string) ($p->website_url ?: ''),
                );
            }
        }
        self::header(self::t('Оголошення та звіти', 'Listings and reports'));
        echo '<h2>' . esc_html(self::t('Створити оголошення', 'Create a listing')) . '</h2>';
        if ($projects_map) {
            echo '<p><label><strong>' . esc_html(self::t('Заповнити з проєкту UAPM:', 'Pre-fill from UAPM project:')) . '</strong> <select id="uapp-project-prefill"><option value="">— ' . esc_html(self::t('обрати проєкт', 'choose project')) . ' —</option>';
            foreach ($projects_map as $pid => $pdata) {
                echo '<option value="' . (int) $pid . '">' . esc_html($pdata['title']) . '</option>';
            }
            echo '</select></label></p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapp_campaign">';
        wp_nonce_field('uapp');
        echo '<p><label><strong>' . esc_html(self::t('Заголовок', 'Title')) . '</strong><br><input class="large-text" required id="uapp-c-title" name="title"></label></p>';
        echo '<p><label><strong>' . esc_html(self::t('Опис оголошення', 'Listing description')) . '</strong><br><textarea class="large-text" rows="6" required id="uapp-c-desc" name="description"></textarea></label></p>';
        echo '<p><label><strong>' . esc_html(self::t('Посилання на сайт / продукт', 'Website / product URL')) . '</strong><br><input class="large-text" type="url" id="uapp-c-url" name="target_url" placeholder="https://..."></label></p>';
        echo '<h3>' . esc_html(self::t('Виберіть майданчики', 'Select destinations')) . '</h3>';
        echo '<p><button type="button" class="button button-small" onclick="document.querySelectorAll(\'.uapp-res-cb\').forEach(function(c){c.checked=true;});">' . esc_html(self::t('Вибрати всі', 'Select all')) . '</button> <button type="button" class="button button-small" onclick="document.querySelectorAll(\'.uapp-res-cb\').forEach(function(c){c.checked=false;});">' . esc_html(self::t('Зняти вибір', 'Clear')) . '</button></p>';
        $rows = $wpdb->get_results("SELECT id,title,category,kind,publish_method,link_status FROM $resources WHERE active=1 ORDER BY category,title");
        echo '<div style="max-height:260px;overflow:auto;border:1px solid #dcdcde;background:#fff;padding:6px;margin-bottom:12px;">';
        foreach ($rows as $r) {
            echo '<label style="display:block;padding:6px;border-bottom:1px solid #eee"><input class="uapp-res-cb" type="checkbox" name="ids[]" value="' . esc_attr($r->id) . '"> <strong>' . esc_html($r->title) . '</strong> <small>' . esc_html($r->category) . ' · ' . esc_html($r->kind) . ' · ' . ($r->publish_method === 'api' ? 'API' : self::t('ручне розміщення', 'guided submission')) . ' · ' . esc_html($r->link_status) . '</small></label>';
        }
        echo '</div>';
        echo '<p><button class="button button-primary">' . esc_html(self::t('Створити оголошення', 'Create listing')) . '</button></p></form><hr><h2>' . esc_html(self::t('Історія та звіти', 'History and reports')) . '</h2>';
        foreach ($wpdb->get_results("SELECT * FROM $campaigns ORDER BY id DESC LIMIT 50") as $campaign) {
            $list = $wpdb->get_results($wpdb->prepare("SELECT i.*,r.title AS resource_title,r.submit_url,r.publish_method,r.instructions FROM $items i LEFT JOIN $resources r ON r.id=i.resource_id WHERE i.campaign_id=%d ORDER BY i.id", $campaign->id));
            $labels = array('needs_action' => self::t('Потрібна дія', 'Action required'), 'submitted' => self::t('Запит надіслано', 'Submitted'), 'pending' => self::t('На модерації', 'Pending review'), 'published' => self::t('Опубліковано', 'Published'), 'rejected' => self::t('Відхилено', 'Rejected'), 'failed' => self::t('Помилка', 'Failed'));
            $del_c = wp_nonce_url(admin_url('admin-post.php?action=uapp_delete_campaign&id=' . $campaign->id), 'uapp');
            echo '<section style="background:#fff;border:1px solid #ccd0d4;padding:16px;margin:16px 0"><div style="display:flex;justify-content:space-between;align-items:center;"><h3 style="margin:0;">' . esc_html($campaign->title) . '</h3><a class="button button-small button-link-delete" href="' . esc_url($del_c) . '" onclick="return confirm(' . esc_attr(wp_json_encode(self::t('Видалити оголошення?', 'Delete listing?'))) . ')">' . esc_html(self::t('Видалити', 'Delete')) . '</a></div><p>' . nl2br(esc_html($campaign->description)) . '</p>';
            if ($campaign->target_url) echo '<p><a href="' . esc_url($campaign->target_url) . '" target="_blank" rel="noopener">' . esc_html($campaign->target_url) . '</a></p>';
            echo '<table class="widefat striped"><thead><tr><th>' . esc_html(self::t('Майданчик', 'Destination')) . '</th><th>' . esc_html(self::t('Контактний email', 'Contact email')) . '</th><th>' . esc_html(self::t('Статус', 'Status')) . '</th><th>' . esc_html(self::t('Дія / результат', 'Action / result')) . '</th><th>' . esc_html(self::t('Оновити звіт', 'Update report')) . '</th></tr></thead><tbody>';
            foreach ($list as $row) {
                echo '<tr><td><strong>' . esc_html($row->resource_title ?: self::t('Майданчик видалено', 'Destination deleted')) . '</strong><br><a href="' . esc_url($row->submit_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::t('Відкрити майданчик', 'Open destination')) . '</a>';
                if ($row->instructions) echo '<br><small>' . esc_html($row->instructions) . '</small>';
                echo '</td><td>' . ($row->contact_email ? '<a href="mailto:' . esc_attr($row->contact_email) . '">' . esc_html($row->contact_email) . '</a>' : '—') . '</td>';
                echo '<td><strong>' . esc_html($labels[$row->status] ?? $row->status) . '</strong>' . ($row->publish_message ? '<br><small>' . esc_html($row->publish_message) . '</small>' : '') . '</td><td>';
                if ($row->publish_method === 'api') {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapp_publish_item"><input type="hidden" name="item_id" value="' . esc_attr($row->id) . '">';
                    wp_nonce_field('uapp');
                    echo '<button class="button button-primary">' . esc_html(self::t('Надіслати через API', 'Submit via API')) . '</button></form>';
                } else {
                    $prepared = $campaign->title . "\n\n" . $campaign->description . ($campaign->target_url ? "\n\n" . $campaign->target_url : '') . ($row->contact_email ? "\n\n" . self::t('Контактний email:', 'Contact email:') . " " . $row->contact_email : '');
                    echo '<textarea readonly rows="4" style="width:100%" id="uapp-copy-' . esc_attr($row->id) . '">' . esc_textarea($prepared) . '</textarea><button type="button" class="button" onclick="var e=document.getElementById(\'uapp-copy-' . esc_attr($row->id) . '\');e.focus();e.select();try{document.execCommand(\'copy\');this.textContent=' . esc_attr(wp_json_encode(self::t('Скопійовано', 'Copied'))) . ';}catch(x){}">' . esc_html(self::t('Копіювати оголошення', 'Copy listing')) . '</button>';
                }
                echo '</td><td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapp_status"><input type="hidden" name="id" value="' . esc_attr($row->id) . '">';
                wp_nonce_field('uapp');
                echo '<select name="status">';
                foreach ($labels as $key => $label) echo '<option value="' . esc_attr($key) . '" ' . selected($row->status, $key, false) . '>' . esc_html($label) . '</option>';
                echo '</select><br><input type="url" name="url" placeholder="URL опублікованого оголошення" value="' . esc_attr($row->publication_url) . '" style="width:100%;margin:4px 0">';
                echo '<input type="text" name="reply" placeholder="' . esc_attr(self::t('Примітка / відповідь модератора', 'Note / moderator response')) . '" value="' . esc_attr($row->moderator_reply) . '" style="width:100%;margin:4px 0"><button class="button button-small">' . esc_html(self::t('Зберегти', 'Save')) . '</button></form></td></tr>';
            }
            if (!$list) echo '<tr><td colspan="5">' . esc_html(self::t('Для цього оголошення не вибрано майданчиків.', 'No destinations selected for this listing.')) . '</td></tr>';
            echo '</tbody></table></section>';
        }
        if ($projects_map) {
            echo '<script>(function(){var pm=' . wp_json_encode($projects_map) . ';var sel=document.getElementById("uapp-project-prefill");if(!sel)return;sel.addEventListener("change",function(){var p=pm[this.value];if(!p)return;document.getElementById("uapp-c-title").value=p.title||"";document.getElementById("uapp-c-desc").value=p.description||"";document.getElementById("uapp-c-url").value=p.url||"";});})();</script>';
        }
        self::footer();
    }

    public static function settings_page() {
        if (!self::can_manage()) return;
        self::header(self::t('Налаштування', 'Settings'));
        echo '<h2>' . esc_html(self::t('Контактні дані автора оголошень', 'Listing author contact details')) . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapp_settings">';
        wp_nonce_field('uapp');
        echo '<p><label><strong>' . esc_html(self::t('Контактний email для оголошень', 'Contact email for listings')) . '</strong><br><input class="regular-text" type="email" name="contact_email" value="' . esc_attr(get_option('uapp_contact_email', '')) . '" placeholder="' . esc_attr(self::t('Введіть ваш email', 'Enter your email')) . '"></label></p>';
        echo '<p>' . esc_html(self::t('Мова інтерфейсу', 'Interface language')) . ' <select name="language">';
        foreach (array('auto' => self::t('Автоматично (як у UAPM)', 'Automatic (UAPM)'), 'uk' => 'Українська', 'en' => 'English') as $key => $label) {
            echo '<option value="' . esc_attr($key) . '" ' . selected(get_option('uapp_language', 'auto'), $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></p><button class="button button-primary">' . esc_html(self::t('Зберегти налаштування', 'Save settings')) . '</button></form>';
        self::payment_panel();
        echo '<h2>Shortcode</h2><p><code>[ua_promo_publisher_payment]</code></p>';
        self::footer();
    }

    public static function settings() {
        self::guard();
        $email = sanitize_email(wp_unslash($_POST['contact_email'] ?? ''));
        if (!empty($_POST['contact_email']) && !is_email($email)) self::redirect('uapp-settings', self::t('Вкажіть коректний email.', 'Enter a valid email.'));
        update_option('uapp_contact_email', $email);
        $lang = sanitize_key($_POST['language'] ?? 'auto');
        if (!in_array($lang, array('auto', 'uk', 'en'), true)) $lang = 'auto';
        update_option('uapp_language', $lang);
        self::redirect('uapp-settings', self::t('Налаштування збережено.', 'Settings saved.'));
    }

    private static function redirect($page, $message) {
        wp_safe_redirect(add_query_arg('msg', rawurlencode($message), admin_url('admin.php?page=' . $page)));
        exit;
    }

    public static function register_payment_service() {
        if (!current_user_can('manage_options') || !class_exists('UAPM\\PayBox\\UPB_Services')) return;
        $class = 'UAPM\\PayBox\\UPB_Services';
        if (!$class::by_slug('ua-promo-publisher')) {
            $class::register('ua-promo-publisher', 'UA Promo Publisher', array('service_type' => 'license', 'description' => 'UA Promo Publisher PRO — listing publication and tracking.', 'enabled' => 1));
        }
    }

    private static function payment_service() {
        if (!class_exists('\\UAPM\\PayBox\\UPB_Services')) return null;
        $class = '\\UAPM\\PayBox\\UPB_Services';
        $service = $class::by_slug('ua-promo-publisher');
        return $service ?: null;
    }

    public static function payment_panel() {
        $service = self::payment_service();
        if (!$service) {
            echo '<h2>' . esc_html(self::t('Оплата через UA Project Manager', 'Payments via UA Project Manager')) . '</h2><p>' . esc_html(self::t('Сервіс ще не зареєстровано у Pay Box.', 'Service is not registered in Pay Box yet.')) . '</p>';
            return;
        }
        $id = absint($service['id'] ?? 0);
        $manage = $id ? admin_url('admin.php?page=uapm-paybox-services&action=edit&id=' . $id) : admin_url('admin.php?page=uapm-paybox-services');
        echo '<h2>' . esc_html(self::t('Оплата через центральний Pay Box', 'Payments via central Pay Box')) . '</h2><p><a class="button" href="' . esc_url($manage) . '">' . esc_html(self::t('Відкрити налаштування оплати', 'Open payment settings')) . '</a></p>';
    }

    public static function payment_shortcode() {
        $service = self::payment_service();
        if (!$service || empty($service['enabled']) || empty($service['freemius_product_id']) || empty($service['freemius_plan_id']) || empty($service['freemius_secret_key']) || !class_exists('\\UAPM\\PayBox\\UPB_Freemius')) return '';
        $class = '\\UAPM\\PayBox\\UPB_Freemius';
        $url = $class::checkout_url($service);
        return $url ? '<a href="' . esc_url($url) . '" target="_blank" rel="nofollow sponsored noopener" class="button">' . esc_html(self::t('Придбати Pro', 'Get Pro')) . '</a>' : '';
    }
}

add_action('plugins_loaded', array('UA_Promo_Publisher', 'init'), 22);

endif;
