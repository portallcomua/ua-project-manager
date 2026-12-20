<?php
/**
 * UA Project Manager — Advertising module.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_Advertising {
    public const DEFAULT_PROJECT_BANNER_HTML = '<a href="https://hyperhost.ua/client/aff.php?aff=130"><img alt="Хостинг від HyperHost" src="https://hyperhost.ua/img/bannersv2/UA_728x90.png" title="Хостинг від HyperHost"></a>';

    const DB_VERSION = '1.1.0';
    const CRON_HOOK = 'uapm_advertising_daily';

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'menu'), 40);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('admin_post_uapm_browzira_save_layout', array(__CLASS__, 'save_browzira_layout'));
        add_action('admin_post_uapm_ad_save_advertiser', array(__CLASS__, 'save_advertiser'));
        add_action('admin_post_uapm_ads_save_settings', array(__CLASS__, 'save_adsense_settings'));
        add_action('admin_notices', array(__CLASS__, 'render_expiry_notice'));
        add_action('admin_post_uapm_ad_save_block', array(__CLASS__, 'save_block'));
        add_action('admin_post_uapm_ad_save_payment', array(__CLASS__, 'save_payment'));
        add_action('admin_post_uapm_ad_send_reports_now', array(__CLASS__, 'handle_send_reports_now'));
        add_action('admin_post_uapm_ad_create_from_project', array(__CLASS__, 'create_from_project'));
        add_action('admin_post_uapm_ad_attach_project', array(__CLASS__, 'attach_block_to_project'));
        add_action('init', array(__CLASS__, 'track_click'));
        add_action('init', array(__CLASS__, 'register_shortcodes'));
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'daily_tasks'));
        add_action('init', array(__CLASS__, 'schedule'));
        self::install();
    }

    private static function table($name) {
        global $wpdb;
        return $wpdb->prefix . 'uapm_ad_' . $name;
    }

    private static function sanitize_banner_html($html) {
        $html = (string)$html;
        return current_user_can('unfiltered_html') ? $html : wp_kses_post($html);
    }

    public static function install() {
        global $wpdb;
        if (get_option('uapm_ad_db_version') === self::DB_VERSION) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE " . self::table('advertisers') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            website varchar(500) NOT NULL DEFAULT '',
            email varchar(191) NOT NULL DEFAULT '',
            phone varchar(100) NOT NULL DEFAULT '',
            viber varchar(191) NOT NULL DEFAULT '',
            telegram varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY email (email)
        ) $c;");
        dbDelta("CREATE TABLE " . self::table('blocks') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            advertiser_id bigint(20) unsigned NOT NULL,
            project_ids longtext NULL,
            placement varchar(20) NOT NULL DEFAULT 'footer',
            banner_html longtext NULL,
            banner_image varchar(500) NOT NULL DEFAULT '',
            target_url varchar(1000) NOT NULL DEFAULT '',
            monthly_price decimal(18,2) NOT NULL DEFAULT 0.00,
            currency varchar(3) NOT NULL DEFAULT 'UAH',
            start_date date NOT NULL,
            end_date date NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            service_id bigint(20) unsigned NOT NULL DEFAULT 0,
            reminder_7_sent tinyint(1) NOT NULL DEFAULT 0,
            reminder_end_sent tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY advertiser_id (advertiser_id),
            KEY status_dates (status,start_date,end_date)
        ) $c;");
        dbDelta("CREATE TABLE " . self::table('payments') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            block_id bigint(20) unsigned NOT NULL,
            amount decimal(18,2) NOT NULL DEFAULT 0.00,
            currency varchar(3) NOT NULL DEFAULT 'UAH',
            payment_type varchar(30) NOT NULL DEFAULT 'cash',
            payment_date date NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'paid',
            reference varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY block_id (block_id),
            KEY payment_date (payment_date)
        ) $c;");
        dbDelta("CREATE TABLE " . self::table('events') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            block_id bigint(20) unsigned NOT NULL,
            event_type varchar(12) NOT NULL,
            visitor_hash char(64) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY block_type_date (block_id,event_type,created_at)
        ) $c;");
        dbDelta("CREATE TABLE " . self::table('renewals') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            block_id bigint(20) unsigned NOT NULL,
            advertiser_id bigint(20) unsigned NOT NULL,
            service_id bigint(20) unsigned NOT NULL,
            token char(64) NOT NULL,
            checkout_url text NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            freemius_license_id varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            completed_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token (token),
            KEY service_status (service_id,status),
            KEY advertiser_id (advertiser_id)
        ) $c;");
        update_option('uapm_ad_db_version', self::DB_VERSION, false);
    }

    public static function schedule() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    public static function menu() {
        add_submenu_page('uapm', 'Рекламодавці', 'Рекламодавці', 'manage_options', 'uapm-advertisers', array(__CLASS__, 'render_page'));
        add_submenu_page('uapm', 'Рекламні блоки', 'Рекламні блоки', 'manage_options', 'uapm-ad-blocks', array(__CLASS__, 'render_blocks_index'));
        add_submenu_page('uapm', 'Browzira Header/Footer', 'Browzira Header/Footer', 'manage_options', 'uapm-browzira', array(__CLASS__, 'render_browzira_layout'));
        add_submenu_page('uapm', 'Звіти реклами', 'Звіти', 'manage_options', 'uapm-ad-reports', array(__CLASS__, 'render_reports'));
        add_submenu_page('uapm', 'Налаштування реклами', 'Налаштування реклами', 'manage_options', 'uapm-ad-settings', array(__CLASS__, 'render_adsense_settings'));
        // Canonical advertising entry is uapm-advertisers; keep handler backward-compatible via menu hook if needed.
    }

    public static function assets($hook) {
        if (strpos((string) $hook, 'uapm-advertising') === false && strpos((string) $hook, 'uapm-advertisers') === false && strpos((string) $hook, 'uapm-ad-blocks') === false && strpos((string) $hook, 'uapm-ad-reports') === false && strpos((string) $hook, 'uapm-projects') === false) {
            return;
        }
        wp_enqueue_media();
        wp_add_inline_script('jquery', "jQuery(function($){var frame;$(document).on('click','.uapm-ad-media',function(e){e.preventDefault();if(frame){frame.open();return;}frame=wp.media({title:'Вибрати банер',button:{text:'Використати банер'},multiple:false,library:{type:'image'}});frame.on('select',function(){var a=frame.state().get('selection').first().toJSON();$('#uapm-ad-image').val(a.url);$('#uapm-ad-image-preview').attr('src',a.url).show();});frame.open();});});");
    }

    private static function guard() {
        if (!current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
    }


    /**
     * Global Google AdSense settings. Site Kit remains the preferred WordPress code manager;
     * this configuration is exposed to supported web/PWA project integrations.
     */
    public static function supports_adsense_project($project_type) {
        return !preg_match('/android|apk|ios|windows|desktop|native|(^|[^a-z])app([^a-z]|$)/i', (string)$project_type);
    }

    public static function get_adsense_settings() {
        $saved = get_option('uapm_adsense_settings', array());
        if (!is_array($saved)) $saved = array();
        return wp_parse_args($saved, array('enabled' => 0, 'publisher_id' => ''));
    }

    public static function save_adsense_settings() {
        self::guard();
        check_admin_referer('uapm_ads_save_settings');
        $publisher_id = sanitize_text_field(wp_unslash($_POST['publisher_id'] ?? ''));
        if ($publisher_id !== '' && !preg_match('/^ca-pub-[0-9]{6,30}$/', $publisher_id)) {
            wp_die('Вкажіть коректний Publisher ID у форматі ca-pub-XXXXXXXXXXXXXXXX.');
        }
        update_option('uapm_adsense_settings', array(
            'enabled' => !empty($_POST['enabled']) && $publisher_id !== '' ? 1 : 0,
            'publisher_id' => $publisher_id,
            'updated_at' => current_time('mysql'),
        ), false);
        wp_safe_redirect(add_query_arg(array('page'=>'uapm-ad-settings','saved'=>'1'), admin_url('admin.php')));
        exit;
    }

    public static function render_adsense_settings() {
        self::guard();
        $settings = self::get_adsense_settings();
        echo '<div class="wrap"><h1>Налаштування реклами</h1>';
        if (!empty($_GET['saved'])) echo '<div class="notice notice-success"><p>Налаштування збережено.</p></div>';
        echo '<h2>Google AdSense для вебпроєктів і PWA</h2>';
        echo '<p>Site Kit by Google спрощує підключення AdSense та показує статистику. Важливо: якщо дозволити Site Kit самостійно вставляти код, Auto Ads діятиме на рівні всього WordPress-сайту, а перемикач UA Project Manager не зможе обмежити показ окремим проєктом.</p>';
        echo '<p><strong>Для керування окремо кожним проєктом:</strong> підключи AdSense у Site Kit, але відмовся від автоматичного вставлення коду Site Kit; потім використовуй згенерований UA Project Manager код інтеграції. Для простого показу на всьому WordPress-сайті можна натомість дозволити Site Kit вставити код, але не дублюй інтеграцію UA Project Manager.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapm_ads_save_settings">';
        wp_nonce_field('uapm_ads_save_settings');
        echo '<p><label>Publisher ID<br><input class="regular-text code" name="publisher_id" value="' . esc_attr($settings['publisher_id']) . '" placeholder="ca-pub-XXXXXXXXXXXXXXXX"></label></p>';
        echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked(!empty($settings['enabled']), true, false) . '> Дозволити передачу AdSense-конфігурації вебпроєктам, де це окремо ввімкнено</label></p>';
        echo '<p class="description">Це глобальне налаштування. Для кожного проєкту показ Google додатково вмикається в його картці. Кожен домен має бути доданий до AdSense та окремо схвалений Google; Auto Ads також потрібно ввімкнути в кабінеті AdSense. Android APK не використовує AdSense — для нього залишаємо кампанії реальних рекламодавців.</p>';
        submit_button('Зберегти налаштування');
        echo '</form></div>';
    }

    public static function render_expiry_notice() {
        if (!is_admin() || !current_user_can('manage_options')) return;
        global $wpdb;
        $today = current_time('Y-m-d');
        $soon = wp_date('Y-m-d', current_time('timestamp') + 7 * DAY_IN_SECONDS);
        $recent = wp_date('Y-m-d', current_time('timestamp') - 7 * DAY_IN_SECONDS);
        $table = self::table('blocks');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, end_date FROM {$table} WHERE status IN ('active','pending_payment','scheduled','expired') AND end_date BETWEEN %s AND %s ORDER BY end_date ASC LIMIT 5",
            $recent, $soon
        ));
        if (!$rows) return;
        $items = array();
        foreach ($rows as $row) {
            $items[] = '#' . (int)$row->id . ' — ' . esc_html($row->end_date) . ($row->end_date < $today ? ' (термін минув)' : '');
        }
        echo '<div class="notice notice-warning"><p><strong>UA Project Manager — реклама:</strong> наближається або минув термін розміщення: ' . implode('; ', $items) . '. Перевірте кампанії та за потреби вручну погодьте продовження й оплату.</p></div>';
    }

    /**
     * Save the two remote HTML fragments used by the Browzira browser start page.
     */
    public static function save_browzira_layout() {
        self::guard();
        check_admin_referer('uapm_browzira_save_layout');

        $header = self::sanitize_banner_html(wp_unslash($_POST['header_html'] ?? ''));
        $footer = self::sanitize_banner_html(wp_unslash($_POST['footer_html'] ?? ''));

        update_option('uapm_browzira_layout', array(
            'header_html' => $header,
            'footer_html' => $footer,
            'updated_at' => current_time('mysql'),
            'version' => 1,
        ), false);

        wp_safe_redirect(add_query_arg(array(
            'page' => 'uapm-browzira',
            'saved' => '1',
        ), admin_url('admin.php')));
        exit;
    }

    /**
     * Admin interface: independent Header and Footer HTML slots.
     */
    public static function render_browzira_layout() {
        self::guard();
        $layout = get_option('uapm_browzira_layout', array());
        $header = isset($layout['header_html']) ? (string) $layout['header_html'] : '';
        $footer = isset($layout['footer_html']) ? (string) $layout['footer_html'] : '';
        $endpoint = rest_url('uapm/v1/browzira-layout');

        echo '<div class="wrap">';
        if (class_exists('UAPM_Admin')) {
            UAPM_Admin::render_breadcrumb('Реклама', 'Browzira Header/Footer');
        }
        echo '<h1>Browzira — блоки Header і Footer</h1>';
        echo '<p>Ці два HTML-фрагменти показуються на стартовій сторінці браузера Browzira. Вони віддаються окремо через REST API без теми WordPress, шапки або підвалу сайту.</p>';
        if (!empty($_GET['saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>Блоки Browzira збережено.</p></div>';
        }
        echo '<p><strong>API:</strong> <code>' . esc_html($endpoint) . '</code></p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_browzira_save_layout">';
        wp_nonce_field('uapm_browzira_save_layout');
        echo '<div class="uapm-card" style="background:#fff;padding:18px;margin:18px 0;border:1px solid #ccd0d4">';
        echo '<h2>1. Header — над пошуком</h2>';
        echo '<p class="description">Наприклад: сезонне оформлення, привітання, короткий текст, анімований GIF або HTML-реклама.</p>';
        echo '<textarea name="header_html" rows="9" class="large-text code" spellcheck="false" placeholder="<div class=&quot;browzira-header&quot;>Вітаємо у Browzira!</div>">' . esc_textarea($header) . '</textarea>';
        echo '</div>';
        echo '<div class="uapm-card" style="background:#fff;padding:18px;margin:18px 0;border:1px solid #ccd0d4">';
        echo '<h2>2. Footer — під пошуком</h2>';
        echo '<p class="description">Наприклад: реклама UA Tools, кнопки, посилання, повідомлення або інший HTML-фрагмент.</p>';
        echo '<textarea name="footer_html" rows="9" class="large-text code" spellcheck="false" placeholder="<div class=&quot;browzira-footer&quot;>Створено UA Tools</div>">' . esc_textarea($footer) . '</textarea>';
        echo '</div>';
        submit_button('Зберегти Header і Footer');
        echo '</form>';
        echo '<p><strong>Оновлення:</strong> Browzira перевіряє API під час відкриття стартової сторінки, зберігає останню успішну відповідь у локальному профілі та використовує її без інтернету.</p>';
        echo '</div>';
    }

    public static function save_advertiser() {
        self::guard();
        check_admin_referer('uapm_ad_save_advertiser');
        global $wpdb;
        $id = absint($_POST['advertiser_id'] ?? 0);
        $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        if (!$name || ($email && !is_email($email))) {
            wp_die('Вкажіть назву рекламодавця та коректний email.');
        }
        $data = array(
            'name' => $name,
            'website' => esc_url_raw(wp_unslash($_POST['website'] ?? '')),
            'email' => $email,
            'phone' => sanitize_text_field(wp_unslash($_POST['phone'] ?? '')),
            'viber' => sanitize_text_field(wp_unslash($_POST['viber'] ?? '')),
            'telegram' => sanitize_text_field(wp_unslash($_POST['telegram'] ?? '')),
            'updated_at' => current_time('mysql'),
        );
        if ($id) {
            $wpdb->update(self::table('advertisers'), $data, array('id' => $id));
        } else {
            $data['created_at'] = current_time('mysql');
            $wpdb->insert(self::table('advertisers'), $data);
            $id = (int) $wpdb->insert_id;
        }
        wp_safe_redirect(add_query_arg(array('page'=>'uapm-advertisers','advertiser_id'=>$id,'saved'=>'1'), admin_url('admin.php')));
        exit;
    }

    public static function save_block() {
        self::guard();
        check_admin_referer('uapm_ad_save_block');
        global $wpdb;
        $advertiser_id = absint($_POST['advertiser_id'] ?? 0);
        $advertiser = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table('advertisers') . " WHERE id=%d", $advertiser_id));
        if (!$advertiser) wp_die('Рекламодавця не знайдено.');

        $projects = isset($_POST['project_ids']) ? array_values(array_unique(array_filter(array_map('absint', (array) wp_unslash($_POST['project_ids']))))) : array();
        if (!$projects) wp_die('Оберіть хоча б один проєкт.');
        $placement = sanitize_key(wp_unslash($_POST['placement'] ?? 'footer'));
        if (!in_array($placement, array('footer', 'right'), true)) {
            wp_die('Оберіть коректне місце показу реклами.');
        }
        $available = self::available_project_ids($placement);
        if (array_diff($projects, $available)) {
            wp_die('Один із вибраних проєктів уже має активне або очікуване розміщення в цьому місці.');
        }

        $start = sanitize_text_field(wp_unslash($_POST['start_date'] ?? ''));
        $end = sanitize_text_field(wp_unslash($_POST['end_date'] ?? ''));
        if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $start) || !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $end) ||
            !checkdate((int)substr($start,5,2),(int)substr($start,8,2),(int)substr($start,0,4)) ||
            !checkdate((int)substr($end,5,2),(int)substr($end,8,2),(int)substr($end,0,4)) || $end < $start) {
            wp_die('Перевірте дати початку та закінчення розміщення.');
        }

        $currency = strtoupper(sanitize_key(wp_unslash($_POST['currency'] ?? 'UAH')));
        if (!in_array($currency, array('UAH','USD'), true)) $currency = 'UAH';
        $banner_html = self::sanitize_banner_html(wp_unslash($_POST['banner_html'] ?? ''));
        $banner_image = esc_url_raw(wp_unslash($_POST['banner_image'] ?? ''));
        $target_url = esc_url_raw(wp_unslash($_POST['target_url'] ?? ''));
        if ('' === trim($banner_html) && '' === $banner_image) wp_die('Додай HTML-код або завантаж зображення банера.');
        if (!$target_url || !preg_match('~^https?://~i', $target_url)) wp_die('Вкажи коректне посилання для переходу з банера.');
        $monthly_price = max(0, (float) str_replace(',', '.', sanitize_text_field(wp_unslash($_POST['monthly_price'] ?? '0'))));
        if ($monthly_price <= 0) wp_die('Вкажіть ціну розміщення за місяць, більшу за нуль.');

        $wpdb->insert(self::table('blocks'), array(
            'advertiser_id' => $advertiser_id,
            'project_ids' => wp_json_encode($projects),
            'placement' => $placement,
            'banner_html' => $banner_html,
            'banner_image' => $banner_image,
            'target_url' => $target_url,
            'monthly_price' => $monthly_price,
            'currency' => $currency,
            'start_date' => $start,
            'end_date' => $end,
            'status' => 'pending_payment',
            'service_id' => 0,
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql'),
        ));
        $block_id = (int)$wpdb->insert_id;
        if (!$block_id) wp_die('Не вдалося зберегти рекламний блок: ' . esc_html($wpdb->last_error));

        wp_safe_redirect(add_query_arg(array('page'=>'uapm-advertisers','advertiser_id'=>$advertiser_id,'block_saved'=>$block_id), admin_url('admin.php')));
        exit;
    }

    public static function save_payment() {
        self::guard();
        check_admin_referer('uapm_ad_save_payment');
        global $wpdb;
        $block_id = absint($_POST['block_id'] ?? 0);
        $block = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table('blocks') . " WHERE id=%d", $block_id));
        if (!$block) wp_die('Рекламний блок не знайдено.');

        $amount = max(0, (float)str_replace(',', '.', sanitize_text_field(wp_unslash($_POST['amount'] ?? '0'))));
        if ($amount <= 0) wp_die('Сума оплати має бути більшою за нуль.');
        $currency = strtoupper(sanitize_key(wp_unslash($_POST['currency'] ?? $block->currency)));
        if (!in_array($currency, array('UAH','USD'), true)) $currency = $block->currency;
        $type = sanitize_key(wp_unslash($_POST['payment_type'] ?? 'cash'));
        if (!in_array($type, array('privat_envelope','cash'), true)) $type = 'cash';
        $date = sanitize_text_field(wp_unslash($_POST['payment_date'] ?? current_time('Y-m-d')));
        if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $date) || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))) {
            wp_die('Вкажіть коректну дату оплати.');
        }
        $reference = sanitize_text_field(wp_unslash($_POST['reference'] ?? ''));
        $wpdb->insert(self::table('payments'), array(
            'block_id'=>$block_id,'amount'=>$amount,'currency'=>$currency,'payment_type'=>$type,
            'payment_date'=>$date,'status'=>'paid','reference'=>$reference,'created_at'=>current_time('mysql')
        ));

        $today = current_time('Y-m-d');
        $new_status = ($block->end_date < $today) ? 'expired' : (($block->start_date > $today) ? 'scheduled' : 'active');
        $wpdb->update(self::table('blocks'), array('status'=>$new_status,'updated_at'=>current_time('mysql')), array('id'=>$block_id));
        wp_safe_redirect(add_query_arg(array('page'=>'uapm-advertisers','advertiser_id'=>(int)$block->advertiser_id,'payment_saved'=>'1'), admin_url('admin.php')));
        exit;
    }

    public static function get_project_extras($project_id) {
        $all = get_option('uapm_project_display_options', array());
        $v = isset($all[(int)$project_id]) && is_array($all[(int)$project_id]) ? $all[(int)$project_id] : array();
        $parsed = wp_parse_args($v, array(
            'all_projects_url' => 'https://uaserver.pp.ua/',
            'all_projects_visible' => 0,
            'project_banner_html' => '',
            'project_banner_visible' => 1,
            'project_banner_auto' => 1,
            'ads_available' => 0,
            'adsense_enabled' => 0,
        ));
        $raw_banner = trim((string) ($parsed['project_banner_html'] ?? ''));
        $is_legacy_auto = !empty($parsed['project_banner_auto']) && strpos($raw_banner, 'uapm-project-promo') !== false;
        if ($raw_banner === '' || $is_legacy_auto) {
            $parsed['project_banner_html'] = self::DEFAULT_PROJECT_BANNER_HTML;
            $parsed['project_banner_auto'] = 1;
            if (!array_key_exists('project_banner_visible', $v)) {
                $parsed['project_banner_visible'] = 1;
            }
        }
        return $parsed;
    }

    public static function save_project_extras($project_id, $data) {
        $project_id = absint($project_id);
        if (!$project_id || !is_array($data)) return;
        $all = get_option('uapm_project_display_options', array());
        if (!is_array($all)) $all = array();
        $existing = self::get_project_extras($project_id);
        $project = class_exists('UAPM_Projects') ? UAPM_Projects::get($project_id) : null;
        $project_type = $project ? (string) $project->project_type : (isset($data['project_type']) ? sanitize_text_field($data['project_type']) : '');
        $global_adsense = self::get_adsense_settings();
        $adsense_requested = !empty($global_adsense['enabled'])
            ? !empty($data['adsense_enabled'])
            : !empty($existing['adsense_enabled']);
        $existing_banner_html = self::sanitize_banner_html($existing['project_banner_html'] ?? '');
        $banner_was_submitted = array_key_exists('project_banner_html', $data);
        $banner_html = $banner_was_submitted
            ? self::sanitize_banner_html($data['project_banner_html'])
            : $existing_banner_html;
        $existing_banner_auto = !empty($existing['project_banner_auto']);
        $banner_visible = array_key_exists('project_banner_visible', $data)
            ? (!empty($data['project_banner_visible']) ? 1 : 0)
            : (!empty($existing['project_banner_visible']) ? 1 : 0);
        $banner_auto = 0;
        // A submitted custom HTML snippet is intentional even when it contains only
        // iframe/script/embed markup and therefore has no visible plain text.
        // Never replace submitted custom code with the generated promotional banner.
        $trimmed_banner = trim((string) $banner_html);
        $is_default_banner = ($trimmed_banner === trim(self::DEFAULT_PROJECT_BANNER_HTML));
        $is_legacy_auto = $existing_banner_auto && strpos($trimmed_banner, 'uapm-project-promo') !== false;
        if ($trimmed_banner === '' || $is_legacy_auto) {
            $banner_html = self::sanitize_banner_html(self::DEFAULT_PROJECT_BANNER_HTML);
            $banner_auto = 1;
            if (!array_key_exists('project_banner_visible', $data)) {
                $banner_visible = 1;
            }
        } elseif ($is_default_banner) {
            $banner_html = self::sanitize_banner_html(self::DEFAULT_PROJECT_BANNER_HTML);
            $banner_auto = 1;
        } else {
            // User supplied custom HTML banner — keep it intact and mark as non-auto.
            $banner_auto = 0;
        }
        $all[$project_id] = array(
            'all_projects_url' => esc_url_raw($data['all_projects_url'] ?? ($existing['all_projects_url'] ?? 'https://uaserver.pp.ua/')),
            'all_projects_visible' => !empty($data['all_projects_visible']) ? 1 : 0,
            'project_banner_html' => $banner_html,
            'project_banner_visible' => $banner_visible,
            'project_banner_auto' => $banner_auto,
            'ads_available' => !empty($data['ads_available']) ? 1 : 0,
            'adsense_enabled' => ($adsense_requested && self::supports_adsense_project($project_type)) ? 1 : 0,
        );
        update_option('uapm_project_display_options', $all, false);
    }

    public static function project_options($exclude_booked = true, $placement = 'footer') {
        if (!class_exists('UAPM_Projects')) return array();
        $projects = UAPM_Projects::get_all(array('status'=>'active','limit'=>200,'orderby'=>'name','order'=>'ASC'));
        $booked = $exclude_booked ? self::booked_project_ids($placement) : array();
        $out = array();
        foreach ($projects as $p) {
            $extra = self::get_project_extras($p->id);
            if (!$extra['ads_available'] || in_array((int)$p->id, $booked, true)) continue;
            $out[(int)$p->id] = $p->name . ' (' . $p->project_type . ')';
        }
        return $out;
    }

    private static function available_project_ids($placement = 'footer') {
        return array_map('intval', array_keys(self::project_options(true, $placement)));
    }

    private static function booked_project_ids($placement = null) {
        global $wpdb;
        $sql = "SELECT project_ids FROM " . self::table('blocks') . " WHERE status IN ('active','pending_payment','scheduled') AND end_date >= %s";
        $args = array(current_time('Y-m-d'));
        if (in_array($placement, array('footer', 'right'), true)) {
            $sql .= " AND placement = %s";
            $args[] = $placement;
        }
        $rows = $wpdb->get_col($wpdb->prepare($sql, $args));
        $ids = array();
        foreach ((array)$rows as $json) {
            $values = json_decode($json, true);
            foreach ((array)$values as $id) $ids[] = absint($id);
        }
        return array_values(array_unique($ids));
    }

    private static function services_for_advertising() {
        if (!class_exists('\\UAPM\\PayBox\\UPB_Services')) return array();
        $out = array();
        foreach (\UAPM\PayBox\UPB_Services::all() as $id=>$service) {
            if (($service['service_type'] ?? 'license') === 'advertising' && !empty($service['enabled'])) $out[(int)$id] = $service['name'];
        }
        return $out;
    }

    public static function render_page() {
        self::guard();
        global $wpdb;
        $edit_id = absint($_GET['advertiser_id'] ?? 0);
        $advertiser = $edit_id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table('advertisers') . " WHERE id=%d", $edit_id)) : null;
        $advertisers = $wpdb->get_results("SELECT * FROM " . self::table('advertisers') . " ORDER BY created_at DESC");
        echo '<div class="wrap">';
        if (class_exists('UAPM_Admin')) { UAPM_Admin::render_breadcrumb('Реклама', 'Рекламодавці'); }
        echo '<h1>Реклама — рекламодавці та розміщення</h1>';
        if (!empty($_GET['saved'])) echo '<div class="notice notice-success"><p>Рекламодавця збережено.</p></div>';
        if (!empty($_GET['block_saved'])) echo '<div class="notice notice-success"><p>Рекламний блок додано.</p></div>';
        if (!empty($_GET['payment_saved'])) echo '<div class="notice notice-success"><p>Платіж записано.</p></div>';
        echo '<div class="uapm-card" style="background:#fff;padding:18px;margin:15px 0;border:1px solid #ccd0d4">';
        echo '<h2>' . ($advertiser ? 'Редагувати рекламодавця' : 'Створити рекламодавця') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapm_ad_save_advertiser"><input type="hidden" name="advertiser_id" value="' . (int)($advertiser->id ?? 0) . '">';
        wp_nonce_field('uapm_ad_save_advertiser');
        echo '<p><label>Назва рекламодавця<br><input class="regular-text" required name="name" value="' . esc_attr($advertiser->name ?? '') . '"></label>　<label>Дата створення<br><input type="text" readonly value="' . esc_attr($advertiser->created_at ?? current_time('mysql')) . '"></label></p>';
        echo '<p><label>Сайт<br><input type="url" class="regular-text" name="website" value="' . esc_attr($advertiser->website ?? '') . '"></label></p>';
        echo '<p><label>Email<br><input type="email" class="regular-text" name="email" value="' . esc_attr($advertiser->email ?? '') . '"></label> ';
        echo '<label>Телефон<br><input class="regular-text" name="phone" value="' . esc_attr($advertiser->phone ?? '') . '"></label></p>';
        echo '<p><label>Viber<br><input class="regular-text" name="viber" value="' . esc_attr($advertiser->viber ?? '') . '"></label> ';
        echo '<label>Telegram (@username або посилання)<br><input class="regular-text" name="telegram" value="' . esc_attr($advertiser->telegram ?? '') . '"></label></p>';
        submit_button($advertiser ? 'Зберегти рекламодавця' : 'Створити рекламодавця');
        echo '</form></div>';

        echo '<h2>Рекламодавці</h2><table class="widefat striped"><thead><tr><th>Назва</th><th>Контакти</th><th>Створено</th><th></th></tr></thead><tbody>';
        foreach ($advertisers as $a) {
            $contacts = array();
            if ($a->website) $contacts[] = '<a href="' . esc_url($a->website) . '" target="_blank" rel="noopener">Сайт</a>';
            if ($a->email) $contacts[] = '<a href="' . esc_url('https://mail.google.com/mail/?view=cm&fs=1&to=' . rawurlencode($a->email)) . '" target="_blank" rel="noopener">' . esc_html($a->email) . '</a>';
            if ($a->phone) $contacts[] = '<a href="tel:' . esc_attr(preg_replace('/[^0-9+]/','',$a->phone)) . '">' . esc_html($a->phone) . '</a>';
            if ($a->viber) $contacts[] = '<a href="' . esc_url('viber://chat?number=' . rawurlencode($a->viber)) . '">Viber</a>';
            if ($a->telegram) { $tg = preg_match('~^https?://~i',$a->telegram) ? $a->telegram : 'https://t.me/' . ltrim($a->telegram,'@'); $contacts[] = '<a href="' . esc_url($tg) . '" target="_blank" rel="noopener">Telegram</a>'; }
            echo '<tr><td><strong>' . esc_html($a->name) . '</strong></td><td>' . implode(' · ', $contacts) . '</td><td>' . esc_html($a->created_at) . '</td><td><a class="button button-small" href="' . esc_url(add_query_arg(array('page'=>'uapm-advertisers','advertiser_id'=>$a->id),admin_url('admin.php'))) . '">Відкрити / редагувати</a></td></tr>';
        }
        if (!$advertisers) echo '<tr><td colspan="4">Рекламодавців ще немає.</td></tr>';
        echo '</tbody></table>';

        if ($advertiser) {
            self::render_block_form($advertiser);
            self::render_blocks($advertiser->id);
        }
        echo '</div>';
    }

    public static function create_from_project() {
        self::guard();
        $project_id = absint($_POST['project_id'] ?? $_GET['project_id'] ?? 0);
        check_admin_referer('uapm_ad_create_from_project_' . $project_id);
        $project = class_exists('UAPM_Projects') ? UAPM_Projects::get($project_id) : null;
        if (!$project) {
            wp_die('Проєкт не знайдено.');
        }
        global $wpdb;
        $table = self::table('advertisers');
        $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE name = %s LIMIT 1", $project->name));
        if ($existing) {
            $adv_id = (int) $existing->id;
        } else {
            $wpdb->insert($table, array(
                'name'       => sanitize_text_field($project->name),
                'website'    => esc_url_raw((string) $project->website_url),
                'email'      => sanitize_email(get_option('admin_email', '')),
                'phone'      => '',
                'viber'      => '',
                'telegram'   => '',
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ));
            $adv_id = (int) $wpdb->insert_id;
        }
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-advertisers', 'advertiser_id' => $adv_id, 'saved' => 1), admin_url('admin.php')));
        exit;
    }

    public static function attach_block_to_project() {
        self::guard();
        $block_id   = absint($_POST['block_id'] ?? 0);
        $project_id = absint($_POST['project_id'] ?? 0);
        check_admin_referer('uapm_ad_attach_project_' . $block_id);
        global $wpdb;
        $block = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table('blocks') . " WHERE id=%d", $block_id));
        if (!$block || !$project_id) {
            wp_die('Блок або проєкт не знайдено.');
        }
        $ids = array_values(array_unique(array_filter(array_map('absint', (array) json_decode($block->project_ids, true)))));
        if (!in_array($project_id, $ids, true)) {
            $placement = in_array(($block->placement ?? 'footer'), array('footer', 'right'), true) ? $block->placement : 'footer';
            if (!in_array($project_id, self::available_project_ids($placement), true)) {
                wp_die('Цей проєкт уже має кампанію в обраному місці або реклама для нього вимкнена.');
            }
            $ids[] = $project_id;
        }
        $wpdb->update(
            self::table('blocks'),
            array('project_ids' => wp_json_encode($ids), 'updated_at' => current_time('mysql')),
            array('id' => $block_id)
        );
        $extra = self::get_project_extras($project_id);
        $extra['ads_available'] = 1;
        self::save_project_extras($project_id, $extra);
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-ad-blocks', 'attached' => $project_id), admin_url('admin.php')));
        exit;
    }

    public static function render_blocks_index() {
        self::guard();
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT b.*, a.name AS advertiser_name FROM " . self::table('blocks') . " b
             LEFT JOIN " . self::table('advertisers') . " a ON a.id = b.advertiser_id
             ORDER BY b.id DESC"
        );
        $all_projects = class_exists('UAPM_Projects') ? UAPM_Projects::get_all(array('limit' => 200, 'orderby' => 'name', 'order' => 'ASC')) : array();
        $install_table = $wpdb->prefix . 'uapm_installations';
        $has_install_table = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($install_table))) === $install_table);

        echo '<div class="wrap">';
        if (class_exists('UAPM_Admin')) { UAPM_Admin::render_breadcrumb('Реклама', 'Рекламні блоки'); }
        echo '<h1>Рекламні блоки та розміщення</h1><p>Візуальний перегляд банерів, вставка в проєкти, коди для плагінів/додатків і перелік сайтів, де показується реклама.</p>';
        if (!empty($_GET['attached'])) {
            echo '<div class="notice notice-success is-dismissible"><p>Рекламний блок вставлено в проєкт #' . absint($_GET['attached']) . '.</p></div>';
        }

        echo '<table class="widefat striped"><thead><tr><th>Рекламодавець</th><th>Візуальний перегляд</th><th>Проєкти та вставка</th><th>Коди вставки</th><th>Період / ціна</th><th>Статистика</th><th>Статус</th><th></th></tr></thead><tbody>';
        $placements = array();
        foreach ((array) $rows as $block) {
            $p_ids = array_values(array_filter(array_map('absint', (array) json_decode($block->project_ids, true))));
            $project_names = array();
            foreach ($p_ids as $pid) {
                $project = UAPM_Projects::get($pid);
                if ($project) {
                    $project_names[] = $project->name;
                    $sites = array();
                    if (!empty($project->website_url)) {
                        $sites[] = $project->website_url;
                    }
                    if ($has_install_table) {
                        $inst_urls = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT site_url FROM {$install_table} WHERE project_id=%d AND site_url <> '' LIMIT 20", $pid));
                        foreach ((array) $inst_urls as $u) {
                            $sites[] = $u;
                        }
                    }
                    $placements[] = array(
                        'block_id'   => (int) $block->id,
                        'advertiser' => $block->advertiser_name ?: '—',
                        'placement'  => ($block->placement ?? 'footer') === 'right' ? 'Праворуч' : 'Футер',
                        'project'    => $project->name,
                        'slug'       => $project->slug,
                        'sites'      => array_values(array_unique(array_filter($sites))),
                        'status'     => $block->status,
                        'period'     => $block->start_date . ' — ' . $block->end_date,
                    );
                }
            }
            $stats = self::counts((int) $block->id);
            $status = $block->status === 'pending_payment' ? 'Очікує оплати' : ($block->end_date < current_time('Y-m-d') ? 'Завершено' : 'Активне');
            $manage_url = add_query_arg(array('page'=>'uapm-advertisers','advertiser_id'=>(int)$block->advertiser_id), admin_url('admin.php'));
            $first_slug = ($p_ids && ($fp = UAPM_Projects::get($p_ids[0]))) ? $fp->slug : 'my-plugin';
            $placement = in_array(($block->placement ?? 'footer'), array('footer', 'right'), true) ? $block->placement : 'footer';
            $rest_ad_url = add_query_arg('placement', $placement, rest_url('uapm/v1/ad/' . rawurlencode($first_slug)));
            $js_snippet = '<div id="uapm-ad-' . (int) $block->id . '"></div><script>fetch("' . esc_url_raw($rest_ad_url) . '").then(r=>r.json()).then(d=>{if(d&&d.html)document.getElementById("uapm-ad-' . (int) $block->id . '").innerHTML=d.html;});</script>';

            echo '<tr>';
            echo '<td><strong>' . esc_html($block->advertiser_name ? $block->advertiser_name : '—') . '</strong><br><small>ID #' . (int) $block->id . ' · ' . esc_html($placement === 'right' ? 'Праворуч' : 'Футер') . '</small></td>';
            echo '<td style="max-width:260px;"><div style="border:1px dashed #c3c4c7;padding:6px;background:#fff;border-radius:4px;overflow:hidden;">' . self::ad_html($block) . '</div></td>';
            echo '<td>';
            echo $project_names ? '<strong>' . esc_html(implode(', ', $project_names)) . '</strong>' : '<em>Не прив’язано</em>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:6px;">';
            echo '<input type="hidden" name="action" value="uapm_ad_attach_project">';
            echo '<input type="hidden" name="block_id" value="' . (int) $block->id . '">';
            wp_nonce_field('uapm_ad_attach_project_' . (int) $block->id);
            echo '<select name="project_id" style="max-width:170px;">';
            foreach ($all_projects as $ap) {
                echo '<option value="' . (int) $ap->id . '">' . esc_html($ap->name) . '</option>';
            }
            echo '</select> <button type="submit" class="button button-small">Вставити в проєкт</button>';
            echo '</form>';
            echo '</td>';
            echo '<td style="max-width:240px;">';
            echo '<small>Shortcode:</small><br><input type="text" readonly class="regular-text code" style="width:100%" value="[uapm_ad project=&quot;' . esc_attr($first_slug) . '&quot; placement=&quot;' . esc_attr($placement) . '&quot;]" onclick="this.select()"><br>';
            echo '<small>JS / REST:</small><br><input type="text" readonly class="regular-text code" style="width:100%" value="' . esc_attr($js_snippet) . '" onclick="this.select()">';
            echo '</td>';
            echo '<td>' . esc_html($block->start_date . ' — ' . $block->end_date) . '<br><strong>' . esc_html(number_format_i18n((float)$block->monthly_price,2) . ' ' . $block->currency) . '</strong></td>';
            echo '<td>Покази: <strong>' . (int)$stats['impressions'] . '</strong><br>Кліки: <strong>' . (int)$stats['clicks'] . '</strong></td>';
            echo '<td>' . esc_html($status) . '</td>';
            echo '<td><a class="button button-small" href="' . esc_url($manage_url) . '">Керувати</a></td>';
            echo '</tr>';
        }
        if (!$rows) echo '<tr><td colspan="8">Рекламних блоків ще немає.</td></tr>';
        echo '</tbody></table>';

        echo '<h2 style="margin-top:28px;">Плагіни та сайти, на яких розміщена реклама</h2>';
        echo '<table class="widefat striped"><thead><tr><th>Блок</th><th>Рекламодавець</th><th>Місце</th><th>Плагін / Проєкт</th><th>Сайти відображення</th><th>Період</th><th>Статус</th></tr></thead><tbody>';
        if ($placements) {
            foreach ($placements as $pl) {
                echo '<tr>';
                echo '<td>#' . (int) $pl['block_id'] . '</td>';
                echo '<td>' . esc_html($pl['advertiser']) . '</td>';
                echo '<td>' . esc_html($pl['placement']) . '</td>';
                echo '<td><strong>' . esc_html($pl['project']) . '</strong> (<code>' . esc_html($pl['slug']) . '</code>)</td>';
                echo '<td>';
                if ($pl['sites']) {
                    foreach ($pl['sites'] as $su) {
                        echo '<a href="' . esc_url($su) . '" target="_blank" rel="noopener">' . esc_html($su) . '</a><br>';
                    }
                } else {
                    echo '<em>Очікує активних сайтів / підключення REST або шорткоду</em>';
                }
                echo '</td>';
                echo '<td>' . esc_html($pl['period']) . '</td>';
                echo '<td>' . esc_html($pl['status']) . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="7">Ще немає проєктів із прив’язаною рекламою.</td></tr>';
        }
        echo '</tbody></table>';
        echo '</div>';
    }

    private static function render_block_form($advertiser) {
        $projects = self::project_options(false);
        echo '<div style="background:#fff;padding:18px;margin:20px 0;border:1px solid #ccd0d4"><h2>Додати рекламний блок — ' . esc_html($advertiser->name) . '</h2>';
        echo '<p class="description">Для одного проєкту можна створити окремі кампанії у футері та правій колонці. У межах одного місця одночасно допускається лише одна кампанія.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapm_ad_save_block"><input type="hidden" name="advertiser_id" value="' . (int)$advertiser->id . '">';
        wp_nonce_field('uapm_ad_save_block');
        echo '<p><label>Місце показу<br><select name="placement" required><option value="footer">Горизонтальний банер у футері</option><option value="right">Вертикальний банер праворуч</option></select></label></p>';
        echo '<p><label>Проєкти (можна вибрати декілька)<br><select name="project_ids[]" multiple size="6" required style="min-width:360px">';
        foreach ($projects as $id=>$label) echo '<option value="' . (int)$id . '">' . esc_html($label) . '</option>';
        echo '</select></label></p>';
        echo '<p><label>HTML-код банера<br><textarea id="uapm-ad-html" name="banner_html" rows="5" class="large-text code" placeholder="Вставте HTML банера"></textarea></label></p>';
        echo '<div style="margin:8px 0 14px;padding:10px;border:1px dashed #c3c4c7;background:#f9fafb;border-radius:6px;"><strong>Попередній перегляд банера:</strong><div id="uapm-ad-live-preview" style="margin-top:8px;"><em>Введіть HTML або виберіть зображення нижче</em></div></div>';
        echo '<script>(function(){var t=document.getElementById("uapm-ad-html"),p=document.getElementById("uapm-ad-live-preview"),img=document.getElementById("uapm-ad-image");function upd(){if(!p)return;if(t&&t.value.trim()){p.innerHTML=t.value;}else if(img&&img.value.trim()){p.innerHTML="<img src=\""+img.value.replace(/"/g,"")+"\" style=\"max-width:320px;height:auto\">";}}if(t)t.addEventListener("input",upd);if(img)img.addEventListener("input",upd);})();</script>';
        echo '<p><label>Завантажити банер<br><input type="url" id="uapm-ad-image" name="banner_image" class="regular-text" placeholder="URL з медіатеки"> <button class="button uapm-ad-media">Вибрати банер</button></label><br><img id="uapm-ad-image-preview" style="max-width:240px;max-height:120px;display:none" alt=""></p>';
        echo '<p><label>Посилання банера<br><input type="url" name="target_url" class="large-text" placeholder="https://..." required></label></p>';
        echo '<p><label>Ціна за місяць<br><input type="number" min="0" step="0.01" name="monthly_price" required> <select name="currency"><option value="UAH">грн</option><option value="USD">USD</option></select></label></p>';
        echo '<p><label>Початок розміщення <input type="date" name="start_date" required value="' . esc_attr(current_time('Y-m-d')) . '"></label>　<label>Закінчення <input type="date" name="end_date" required></label></p>';
        echo '<p class="description">Після створення кампанія матиме статус «Очікує оплату». Після фактичного отримання коштів внеси платіж вручну — тоді розміщення активується.</p>';
        submit_button('Додати рекламний блок');
        echo '</form></div>';
    }

    private static function render_blocks($advertiser_id) {
        global $wpdb;
        $blocks = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::table('blocks') . " WHERE advertiser_id=%d ORDER BY id DESC", $advertiser_id));
        echo '<h2>Рекламні блоки та оплати</h2>';
        echo '<table class="widefat striped"><thead><tr><th>Проєкти</th><th>Місце</th><th>Період</th><th>Ціна / місяць</th><th>Покази</th><th>Кліки</th><th>Оплати</th><th>Статус</th></tr></thead><tbody>';
        foreach ($blocks as $b) {
            $ids = json_decode($b->project_ids, true); $names = array();
            foreach ((array)$ids as $id) { $p = UAPM_Projects::get($id); if ($p) $names[] = $p->name; }
            $stats = self::counts($b->id);
            $payments = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::table('payments') . " WHERE block_id=%d ORDER BY payment_date DESC", $b->id));
            $paid = array();
            foreach ($payments as $p) {
                $type_label = array('freemius'=>'Стара оплата Freemius','privat_envelope'=>'Приват Конверт','cash'=>'Готівка')[$p->payment_type] ?? $p->payment_type;
                $status_label = $p->status === 'paid' ? 'Оплачено' : 'Очікує підтвердження';
                $paid[] = number_format_i18n((float)$p->amount,2) . ' ' . esc_html($p->currency) . ' · ' . esc_html($type_label) . ' · ' . esc_html($p->payment_date) . ' (' . esc_html($status_label) . ')';
            }
            $status_label = $b->status === 'pending_payment' ? 'Очікує оплати' : ($b->status === 'scheduled' ? 'Заплановано' : (($b->status === 'expired' || $b->end_date < current_time('Y-m-d')) ? 'Завершено' : 'Активне'));
            echo '<tr><td>' . esc_html(implode(', ', $names)) . '</td><td>' . esc_html(($b->placement ?? 'footer') === 'right' ? 'Праворуч' : 'Футер') . '</td><td>' . esc_html($b->start_date . ' — ' . $b->end_date) . '</td><td>' . esc_html(number_format_i18n((float)$b->monthly_price,2) . ' ' . $b->currency) . '</td><td>' . (int)$stats['impressions'] . '</td><td>' . (int)$stats['clicks'] . '</td><td>' . ($paid ? implode('<br>', $paid) : '—') . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:6px"><input type="hidden" name="action" value="uapm_ad_save_payment"><input type="hidden" name="block_id" value="' . (int)$b->id . '">';
            wp_nonce_field('uapm_ad_save_payment');
            echo '<input type="number" min="0" step="0.01" name="amount" placeholder="Сума" required style="width:90px"><select name="currency"><option value="UAH">грн</option><option value="USD">USD</option></select><select name="payment_type"><option value="privat_envelope">Приват Конверт</option><option value="cash">Готівка</option></select><input type="date" name="payment_date" value="' . esc_attr(current_time('Y-m-d')) . '"><button class="button button-small">Додати оплату</button></form></td><td>' . esc_html($status_label) . '</td></tr>';
        }
        if (!$blocks) echo '<tr><td colspan="8">Рекламних блоків ще немає.</td></tr>';
        echo '</tbody></table>';
    }

    public static function handle_send_reports_now() {
        self::guard();
        check_admin_referer('uapm_ad_send_reports_now');
        $from = sanitize_text_field(wp_unslash($_POST['from'] ?? date('Y-m-01', strtotime('-1 month'))));
        $to   = sanitize_text_field(wp_unslash($_POST['to'] ?? date('Y-m-t', strtotime('-1 month'))));
        $sent_count = self::send_monthly_reports($from, $to, true);
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-ad-reports', 'from' => $from, 'to' => $to, 'report_sent' => $sent_count), admin_url('admin.php')));
        exit;
    }

    public static function render_reports() {
        self::guard();
        global $wpdb;
        $from = sanitize_text_field($_GET['from'] ?? date('Y-m-01', strtotime('-1 month')));
        $to = sanitize_text_field($_GET['to'] ?? date('Y-m-t', strtotime('-1 month')));
        echo '<div class="wrap">';
        if (class_exists('UAPM_Admin')) { UAPM_Admin::render_breadcrumb('Реклама', 'Звіти реклами'); }
        echo '<h1>Звіти реклами</h1>';
        if (isset($_GET['report_sent'])) {
            echo '<div class="notice notice-success is-dismissible"><p>Щомісячний звіт надіслано рекламодавцям: <strong>' . absint($_GET['report_sent']) . '</strong>.</p></div>';
        }
        echo '<form method="get" style="display:inline-block;margin-right:16px"><input type="hidden" name="page" value="uapm-ad-reports"><label>З <input type="date" name="from" value="' . esc_attr($from) . '"></label> <label>По <input type="date" name="to" value="' . esc_attr($to) . '"></label> <button class="button">Показати</button></form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block"><input type="hidden" name="action" value="uapm_ad_send_reports_now"><input type="hidden" name="from" value="' . esc_attr($from) . '"><input type="hidden" name="to" value="' . esc_attr($to) . '">';
        wp_nonce_field('uapm_ad_send_reports_now');
        echo '<button type="submit" class="button button-primary">Надіслати місячний звіт зараз</button></form>';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT a.name advertiser,b.id block_id,b.project_ids,b.start_date,b.end_date, SUM(e.event_type='impression') impressions,SUM(e.event_type='click') clicks FROM " . self::table('blocks') . " b INNER JOIN " . self::table('advertisers') . " a ON a.id=b.advertiser_id LEFT JOIN " . self::table('events') . " e ON e.block_id=b.id AND DATE(e.created_at) BETWEEN %s AND %s GROUP BY b.id ORDER BY a.name,b.id DESC", $from, $to));
        echo '<table class="widefat striped"><thead><tr><th>Рекламодавець</th><th>Блок / проєкти</th><th>Покази</th><th>Кліки</th><th>Період</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $names=array(); foreach ((array)json_decode($r->project_ids,true) as $id) {$p=UAPM_Projects::get($id);if($p)$names[]=$p->name;}
            echo '<tr><td>'.esc_html($r->advertiser).'</td><td>#'.(int)$r->block_id.' — '.esc_html(implode(', ',$names)).'</td><td>'.(int)$r->impressions.'</td><td>'.(int)$r->clicks.'</td><td>'.esc_html($r->start_date.' — '.$r->end_date).'</td></tr>';
        }
        if (!$rows) echo '<tr><td colspan="5">За цей період подій немає.</td></tr>';
        echo '</tbody></table></div>';
    }

    private static function counts($block_id, $from = '', $to = '') {
        global $wpdb;
        $where = 'block_id=%d'; $args = array((int)$block_id);
        if ($from && $to) { $where .= ' AND DATE(created_at) BETWEEN %s AND %s'; $args[]=$from; $args[]=$to; }
        $sql = $wpdb->prepare("SELECT SUM(event_type='impression') impressions,SUM(event_type='click') clicks FROM " . self::table('events') . " WHERE $where", $args);
        $r = $wpdb->get_row($sql, ARRAY_A);
        return array('impressions'=>(int)($r['impressions'] ?? 0),'clicks'=>(int)($r['clicks'] ?? 0));
    }

    private static function record_event($block_id, $type) {
        global $wpdb;
        $ip = sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? '');
        $visitor = hash_hmac('sha256', $ip . '|' . wp_salt('auth'), wp_salt('secure_auth'));
        if ($type === 'impression') {
            $recent = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM " . self::table('events') . " WHERE block_id=%d AND event_type='impression' AND visitor_hash=%s AND created_at >= %s LIMIT 1",
                (int)$block_id, $visitor, wp_date('Y-m-d H:i:s', current_time('timestamp') - DAY_IN_SECONDS)
            ));
            if ($recent) return;
        }
        $wpdb->insert(self::table('events'), array('block_id'=>(int)$block_id,'event_type'=>$type,'visitor_hash'=>$visitor,'created_at'=>current_time('mysql')));
    }

    private static function active_block_for_project($project_id, $placement = 'footer') {
        global $wpdb;
        if (!in_array($placement, array('footer', 'right'), true)) return null;
        $today = current_time('Y-m-d');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::table('blocks') . " WHERE status='active' AND placement=%s AND start_date<=%s AND end_date>=%s ORDER BY id DESC", $placement, $today, $today));
        foreach ($rows as $b) {
            if (in_array((int)$project_id, array_map('intval',(array)json_decode($b->project_ids,true)), true)) return $b;
        }
        return null;
    }

    private static function ad_html($block) {
        $click = add_query_arg(array('uapm_ad_click'=>(int)$block->id), home_url('/'));
        if (!empty($block->banner_html)) {
            $html = $block->banner_html;
            if (!empty($block->target_url)) {
                if (preg_match('/<a\\b/i', $html)) {
                    $html = preg_replace('/href\\s*=\\s*([\"\']).*?\\1/i', 'href="' . esc_url($click) . '" target="_blank" rel="sponsored noopener"', $html);
                } else {
                    $html = '<a href="' . esc_url($click) . '" target="_blank" rel="sponsored noopener">' . $html . '</a>';
                }
            }
            return $html;
        }
        if (!empty($block->banner_image)) {
            return '<a href="' . esc_url($click) . '" target="_blank" rel="sponsored noopener"><img src="' . esc_url($block->banner_image) . '" alt="Реклама" style="max-width:100%;height:auto"></a>';
        }
        return '';
    }

    public static function register_shortcodes() {
        add_shortcode('uapm_project_header', function ($atts) {
            $atts = shortcode_atts(array('project'=>''), $atts);
            $project = UAPM_Projects::get_by_slug($atts['project']);
            if (!$project) return '';
            $extra = self::get_project_extras($project->id);
            return !empty($extra['project_banner_visible']) ? (string)$extra['project_banner_html'] : '';
        });
        add_shortcode('uapm_project_footer', function ($atts) {
            $atts = shortcode_atts(array('project'=>''), $atts);
            $project = UAPM_Projects::get_by_slug($atts['project']);
            if (!$project) return '';
            $extra = self::get_project_extras($project->id);
            if (empty($extra['all_projects_visible']) || empty($extra['all_projects_url'])) return '';
            return '<p class="uapm-all-projects"><a href="' . esc_url($extra['all_projects_url']) . '">Всі проєкти</a></p>';
        });
        add_shortcode('uapm_project_display', function ($atts) {
            $atts = shortcode_atts(array('project'=>''), $atts);
            $project = UAPM_Projects::get_by_slug($atts['project']);
            if (!$project) return '';
            $extra = self::get_project_extras($project->id);
            $html = '';
            if (!empty($extra['all_projects_visible']) && !empty($extra['all_projects_url'])) $html .= '<p class="uapm-all-projects"><a href="' . esc_url($extra['all_projects_url']) . '">Всі проєкти</a></p>';
            if (!empty($extra['project_banner_visible']) && !empty($extra['project_banner_html'])) $html .= '<div class="uapm-project-banner">' . $extra['project_banner_html'] . '</div>';
            return $html;
        });
        add_shortcode('uapm_ad', function ($atts) {
            $atts = shortcode_atts(array('project'=>'', 'placement'=>'footer'), $atts);
            $project = UAPM_Projects::get_by_slug($atts['project']);
            if (!$project) return '';
            $placement = sanitize_key($atts['placement']);
            if (!in_array($placement, array('footer', 'right'), true)) return '';
            $block = self::active_block_for_project($project->id, $placement);
            if (!$block) return '';
            self::record_event($block->id, 'impression');
            return '<div class="uapm-ad-slot" data-ad-block="' . (int)$block->id . '">' . self::ad_html($block) . '</div>';
        });
    }

    public static function track_click() {
        if (empty($_GET['uapm_ad_click'])) return;
        global $wpdb;
        $id = absint($_GET['uapm_ad_click']);
        $block = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table('blocks') . " WHERE id=%d", $id));
        if (!$block || $block->status !== 'active' || empty($block->target_url)) wp_die('Рекламне посилання недоступне.', '', array('response'=>404));
        self::record_event($id, 'click');
        wp_redirect(esc_url_raw($block->target_url), 302, 'UA Project Manager Advertising');
        exit;
    }

    public static function register_routes() {
        register_rest_route('uapm/v1', '/browzira-layout', array(
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => function() {
                $layout = get_option('uapm_browzira_layout', array());
                $response = array(
                    'header_html' => isset($layout['header_html']) ? (string) $layout['header_html'] : '',
                    'footer_html' => isset($layout['footer_html']) ? (string) $layout['footer_html'] : '',
                    'updated_at' => isset($layout['updated_at']) ? (string) $layout['updated_at'] : '',
                    'version' => 1,
                );
                $rest = new WP_REST_Response($response, 200);
                $rest->header('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
                $rest->header('Access-Control-Allow-Origin', '*');
                $rest->header('Access-Control-Allow-Methods', 'GET, OPTIONS');
                return $rest;
            },
        ));

        register_rest_route('uapm/v1', '/project-config/(?P<project>[a-z0-9-]+)', array(
            'methods'=>'GET','permission_callback'=>'__return_true',
            'callback'=>function($request) {
                $project=UAPM_Projects::get_by_slug($request['project']);
                if (!$project) return new WP_REST_Response(array('visible'=>false),404);
                $extra=self::get_project_extras($project->id);
                $adsense_settings = self::get_adsense_settings();
                $adsense_enabled = !empty($extra['adsense_enabled']) && !empty($adsense_settings['enabled']) && self::supports_adsense_project($project->project_type);
                $response = new WP_REST_Response(array(
                    'all_projects_url'=>!empty($extra['all_projects_visible']) ? $extra['all_projects_url'] : '',
                    'project_banner_html'=>!empty($extra['project_banner_visible']) ? $extra['project_banner_html'] : '',
                    'advertising_available'=>(bool)$extra['ads_available'],
                    'adsense' => array(
                        'enabled' => (bool)$adsense_enabled,
                        'publisher_id' => $adsense_enabled ? $adsense_settings['publisher_id'] : ''
                    )
                ), 200);
                $response->header('Access-Control-Allow-Origin', '*');
                $response->header('Access-Control-Allow-Methods', 'GET, OPTIONS');
                $response->header('Cache-Control', 'public, max-age=60');
                return $response;
            }
        ));
        register_rest_route('uapm/v1', '/ad/(?P<project>[a-z0-9-]+)', array(
            'methods'=>'GET','permission_callback'=>'__return_true',
            'callback'=>function($request) {
                $project=UAPM_Projects::get_by_slug($request['project']);
                if (!$project) return new WP_REST_Response(array('html'=>''),404);
                $placement = sanitize_key($request->get_param('placement') ?: 'footer');
                if (!in_array($placement, array('footer', 'right'), true)) {
                    return new WP_REST_Response(array('html'=>'','active'=>false,'error'=>'invalid_placement'), 400);
                }
                $block=self::active_block_for_project($project->id, $placement);
                if (!$block) {
                    $response = new WP_REST_Response(array('html'=>'','active'=>false), 200);
                } else {
                    self::record_event($block->id,'impression');
                    $response = new WP_REST_Response(array('html'=>self::ad_html($block),'active'=>true,'block_id'=>(int)$block->id,'placement'=>$placement), 200);
                }
                $response->header('Access-Control-Allow-Origin', '*');
                $response->header('Access-Control-Allow-Methods', 'GET, OPTIONS');
                $response->header('Cache-Control', 'no-store');
                return $response;
            }
        ));
    }

    public static function project_embed_code($project_id) {
        $project = UAPM_Projects::get($project_id);
        if (!$project) return '';
        $slug = $project->slug;
        $fn = 'uapm_remote_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($slug));
        $url = rest_url('uapm/v1/ad/' . rawurlencode($slug));
        $config_url = rest_url('uapm/v1/project-config/' . rawurlencode($slug));
        $template = <<<'UAPM_CODE'
// Зовнішній WordPress-плагін: конфігурація та відображення реклами UA Project Manager.
if (!function_exists('%FN%_render_adsense_head')) {
    function %FN%_render_adsense_head() {
        // Use this integration OR let Site Kit insert the AdSense snippet; never enable both.
        $cache_key = '%FN%_adsense_cfg';
        $cfg = get_transient($cache_key);
        if (!is_array($cfg)) {
            $cfg = array('enabled' => false, 'publisher_id' => '');
            $response = wp_remote_get('%CONFIG_URL%', array('timeout' => 5));
            if (!is_wp_error($response) && 200 === (int) wp_remote_retrieve_response_code($response)) {
                $data = json_decode(wp_remote_retrieve_body($response), true);
                if (is_array($data) && !empty($data['adsense']['enabled']) && !empty($data['adsense']['publisher_id'])) {
                    $publisher_id = sanitize_text_field($data['adsense']['publisher_id']);
                    if (preg_match('/^ca-pub-[0-9]{6,30}$/', $publisher_id)) {
                        $cfg = array('enabled' => true, 'publisher_id' => $publisher_id);
                    }
                }
            }
            set_transient($cache_key, $cfg, 5 * MINUTE_IN_SECONDS);
        }
        if (!empty($cfg['enabled']) && !empty($cfg['publisher_id'])) {
            echo '<script async data-uapm-adsense="1" src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' . esc_attr($cfg['publisher_id']) . '" crossorigin="anonymous"></script>' . "\n";
        }
    }
    add_action('wp_head', '%FN%_render_adsense_head', 5);
}
if (!function_exists('%FN%_render_bottom_banner')) {
    function %FN%_render_bottom_banner() {
        $cache_key = '%FN%_remote_cfg';
        $cfg = get_transient($cache_key);
        if (!is_array($cfg)) {
            $cfg = array('all_projects_url' => '', 'project_banner_html' => '', 'ad_html' => '');
            $r1 = wp_remote_get('%CONFIG_URL%', array('timeout' => 5));
            if (!is_wp_error($r1) && 200 === (int) wp_remote_retrieve_response_code($r1)) {
                $d1 = json_decode(wp_remote_retrieve_body($r1), true);
                if (is_array($d1)) {
                    $cfg['all_projects_url'] = !empty($d1['all_projects_url']) ? esc_url_raw($d1['all_projects_url']) : '';
                    $cfg['project_banner_html'] = !empty($d1['project_banner_html']) ? (string) $d1['project_banner_html'] : '';
                }
            }
            $r2 = wp_remote_get('%AD_URL%', array('timeout' => 5));
            if (!is_wp_error($r2) && 200 === (int) wp_remote_retrieve_response_code($r2)) {
                $d2 = json_decode(wp_remote_retrieve_body($r2), true);
                if (is_array($d2) && !empty($d2['active']) && !empty($d2['html'])) {
                    $cfg['ad_html'] = (string) $d2['html'];
                }
            }
            set_transient($cache_key, $cfg, 30 * MINUTE_IN_SECONDS);
        }
        if ($cfg['ad_html'] || $cfg['project_banner_html'] || $cfg['all_projects_url']) {
            echo '<div class="uapm-remote-footer" style="margin-top:20px;padding:12px 16px;background:#fff;border:1px solid #dcdcde;border-radius:6px">';
            if ($cfg['ad_html']) echo '<div class="uapm-remote-ad">' . wp_kses_post($cfg['ad_html']) . '</div>';
            if ($cfg['project_banner_html']) echo '<div class="uapm-remote-banner">' . wp_kses_post($cfg['project_banner_html']) . '</div>';
            if ($cfg['all_projects_url']) echo '<p style="margin:8px 0 0"><a href="' . esc_url($cfg['all_projects_url']) . '" target="_blank" rel="noopener">Усі наші проєкти →</a></p>';
            echo '</div>';
        }
    }
}

// REST endpoints для інтеграцій вебсайтів і PWA. Android APK використовує лише кампанії зовнішніх рекламодавців:
// Конфігурація проєкту (включно з AdSense): GET %CONFIG_URL%
// Активний рекламний блок зовнішнього рекламодавця: GET %AD_URL%
UAPM_CODE;
        return str_replace(
            array('%FN%', '%CONFIG_URL%', '%AD_URL%'),
            array($fn, $config_url, $url),
            $template
        );
    }

    /**
     * JavaScript integration for web apps and PWAs. Android APK projects are excluded.
     */
    public static function project_pwa_embed_code($project_id) {
        $project = UAPM_Projects::get($project_id);
        if (!$project || !self::supports_adsense_project($project->project_type)) return '';
        $config_url = rest_url('uapm/v1/project-config/' . rawurlencode($project->slug));
        return "(function(){\n" .
            "  var configUrl = " . wp_json_encode($config_url) . ";\n" .
            "  fetch(configUrl, {credentials: 'omit'}).then(function(r){return r.json();}).then(function(config){\n" .
            "    var ads = config && config.adsense ? config.adsense : null;\n" .
            "    if (!ads || !ads.enabled || !/^ca-pub-[0-9]{6,30}$/.test(ads.publisher_id || '')) return;\n" .
            "    if (document.querySelector('script[data-uapm-adsense]')) return;\n" .
            "    var script = document.createElement('script');\n" .
            "    script.async = true; script.crossOrigin = 'anonymous'; script.setAttribute('data-uapm-adsense', '1');\n" .
            "    script.src = 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' + encodeURIComponent(ads.publisher_id);\n" .
            "    document.head.appendChild(script);\n" .
            "  }).catch(function(){});\n" .
            "})();";
    }

    public static function project_ad_summary($project_id) {
        global $wpdb;
        $blocks = $wpdb->get_results("SELECT * FROM " . self::table('blocks') . " WHERE status='active' ORDER BY end_date DESC");
        foreach ($blocks as $block) {
            if (!in_array((int)$project_id, array_map('intval', (array)json_decode($block->project_ids, true)), true)) continue;
            $advertiser = $wpdb->get_var($wpdb->prepare("SELECT name FROM " . self::table('advertisers') . " WHERE id=%d", (int)$block->advertiser_id));
            $counts = self::counts($block->id);
            return array('advertiser'=>(string)$advertiser,'impressions'=>$counts['impressions'],'clicks'=>$counts['clicks'],'start'=>$block->start_date,'end'=>$block->end_date);
        }
        return array();
    }

    /** Legacy hook: advertising payments are administrator-managed only. */
    public static function handle_freemius_license($service_id, $email, $license_id, $paid_amount = 0, $paid_currency = '') {
        return false;
    }

    public static function daily_tasks() {
        global $wpdb;
        $today = current_time('Y-m-d');
        $soon = wp_date('Y-m-d', current_time('timestamp') + 7 * DAY_IN_SECONDS);
        $blocks = $wpdb->get_results($wpdb->prepare(
            "SELECT b.*,a.name advertiser,a.email FROM " . self::table('blocks') . " b
             INNER JOIN " . self::table('advertisers') . " a ON a.id=b.advertiser_id
             WHERE b.status IN ('active','scheduled','pending_payment') AND b.end_date <= %s
             AND (b.reminder_7_sent=0 OR b.reminder_end_sent=0)",
            $soon
        ));
        foreach ($blocks as $block) {
            if (!is_email($block->email)) continue;
            if ($block->end_date > $today && !$block->reminder_7_sent) {
                $body = 'Добрий день, ' . $block->advertiser . '! Термін рекламного розміщення завершується ' . $block->end_date . '. Якщо бажаєте продовжити розміщення, зв’яжіться з адміністратором для погодження нового періоду та оплати.';
                if (wp_mail($block->email, 'Нагадування: завершується розміщення реклами', $body)) {
                    $wpdb->update(self::table('blocks'), array('reminder_7_sent'=>1), array('id'=>(int)$block->id));
                }
            }
            if ($block->end_date <= $today && !$block->reminder_end_sent) {
                $body = 'Добрий день, ' . $block->advertiser . '! Термін рекламного розміщення завершився ' . $block->end_date . '. Для продовження необхідно вручну погодити новий період та оплату з адміністратором.';
                if (wp_mail($block->email, 'Рекламне розміщення завершено', $body)) {
                    $wpdb->update(self::table('blocks'), array('reminder_end_sent'=>1), array('id'=>(int)$block->id));
                }
            }
        }
        $wpdb->query($wpdb->prepare(
            "UPDATE " . self::table('blocks') . " SET status='expired', updated_at=%s WHERE status IN ('active','scheduled','pending_payment') AND end_date < %s",
            current_time('mysql'), $today
        ));
        self::send_monthly_reports();
    }

    private static function send_monthly_reports($custom_from = '', $custom_to = '', $force = false) {
        global $wpdb;
        $report_month = wp_date('Y-m', strtotime('first day of last month', current_time('timestamp')));
        if (!$force && get_option('uapm_ad_report_sent_month') === $report_month) return 0;
        $from = $custom_from ?: ($report_month . '-01');
        $to = $custom_to ?: wp_date('Y-m-t', strtotime('last day of last month', current_time('timestamp')));
        $advertisers=$wpdb->get_results("SELECT * FROM " . self::table('advertisers') . " WHERE email<>''");
        $sent_count = 0;
        foreach ($advertisers as $a) {
            if (!is_email($a->email)) continue;
            $rows=$wpdb->get_results($wpdb->prepare("SELECT b.id,b.project_ids,b.start_date,b.end_date,SUM(e.event_type='impression') impressions,SUM(e.event_type='click') clicks FROM " . self::table('blocks') . " b LEFT JOIN " . self::table('events') . " e ON e.block_id=b.id AND DATE(e.created_at) BETWEEN %s AND %s WHERE b.advertiser_id=%d GROUP BY b.id", $from,$to,$a->id));
            if (!$rows) continue;
            $body="Звіт про рекламне розміщення за період $from — $to\n\n";
            foreach ($rows as $r) {
                $names=array();foreach((array)json_decode($r->project_ids,true) as $id){$p=UAPM_Projects::get($id);if($p)$names[]=$p->name;}
                $body.='Проєкти: '.implode(', ',$names)."\nПокази: ".(int)$r->impressions."\nКліки: ".(int)$r->clicks."\nПеріод: ".$r->start_date.' — '.$r->end_date."\n\n";
            }
            if (wp_mail($a->email,'Щомісячний звіт рекламного розміщення',$body)) {
                $sent_count++;
            }
        }
        if (!$force) {
            update_option('uapm_ad_report_sent_month',$report_month,false);
        }
        return $sent_count;
    }
}
