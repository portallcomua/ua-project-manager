<?php
/**
 * UA Project Manager - Referral & Partner System.
 *
 * Shortlinks (/r{user_id} and /r{user_id}/{slug}), signed 30-day attribution cookies,
 * Click Counter download tracking, live Freemius payment commissions,
 * frontend partner cabinet (/partner/ + [uapm_referral_portal]), and payout ledger.
 */

if (!defined('ABSPATH')) {
    exit;
}

class UAPM_Referrals {

    const DB_VERSION = '1.3.0';
    const COOKIE_NAME = 'uapm_ref';
    const PARTNER_ROLE = 'uapm_partner';
    const PARTNER_CAP = 'uapm_access_partner_portal';
    const PORTAL_PAGE_OPTION = 'uapm_ref_portal_page_id';
    const REWRITE_OPTION = 'uapm_ref_rewrite_flushed_ver';

    public static function init() {
        add_action('init', array(__CLASS__, 'register_rewrites'), 10);
        add_action('init', array(__CLASS__, 'maybe_upgrade_portal'), 25);
        add_filter('query_vars', array(__CLASS__, 'register_query_vars'));
        add_action('template_redirect', array(__CLASS__, 'handle_frontend_routes'), 5);
        add_shortcode('uapm_referral_portal', array(__CLASS__, 'render_portal_shortcode'));
        add_filter('login_redirect', array(__CLASS__, 'partner_login_redirect'), 20, 3);
        add_action('admin_bar_menu', array(__CLASS__, 'add_admin_bar_link'), 90);
        add_action('wp_dashboard_setup', array(__CLASS__, 'register_dashboard_widget'));

        add_action('admin_menu', array(__CLASS__, 'register_menu'), 65);
        add_action('admin_post_uapm_ref_admin_add_partner', array(__CLASS__, 'handle_admin_add_partner'));
        add_action('admin_post_uapm_ref_admin_partner_status', array(__CLASS__, 'handle_admin_partner_status'));
        add_action('admin_post_uapm_ref_save_settings', array(__CLASS__, 'handle_save_settings'));
        add_action('admin_post_uapm_ref_save_rates', array(__CLASS__, 'handle_save_rates'));
        add_action('admin_post_uapm_ref_save_partner_rates', array(__CLASS__, 'handle_save_partner_rates'));
        add_action('admin_post_uapm_ref_mark_paid', array(__CLASS__, 'handle_mark_paid'));
        add_action('admin_post_uapm_ref_save_partner_details', array(__CLASS__, 'handle_partner_save_details'));
        add_action('admin_post_uapm_ref_join_partner', array(__CLASS__, 'handle_join_partner'));

        add_action('uacc_recorded_email', array(__CLASS__, 'handle_click_counter_lead'), 10, 4);

    }

    private static function table($name) {
        global $wpdb;
        $allowed = array(
            'partners' => $wpdb->prefix . 'uapm_referrals_partners',
            'rates'    => $wpdb->prefix . 'uapm_referral_rates',
            'partner_rates' => $wpdb->prefix . 'uapm_referral_partner_rates',
            'events'   => $wpdb->prefix . 'uapm_referral_events',
            'payouts'  => $wpdb->prefix . 'uapm_referral_payouts',
            'allocations' => $wpdb->prefix . 'uapm_referral_payout_allocations',
        );
        return isset($allowed[$name]) ? $allowed[$name] : '';
    }

    public static function install_schema() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        $t_partners = self::table('partners');
        $t_rates    = self::table('rates');
        $t_partner_rates = self::table('partner_rates');
        $t_events   = self::table('events');
        $t_payouts  = self::table('payouts');
        $t_allocations = self::table('allocations');

        $sql = array(
            "CREATE TABLE {$t_partners} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned NOT NULL,
                status varchar(20) NOT NULL DEFAULT 'active',
                payout_method varchar(40) NOT NULL DEFAULT 'card',
                payout_details text NULL,
                notes text NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY user_id (user_id),
                KEY status (status)
            ) {$charset};",

            "CREATE TABLE {$t_rates} (
                project_id bigint(20) unsigned NOT NULL,
                commission_percent decimal(5,2) NOT NULL DEFAULT 0.00,
                is_active tinyint(1) NOT NULL DEFAULT 1,
                promo_text longtext NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (project_id)
            ) {$charset};",

            "CREATE TABLE {$t_partner_rates} (
                partner_user_id bigint(20) unsigned NOT NULL,
                project_id bigint(20) unsigned NOT NULL DEFAULT 0,
                commission_percent decimal(5,2) NOT NULL DEFAULT 0.00,
                is_active tinyint(1) NOT NULL DEFAULT 1,
                updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (partner_user_id,project_id),
                KEY project_id (project_id)
            ) {$charset};",

            "CREATE TABLE {$t_events} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                partner_user_id bigint(20) unsigned NOT NULL,
                project_id bigint(20) unsigned NOT NULL DEFAULT 0,
                event_type varchar(20) NOT NULL DEFAULT 'visit',
                visitor_hash char(64) NOT NULL DEFAULT '',
                email varchar(191) NOT NULL DEFAULT '',
                transaction_id varchar(191) NOT NULL DEFAULT '',
                gross_amount decimal(18,2) NOT NULL DEFAULT 0.00,
                currency varchar(10) NOT NULL DEFAULT 'UAH',
                commission_percent decimal(5,2) NOT NULL DEFAULT 0.00,
                commission_uah decimal(18,2) NOT NULL DEFAULT 0.00,
                status varchar(20) NOT NULL DEFAULT 'approved',
                payout_id bigint(20) unsigned NOT NULL DEFAULT 0,
                meta longtext NULL,
                created_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY partner_user_id (partner_user_id),
                KEY project_id (project_id),
                KEY event_type (event_type),
                KEY email (email),
                KEY transaction_id (transaction_id),
                KEY status (status),
                KEY payout_id (payout_id)
            ) {$charset};",

            "CREATE TABLE {$t_allocations} (
                payout_id bigint(20) unsigned NOT NULL,
                event_id bigint(20) unsigned NOT NULL,
                amount_uah decimal(18,2) NOT NULL DEFAULT 0.00,
                created_at datetime NOT NULL,
                PRIMARY KEY  (payout_id,event_id),
                KEY event_id (event_id)
            ) {$charset};",

            "CREATE TABLE {$t_payouts} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                partner_user_id bigint(20) unsigned NOT NULL,
                amount_uah decimal(18,2) NOT NULL DEFAULT 0.00,
                payout_method varchar(40) NOT NULL DEFAULT 'card',
                payout_details text NULL,
                reference varchar(191) NOT NULL DEFAULT '',
                status varchar(20) NOT NULL DEFAULT 'paid',
                paid_by bigint(20) unsigned NOT NULL DEFAULT 0,
                paid_at datetime NOT NULL,
                created_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY partner_user_id (partner_user_id),
                KEY status (status)
            ) {$charset};",
        );

        foreach ($sql as $query) {
            dbDelta($query);
        }

        if (false === get_option('uapm_ref_min_payout_uah', false)) {
            add_option('uapm_ref_min_payout_uah', 1000, '', false);
        }
        if (false === get_option('uapm_ref_payout_day', false)) {
            add_option('uapm_ref_payout_day', 25, '', false);
        }

        // Migrate old all-at-once payouts into the allocation ledger exactly once.
        $wpdb->query("INSERT IGNORE INTO {$t_allocations} (payout_id,event_id,amount_uah,created_at)
            SELECT payout_id,id,commission_uah,created_at FROM {$t_events}
            WHERE payout_id > 0 AND event_type = 'sale'");

        update_option('uapm_referrals_db_version', self::DB_VERSION, false);
    }

    public static function portal_url() {
        $page_id = absint(get_option(self::PORTAL_PAGE_OPTION, 0));
        if ($page_id) {
            $post = get_post($page_id);
            if ($post && $post->post_type === 'page' && $post->post_status === 'publish') {
                $link = get_permalink($page_id);
                if ($link) {
                    return $link;
                }
            }
        }
        return home_url('/partner/');
    }

    public static function ensure_portal_page() {
        $page_id = absint(get_option(self::PORTAL_PAGE_OPTION, 0));
        if ($page_id) {
            $post = get_post($page_id);
            if ($post && $post->post_type === 'page' && $post->post_status !== 'trash') {
                if ($post->post_status !== 'publish') {
                    wp_update_post(array('ID' => $page_id, 'post_status' => 'publish'));
                }
                return $page_id;
            }
        }
        // Check if a page with slug "partner" already exists.
        $existing = get_page_by_path('partner');
        if ($existing && $existing->post_type === 'page' && $existing->post_status !== 'trash') {
            if (strpos((string) $existing->post_content, '[uapm_referral_portal]') === false) {
                wp_update_post(array(
                    'ID' => (int) $existing->ID,
                    'post_content' => trim((string) $existing->post_content . "\n\n[uapm_referral_portal]"),
                ));
            }
            update_option(self::PORTAL_PAGE_OPTION, (int) $existing->ID, false);
            return (int) $existing->ID;
        }
        $created = wp_insert_post(array(
            'post_title'   => 'Партнерський кабінет',
            'post_name'    => 'partner',
            'post_content' => '[uapm_referral_portal]',
            'post_status'  => 'publish',
            'post_type'    => 'page',
            'comment_status' => 'closed',
            'ping_status'  => 'closed',
        ), true);
        if (!is_wp_error($created) && $created > 0) {
            update_option(self::PORTAL_PAGE_OPTION, (int) $created, false);
            return (int) $created;
        }
        return 0;
    }

    public static function maybe_upgrade_portal() {
        if (get_option(self::REWRITE_OPTION, '') !== self::DB_VERSION) {
            if (is_admin() || (defined('WP_CLI') && WP_CLI)) {
                self::install_schema();
            }
            self::ensure_portal_page();
            self::register_rewrites();
            flush_rewrite_rules(false);
            update_option(self::REWRITE_OPTION, self::DB_VERSION, false);
        }
    }

    public static function is_active_partner($user_id = 0) {
        $user_id = $user_id ? absint($user_id) : get_current_user_id();
        if (!$user_id) {
            return false;
        }
        $partner = self::get_partner($user_id);
        if (!$partner || $partner->status !== 'active') {
            return false;
        }
        $user = get_userdata($user_id);
        if (!$user) {
            return false;
        }
        return user_can($user, self::PARTNER_CAP) || user_can($user, 'manage_options');
    }

    private static function grant_partner_cap($user_id) {
        $user = get_userdata(absint($user_id));
        if (!$user) {
            return;
        }
        if (class_exists('UAPM_Roles') && method_exists('UAPM_Roles', 'create_partner_role')) {
            UAPM_Roles::create_partner_role();
        }
        $user->add_cap(self::PARTNER_CAP);
    }

    private static function revoke_partner_cap($user_id) {
        $user = get_userdata(absint($user_id));
        if (!$user || user_can($user, 'manage_options')) {
            return;
        }
        $user->remove_cap(self::PARTNER_CAP);
    }

    public static function partner_login_redirect($redirect_to, $requested_redirect_to, $user) {
        if (!($user instanceof WP_User) || is_wp_error($user)) {
            return $redirect_to;
        }
        $roles = (array) $user->roles;
        $is_pure_partner = in_array(self::PARTNER_ROLE, $roles, true)
            && !user_can($user, 'manage_options')
            && !user_can($user, 'uapm_manage_projects');
        if ($is_pure_partner && self::is_active_partner($user->ID)) {
            return self::portal_url();
        }
        if (self::is_active_partner($user->ID) && !user_can($user, 'manage_options') && !user_can($user, 'uapm_manage_projects') && empty($requested_redirect_to)) {
            return self::portal_url();
        }
        return $redirect_to;
    }

    public static function add_admin_bar_link($wp_admin_bar) {
        if (!is_user_logged_in() || !is_object($wp_admin_bar)) {
            return;
        }
        if (!self::is_active_partner(get_current_user_id()) && !current_user_can('manage_options')) {
            return;
        }
        $wp_admin_bar->add_node(array(
            'id'    => 'uapm-partner-cabinet',
            'title' => 'Партнерський кабінет',
            'href'  => self::portal_url(),
            'meta'  => array('title' => 'Відкрити фронтенд-кабінет партнера'),
        ));
    }

    public static function register_dashboard_widget() {
        if (!is_user_logged_in()) {
            return;
        }
        $uid = get_current_user_id();
        if (!self::is_active_partner($uid)) {
            return;
        }
        wp_add_dashboard_widget(
            'uapm_partner_dashboard_widget',
            'Партнерський кабінет UA Project Manager',
            array(__CLASS__, 'render_dashboard_widget')
        );
    }

    public static function render_dashboard_widget() {
        $uid = get_current_user_id();
        $url = self::portal_url();
        $ref = home_url('/r' . $uid);
        $summary = self::get_partner_summary($uid);
        echo '<p><strong>Ваше партнерське посилання:</strong><br><input type="text" readonly value="' . esc_attr($ref) . '" onclick="this.select()" style="width:100%"></p>';
        echo '<p>Переходи: <strong>' . (int) $summary['visits'] . '</strong> · Продажі: <strong>' . (int) $summary['sales'] . '</strong> · До виплати: <strong>' . esc_html(number_format_i18n($summary['unpaid_uah'], 2)) . ' грн</strong></p>';
        echo '<p><a class="button button-primary" href="' . esc_url($url) . '">Відкрити кабінет партнера</a></p>';
    }

    public static function register_rewrites() {
        add_rewrite_rule('^r([0-9]+)/([a-zA-Z0-9_-]+)/?$', 'index.php?uapm_ref_uid=$matches[1]&uapm_ref_proj=$matches[2]', 'top');
        add_rewrite_rule('^r([0-9]+)/?$', 'index.php?uapm_ref_uid=$matches[1]', 'top');
        add_rewrite_rule('^partner/?$', 'index.php?uapm_ref_portal=1', 'top');
    }

    public static function register_query_vars($vars) {
        $vars[] = 'uapm_ref_uid';
        $vars[] = 'uapm_ref_proj';
        $vars[] = 'uapm_ref_portal';
        return $vars;
    }

    private static function visitor_hash() {
        $ip = sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? '');
        $ua = sanitize_text_field($_SERVER['HTTP_USER_AGENT'] ?? '');
        return hash_hmac('sha256', $ip . '|' . $ua, wp_salt('auth'));
    }

    private static function sign_cookie_payload($payload) {
        $json = wp_json_encode($payload);
        $b64  = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $sig  = hash_hmac('sha256', $b64, wp_salt('auth'));
        return $b64 . '.' . $sig;
    }

    private static function parse_cookie() {
        if (empty($_COOKIE[self::COOKIE_NAME]) || !is_string($_COOKIE[self::COOKIE_NAME])) {
            return null;
        }
        $parts = explode('.', wp_unslash($_COOKIE[self::COOKIE_NAME]), 2);
        if (count($parts) !== 2) {
            return null;
        }
        list($b64, $sig) = $parts;
        $expected = hash_hmac('sha256', $b64, wp_salt('auth'));
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $pad = strlen($b64) % 4;
        if ($pad) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $decoded = json_decode(base64_decode(strtr($b64, '-_', '+/')), true);
        if (!is_array($decoded) || empty($decoded['uid']) || empty($decoded['exp']) || (int) $decoded['exp'] < time()) {
            return null;
        }
        return $decoded;
    }

    private static function set_ref_cookie($uid, $project_id = 0) {
        $exp = time() + (30 * DAY_IN_SECONDS);
        $val = self::sign_cookie_payload(array(
            'uid' => absint($uid),
            'pid' => absint($project_id),
            'exp' => $exp,
        ));
        $_COOKIE[self::COOKIE_NAME] = $val;
        if (!headers_sent()) {
            setcookie(self::COOKIE_NAME, $val, array(
                'expires'  => $exp,
                'path'     => COOKIEPATH ? COOKIEPATH : '/',
                'domain'   => COOKIE_DOMAIN,
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ));
        }
    }

    private static function get_partner($user_id) {
        global $wpdb;
        $user_id = absint($user_id);
        if (!$user_id) {
            return false;
        }
        $table = self::table('partners');
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d", $user_id));
    }

    private static function ensure_partner($user_id, $status = 'active') {
        global $wpdb;
        $user_id = absint($user_id);
        if (!$user_id || !get_userdata($user_id)) {
            return false;
        }
        $status = in_array($status, array('active', 'pending', 'suspended'), true) ? $status : 'pending';
        $table = self::table('partners');
        $exists = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d", $user_id));
        if ($exists) {
            return $exists;
        }
        $now = current_time('mysql');
        $wpdb->insert($table, array(
            'user_id'        => $user_id,
            'status'         => $status,
            'payout_method'  => 'card',
            'payout_details' => '',
            'notes'          => '',
            'created_at'     => $now,
            'updated_at'     => $now,
        ));
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d", $user_id));
    }

    public static function handle_frontend_routes() {
        $portal = get_query_var('uapm_ref_portal');
        if ($portal) {
            $page_id = absint(get_option(self::PORTAL_PAGE_OPTION, 0));
            $page = $page_id ? get_post($page_id) : null;
            if ($page && $page->post_type === 'page' && $page->post_status === 'publish') {
                // Redirect only if we are on the synthetic route instead of the real page.
                if (!is_page($page_id)) {
                    $link = get_permalink($page_id);
                    if ($link) {
                        wp_safe_redirect($link, 302);
                        exit;
                    }
                }
                return;
            }
            self::render_frontend_portal_page();
            exit;
        }

        $uid = absint(get_query_var('uapm_ref_uid'));
        $proj_slug = sanitize_title((string) get_query_var('uapm_ref_proj'));

        if (!$uid && !empty($_GET['ref'])) {
            $raw_ref = sanitize_text_field(wp_unslash($_GET['ref']));
            if (preg_match('/^r?(\d+)$/i', $raw_ref, $m)) {
                $uid = absint($m[1]);
            }
            if (!$proj_slug && !empty($_GET['project'])) {
                $proj_slug = sanitize_title(wp_unslash($_GET['project']));
            }
        }

        if (!$uid) {
            return;
        }

        $user = get_userdata($uid);
        if (!$user) {
            return;
        }

        $partner = self::get_partner($uid);
        if (!$partner || $partner->status !== 'active') {
            wp_safe_redirect(home_url('/'));
            exit;
        }

        $project = null;
        if ($proj_slug && class_exists('UAPM_Projects')) {
            $project = UAPM_Projects::get_by_slug($proj_slug);
        }
        $project_id = $project ? absint($project->id) : 0;

        self::set_ref_cookie($uid, $project_id);

        // Log deduplicated 24h visit per visitor hash + partner + project.
        global $wpdb;
        $t_events = self::table('events');
        $vhash    = self::visitor_hash();
        $since    = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
        $dup = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$t_events} WHERE partner_user_id=%d AND project_id=%d AND event_type='visit' AND visitor_hash=%s AND created_at >= %s LIMIT 1",
            $uid, $project_id, $vhash, $since
        ));
        if (!$dup) {
            $wpdb->insert($t_events, array(
                'partner_user_id'    => $uid,
                'project_id'         => $project_id,
                'event_type'         => 'visit',
                'visitor_hash'       => $vhash,
                'email'              => '',
                'transaction_id'     => '',
                'gross_amount'       => 0,
                'currency'           => 'UAH',
                'commission_percent' => 0,
                'commission_uah'     => 0,
                'status'             => 'approved',
                'payout_id'          => 0,
                'meta'               => wp_json_encode(array('referer' => esc_url_raw($_SERVER['HTTP_REFERER'] ?? ''))),
                'created_at'         => current_time('mysql'),
            ));
        }

        $target = home_url('/');
        if ($project && !empty($project->website_url)) {
            $target = esc_url_raw($project->website_url);
        } elseif ($project && !empty($project->documentation_url)) {
            $target = esc_url_raw($project->documentation_url);
        } elseif (!$project) {
            $collection_url = get_option('uapm_ref_collection_url', home_url('/'));
            $target = wp_validate_redirect($collection_url, home_url('/'));
        }

        $scheme = strtolower((string) wp_parse_url($target, PHP_URL_SCHEME));
        if (!in_array($scheme, array('http', 'https'), true)) {
            $target = home_url('/');
        }
        wp_redirect($target, 302);
        exit;
    }

    public static function handle_click_counter_lead($button_id, $email, $consent, $url) {
        if (!$consent || !is_email($email)) {
            return;
        }
        $cookie = self::parse_cookie();
        if (!$cookie || empty($cookie['uid'])) {
            return;
        }
        $uid = absint($cookie['uid']);
        $project_id = absint(get_post_meta($button_id, '_uacc_project_id', true));
        if (!$project_id && !empty($cookie['pid'])) {
            $project_id = absint($cookie['pid']);
        }
        global $wpdb;
        $t_events = self::table('events');
        $wpdb->insert($t_events, array(
            'partner_user_id'    => $uid,
            'project_id'         => $project_id,
            'event_type'         => 'download',
            'visitor_hash'       => self::visitor_hash(),
            'email'              => sanitize_email($email),
            'transaction_id'     => 'uacc_' . absint($button_id) . '_' . md5(strtolower($email) . gmdate('Y-m-d')),
            'gross_amount'       => 0,
            'currency'           => 'UAH',
            'commission_percent' => 0,
            'commission_uah'     => 0,
            'status'             => 'approved',
            'payout_id'          => 0,
            'meta'               => wp_json_encode(array('button_id' => absint($button_id), 'url' => esc_url_raw((string) $url))),
            'created_at'         => current_time('mysql'),
        ));
    }

    private static function project_id_for_paybox_service($service_id) {
        $map = get_option('uapm_paybox_project_map', array());
        if (is_array($map)) {
            foreach ($map as $proj_id => $svc_id) {
                if (absint($svc_id) === absint($service_id)) {
                    return absint($proj_id);
                }
            }
        }
        return 0;
    }

    /**
     * Resolve commission rate in the agreed order:
     * partner + project, partner default, project default, system default.
     */
    private static function rate_for_project($project_id, $partner_user_id = 0) {
        global $wpdb;
        $project_id = absint($project_id);
        $partner_user_id = absint($partner_user_id);

        if ($partner_user_id) {
            $partner_table = self::table('partner_rates');
            $specific = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$partner_table} WHERE partner_user_id = %d AND project_id = %d",
                $partner_user_id,
                $project_id
            ), ARRAY_A);
            if ($specific) {
                return $specific;
            }

            $general = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$partner_table} WHERE partner_user_id = %d AND project_id = 0",
                $partner_user_id
            ), ARRAY_A);
            if ($general) {
                return $general;
            }
        }

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::table('rates') . " WHERE project_id = %d",
            $project_id
        ), ARRAY_A);
        if ($row) {
            return $row;
        }

        return array(
            'project_id'         => $project_id,
            'commission_percent' => (float) get_option('uapm_default_commission', 0),
            'is_active'          => 1,
            'promo_text'         => '',
        );
    }

    /** Public resolver shared by Pay Box and manual payment workflows. */
    public static function get_commission_rate($partner_user_id, $project_id) {
        $partner_user_id = absint($partner_user_id);
        $rate = self::rate_for_project(absint($project_id), $partner_user_id);
        if (empty($rate['is_active'])) {
            return 0.0;
        }
        return min(100, max(0, (float) ($rate['commission_percent'] ?? 0)));
    }

    /** Return the active partner attributed to this visitor, excluding self-referrals. */
    public static function attributed_partner_id($email = '') {
        global $wpdb;
        $partner_uid = 0;
        $cookie = self::parse_cookie();
        if ($cookie && !empty($cookie['uid'])) {
            $partner_uid = absint($cookie['uid']);
        }

        $email = sanitize_email((string) $email);
        if (!$partner_uid && is_email($email)) {
            $partner_uid = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT partner_user_id FROM " . self::table('events') . "
                 WHERE LOWER(email) = LOWER(%s) AND event_type = 'download'
                 AND created_at >= %s ORDER BY id DESC LIMIT 1",
                $email,
                wp_date('Y-m-d H:i:s', time() - (30 * DAY_IN_SECONDS))
            ));
        }

        if (!$partner_uid || (get_current_user_id() && get_current_user_id() === $partner_uid)) {
            return 0;
        }

        $partner = self::get_partner($partner_uid);
        return ($partner && $partner->status === 'active') ? $partner_uid : 0;
    }

    /** Record a confirmed Pay Box receipt in the same partner ledger as Freemius sales. */
    public static function record_manual_payment($payment, $payment_transaction_id, $amount, $commission_rate) {
        global $wpdb;
        if (!is_object($payment) || empty($payment->manager_id) || (float) $amount <= 0) {
            return false;
        }
        $partner_uid = absint($payment->manager_id);
        $partner = self::get_partner($partner_uid);
        if (!$partner || $partner->status !== 'active') {
            return false;
        }
        $transaction_id = 'pm_' . absint($payment_transaction_id);
        $table = self::table('events');
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE transaction_id = %s AND event_type = 'sale' LIMIT 1",
            $transaction_id
        ));
        if ($exists) {
            return false;
        }
        $currency = strtoupper(sanitize_text_field((string) $payment->currency));
        $gross = round((float) $amount, 2);
        $gross_uah = self::convert_to_uah($gross, $currency, 0);
        $pct = min(100, max(0, (float) $commission_rate));
        $commission_uah = round($gross_uah * $pct / 100, 2);
        if ($commission_uah <= 0) {
            return false;
        }
        $wpdb->insert($table, array(
            'partner_user_id' => $partner_uid,
            'project_id' => absint($payment->project_id),
            'event_type' => 'sale',
            'visitor_hash' => '',
            'email' => sanitize_email((string) $payment->customer_email),
            'transaction_id' => $transaction_id,
            'gross_amount' => $gross,
            'currency' => substr($currency, 0, 10),
            'commission_percent' => $pct,
            'commission_uah' => $commission_uah,
            'status' => 'approved',
            'payout_id' => 0,
            'meta' => wp_json_encode(array('source' => 'paybox', 'payment_id' => absint($payment->id), 'payment_transaction_id' => absint($payment_transaction_id), 'gross_uah' => $gross_uah)),
            'created_at' => current_time('mysql'),
        ));
        return $wpdb->insert_id ? (int) $wpdb->insert_id : false;
    }

    private static function convert_to_uah($amount, $currency, $service_id = 0) {
        $amount = (float) $amount;
        $currency = strtoupper(trim((string) $currency));
        if ($amount <= 0) {
            return 0.0;
        }
        if ($currency === '' || $currency === 'UAH') {
            return round($amount, 2);
        }
        if ($currency === 'USD') {
            $rate = 0.0;
            if ($service_id && class_exists('\\UAPM\\PayBox\\UPB_Services')) {
                $svc = \UAPM\PayBox\UPB_Services::get($service_id);
                if (!empty($svc['freemius_price_cache']['exchange_rate'])) {
                    $rate = (float) $svc['freemius_price_cache']['exchange_rate'];
                }
            }
            if ($rate <= 0) {
                $cached = get_transient('uapm_nbu_usd_rate');
                if ($cached && (float) $cached > 0) {
                    $rate = (float) $cached;
                } else {
                    $res = wp_remote_get('https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange?valcode=USD&json', array('timeout' => 10));
                    if (!is_wp_error($res) && 200 === (int) wp_remote_retrieve_response_code($res)) {
                        $json = json_decode(wp_remote_retrieve_body($res), true);
                        if (!empty($json[0]['rate'])) {
                            $rate = (float) $json[0]['rate'];
                            set_transient('uapm_nbu_usd_rate', $rate, 12 * HOUR_IN_SECONDS);
                        }
                    }
                }
            }
            if ($rate <= 0) {
                $rate = 41.5;
            }
            return round($amount * $rate, 2);
        }
        return round($amount, 2);
    }

    public static function record_freemius_payment($service_id, $email, $license_id, $paid_amount = 0, $paid_currency = 'USD', $payment = array()) {
        global $wpdb;
        $service_id = absint($service_id);
        $email = sanitize_email($email);
        $license_id = sanitize_text_field((string) $license_id);
        if (!$service_id || !is_email($email) || $license_id === '') {
            return false;
        }

        $t_events = self::table('events');
        $payment_key = '';
        if (is_array($payment)) {
            $payment_key = sanitize_text_field((string) ($payment['id'] ?? $payment['payment_id'] ?? ''));
        }
        $tx_id = $payment_key !== '' ? ('fs_' . $service_id . '_' . $payment_key) : ('fs_license_' . $service_id . '_' . $license_id);
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$t_events} WHERE transaction_id = %s AND event_type = 'sale' LIMIT 1",
            $tx_id
        ));
        if ($exists) {
            return false;
        }

        $project_id = self::project_id_for_paybox_service($service_id);
        $partner_uid = 0;

        $partner_uid = self::attributed_partner_id($email);
        if (!$partner_uid) {
            $since = wp_date('Y-m-d H:i:s', time() - (30 * DAY_IN_SECONDS));
            $partner_uid = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT partner_user_id FROM {$t_events} WHERE LOWER(email) = LOWER(%s) AND event_type IN ('download','visit') AND created_at >= %s ORDER BY id DESC LIMIT 1",
                $email, $since
            ));
        }

        if (!$partner_uid || (get_current_user_id() && get_current_user_id() === $partner_uid)) {
            return false;
        }

        $partner = self::get_partner($partner_uid);
        if (!$partner || $partner->status !== 'active') {
            return false;
        }

        $rate = $project_id ? self::rate_for_project($project_id, $partner_uid) : array('commission_percent' => 0, 'is_active' => 1);
        if (empty($rate['is_active']) || (float) $rate['commission_percent'] <= 0) {
            return false;
        }

        $pct = (float) $rate['commission_percent'];
        $gross = (float) $paid_amount;
        $cur = strtoupper(trim((string) $paid_currency));
        if ($gross <= 0 && class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            $svc = \UAPM\PayBox\UPB_Services::get($service_id);
            if (!empty($svc['freemius_price_cache']['usd_price'])) {
                $gross = (float) $svc['freemius_price_cache']['usd_price'];
                $cur = 'USD';
            }
        }
        if ($gross <= 0) {
            return false;
        }

        $gross_uah = self::convert_to_uah($gross, $cur ?: 'USD', $service_id);
        $commission_uah = round($gross_uah * ($pct / 100), 2);

        $wpdb->insert($t_events, array(
            'partner_user_id'    => $partner_uid,
            'project_id'         => $project_id,
            'event_type'         => 'sale',
            'visitor_hash'       => '',
            'email'              => $email,
            'transaction_id'     => $tx_id,
            'gross_amount'       => $gross,
            'currency'           => substr($cur ?: 'USD', 0, 10),
            'commission_percent' => $pct,
            'commission_uah'     => $commission_uah,
            'status'             => 'approved',
            'payout_id'          => 0,
            'meta'               => wp_json_encode(array('service_id' => $service_id, 'license_id' => $license_id, 'gross_uah' => $gross_uah)),
            'created_at'         => current_time('mysql'),
        ));

        return (int) $wpdb->insert_id;
    }

    public static function revoke_transaction($license_id) {
        global $wpdb;
        $license_id = sanitize_text_field((string) $license_id);
        if ($license_id === '') {
            return false;
        }
        $table = self::table('events');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, meta FROM {$table} WHERE event_type = 'sale' AND status <> 'revoked' AND meta LIKE %s",
            '%' . $wpdb->esc_like($license_id) . '%'
        ));
        $revoked = 0;
        foreach ((array) $rows as $row) {
            $meta = json_decode((string) ($row->meta ?? ''), true);
            if (is_array($meta) && isset($meta['license_id']) && (string) $meta['license_id'] === $license_id) {
                $ok = $wpdb->update($table, array('status' => 'revoked'), array('id' => absint($row->id)));
                if ($ok) {
                    $revoked++;
                }
            }
        }
        return $revoked;
    }

    public static function get_partner_summary($user_id) {
        global $wpdb;
        $user_id = absint($user_id);
        $t_events = self::table('events');
        $t_payouts = self::table('payouts');

        $visits = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$t_events} WHERE partner_user_id = %d AND event_type = 'visit'",
            $user_id
        ));
        $downloads = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$t_events} WHERE partner_user_id = %d AND event_type = 'download'",
            $user_id
        ));
        $sales = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$t_events} WHERE partner_user_id = %d AND event_type = 'sale' AND status = 'approved'",
            $user_id
        ));
        $earned = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(commission_uah), 0) FROM {$t_events} WHERE partner_user_id = %d AND event_type = 'sale' AND status = 'approved'",
            $user_id
        ));
        $t_allocations = self::table('allocations');
        $unpaid = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(GREATEST(e.commission_uah - COALESCE(a.paid_amount, 0), 0)), 0)
             FROM {$t_events} e
             LEFT JOIN (
                SELECT event_id, SUM(amount_uah) AS paid_amount
                FROM {$t_allocations}
                GROUP BY event_id
             ) a ON a.event_id = e.id
             WHERE e.partner_user_id = %d AND e.event_type = 'sale' AND e.status = 'approved'",
            $user_id
        ));
        $paid = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount_uah), 0) FROM {$t_payouts} WHERE partner_user_id = %d AND status = 'paid'",
            $user_id
        ));

        return array(
            'visits'     => $visits,
            'downloads'  => $downloads,
            'sales'      => $sales,
            'earned_uah' => round($earned, 2),
            'unpaid_uah' => round($unpaid, 2),
            'paid_uah'   => round($paid, 2),
        );
    }

    public static function handle_join_partner() {
        $portal = self::portal_url();
        if (!is_user_logged_in()) {
            wp_safe_redirect(wp_login_url($portal));
            exit;
        }
        check_admin_referer('uapm_ref_join');
        $uid = get_current_user_id();
        $existing = self::get_partner($uid);
        if (!$existing) {
            self::ensure_partner($uid, 'pending');
        }
        wp_safe_redirect(add_query_arg('requested', '1', $portal));
        exit;
    }

    public static function handle_partner_save_details() {
        if (!is_user_logged_in()) {
            wp_die('Увійдіть у свій акаунт.');
        }
        check_admin_referer('uapm_ref_partner_details');
        global $wpdb;
        $uid = get_current_user_id();
        if (!self::is_active_partner($uid)) {
            wp_die('Ваш партнерський доступ ще не активований адміністратором.');
        }
        $method = sanitize_key(wp_unslash($_POST['payout_method'] ?? 'card'));
        if (!in_array($method, array('card', 'monobank', 'iban', 'privat24'), true)) {
            $method = 'card';
        }
        $details = sanitize_textarea_field(wp_unslash($_POST['payout_details'] ?? ''));
        $wpdb->update(
            self::table('partners'),
            array(
                'payout_method'  => $method,
                'payout_details' => $details,
                'updated_at'     => current_time('mysql'),
            ),
            array('user_id' => $uid)
        );
        $redirect = wp_get_referer() ?: home_url('/partner/');
        wp_safe_redirect(add_query_arg('details_saved', '1', $redirect));
        exit;
    }

    private static function render_frontend_portal_page() {
        status_header(200);
        nocache_headers();
        ?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Партнерський кабінет — <?php bloginfo('name'); ?></title>
<?php wp_head(); ?>
<style>
body.uapm-partner-page{background:#f5f6f8;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1d2327;margin:0;padding:32px 16px}
.uapm-partner-shell{max-width:1040px;margin:0 auto;background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:28px;box-shadow:0 2px 8px rgba(0,0,0,.04)}
.uapm-partner-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:18px 0}
.uapm-partner-stat{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px}
.uapm-partner-stat strong{display:block;font-size:22px;margin-top:4px;color:#0f172a}
.uapm-partner-table{width:100%;border-collapse:collapse;margin:14px 0}
.uapm-partner-table th,.uapm-partner-table td{border:1px solid #e2e8f0;padding:10px;text-align:left;vertical-align:top}
.uapm-partner-table th{background:#f8fafc}
.uapm-badge-ok{display:inline-block;background:#dcfce7;color:#166534;padding:3px 8px;border-radius:4px;font-weight:600;font-size:12px}
.uapm-badge-due{display:inline-block;background:#fee2e2;color:#991b1b;padding:3px 8px;border-radius:4px;font-weight:600;font-size:12px}
</style>
</head>
<body class="uapm-partner-page">
<div class="uapm-partner-shell">
<?php echo self::render_portal_shortcode(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</div>
<?php wp_footer(); ?>
</body>
</html><?php
    }

    public static function render_portal_shortcode() {
        ob_start();
        $min_payout = (float) get_option('uapm_ref_min_payout_uah', 1000);
        $payout_day = (int) get_option('uapm_ref_payout_day', 25);

        if (!is_user_logged_in()) {
            ?>
            <div class="uapm-ref-guest">
                <h1>Партнерська програма</h1>
                <p>Запрошуйте користувачів до наших WordPress-плагінів та сервісів за вашим персональним посиланням і отримуйте відсоток з кожної підтвердженої оплати (Freemius, Pay Box / Приват Конверт).</p>
                <ul>
                    <li>Термін дії cookie: <strong>30 днів</strong>.</li>
                    <li>Мінімальна сума виплати: <strong><?php echo esc_html(number_format_i18n($min_payout, 0)); ?> грн</strong> (виплата <?php echo (int) $payout_day; ?>-го числа кожного місяця).</li>
                    <li>Після реєстрації подайте заявку в один клік або повідомте свій email адміністратору для активації партнерських прав.</li>
                </ul>
                <p>
                    <a class="button button-primary" href="<?php echo esc_url(wp_login_url(self::portal_url())); ?>">Увійти в партнерський кабінет</a>
                    <?php if (get_option('users_can_register')) : ?>
                        <a class="button" href="<?php echo esc_url(wp_registration_url()); ?>">Зареєструватися</a>
                    <?php endif; ?>
                </p>
            </div>
            <?php
            return ob_get_clean();
        }

        $uid = get_current_user_id();
        global $wpdb;
        $partner = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table('partners') . " WHERE user_id = %d", $uid));

        if (!$partner) {
            ?>
            <div class="uapm-ref-join">
                <h1>Доступ до партнерської програми</h1>
                <p>Партнерський кабінет відкривається лише після активації партнерських прав адміністратором (акаунт: <strong><?php echo esc_html(wp_get_current_user()->user_email); ?></strong>).</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="uapm_ref_join_partner">
                    <?php wp_nonce_field('uapm_ref_join'); ?>
                    <button type="submit" class="button button-primary">Подати заявку на партнерство</button>
                </form>
            </div>
            <?php
            return ob_get_clean();
        }

        if ($partner->status !== 'active' || !self::is_active_partner($uid)) {
            $is_pending = ($partner->status === 'pending');
            ?>
            <div class="uapm-ref-pending">
                <h1><?php echo $is_pending ? 'Заявку на партнерство надіслано' : 'Партнерський доступ призупинено'; ?></h1>
                <?php if (!empty($_GET['requested'])) : ?>
                    <p style="background:#dbeafe;color:#1e40af;padding:10px;border-radius:6px">Дякуємо! Вашу заявку передано адміністратору.</p>
                <?php endif; ?>
                <p><?php echo $is_pending
                    ? 'Адміністратор перевірить ваш email (<strong>' . esc_html(wp_get_current_user()->user_email) . '</strong>) і активує партнерські права. Після цього на цій сторінці відкриються ваші реферальні посилання та статистика.'
                    : 'Зверніться до адміністратора сайту для відновлення партнерського доступу.'; ?></p>
            </div>
            <?php
            return ob_get_clean();
        }

        $summary = self::get_partner_summary($uid);
        $projects = class_exists('UAPM_Projects') ? UAPM_Projects::get_all(array('status' => 'active', 'limit' => 200, 'orderby' => 'name', 'order' => 'ASC')) : array();
        $today_day = (int) current_time('j');
        $payout_ready = $summary['unpaid_uah'] >= $min_payout || ($summary['unpaid_uah'] > 0 && $today_day >= $payout_day);
        ?>
        <div class="uapm-ref-cabinet">
            <h1>Партнерський кабінет</h1>
            <?php if (!empty($_GET['details_saved'])) : ?>
                <p style="background:#dcfce7;color:#166534;padding:10px;border-radius:6px">Реквізити виплати збережено.</p>
            <?php endif; ?>
            <?php if (!empty($_GET['joined'])) : ?>
                <p style="background:#dcfce7;color:#166534;padding:10px;border-radius:6px">Вітаємо! Ваш партнерський акаунт активовано.</p>
            <?php endif; ?>

            <p><strong>Загальне посилання на каталог продуктів:</strong> <input type="text" readonly value="<?php echo esc_attr(home_url('/r' . $uid)); ?>" onclick="this.select()" style="width:320px;max-width:100%"> <button type="button" class="button button-small" onclick="navigator.clipboard&&navigator.clipboard.writeText('<?php echo esc_js(home_url('/r' . $uid)); ?>');this.textContent='Скопійовано!';">Копіювати</button><br><small>Веде на каталог, адресу якого налаштував адміністратор. Також можна ділитися окремими посиланнями на продукти нижче.</small></p>

            <div class="uapm-partner-stats">
                <div class="uapm-partner-stat"><span>Переходи</span><strong><?php echo (int) $summary['visits']; ?></strong></div>
                <div class="uapm-partner-stat"><span>Завантаження (email)</span><strong><?php echo (int) $summary['downloads']; ?></strong></div>
                <div class="uapm-partner-stat"><span>Продажі PRO</span><strong><?php echo (int) $summary['sales']; ?></strong></div>
                <div class="uapm-partner-stat"><span>До виплати</span><strong><?php echo esc_html(number_format_i18n($summary['unpaid_uah'], 2)); ?> грн</strong></div>
                <div class="uapm-partner-stat"><span>Виплачено всього</span><strong><?php echo esc_html(number_format_i18n($summary['paid_uah'], 2)); ?> грн</strong></div>
            </div>

            <p>
                Статус виплати (поріг <?php echo esc_html(number_format_i18n($min_payout, 0)); ?> грн · день <?php echo (int) $payout_day; ?>):
                <?php if ($payout_ready) : ?>
                    <span class="uapm-badge-due">Готово до виплати</span>
                <?php else : ?>
                    <span class="uapm-badge-ok">Накопичення / все сплачено</span>
                <?php endif; ?>
            </p>

            <h2>Партнерські посилання та промо-матеріали за проєктами</h2>
            <table class="uapm-partner-table">
                <thead><tr><th>Проєкт</th><th>Комісія</th><th>Реферальне посилання</th><th>Промо-текст</th></tr></thead>
                <tbody>
                <?php foreach ((array) $projects as $project) :
                    $rate = self::rate_for_project((int) $project->id, $uid);
                    if (empty($rate['is_active']) || (float) $rate['commission_percent'] <= 0) {
                        continue;
                    }
                    $project_promo = self::rate_for_project((int) $project->id);
                    $promo_text = isset($rate['promo_text']) ? (string) $rate['promo_text'] : (string) ($project_promo['promo_text'] ?? '');
                    $ref_link = home_url('/r' . $uid . '/' . $project->slug);
                    $promo = str_replace('{{REF_LINK}}', $ref_link, $promo_text);
                ?>
                    <tr>
                        <td><strong><?php echo esc_html($project->name); ?></strong></td>
                        <td><?php echo esc_html(number_format_i18n((float) $rate['commission_percent'], 1)); ?>%</td>
                        <td><input type="text" readonly value="<?php echo esc_attr($ref_link); ?>" onclick="this.select()" style="width:100%;min-width:220px"><button type="button" class="button button-small" style="margin-top:4px" onclick="navigator.clipboard&&navigator.clipboard.writeText('<?php echo esc_js($ref_link); ?>');this.textContent='Скопійовано!';">Копіювати</button></td>
                        <td><?php echo $promo !== '' ? nl2br(esc_html($promo)) : '—'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2>Реквізити для отримання виплат</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="max-width:520px">
                <input type="hidden" name="action" value="uapm_ref_save_partner_details">
                <?php wp_nonce_field('uapm_ref_partner_details'); ?>
                <p>
                    <label>Спосіб виплати<br>
                    <select name="payout_method">
                        <option value="card" <?php selected($partner->payout_method, 'card'); ?>>Банківська картка</option>
                        <option value="monobank" <?php selected($partner->payout_method, 'monobank'); ?>>Monobank</option>
                        <option value="privat24" <?php selected($partner->payout_method, 'privat24'); ?>>Приват24</option>
                        <option value="iban" <?php selected($partner->payout_method, 'iban'); ?>>IBAN</option>
                    </select></label>
                </p>
                <p>
                    <label>Номер картки / IBAN / коментар<br>
                    <textarea name="payout_details" rows="3" style="width:100%"><?php echo esc_textarea((string) $partner->payout_details); ?></textarea></label>
                </p>
                <button type="submit" class="button button-primary">Зберегти реквізити</button>
            </form>

            <?php
            $my_payouts = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM " . self::table('payouts') . " WHERE partner_user_id = %d ORDER BY paid_at DESC, id DESC LIMIT 50",
                $uid
            ));
            ?>
            <h2>Історія моїх виплат</h2>
            <table class="uapm-partner-table">
                <thead><tr><th>Дата</th><th>Сума</th><th>Спосіб</th><th>Примітка</th></tr></thead>
                <tbody>
                <?php foreach ((array) $my_payouts as $payout) : ?>
                    <tr>
                        <td><?php echo esc_html($payout->paid_at); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n((float) $payout->amount_uah, 2)); ?> грн</strong></td>
                        <td><?php echo esc_html($payout->payout_method === 'cash' ? 'Готівка' : $payout->payout_method); ?></td>
                        <td><?php echo esc_html(trim($payout->payout_details . ' ' . $payout->reference)); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$my_payouts) : ?><tr><td colspan="4">Виплат поки немає.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
        return ob_get_clean();
    }

    public static function register_menu() {
        add_submenu_page(
            'uapm',
            'Реферальна система',
            'Реферальна система',
            'uapm_manage_projects',
            'uapm-referrals',
            array(__CLASS__, 'render_admin_page')
        );
    }

    /**
     * Add an existing WordPress account as a partner, or create a subscriber account
     * and activate its partner profile. Partner access is stored in our own table;
     * never grant elevated WordPress capabilities for referral participation.
     */
    public static function handle_admin_add_partner() {
        if (!current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        check_admin_referer('uapm_ref_admin_add_partner');

        $email = sanitize_email(wp_unslash($_POST['partner_email'] ?? ''));
        if (!is_email($email)) {
            wp_die('Вкажіть коректну email-адресу.');
        }

        $user = get_user_by('email', $email);
        $created = false;
        if (!$user) {
            $parts = explode('@', $email);
            $local = sanitize_user((string) ($parts[0] ?? ''), true);
            if ($local === '') {
                $local = 'partner';
            }
            $login = $local;
            $suffix = 1;
            while (username_exists($login)) {
                $login = $local . $suffix;
                $suffix++;
            }
            $password = wp_generate_password(24, true, true);
            if (class_exists('UAPM_Roles') && method_exists('UAPM_Roles', 'create_partner_role')) {
                UAPM_Roles::create_partner_role();
            }
            $user_id = wp_insert_user(array(
                'user_login' => $login,
                'user_email' => $email,
                'user_pass' => $password,
                'display_name' => sanitize_text_field(wp_unslash($_POST['partner_name'] ?? '')) ?: $login,
                'role' => get_role(self::PARTNER_ROLE) ? self::PARTNER_ROLE : 'subscriber',
            ));
            if (is_wp_error($user_id)) {
                wp_die(esc_html($user_id->get_error_message()));
            }
            $user = get_user_by('id', $user_id);
            $created = true;
            if (function_exists('wp_new_user_notification')) {
                wp_new_user_notification($user_id, null, 'user');
            }
        }

        if (!$user) {
            wp_die('Не вдалося знайти або створити користувача.');
        }
        $partner_row = self::ensure_partner((int) $user->ID, 'active');
        if (!$partner_row) {
            wp_die('Не вдалося активувати партнерський профіль.');
        }
        global $wpdb;
        $wpdb->update(
            self::table('partners'),
            array('status' => 'active', 'updated_at' => current_time('mysql')),
            array('user_id' => (int) $user->ID)
        );
        self::grant_partner_cap((int) $user->ID);

        $target = add_query_arg(
            array('page' => 'uapm-referrals', 'saved' => $created ? 'partner_created' : 'partner_added'),
            admin_url('admin.php')
        );
        wp_safe_redirect($target);
        exit;
    }

    public static function handle_admin_partner_status() {
        if (!current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        $uid = absint($_POST['partner_user_id'] ?? 0);
        check_admin_referer('uapm_ref_partner_status_' . $uid);
        $status = sanitize_key(wp_unslash($_POST['status'] ?? 'active'));
        if (!in_array($status, array('active', 'suspended'), true) || !$uid || !get_userdata($uid)) {
            wp_die('Некоректний запит.');
        }
        global $wpdb;
        self::ensure_partner($uid, $status);
        $wpdb->update(
            self::table('partners'),
            array('status' => $status, 'updated_at' => current_time('mysql')),
            array('user_id' => $uid)
        );
        if ($status === 'active') {
            self::grant_partner_cap($uid);
            $notice = 'partner_activated';
        } else {
            self::revoke_partner_cap($uid);
            $notice = 'partner_suspended';
        }
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-referrals', 'saved' => $notice), admin_url('admin.php')));
        exit;
    }

    public static function handle_save_settings() {
        if (!current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        check_admin_referer('uapm_ref_settings');
        $min = max(1, (float) str_replace(',', '.', sanitize_text_field(wp_unslash($_POST['min_payout_uah'] ?? '1000'))));
        $day = min(28, max(1, absint($_POST['payout_day'] ?? 25)));
        $default_commission = min(100, max(0, (float) str_replace(',', '.', sanitize_text_field(wp_unslash($_POST['default_commission'] ?? '0')))));
        $collection_url = esc_url_raw(wp_unslash($_POST['collection_url'] ?? home_url('/')));
        if (!$collection_url || !wp_validate_redirect($collection_url, false)) {
            $collection_url = home_url('/');
        }
        update_option('uapm_ref_min_payout_uah', $min, false);
        update_option('uapm_ref_payout_day', $day, false);
        update_option('uapm_default_commission', $default_commission, false);
        update_option('uapm_ref_collection_url', $collection_url, false);
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-referrals', 'saved' => 'settings'), admin_url('admin.php')));
        exit;
    }

    public static function handle_save_rates() {
        if (!current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        check_admin_referer('uapm_ref_rates');
        global $wpdb;
        $table = self::table('rates');
        $rates = isset($_POST['rates']) && is_array($_POST['rates']) ? wp_unslash($_POST['rates']) : array();
        $now = current_time('mysql');

        foreach ($rates as $project_id => $row) {
            $pid = absint($project_id);
            if (!$pid || !is_array($row)) {
                continue;
            }
            $pct = min(90, max(0, (float) str_replace(',', '.', sanitize_text_field($row['commission_percent'] ?? '0'))));
            $active = !empty($row['is_active']) ? 1 : 0;
            $promo = sanitize_textarea_field($row['promo_text'] ?? '');
            $wpdb->replace($table, array(
                'project_id'         => $pid,
                'commission_percent' => $pct,
                'is_active'          => $active,
                'promo_text'         => $promo,
                'updated_at'         => $now,
            ));
        }

        wp_safe_redirect(add_query_arg(array('page' => 'uapm-referrals', 'saved' => 'rates'), admin_url('admin.php')));
        exit;
    }

    public static function handle_save_partner_rates() {
        if (!current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        check_admin_referer('uapm_ref_partner_rates');
        global $wpdb;
        $table = self::table('partner_rates');
        $submitted = isset($_POST['partner_rates']) && is_array($_POST['partner_rates']) ? wp_unslash($_POST['partner_rates']) : array();
        $now = current_time('mysql');

        foreach ($submitted as $partner_id => $projects) {
            $partner_id = absint($partner_id);
            if (!$partner_id || !get_userdata($partner_id) || !is_array($projects)) {
                continue;
            }
            foreach ($projects as $project_id => $raw_rate) {
                $project_id = absint($project_id);
                $raw_rate = trim(str_replace(',', '.', sanitize_text_field((string) $raw_rate)));
                if ($raw_rate === '') {
                    $wpdb->delete($table, array('partner_user_id' => $partner_id, 'project_id' => $project_id), array('%d', '%d'));
                    continue;
                }
                $rate = (float) $raw_rate;
                if (!is_finite($rate) || $rate < 0 || $rate > 100) {
                    continue;
                }
                $wpdb->replace($table, array(
                    'partner_user_id' => $partner_id,
                    'project_id' => $project_id,
                    'commission_percent' => number_format($rate, 2, '.', ''),
                    'is_active' => $rate > 0 ? 1 : 0,
                    'updated_by' => get_current_user_id(),
                    'updated_at' => $now,
                ));
            }
        }
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-referrals', 'saved' => 'partner_rates'), admin_url('admin.php')));
        exit;
    }

    public static function handle_mark_paid() {
        if (!current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        $partner_uid = absint($_POST['partner_user_id'] ?? 0);
        check_admin_referer('uapm_ref_mark_paid_' . $partner_uid);
        global $wpdb;
        $partner = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table('partners') . " WHERE user_id = %d", $partner_uid));
        if (!$partner) {
            wp_die('Партнера не знайдено.');
        }

        $t_events = self::table('events');
        $t_allocations = self::table('allocations');
        $requested = round((float) str_replace(',', '.', sanitize_text_field(wp_unslash($_POST['amount_uah'] ?? '0'))), 2);
        $method = sanitize_key(wp_unslash($_POST['payout_method'] ?? 'card'));
        if (!in_array($method, array('cash', 'card', 'monobank', 'privat24', 'iban'), true)) {
            $method = 'card';
        }
        if ($requested <= 0) {
            wp_die('Вкажіть суму виплати більше нуля.');
        }

        $wpdb->query('START TRANSACTION');
        $events = $wpdb->get_results($wpdb->prepare(
            "SELECT e.*, COALESCE(a.paid_amount, 0) AS paid_amount
             FROM {$t_events} e
             LEFT JOIN (
                SELECT event_id, SUM(amount_uah) AS paid_amount
                FROM {$t_allocations}
                GROUP BY event_id
             ) a ON a.event_id = e.id
             WHERE e.partner_user_id = %d AND e.event_type = 'sale' AND e.status = 'approved'
             ORDER BY e.created_at ASC, e.id ASC
             FOR UPDATE",
            $partner_uid
        ));
        $available = 0.0;
        foreach ((array) $events as $event) {
            $available += max(0, (float) $event->commission_uah - (float) $event->paid_amount);
        }
        $available = round($available, 2);
        if ($requested > $available + 0.001) {
            $wpdb->query('ROLLBACK');
            wp_die('Сума виплати перевищує доступний залишок: ' . esc_html(number_format_i18n($available, 2)) . ' грн.');
        }

        $now = current_time('mysql');
        $wpdb->insert(self::table('payouts'), array(
            'partner_user_id' => $partner_uid,
            'amount_uah'      => $requested,
            'payout_method'   => $method,
            'payout_details'  => sanitize_textarea_field(wp_unslash($_POST['payout_details'] ?? $partner->payout_details)),
            'reference'       => sanitize_text_field(wp_unslash($_POST['reference'] ?? '')),
            'status'          => 'paid',
            'paid_by'         => get_current_user_id(),
            'paid_at'         => $now,
            'created_at'      => $now,
        ));
        $payout_id = (int) $wpdb->insert_id;
        if (!$payout_id) {
            $wpdb->query('ROLLBACK');
            wp_die('Не вдалося зберегти виплату.');
        }

        $remaining = $requested;
        foreach ((array) $events as $event) {
            if ($remaining <= 0.001) {
                break;
            }
            $event_due = max(0, (float) $event->commission_uah - (float) $event->paid_amount);
            if ($event_due <= 0) {
                continue;
            }
            $allocated = min($remaining, $event_due);
            $wpdb->insert($t_allocations, array(
                'payout_id' => $payout_id,
                'event_id' => (int) $event->id,
                'amount_uah' => number_format($allocated, 2, '.', ''),
                'created_at' => $now,
            ));
            $remaining = round($remaining - $allocated, 2);
        }
        if ($remaining > 0.001) {
            $wpdb->query('ROLLBACK');
            wp_die('Не вдалося повністю розподілити суму виплати. Операцію скасовано.');
        }
        $wpdb->query('COMMIT');

        wp_safe_redirect(add_query_arg(array('page' => 'uapm-referrals', 'saved' => 'paid'), admin_url('admin.php')));
        exit;
    }

    public static function render_admin_page() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }

        global $wpdb;
        $min_payout = (float) get_option('uapm_ref_min_payout_uah', 1000);
        $payout_day = (int) get_option('uapm_ref_payout_day', 25);
        $today_day = (int) current_time('j');

        $projects = class_exists('UAPM_Projects') ? UAPM_Projects::get_all(array('limit' => 200, 'orderby' => 'name', 'order' => 'ASC')) : array();
        // Ensure registered UAPM managers are available for individual commission settings.
        $manager_ids = get_users(array('role' => 'uapm_manager', 'fields' => 'ID', 'number' => 500));
        foreach ((array) $manager_ids as $manager_id) {
            self::ensure_partner($manager_id, 'active');
            self::grant_partner_cap($manager_id);
        }
        $partners = $wpdb->get_results("SELECT * FROM " . self::table('partners') . " ORDER BY id DESC");
        $recent_events = $wpdb->get_results("SELECT * FROM " . self::table('events') . " ORDER BY id DESC LIMIT 40");

        echo '<div class="wrap uapm-admin">';
        if (class_exists('UAPM_Admin')) {
            UAPM_Admin::render_breadcrumb('Реклама', 'Реферальна система');
        }
        echo '<h1>Реферальна система</h1>';
        $portal_link = self::portal_url();
        echo '<p class="description">Публічний кабінет партнерів (створюється автоматично при активації/оновленні): <a href="' . esc_url($portal_link) . '" target="_blank" rel="noopener"><strong>' . esc_html($portal_link) . '</strong></a> · Формат посилання: <code>' . esc_html(home_url('/r{USER_ID}/{project-slug}')) . '</code> · Шорткод: <code>[uapm_referral_portal]</code> · Роль партнера: <code>uapm_partner</code> (окреме право <code>uapm_access_partner_portal</code>).</p>';

        if (!empty($_GET['saved'])) {
            $msg = sanitize_key(wp_unslash($_GET['saved']));
            $map = array(
                'settings'    => 'Параметри виплат збережено.',
                'rates'       => 'Комісії та промо-матеріали по проєктах збережено.',
                'partner_rates' => 'Індивідуальні ставки партнерів збережено.',
                'partner_added' => 'Існуючого користувача активовано як партнера (надано окреме право uapm_access_partner_portal без зміни основної ролі).',
                'partner_created' => 'Створено акаунт із роллю «Партнер UA Project Manager», активовано партнерський кабінет і надіслано лист для встановлення пароля.',
                'partner_activated' => 'Партнера активовано — доступ до кабінету відкрито.',
                'partner_suspended' => 'Партнерський доступ призупинено.',
                'paid'        => 'Виплату партнеру зафіксовано.',
                'invalid_amount' => 'Перевірте суму виплати.',
                'nothing_due' => 'Немає несплаченої комісії для цього партнера.',
            );
            if (isset($map[$msg])) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($map[$msg]) . '</p></div>';
            }
        }

        // Add or activate a partner account.
        echo '<h2>Додати / авторизувати партнера</h2>';
        echo '<p class="description">Вкажіть email. Якщо акаунт WordPress уже існує — йому додається окреме право <code>uapm_access_partner_portal</code> без зміни основної ролі. Якщо акаунта ще немає — буде створено користувача з окремою роллю <strong>«Партнер UA Project Manager»</strong> (<code>uapm_partner</code>) і надіслано лист для встановлення пароля. При вході партнери бачать посилання на свій кабінет <a href="' . esc_url($portal_link) . '" target="_blank" rel="noopener">' . esc_html($portal_link) . '</a>.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="background:#fff;padding:14px;border:1px solid #ccd0d4;max-width:760px;margin-bottom:20px">';
        echo '<input type="hidden" name="action" value="uapm_ref_admin_add_partner">';
        wp_nonce_field('uapm_ref_admin_add_partner');
        echo '<p><label>Email партнера: <input type="email" name="partner_email" class="regular-text" required placeholder="partner@example.com"></label></p>';
        echo '<p><label>Ім’я (для нового акаунта, необов’язково): <input type="text" name="partner_name" class="regular-text" placeholder="Ім’я партнера"></label></p>';
        submit_button('Додати та активувати партнера', 'primary', 'submit', false);
        echo '</form>';

        // Settings form
        echo '<h2>Налаштування виплат</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="background:#fff;padding:14px;border:1px solid #ccd0d4;max-width:760px;margin-bottom:20px">';
        echo '<input type="hidden" name="action" value="uapm_ref_save_settings">';
        wp_nonce_field('uapm_ref_settings');
        echo '<label style="margin-right:16px">Мінімальний поріг виплати (грн): <input type="number" min="1" step="1" name="min_payout_uah" value="' . esc_attr((string) $min_payout) . '" style="width:110px"></label>';
        echo '<label style="margin-right:16px">День виплат (число місяця): <input type="number" min="1" max="28" name="payout_day" value="' . (int) $payout_day . '" style="width:70px"></label>';
        echo '<label style="margin-right:16px">Загальна комісія системи (%): <input type="number" min="0" max="100" step="0.5" name="default_commission" value="' . esc_attr((string) get_option('uapm_default_commission', 0)) . '" style="width:85px"></label>';
        echo '<p><label>Адреса каталогу для загального партнерського посилання: <input type="url" name="collection_url" value="' . esc_attr((string) get_option('uapm_ref_collection_url', home_url('/'))) . '" class="regular-text"></label></p>';
        submit_button('Зберегти параметри', 'secondary', 'submit', false);
        echo '</form>';

        // Commission rates per project
        echo '<h2>Відсоток комісії та промо-матеріали по проєктах</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_ref_save_rates">';
        wp_nonce_field('uapm_ref_rates');
        echo '<table class="widefat striped"><thead><tr><th>Проєкт</th><th>Активний</th><th>Комісія (%)</th><th>Промо-текст (плейсхолдер <code>{{REF_LINK}}</code>)</th></tr></thead><tbody>';
        foreach ((array) $projects as $project) {
            $pid = (int) $project->id;
            $r = self::rate_for_project($pid);
            echo '<tr>';
            echo '<td><strong>' . esc_html($project->name) . '</strong><br><code>' . esc_html($project->slug) . '</code></td>';
            echo '<td><input type="checkbox" name="rates[' . $pid . '][is_active]" value="1" ' . checked(!empty($r['is_active']), true, false) . '></td>';
            echo '<td><input type="number" min="0" max="90" step="0.5" name="rates[' . $pid . '][commission_percent]" value="' . esc_attr((string) $r['commission_percent']) . '" style="width:85px"> %</td>';
            echo '<td><textarea name="rates[' . $pid . '][promo_text]" rows="2" class="large-text">' . esc_textarea((string) $r['promo_text']) . '</textarea></td>';
            echo '</tr>';
        }
        if (!$projects) {
            echo '<tr><td colspan="4">Спочатку створіть проєкти.</td></tr>';
        }
        echo '</tbody></table>';
        submit_button('Зберегти ставки проєктів');
        echo '</form>';

        // Individual partner defaults and partner/project overrides.
        echo '<h2>Індивідуальні ставки менеджерів / партнерів</h2>';
        echo '<p class="description">Порожнє поле означає успадкування наступної ставки. 0% вимикає комісію для цього рівня.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_ref_save_partner_rates">';
        wp_nonce_field('uapm_ref_partner_rates');
        echo '<table class="widefat striped"><thead><tr><th>Менеджер / партнер</th><th>Загальна ставка (%)</th>';
        foreach ((array) $projects as $project) {
            echo '<th>' . esc_html($project->name) . ' (%)</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ((array) $partners as $partner_row) {
            $uid = (int) $partner_row->user_id;
            $user = get_userdata($uid);
            echo '<tr><td><strong>' . esc_html($user ? $user->display_name : ('#' . $uid)) . '</strong><br><small>#' . $uid . '</small></td>';
            $global_rate = $wpdb->get_var($wpdb->prepare("SELECT commission_percent FROM " . self::table('partner_rates') . " WHERE partner_user_id=%d AND project_id=0", $uid));
            echo '<td><input type="number" min="0" max="100" step="0.5" name="partner_rates[' . $uid . '][0]" value="' . ($global_rate === null ? '' : esc_attr((string) $global_rate)) . '" placeholder="За замовчуванням" style="width:100px"></td>';
            foreach ((array) $projects as $project) {
                $pid = (int) $project->id;
                $custom_rate = $wpdb->get_var($wpdb->prepare("SELECT commission_percent FROM " . self::table('partner_rates') . " WHERE partner_user_id=%d AND project_id=%d", $uid, $pid));
                echo '<td><input type="number" min="0" max="100" step="0.5" name="partner_rates[' . $uid . '][' . $pid . ']" value="' . ($custom_rate === null ? '' : esc_attr((string) $custom_rate)) . '" placeholder="Успадкувати" style="width:100px"></td>';
            }
            echo '</tr>';
        }
        if (!$partners) {
            echo '<tr><td colspan="' . (2 + count((array) $projects)) . '">Партнерів поки немає.</td></tr>';
        }
        echo '</tbody></table>';
        submit_button('Зберегти індивідуальні ставки');
        echo '</form>';

        // Partners & payouts table (Red = due for payout, Green = paid / below threshold)
        echo '<h2>Партнери та виплати</h2>';
        echo '<table class="widefat striped"><thead><tr><th>Партнер</th><th>Реквізити</th><th>Переходи</th><th>Завантаження</th><th>Продажі</th><th>До виплати</th><th>Виплачено</th><th>Статус</th><th>Дія</th></tr></thead><tbody>';
        foreach ((array) $partners as $partner) {
            $uid = (int) $partner->user_id;
            $user = get_userdata($uid);
            $summary = self::get_partner_summary($uid);
            $due = $summary['unpaid_uah'] >= $min_payout || ($summary['unpaid_uah'] > 0 && $today_day >= $payout_day);
            $badge = $due
                ? '<span style="display:inline-block;background:#fee2e2;color:#991b1b;padding:3px 8px;border-radius:4px;font-weight:600">Червоний: до виплати</span>'
                : '<span style="display:inline-block;background:#dcfce7;color:#166534;padding:3px 8px;border-radius:4px;font-weight:600">Зелений: сплачено / очікує порогу</span>';
            echo '<tr>';
            $p_status = (string) ($partner->status ?? 'active');
            $p_status_label = $p_status === 'active'
                ? '<span style="color:#166534;font-weight:600">Активний</span>'
                : ($p_status === 'pending'
                    ? '<span style="color:#92400e;font-weight:600">Заявка (очікує)</span>'
                    : '<span style="color:#991b1b;font-weight:600">Призупинено</span>');
            $toggle_form = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:4px">'
                . '<input type="hidden" name="action" value="uapm_ref_admin_partner_status">'
                . '<input type="hidden" name="partner_user_id" value="' . $uid . '">'
                . '<input type="hidden" name="status" value="' . ($p_status === 'active' ? 'suspended' : 'active') . '">'
                . wp_nonce_field('uapm_ref_partner_status_' . $uid, '_wpnonce', true, false)
                . '<button type="submit" class="button button-small">' . ($p_status === 'active' ? 'Призупинити' : 'Активувати права') . '</button></form>';
            echo '<td><strong>' . esc_html($user ? $user->display_name : ('#' . $uid)) . '</strong><br><small>' . esc_html($user ? $user->user_email : '') . '</small><br>Права: ' . $p_status_label . '<br><code>' . esc_html(home_url('/r' . $uid)) . '</code>' . $toggle_form . '</td>';
            echo '<td>' . esc_html($partner->payout_method) . '<br><small>' . esc_html((string) $partner->payout_details) . '</small></td>';
            echo '<td>' . (int) $summary['visits'] . '</td>';
            echo '<td>' . (int) $summary['downloads'] . '</td>';
            echo '<td>' . (int) $summary['sales'] . '</td>';
            echo '<td><strong>' . esc_html(number_format_i18n($summary['unpaid_uah'], 2)) . ' грн</strong></td>';
            echo '<td>' . esc_html(number_format_i18n($summary['paid_uah'], 2)) . ' грн</td>';
            echo '<td>' . $badge . '</td>';
            echo '<td>';
            if ($summary['unpaid_uah'] > 0) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                echo '<input type="hidden" name="action" value="uapm_ref_mark_paid">';
                echo '<input type="hidden" name="partner_user_id" value="' . $uid . '">';
                wp_nonce_field('uapm_ref_mark_paid_' . $uid);
                echo '<input type="number" name="amount_uah" min="0.01" max="' . esc_attr((string) $summary['unpaid_uah']) . '" step="0.01" value="' . esc_attr(number_format((float) $summary['unpaid_uah'], 2, '.', '')) . '" style="width:105px;margin-bottom:4px" required>';
                echo '<select name="payout_method" style="max-width:125px;margin-bottom:4px"><option value="cash">Готівка</option><option value="card">На картку</option><option value="monobank">Monobank</option><option value="privat24">Приват24</option><option value="iban">IBAN</option></select><br>';
                echo '<input type="text" name="payout_details" value="' . esc_attr((string) $partner->payout_details) . '" placeholder="Реквізити / примітка" style="width:180px;margin-bottom:4px"><br>';
                echo '<input type="text" name="reference" placeholder="Коментар / № транзакції" style="width:180px;margin-bottom:4px"><br>';
                echo '<button type="submit" class="button button-small button-primary">Зафіксувати виплату</button>';
                echo '</form>';
            } else {
                echo '—';
            }
            echo '</td>';
            echo '</tr>';
        }
        if (!$partners) {
            echo '<tr><td colspan="9">Партнерів поки немає.</td></tr>';
        }
        echo '</tbody></table>';

        // Payout history is visible to administrators and partners.
        $payout_history = $wpdb->get_results("SELECT * FROM " . self::table('payouts') . " ORDER BY paid_at DESC, id DESC LIMIT 100");
        echo '<h2>Історія виплат партнерам</h2>';
        echo '<table class="widefat striped"><thead><tr><th>Дата</th><th>Партнер</th><th>Сума</th><th>Спосіб</th><th>Реквізити / примітка</th><th>Коментар</th></tr></thead><tbody>';
        foreach ((array) $payout_history as $payout) {
            $payout_user = get_userdata((int) $payout->partner_user_id);
            echo '<tr><td>' . esc_html($payout->paid_at) . '</td><td>' . esc_html($payout_user ? $payout_user->display_name : ('#' . (int) $payout->partner_user_id)) . '</td><td><strong>' . esc_html(number_format_i18n((float) $payout->amount_uah, 2)) . ' грн</strong></td><td>' . esc_html($payout->payout_method === 'cash' ? 'Готівка' : $payout->payout_method) . '</td><td>' . esc_html((string) $payout->payout_details) . '</td><td>' . esc_html((string) $payout->reference) . '</td></tr>';
        }
        if (!$payout_history) {
            echo '<tr><td colspan="6">Виплат поки немає.</td></tr>';
        }
        echo '</tbody></table>';

        // Recent events
        echo '<h2>Останні події рефералів</h2>';
        echo '<table class="widefat striped"><thead><tr><th>Дата</th><th>Партнер</th><th>Подія</th><th>Проєкт</th><th>Email</th><th>Сума</th><th>Комісія</th><th>Статус</th></tr></thead><tbody>';
        foreach ((array) $recent_events as $ev) {
            $proj = $ev->project_id && class_exists('UAPM_Projects') ? UAPM_Projects::get((int) $ev->project_id) : null;
            echo '<tr>';
            echo '<td>' . esc_html($ev->created_at) . '</td>';
            echo '<td>#' . (int) $ev->partner_user_id . '</td>';
            echo '<td>' . esc_html($ev->event_type) . '</td>';
            echo '<td>' . esc_html($proj ? $proj->name : ($ev->project_id ? '#' . $ev->project_id : '—')) . '</td>';
            echo '<td>' . esc_html($ev->email ?: '—') . '</td>';
            echo '<td>' . ((float) $ev->gross_amount > 0 ? esc_html(number_format_i18n((float) $ev->gross_amount, 2) . ' ' . $ev->currency) : '—') . '</td>';
            echo '<td>' . ((float) $ev->commission_uah > 0 ? esc_html(number_format_i18n((float) $ev->commission_uah, 2) . ' грн') : '—') . '</td>';
            echo '<td>' . esc_html($ev->status) . '</td>';
            echo '</tr>';
        }
        if (!$recent_events) {
            echo '<tr><td colspan="8">Подій поки немає.</td></tr>';
        }
        echo '</tbody></table>';
        echo '</div>';
    }
}
