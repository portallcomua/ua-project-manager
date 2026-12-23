<?php
/**
 * UA Project Manager
 * Secure public and integration REST API.
 *
 * @package UA_Project_Manager
 */

if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_REST_API {

    const NAMESPACE = 'uapm/v1';

    public static function init() {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_filter('rest_pre_serve_request', array(__CLASS__, 'mobile_cors_headers'), 15, 4);
        add_filter('determine_current_user', array(__CLASS__, 'restore_basic_auth_headers'), 5);
        add_action('uapm_cmsfc_cron_step', array(__CLASS__, 'process_mailing_cron'), 10, 1);
        // Mobile campaign monitor removed from admin footer; progress stays with the mailing form.
    }

    public static function restore_basic_auth_headers($user_id) {
        if ($user_id) return $user_id;
        if (!empty($_SERVER['PHP_AUTH_USER']) && isset($_SERVER['PHP_AUTH_PW'])) return $user_id;

        $header = '';
        if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
            $header = (string) $_SERVER['HTTP_AUTHORIZATION'];
        } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $header = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    if (strtolower((string) $name) === 'authorization') {
                        $header = (string) $value;
                        break;
                    }
                }
            }
        }
        if (stripos($header, 'Basic ') === 0) {
            $decoded = base64_decode(substr($header, 6), true);
            if (false !== $decoded && false !== strpos($decoded, ':')) {
                list($username, $password) = explode(':', $decoded, 2);
                $_SERVER['PHP_AUTH_USER'] = $username;
                $_SERVER['PHP_AUTH_PW'] = $password;
            }
        }
        return $user_id;
    }

    public static function mobile_cors_headers($served, $result, $request, $server) {
        if (!($request instanceof WP_REST_Request)) return $served;
        $route = $request->get_route();
        if (strpos($route, '/uapm/v1/') === 0 || strpos($route, '/wp/v2/users/me') === 0) {
            if (!headers_sent()) {
                header('Access-Control-Allow-Origin: *');
                header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
                header('Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce');
            }
        }
        return $served;
    }

    private static function mobile_table_exists($table) {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    public static function register_routes() {

        register_rest_route(self::NAMESPACE, '/status', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'status'),
            'permission_callback' => '__return_true',
        ));

        register_rest_route(self::NAMESPACE, '/projects', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'projects'),
            'permission_callback' => '__return_true',
        ));

        register_rest_route(self::NAMESPACE, '/projects/(?P<slug>[a-zA-Z0-9_-]+)', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'project'),
            'permission_callback' => '__return_true',
            'args' => array(
                'slug' => array(
                    'required' => true,
                    'sanitize_callback' => 'sanitize_title',
                ),
            ),
        ));

        register_rest_route(self::NAMESPACE, '/projects/ua-multilang/translate', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'translate_ua_multilang'),
            'permission_callback' => '__return_true',
        ));

        register_rest_route(self::NAMESPACE, '/activation', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'activation_status'),
            'permission_callback' => '__return_true',
            'args' => array(
                'project_id' => array(
                    'required' => true,
                    'sanitize_callback' => 'absint',
                ),
                'target' => array(
                    'required' => true,
                    'sanitize_callback' => 'sanitize_text_field',
                ),
                'type' => array(
                    'required' => true,
                    'sanitize_callback' => 'sanitize_key',
                ),
            ),
        ));
    

        register_rest_route(self::NAMESPACE, '/mobile/sync', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'mobile_sync_get'),
                'permission_callback' => array(__CLASS__, 'mobile_permissions'),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'mobile_sync_post'),
                'permission_callback' => array(__CLASS__, 'mobile_permissions'),
            ),
        ));

        // Backward-compatible endpoints used by the installed Android app.
        // Keep /mobile/sync unchanged for newer clients.
        register_rest_route(self::NAMESPACE, '/mailings/launch', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array(__CLASS__, 'mailings_launch'),
            'permission_callback' => array(__CLASS__, 'mobile_permissions'),
        ));
        register_rest_route(self::NAMESPACE, '/mailings/progress', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'mailings_progress'),
            'permission_callback' => array(__CLASS__, 'mobile_permissions'),
        ));

        register_rest_route(self::NAMESPACE, '/tasks', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'legacy_tasks_get'),
                'permission_callback' => array(__CLASS__, 'mobile_permissions'),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'legacy_tasks_post'),
                'permission_callback' => array(__CLASS__, 'mobile_permissions'),
            ),
        ));
    }

    public static function mobile_permissions() {
        if (!is_user_logged_in()) {
            return new WP_Error('uapm_mobile_auth', 'Потрібна авторизація WordPress.', array('status' => 401));
        }
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            return new WP_Error('uapm_mobile_forbidden', 'Недостатньо прав доступу.', array('status' => 403));
        }
        return true;
    }

    private static function mobile_snapshot() {
        global $wpdb;
        $projects = array();
        if (class_exists('UAPM_Projects')) {
            foreach ((array) UAPM_Projects::get_all(array('limit' => 300, 'orderby' => 'name', 'order' => 'ASC')) as $p) {
                $projects[] = array(
                    'id' => (int) $p->id,
                    'project_key' => (string) ($p->slug ?? $p->project_key),
                    'slug' => (string) ($p->slug ?? ''),

                    'name' => (string) $p->name,
                    'description' => (string) ($p->description ?? ''),
                    'project_type' => (string) ($p->project_type ?? 'plugin'),
                    'status' => (string) ($p->status ?? 'active'),
                    'version' => (string) ($p->version ?? '1.0.0'),
                    'website_url' => (string) ($p->website_url ?? ''),
                    'main_website_url' => (string) ($p->website_url ?? ''),
                    'demo_url' => (string) UAPM_Projects::get_meta((int) $p->id, 'demo_url', ''),
                    'github_url' => (string) ($p->github_repository ?? ''),
                    'github_repository' => (string) ($p->github_repository ?? ''),
                    'site_page_url' => (string) UAPM_Projects::get_meta((int) $p->id, 'product_page_url', ''),
                    'product_page_url' => (string) UAPM_Projects::get_meta((int) $p->id, 'product_page_url', ''),
                    'wporg_url' => UAPM_Projects::get_meta((int) $p->id, 'wporg_url', ''),
                    'price' => (string) UAPM_Projects::get_meta((int) $p->id, 'price', ''),
                    'support_email' => (string) UAPM_Projects::get_meta((int) $p->id, 'support_email', ''),
                    'updated_at' => (string) ($p->updated_at ?? ''),
                );
            }
        }

        $tasks = array();
        $tasks_table = $wpdb->prefix . 'uapm_tasks';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($tasks_table))) === $tasks_table) {
            $rows = $wpdb->get_results("SELECT * FROM {$tasks_table} ORDER BY updated_at DESC LIMIT 500", ARRAY_A);
            foreach ((array) $rows as $row) {
                $tasks[] = array(
                    'id' => (int) $row['id'],
                    'uuid' => (string) ($row['task_uuid'] ?? ''),
                    'project_id' => (int) ($row['project_id'] ?? 0),
                    'title' => (string) ($row['title'] ?? ''),
                    'description' => (string) ($row['description'] ?? ''),
                    'notes' => (string) ($row['notes'] ?? ''),
                    'executor' => (string) ($row['executor'] ?? ''),
                    'status' => (string) ($row['status'] ?? 'pending'),
                    'priority' => (string) ($row['priority'] ?? 'normal'),
                    'due_date' => (string) ($row['due_date'] ?? ''),
                    'deleted_at' => !empty($row['deleted_at']) ? (string) $row['deleted_at'] : null,
                    'completed_at' => (string) ($row['completed_at'] ?? ''),
                    'revision' => (int) ($row['revision'] ?? 1),
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                );
            }
        }

        // Pull newly saved Web Finder/contact-list data into the shared call list before sync.
        if (function_exists('UAPM\\WebFinder\\cmsfc_call_import_from_existing') && !get_transient('uapm_call_mobile_source_sync')) {
            \UAPM\WebFinder\cmsfc_call_import_from_existing();
            set_transient('uapm_call_mobile_source_sync', 1, 5 * MINUTE_IN_SECONDS);
        }

        // Offline call list records are part of the same mobile snapshot.
        $call_records = array();
        $call_table = $wpdb->prefix . 'uapm_call_records';
        if (self::mobile_table_exists($call_table)) {
            $wpdb->query("UPDATE {$call_table} SET client_uuid = UUID() WHERE client_uuid = '' OR client_uuid IS NULL");
            $call_rows = $wpdb->get_results("SELECT * FROM {$call_table} ORDER BY updated_at DESC, id DESC LIMIT 1000", ARRAY_A);
            foreach ((array) $call_rows as $call_row) {
                $call_records[] = array(
                    'id' => (int) $call_row['id'],
                    'client_uuid' => (string) ($call_row['client_uuid'] ?? ''),
                    'revision' => (int) ($call_row['revision'] ?? 1),
                    'domain' => (string) ($call_row['domain'] ?? ''),
                    'country' => (string) ($call_row['country'] ?? ''),
                    'site_type' => (string) ($call_row['site_type'] ?? ''),
                    'email' => (string) ($call_row['email'] ?? ''),
                    'phone' => (string) ($call_row['phone'] ?? ''),
                    'viber' => (string) ($call_row['viber'] ?? ''),
                    'telegram' => (string) ($call_row['telegram'] ?? ''),
                    'whatsapp' => (string) ($call_row['whatsapp'] ?? ''),
                    'socials' => (string) ($call_row['socials'] ?? ''),
                    'comments' => (string) ($call_row['comments'] ?? ''),
                    'project_id' => (int) ($call_row['project_id'] ?? 0),
                    'advertiser_id' => (int) ($call_row['advertiser_id'] ?? 0),
                    'call_status' => (string) ($call_row['call_status'] ?? 'not_called'),
                    'done' => (int) ($call_row['done'] ?? 0),
                    'last_call' => (string) ($call_row['last_call'] ?? ''),
                    'next_call' => (string) ($call_row['next_call'] ?? ''),
                    'reminder_date' => (string) ($call_row['reminder_date'] ?? ''),
                    'deleted_at' => !empty($call_row['deleted_at']) ? (string) $call_row['deleted_at'] : null,
                    'updated_at' => (string) ($call_row['updated_at'] ?? ''),
                );
            }
        }

        $advertising = array();
        $ad_blocks = $wpdb->prefix . 'uapm_ad_blocks';
        $ad_adv = $wpdb->prefix . 'uapm_ad_advertisers';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($ad_blocks))) === $ad_blocks) {
            $rows = $wpdb->get_results("SELECT b.*, a.name AS advertiser_name, a.website AS advertiser_website, a.email AS advertiser_email, a.phone AS advertiser_phone, a.viber AS advertiser_viber, a.telegram AS advertiser_telegram FROM {$ad_blocks} b LEFT JOIN {$ad_adv} a ON a.id = b.advertiser_id ORDER BY b.id DESC LIMIT 300", ARRAY_A);
            foreach ((array) $rows as $row) {
                $advertising[] = array(
                    'id' => (int) $row['id'],
                    'advertiser_id' => (int) ($row['advertiser_id'] ?? 0),
                    'advertiser_name' => (string) ($row['advertiser_name'] ?? ''),
                    'advertiser_email' => (string) ($row['advertiser_email'] ?? ''),
                    'advertiser_website' => (string) ($row['advertiser_website'] ?? ''),
                    'advertiser_phone' => (string) ($row['advertiser_phone'] ?? ''),
                    'advertiser_viber' => (string) ($row['advertiser_viber'] ?? ''),
                    'advertiser_telegram' => (string) ($row['advertiser_telegram'] ?? ''),
                    'project_ids' => array_values(array_unique(array_filter(array_map('absint', (array) json_decode((string) ($row['project_ids'] ?? '[]'), true))))),
                    'target_url' => (string) ($row['target_url'] ?? ''),
                    'banner_image' => (string) ($row['banner_image'] ?? ''),
                    'banner_html' => (string) ($row['banner_html'] ?? ''),
                    'monthly_price' => (string) ($row['monthly_price'] ?? '0'),
                    'currency' => (string) ($row['currency'] ?? 'UAH'),
                    'status' => (string) ($row['status'] ?? 'active'),
                    'start_date' => (string) ($row['start_date'] ?? ''),
                    'end_date' => (string) ($row['end_date'] ?? ''),
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                );
            }
        }

        $payments = array();
        $pay_table = $wpdb->prefix . 'uapm_payments';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($pay_table))) === $pay_table) {
            $rows = $wpdb->get_results("SELECT * FROM {$pay_table} ORDER BY id DESC LIMIT 300", ARRAY_A);
            foreach ((array) $rows as $row) {
                $payments[] = array(
                    'id' => (int) $row['id'],
                    'source' => 'uapm_payment',
                    'project_id' => (int) ($row['project_id'] ?? 0),
                    'project_name' => (class_exists('UAPM_Projects') && UAPM_Projects::get((int) ($row['project_id'] ?? 0))) ? (string) UAPM_Projects::get((int) $row['project_id'])->name : '',
                    'method' => (strpos(strtolower((string) ($row['payment_method'] ?? '')), 'freemius') !== false) ? 'freemius' : ((strpos(strtolower((string) ($row['payment_method'] ?? '')), 'privat') !== false || strpos(strtolower((string) ($row['payment_method'] ?? '')), 'konvert') !== false) ? 'konvert' : 'other'),
                    'environment' => (string) ($row['environment'] ?? 'production'),
                    'customer_email' => (string) ($row['customer_email'] ?? ''),
                    'activation_target' => (string) ($row['activation_target'] ?? ''),
                    'activation_type' => (string) ($row['activation_type'] ?? 'domain'),
                    'amount' => (string) ($row['amount'] ?? '0'),
                    'received_amount' => (string) ($row['received_amount'] ?? '0'),
                    'currency' => (string) ($row['currency'] ?? 'UAH'),
                    'payment_status' => in_array((string) ($row['payment_status'] ?? 'pending'), array('pending', 'paid', 'failed', 'refunded'), true) ? (string) $row['payment_status'] : 'pending',
                    'activation_status' => (string) ($row['activation_status'] ?? 'pending'),
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                );
            }
        }

        // Freemius licenses are read-only webhook records; source prevents ID collisions.
        $license_table = $wpdb->prefix . 'upb_licenses';
        if (self::mobile_table_exists($license_table)) {
            $license_rows = $wpdb->get_results("SELECT * FROM {$license_table} ORDER BY id DESC LIMIT 300", ARRAY_A);
            $service_map = get_option('uapm_paybox_project_map', array());
            $services = class_exists('\\UAPM\\PayBox\\UPB_Services') ? \UAPM\PayBox\UPB_Services::all() : array();
            foreach ((array) $license_rows as $license_row) {
                $service_id = (int) ($license_row['service_id'] ?? 0);
                $project_id = 0;
                foreach ((array) $service_map as $mapped_project => $mapped_service) {
                    if ((int) $mapped_service === $service_id) { $project_id = (int) $mapped_project; break; }
                }
                $service = $services[$service_id] ?? array();
                $license_status = (string) ($license_row['status'] ?? 'active');
                $amount = (string) ($license_row['payment_amount'] ?? '0');
                $payments[] = array(
                    'id' => (int) $license_row['id'],
                    'source' => 'upb_license',
                    'project_id' => $project_id,
                    'project_name' => (string) ($service['name'] ?? ''),
                    'method' => 'freemius',
                    'customer_email' => (string) ($license_row['email'] ?? ''),
                    'activation_target' => !empty($license_row['domain']) ? (string) $license_row['domain'] : (string) ($license_row['email'] ?? ''),
                    'activation_type' => !empty($license_row['domain']) ? 'domain' : 'email',
                    'amount' => $amount,
                    'received_amount' => $amount,
                    'currency' => (string) ($license_row['payment_currency'] ?? 'USD'),
                    'payment_status' => ($license_status === 'active' && (float) $amount > 0) ? 'paid' : (($license_status === 'revoked') ? 'refunded' : 'pending'),
                    'activation_status' => in_array($license_status, array('active', 'revoked'), true) ? $license_status : 'pending',
                    'environment' => (string) ($license_row['environment'] ?? 'production'),
                    'updated_at' => (string) ($license_row['updated_at'] ?? ''),
                );
            }
        }

        $templates = array();
        $tpl_table = $wpdb->prefix . 'cmsf_templates';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($tpl_table))) === $tpl_table) {
            $rows = $wpdb->get_results("SELECT * FROM {$tpl_table} ORDER BY topic ASC, name ASC LIMIT 200", ARRAY_A);
            foreach ((array) $rows as $row) {
                $tpl_info = class_exists('UAPM_Mailings')
                    ? UAPM_Mailings::cmsf_template_active_info((int) $row['id'])
                    : array('is_active' => true, 'project_id' => 0, 'project_status' => '');
                if (empty($tpl_info['is_active'])) {
                    continue;
                }
                $templates[] = array(
                    'id' => (int) $row['id'],
                    'name' => (string) ($row['name'] ?? ''),
                    'topic' => (string) ($row['topic'] ?? ''),
                    'subject' => (string) ($row['subject'] ?? ''),
                    'body' => (string) ($row['body'] ?? ''),
                    'is_html' => !empty($row['is_html']) ? 1 : 0,
                    'project_id' => (int) ($tpl_info['project_id'] ?? 0),
                    'project_status' => (string) ($tpl_info['project_status'] ?? ''),
                    'is_active' => true,
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                );
            }
        }

        $paybox_services = class_exists('\\UAPM\\PayBox\\UPB_Services') ? \UAPM\PayBox\UPB_Services::all() : array();
        $paybox_options = class_exists('\\UAPM\\PayBox\\UPB_Settings') ? \UAPM\PayBox\UPB_Settings::all() : array();
        $paybox_services_mobile = array();
        $paybox_project_map = get_option('uapm_paybox_project_map', array());
        if (!is_array($paybox_project_map)) $paybox_project_map = array();
        foreach ((array) $paybox_services as $service_id => $service) {
            if (!is_array($service)) continue;
            $project_id = 0;
            foreach ($paybox_project_map as $mapped_project_id => $mapped_service_id) {
                if ((int) $mapped_service_id === (int) $service_id) { $project_id = (int) $mapped_project_id; break; }
            }
            $paybox_services_mobile[] = array(
                'id' => (int) $service_id, 'project_id' => $project_id,
                'service_type' => (string) ($service['service_type'] ?? 'license'),
                'slug' => (string) ($service['slug'] ?? ''), 'name' => (string) ($service['name'] ?? ''),
                'price' => (string) ($service['price'] ?? ''), 'description' => (string) ($service['description'] ?? ''),
                'payment_mode' => (string) ($service['payment_mode'] ?? 'freemius'),
                'freemius_product_id' => (string) ($service['freemius_product_id'] ?? ''),
                'freemius_plan_id' => (string) ($service['freemius_plan_id'] ?? ''),
                'freemius_checkout_url' => (string) ($service['freemius_checkout_url'] ?? ''),
                'freemius_secret_key_set' => !empty($service['freemius_secret_key']),
                'freemius_api_token_set' => !empty($service['freemius_api_token']),
                'privat_konvert_enabled' => !empty($service['privat_konvert_enabled']),
                'privat_konvert_url' => (string) ($service['privat_konvert_url'] ?? ''),
                'privat_konvert_payee' => (string) ($service['privat_konvert_payee'] ?? ''),
                'privat_konvert_details' => (string) ($service['privat_konvert_details'] ?? ''),
                'privat_konvert_comment' => (string) ($service['privat_konvert_comment'] ?? 'email'),
                'privat_konvert_identity' => (string) ($service['privat_konvert_identity'] ?? 'email'),
                'privat_konvert_term' => (int) ($service['privat_konvert_term'] ?? 9999),
                'privat_konvert_block_russian' => !empty($service['privat_konvert_block_russian']),
                'block_message' => (string) ($service['block_message'] ?? ''),
                'block_audio_url' => (string) ($service['block_audio_url'] ?? ''),
                'whitelist_emails' => (string) ($service['whitelist_emails'] ?? ''),
                'whitelist_domains' => (string) ($service['whitelist_domains'] ?? ''),
                'days' => (int) ($service['days'] ?? 9999), 'enabled' => !empty($service['enabled']),
            );
        }
        $freemius_enabled = false;
        $konvert_enabled = false;
        foreach ((array) $paybox_services as $service) {
            $mode = (string) ($service['payment_mode'] ?? 'freemius');
            if (!empty($service['enabled']) && in_array($mode, array('freemius', 'both'), true)) $freemius_enabled = true;
            if (!empty($service['enabled']) && (!empty($service['privat_konvert_enabled']) || in_array($mode, array('privat', 'both'), true))) $konvert_enabled = true;
        }

        $contact_lists = array();
        $lists_table = $wpdb->prefix . 'cmsfc_lists';
        if (self::mobile_table_exists($lists_table)) {
            $list_rows = $wpdb->get_results("SELECT id,name,domain,emails_found,status,updated_at FROM {$lists_table} ORDER BY id DESC LIMIT 300", ARRAY_A);
            foreach ((array) $list_rows as $row) $contact_lists[] = array(
                'id' => (int) $row['id'], 'name' => (string) $row['name'], 'domain' => (string) $row['domain'],
                'emails_found' => (int) $row['emails_found'], 'status' => (string) $row['status'], 'updated_at' => (string) $row['updated_at'],
            );
        }

        // Saved Web Finder site lists are separate from collected-email lists.
        $site_lists = array();
        $site_lists_table = $wpdb->prefix . 'cmsf_lists';
        $sites_table = $wpdb->prefix . 'cmsf_sites';
        if (self::mobile_table_exists($site_lists_table) && self::mobile_table_exists($sites_table)) {
            $site_list_rows = $wpdb->get_results(
                "SELECT l.id, l.name, l.created_at, l.updated_at, COUNT(s.id) AS total_sites,
                    SUM(CASE WHEN COALESCE(s.email,'') <> '' OR COALESCE(s.emails,'') <> '' THEN 1 ELSE 0 END) AS sites_with_email
                 FROM {$site_lists_table} l
                 LEFT JOIN {$sites_table} s ON s.list_id = l.id
                 GROUP BY l.id, l.name, l.created_at, l.updated_at
                 ORDER BY l.id DESC LIMIT 300",
                ARRAY_A
            );
            foreach ((array) $site_list_rows as $row) {
                $site_lists[] = array(
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                    'total_sites' => (int) ($row['total_sites'] ?? 0),
                    'sites_with_email' => (int) ($row['sites_with_email'] ?? 0),
                    'created_at' => (string) ($row['created_at'] ?? ''),
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                );
            }
        }

        $mailing_campaigns = array();
        $campaigns_table = $wpdb->prefix . 'cmsfc_campaigns';
        $recipients_table = $wpdb->prefix . 'cmsfc_recipients';
        $templates_table = $wpdb->prefix . 'cmsf_templates';
        if (self::mobile_table_exists($campaigns_table) && self::mobile_table_exists($recipients_table)) {
            $has_lists = self::mobile_table_exists($lists_table);
            $has_templates = self::mobile_table_exists($templates_table);
            $list_join = $has_lists ? "LEFT JOIN {$lists_table} l ON l.id=c.list_id" : '';
            $template_join = $has_templates ? "LEFT JOIN {$templates_table} t ON t.id=c.template_id" : '';
            $list_name = $has_lists ? 'l.name' : "''";
            $template_name = $has_templates ? 't.name' : "''";
            $rows = $wpdb->get_results("SELECT c.*, {$list_name} AS list_name, {$template_name} AS template_name, (SELECT COUNT(*) FROM {$recipients_table} r WHERE r.campaign_id=c.id) AS total FROM {$campaigns_table} c {$list_join} {$template_join} ORDER BY c.id DESC LIMIT 50", ARRAY_A);
            $errors = get_option('uapm_cmsfc_campaign_errors', array());
            $campaign_sources = get_option('uapm_cmsfc_campaign_sources', array());
            if (!is_array($campaign_sources)) $campaign_sources = array();
            foreach ((array) $rows as $row) {
                $campaign_id = (int) $row['id'];
                $source_info = isset($campaign_sources[$campaign_id]) && is_array($campaign_sources[$campaign_id]) ? $campaign_sources[$campaign_id] : array();
                $list_source = sanitize_key($source_info['list_source'] ?? 'contact_list');
                $list_name = (string) ($row['list_name'] ?? '');
                if ($list_source === 'site_list' && self::mobile_table_exists($site_lists_table)) {
                    $site_list_name = $wpdb->get_var($wpdb->prepare("SELECT name FROM {$site_lists_table} WHERE id=%d", (int) $row['list_id']));
                    if ($site_list_name !== null) $list_name = (string) $site_list_name;
                }
                $mailing_campaigns[] = array(
                    'id' => $campaign_id, 'name' => (string) $row['name'], 'list_id' => (int) $row['list_id'],
                    'list_source' => $list_source, 'list_name' => $list_name, 'template_id' => (int) $row['template_id'],
                    'template_name' => (string) ($row['template_name'] ?? ''), 'status' => (string) (in_array(($row['status'] ?? ''), array('done', 'completed'), true) ? 'completed' : ((($row['status'] ?? '') === 'paused') ? 'running' : ($row['status'] ?? 'queued'))),
                    'total' => (int) ($row['total'] ?? 0), 'sent' => (int) ($row['sent'] ?? 0), 'failed' => (int) ($row['failed'] ?? 0),
                    'error_message' => (string) ($errors[$campaign_id] ?? ''), 'created_at' => (string) ($row['created_at'] ?? ''), 'updated_at' => (string) ($row['updated_at'] ?? ''),
                );
            }
        }

        $sms = get_option('uapm_sms_settings', array());
        if (!is_array($sms)) $sms = array();
        $sms_settings = array(
            'enabled' => !empty($sms['enabled']), 'provider' => sanitize_key($sms['provider'] ?? 'turbosms'),
            'senderName' => sanitize_text_field($sms['senderName'] ?? ''), 'phones' => array_slice(array_values(array_filter(array_map('sanitize_text_field', (array) ($sms['phones'] ?? array())))), 0, 5),
            'notifyFreemius' => !empty($sms['notifyFreemius']), 'notifyKonvert' => !empty($sms['notifyKonvert']),
        );

        return array(
            'success' => true,
            'server_time' => current_time('mysql'),
            'projects' => $projects,
            'tasks' => $tasks,
            'call_records' => $call_records,
            'advertising' => $advertising,
            'payments' => $payments,
            'paybox_settings' => array(
                'freemius_enabled' => $freemius_enabled,
                'konvert_enabled' => $konvert_enabled,
                'konvert_default_url' => (string) ($paybox_options['privat_default_url'] ?? ''),
                'konvert_payee' => (string) ($paybox_options['privat_default_payee'] ?? ''),
                'default_currency' => (string) ($paybox_options['default_currency'] ?? 'UAH'),
                'updated_at' => current_time('mysql'),
            ),
            'sms_settings' => $sms_settings,
            'contact_lists' => $contact_lists,
            'site_lists' => $site_lists,
            'mailing_campaigns' => $mailing_campaigns,
            'email_templates' => $templates,
            'paybox_services' => $paybox_services_mobile,
        );
    }

    /**
     * Compatibility GET endpoint for previously installed Android builds.
     * The legacy client expects { tasks: [...] } at /uapm/v1/tasks.
     */
    public static function legacy_tasks_get($request) {
        $snapshot = self::mobile_snapshot();
        return rest_ensure_response(array(
            'success' => true,
            'tasks' => isset($snapshot['tasks']) && is_array($snapshot['tasks']) ? $snapshot['tasks'] : array(),
        ));
    }

    /**
     * Compatibility POST endpoint for previously installed Android builds.
     * Accepts one task and returns { task: {...} }, matching the original app.
     * UUID-based upserts make retries safe and prevent duplicate tasks.
     */
    public static function legacy_tasks_post($request) {
        global $wpdb;

        $table = $wpdb->prefix . 'uapm_tasks';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($exists !== $table) {
            return new WP_Error('uapm_tasks_unavailable', 'Таблиця завдань недоступна.', array('status' => 503));
        }

        $task = $request->get_json_params();
        if (!is_array($task)) {
            return new WP_Error('uapm_task_invalid', 'Некоректні дані завдання.', array('status' => 400));
        }

        $title = sanitize_text_field($task['title'] ?? '');
        if ($title === '') {
            return new WP_Error('uapm_task_title', 'Вкажіть назву завдання.', array('status' => 400));
        }

        $uuid = sanitize_text_field($task['uuid'] ?? '');
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $uuid)) {
            $uuid = wp_generate_uuid4();
        }

        $status = sanitize_key($task['status'] ?? 'pending');
        if (!in_array($status, array('pending', 'in_progress', 'completed', 'cancelled'), true)) {
            $status = 'pending';
        }

        $now = current_time('mysql');
        $existing = $wpdb->get_row(
            $wpdb->prepare("SELECT id, revision FROM {$table} WHERE task_uuid = %s ORDER BY id ASC LIMIT 1", $uuid),
            ARRAY_A
        );

        $fields = array(
            'project_id' => absint($task['project_id'] ?? 0),
            'title' => $title,
            'description' => wp_kses_post($task['description'] ?? ''),
            'notes' => sanitize_textarea_field($task['notes'] ?? ''),
            'executor' => sanitize_text_field($task['executor'] ?? ''),
            'status' => $status,
            'completed_at' => $status === 'completed' ? $now : null,
            'updated_at' => $now,
        );

        if ($existing) {
            $fields['revision'] = max(1, (int) ($existing['revision'] ?? 1)) + 1;
            $saved = $wpdb->update($table, $fields, array('id' => (int) $existing['id']));
            $task_id = (int) $existing['id'];
        } else {
            $fields['task_uuid'] = $uuid;
            $fields['revision'] = 1;
            $fields['created_by'] = get_current_user_id();
            $fields['created_at'] = $now;
            $fields['priority'] = 'normal';
            $fields['assigned_user_id'] = 0;
            $fields['due_date'] = null;
            $fields['deleted_at'] = null;
            $fields['device_id'] = '';
            $saved = $wpdb->insert($table, $fields);
            $task_id = (int) $wpdb->insert_id;
        }

        if (false === $saved || $task_id < 1) {
            return new WP_Error('uapm_task_save_failed', 'Не вдалося зберегти завдання.', array('status' => 500));
        }

        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $task_id),
            ARRAY_A
        );
        if (!$row) {
            return new WP_Error('uapm_task_read_failed', 'Завдання збережено, але не вдалося прочитати його.', array('status' => 500));
        }

        return rest_ensure_response(array(
            'success' => true,
            'task' => array(
                'id' => (int) $row['id'],
                'uuid' => (string) $row['task_uuid'],
                'project_id' => (int) $row['project_id'],
                'title' => (string) $row['title'],
                'description' => (string) ($row['description'] ?? ''),
                'notes' => (string) ($row['notes'] ?? ''),
                'executor' => (string) ($row['executor'] ?? ''),
                'status' => (string) $row['status'],
                'revision' => (int) ($row['revision'] ?? 1),
                'due_date' => (string) ($row['due_date'] ?? ''),
                'completed_at' => (string) ($row['completed_at'] ?? ''),
                'updated_at' => (string) $row['updated_at'],
            ),
        ));
    }

    public static function mobile_sync_get($request) {
        $snapshot = self::mobile_snapshot();
        $since = sanitize_text_field((string) $request->get_param('since'));
        if ($since !== '') {
            $timestamp = strtotime($since);
            if ($timestamp) {
                $cutoff = wp_date('Y-m-d H:i:s', $timestamp);
                foreach ($snapshot as $key => $items) {
                    if (!is_array($items) || !$items || !isset($items[0]) || !is_array($items[0]) || !array_key_exists('updated_at', $items[0])) { continue; }
                    $snapshot[$key] = array_values(array_filter($items, function($item) use ($cutoff) {
                        if (!is_array($item) || empty($item['updated_at'])) { return false; }
                        return (string) $item['updated_at'] >= $cutoff;
                    }));
                }
                $snapshot['delta'] = true;
                $snapshot['since'] = $since;
            }
        }
        return rest_ensure_response($snapshot);
    }

    public static function mobile_sync_post($request) {
        global $wpdb;
        $payload = $request->get_json_params();
        if (!is_array($payload)) {
            $payload = array();
        }
        $applied = 0;
        $conflicts = array();
        $now = current_time('mysql');

        // 1. Projects
        if (!empty($payload['projects']) && is_array($payload['projects']) && class_exists('UAPM_Projects')) {
            foreach ($payload['projects'] as $p) {
                if (!is_array($p)) continue;
                $pid = absint($p['server_id'] ?? $p['id'] ?? 0);
                $name = sanitize_text_field($p['name'] ?? '');
                if ($name === '') continue;
                $data = array(
                    'name' => $name,
                    'slug' => sanitize_title($p['slug'] ?? $p['project_key'] ?? $name),
                    'description' => sanitize_textarea_field($p['description'] ?? ''),
                    'project_type' => sanitize_key($p['project_type'] ?? 'plugin'),
                    'status' => sanitize_key($p['status'] ?? 'active'),
                    'version' => sanitize_text_field($p['version'] ?? '1.0.0'),
                    'website_url' => esc_url_raw($p['main_website_url'] ?? $p['website_url'] ?? ''),
                );
                if (array_key_exists('github_url', $p) || array_key_exists('github_repository', $p)) {
                    $data['github_repository'] = sanitize_text_field((string) ($p['github_url'] ?? $p['github_repository'] ?? ''));
                }
                $saved_project_id = 0;
                if ($pid > 0 && UAPM_Projects::get($pid)) {
                    $saved = UAPM_Projects::update($pid, $data);
                    if (!is_wp_error($saved)) $saved_project_id = $pid;
                } else {
                    $created = UAPM_Projects::create($data + array('author' => 'UAServer'));
                    if (!is_wp_error($created)) $saved_project_id = absint($created);
                }
                if ($saved_project_id) {
                    if (method_exists('UAPM_Projects', 'save_meta')) {
                        UAPM_Projects::save_meta($saved_project_id, 'price', sanitize_text_field($p['price'] ?? ''));
                        UAPM_Projects::save_meta($saved_project_id, 'support_email', sanitize_email($p['support_email'] ?? ''));
                        UAPM_Projects::save_meta($saved_project_id, 'wporg_url', esc_url_raw($p['wporg_url'] ?? ''));
                        if (array_key_exists('site_page_url', $p) || array_key_exists('product_page_url', $p)) {
                            UAPM_Projects::save_meta($saved_project_id, 'product_page_url', esc_url_raw((string) ($p['site_page_url'] ?? $p['product_page_url'] ?? '')));
                        }
                        if (array_key_exists('demo_url', $p)) {
                            UAPM_Projects::save_meta($saved_project_id, 'demo_url', esc_url_raw((string) $p['demo_url']));
                        }
                    }
                    $applied++;
                }
            }
        }

        // 2. Tasks
        $tasks_table = $wpdb->prefix . 'uapm_tasks';
        if (!empty($payload['tasks']) && is_array($payload['tasks']) && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($tasks_table))) === $tasks_table) {
            foreach ($payload['tasks'] as $t) {
                if (!is_array($t)) continue;
                $uuid = sanitize_text_field($t['uuid'] ?? '');
                $title = sanitize_text_field($t['title'] ?? '');
                if ($title === '') continue;
                $status = in_array($t['status'] ?? 'pending', array('pending', 'in_progress', 'completed'), true) ? $t['status'] : 'pending';
                $existing = $uuid ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$tasks_table} WHERE task_uuid=%s LIMIT 1", $uuid), ARRAY_A) : null;
                $priority = sanitize_key($t['priority'] ?? 'normal');
                if (!in_array($priority, array('low', 'normal', 'high', 'urgent'), true)) $priority = 'normal';
                $deleted_at = null;
                if (!empty($t['deleted_at'])) {
                    $deleted_ts = strtotime((string) $t['deleted_at']);
                    $deleted_at = $deleted_ts ? wp_date('Y-m-d H:i:s', $deleted_ts) : current_time('mysql');
                }
                $due_date = null;
                if (!empty($t['due_date'])) {
                    $due_ts = strtotime((string) $t['due_date']);
                    $due_date = $due_ts ? wp_date('Y-m-d H:i:s', $due_ts) : null;
                }
                $fields = array(
                    'project_id' => absint($t['project_id'] ?? 0),
                    'title' => $title,
                    'description' => sanitize_textarea_field($t['description'] ?? ''),
                    'notes' => sanitize_textarea_field($t['notes'] ?? ''),
                    'executor' => sanitize_text_field($t['executor'] ?? ''),
                    'status' => $status,
                    'priority' => $priority,
                    'due_date' => $due_date,
                    'deleted_at' => $deleted_at,
                    'completed_at' => $status === 'completed' ? $now : null,
                    'updated_at' => $now,
                );
                if ($existing) {
                    $server_revision = max(1, (int) ($existing['revision'] ?? 1));
                    if (array_key_exists('revision', $t) && absint($t['revision']) < $server_revision) {
                        $conflicts[] = array(
                            'source'=>'tasks',
                            'uuid'=>$uuid,
                            'server_revision'=>$server_revision,
                            'server_task'=>array(
                                'id'=>(int)$existing['id'],
                                'uuid'=>(string)($existing['task_uuid'] ?? $uuid),
                                'title'=>(string)($existing['title'] ?? ''),
                                'description'=>(string)($existing['description'] ?? ''),
                                'notes'=>(string)($existing['notes'] ?? ''),
                                'executor'=>(string)($existing['executor'] ?? ''),
                                'status'=>(string)($existing['status'] ?? 'pending'),
                                'priority'=>(string)($existing['priority'] ?? 'normal'),
                                'due_date'=>(string)($existing['due_date'] ?? ''),
                                'deleted_at'=>$existing['deleted_at'] ?? null,
                                'completed_at'=>(string)($existing['completed_at'] ?? ''),
                                'revision'=>$server_revision,
                                'updated_at'=>(string)($existing['updated_at'] ?? ''),
                            ),
                        );
                        continue;
                    }
                    $fields['revision'] = $server_revision + 1;
                    $wpdb->update($tasks_table, $fields, array('id' => (int) $existing['id']));
                    $applied++;
                } else {
                    if ($uuid === '') $uuid = wp_generate_uuid4();
                    $fields['task_uuid'] = $uuid;
                    $fields['revision'] = 1;
                    $fields['created_by'] = get_current_user_id();
                    $fields['created_at'] = $now;
                    $fields['assigned_user_id'] = 0;
                    $fields['device_id'] = '';
                    $wpdb->insert($tasks_table, $fields);
                    if ($wpdb->insert_id) $applied++;
                }
            }
        }

        // 3. Call list: UUID upserts, revision checks and soft-delete tombstones.
        $call_table = $wpdb->prefix . 'uapm_call_records';
        if (!empty($payload['call_records']) && is_array($payload['call_records']) && self::mobile_table_exists($call_table)) {
            foreach ($payload['call_records'] as $incoming) {
                if (!is_array($incoming)) continue;
                $uuid = sanitize_text_field($incoming['client_uuid'] ?? '');
                if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $uuid)) {
                    $uuid = wp_generate_uuid4();
                }
                $record_id = absint($incoming['server_id'] ?? $incoming['id'] ?? 0);
                $existing = $record_id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$call_table} WHERE id=%d", $record_id), ARRAY_A) : null;
                if (!$existing) {
                    $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$call_table} WHERE client_uuid=%s LIMIT 1", $uuid), ARRAY_A);
                }
                $server_revision = $existing ? max(1, (int) ($existing['revision'] ?? 1)) : 0;
                if ($existing && array_key_exists('revision', $incoming) && absint($incoming['revision']) <= $server_revision) {
                    $conflicts[] = array(
                        'source' => 'call_records',
                        'client_uuid' => $uuid,
                        'server_revision' => $server_revision,
                        'server_record' => $existing,
                    );
                    continue;
                }
                $call_status = sanitize_key($incoming['call_status'] ?? 'not_called');
                $allowed_call_statuses = array('not_called','no_answer','talked','viber','messenger','not_interested','callback','customer');
                if (!in_array($call_status, $allowed_call_statuses, true)) $call_status = 'not_called';
                $deleted_at = null;
                if (!empty($incoming['deleted_at'])) {
                    $deleted_ts = strtotime((string) $incoming['deleted_at']);
                    $deleted_at = $deleted_ts ? wp_date('Y-m-d H:i:s', $deleted_ts) : $now;
                }
                $date_value = static function($value) {
                    if (empty($value)) return null;
                    $ts = strtotime(str_replace('T', ' ', (string) $value));
                    return $ts ? wp_date('Y-m-d H:i:s', $ts) : null;
                };
                $fields = array(
                    'client_uuid' => $uuid,
                    'domain' => sanitize_text_field($incoming['domain'] ?? ''),
                    'country' => sanitize_text_field($incoming['country'] ?? ''),
                    'site_type' => sanitize_text_field($incoming['site_type'] ?? ''),
                    'email' => sanitize_textarea_field($incoming['email'] ?? ''),
                    'phone' => sanitize_text_field($incoming['phone'] ?? ''),
                    'viber' => sanitize_text_field($incoming['viber'] ?? ''),
                    'telegram' => sanitize_text_field($incoming['telegram'] ?? ''),
                    'whatsapp' => sanitize_text_field($incoming['whatsapp'] ?? ''),
                    'socials' => sanitize_textarea_field($incoming['socials'] ?? ''),
                    'comments' => sanitize_textarea_field($incoming['comments'] ?? ''),
                    'project_id' => absint($incoming['project_id'] ?? 0),
                    'advertiser_id' => absint($incoming['advertiser_id'] ?? 0),
                    'call_status' => $call_status,
                    'done' => !empty($incoming['done']) ? 1 : 0,
                    'last_call' => $date_value($incoming['last_call'] ?? null),
                    'next_call' => $date_value($incoming['next_call'] ?? null),
                    'deleted_at' => $deleted_at,
                    'updated_at' => $now,
                );
                // Legacy app builds do not send reminder_date. Preserve the server
                // value unless the client explicitly sends the field (including an empty value to clear it).
                if (array_key_exists('reminder_date', $incoming)) {
                    $fields['reminder_date'] = !empty($incoming['reminder_date']) && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', (string) $incoming['reminder_date'])
                        ? sanitize_text_field($incoming['reminder_date'])
                        : null;
                }
                if ($existing) {
                    $fields['revision'] = $server_revision + 1;
                    $wpdb->update($call_table, $fields, array('id' => (int) $existing['id']));
                    $applied++;
                } else {
                    if ($fields['domain'] === '') continue;
                    $fields['revision'] = 1;
                    $fields['created_at'] = $now;
                    $wpdb->insert($call_table, $fields);
                    if ($wpdb->insert_id) $applied++;
                }
            }
        }

        // 4. Advertising (blocks / advertisers)
        $ad_blocks = $wpdb->prefix . 'uapm_ad_blocks';
        $ad_adv = $wpdb->prefix . 'uapm_ad_advertisers';
        if (!empty($payload['advertising']) && is_array($payload['advertising']) && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($ad_blocks))) === $ad_blocks) {
            foreach ($payload['advertising'] as $ad) {
                if (!is_array($ad)) continue;
                $bid = absint($ad['server_id'] ?? $ad['id'] ?? 0);
                $adv_name = sanitize_text_field($ad['advertiser_name'] ?? '');
                $target_url = esc_url_raw($ad['target_url'] ?? '');
                if ($bid > 0) {
                    $block_update = array(
                        'target_url' => $target_url,
                        'banner_image' => esc_url_raw($ad['banner_image'] ?? ''),
                        'banner_html' => wp_kses_post($ad['banner_html'] ?? ''),
                        'monthly_price' => max(0, (float) ($ad['monthly_price'] ?? 0)),
                        'currency' => in_array(strtoupper(sanitize_key($ad['currency'] ?? 'UAH')), array('UAH', 'USD'), true) ? strtoupper(sanitize_key($ad['currency'] ?? 'UAH')) : 'UAH',
                        'start_date' => !empty($ad['start_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $ad['start_date']) ? $ad['start_date'] : current_time('Y-m-d'),
                        'end_date' => !empty($ad['end_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $ad['end_date']) ? $ad['end_date'] : date('Y-m-d', strtotime('+30 days', current_time('timestamp'))),
                        'status' => in_array(($ad['status'] ?? 'active'), array('active', 'paused', 'expired'), true) ? $ad['status'] : 'active',
                        'updated_at' => $now,
                    );
                    if (array_key_exists('project_ids', $ad) && is_array($ad['project_ids'])) {
                        $block_update['project_ids'] = wp_json_encode(array_values(array_unique(array_filter(array_map('absint', $ad['project_ids'])))));
                    }
                    $wpdb->update($ad_blocks, $block_update, array('id' => $bid));
                    $advertiser_id = (int) $wpdb->get_var($wpdb->prepare("SELECT advertiser_id FROM {$ad_blocks} WHERE id=%d", $bid));
                    if ($advertiser_id > 0 && self::mobile_table_exists($ad_adv)) {
                        $advertiser_update = array('updated_at' => $now);
                        if ($adv_name !== '') $advertiser_update['name'] = $adv_name;
                        $advertiser_email = sanitize_email($ad['advertiser_email'] ?? '');
                        if ($advertiser_email !== '') $advertiser_update['email'] = $advertiser_email;
                        $advertiser_website = esc_url_raw($ad['advertiser_website'] ?? '');
                        if ($advertiser_website !== '') $advertiser_update['website'] = $advertiser_website;
                        foreach (array('advertiser_phone' => 'phone', 'advertiser_viber' => 'viber', 'advertiser_telegram' => 'telegram') as $input_key => $column) {
                            $contact_value = sanitize_text_field($ad[$input_key] ?? '');
                            if ($contact_value !== '') $advertiser_update[$column] = $contact_value;
                        }
                        $wpdb->update($ad_adv, $advertiser_update, array('id' => $advertiser_id));
                    }
                    $applied++;
                } elseif ($adv_name !== '') {
                    $project_ids = array();
                    if (!empty($ad['project_ids']) && is_array($ad['project_ids'])) {
                        $project_ids = array_values(array_unique(array_filter(array_map('absint', $ad['project_ids']))));
                    } elseif (class_exists('UAPM_Projects')) {
                        $project_rows = UAPM_Projects::get_all(array('limit' => 500, 'orderby' => 'name', 'order' => 'ASC'));
                        $booked_rows = $wpdb->get_col("SELECT project_ids FROM {$ad_blocks} WHERE status IN ('active','pending_payment','scheduled') AND end_date >= '" . esc_sql(current_time('Y-m-d')) . "'");
                        $booked_ids = array();
                        foreach ((array) $booked_rows as $booked_json) {
                            $booked_ids = array_merge($booked_ids, array_map('absint', (array) json_decode($booked_json, true)));
                        }
                        foreach ((array) $project_rows as $project_row) {
                            if (!empty($project_row->id) && (string) ($project_row->status ?? 'active') === 'active' && !in_array((int) $project_row->id, $booked_ids, true)) {
                                $project_ids[] = (int) $project_row->id;
                            }
                        }
                    }
                    $project_ids = array_values(array_unique(array_filter(array_map('absint', $project_ids))));

                    $start_date = !empty($ad['start_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $ad['start_date']) ? $ad['start_date'] : current_time('Y-m-d');
                    $end_date = !empty($ad['end_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $ad['end_date']) ? $ad['end_date'] : date('Y-m-d', strtotime('+30 days', current_time('timestamp')));
                    if ($end_date < $start_date) $end_date = date('Y-m-d', strtotime('+30 days', strtotime($start_date)));
                    $currency = strtoupper(sanitize_key($ad['currency'] ?? 'UAH'));
                    if (!in_array($currency, array('UAH', 'USD'), true)) $currency = 'UAH';

                    $advertiser_email = sanitize_email($ad['advertiser_email'] ?? '');
                    $adv_id = $advertiser_email ? (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$ad_adv} WHERE email=%s ORDER BY id DESC LIMIT 1", $advertiser_email)) : 0;
                    $created_advertiser = false;
                    if (!$adv_id) {
                        $wpdb->insert($ad_adv, array(
                            'name' => $adv_name,
                            'email' => $advertiser_email,
                            'website' => esc_url_raw($ad['advertiser_website'] ?? $target_url),
                            'phone' => sanitize_text_field($ad['advertiser_phone'] ?? ''),
                            'viber' => sanitize_text_field($ad['advertiser_viber'] ?? ''),
                            'telegram' => sanitize_text_field($ad['advertiser_telegram'] ?? ''),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ));
                        $adv_id = (int) $wpdb->insert_id;
                        $created_advertiser = $adv_id > 0;
                    } else {
                        $wpdb->update($ad_adv, array('name' => $adv_name, 'website' => $target_url, 'updated_at' => $now), array('id' => $adv_id));
                    }
                    if ($adv_id > 0) {
                        $block_inserted = $wpdb->insert($ad_blocks, array(
                            'advertiser_id' => $adv_id,
                            'project_ids' => wp_json_encode($project_ids),
                            'target_url' => $target_url,
                            'banner_image' => esc_url_raw($ad['banner_image'] ?? ''),
                            'banner_html' => wp_kses_post($ad['banner_html'] ?? ''),
                            'monthly_price' => max(0, (float) ($ad['monthly_price'] ?? 0)),
                            'currency' => $currency,
                            'start_date' => $start_date,
                            'end_date' => $end_date,
                            'status' => in_array(($ad['status'] ?? 'active'), array('active', 'paused', 'expired'), true) ? $ad['status'] : 'active',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ));
                        if ($block_inserted) {
                            $applied++;
                        } elseif ($created_advertiser) {
                            $wpdb->delete($ad_adv, array('id' => $adv_id));
                        }
                    }
                }
            }
        }

        // 4. Payments
        $pay_table = $wpdb->prefix . 'uapm_payments';
        if (!empty($payload['payments']) && is_array($payload['payments']) && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($pay_table))) === $pay_table) {
            foreach ($payload['payments'] as $pay) {
                if (!is_array($pay)) continue;
                $pay_id = absint($pay['server_id'] ?? $pay['id'] ?? 0);
                $pay_source = sanitize_key($pay['source'] ?? 'uapm_payment');
                if ($pay_source === 'upb_license') {
                    // Freemius license state is controlled only by its signed webhook.
                    $conflicts[] = array('source' => 'upb_license', 'id' => $pay_id, 'message' => 'Freemius records are read-only in the companion app.');
                    continue;
                }
                if ($pay_id > 0) {
                    $want_act = sanitize_key($pay['activation_status'] ?? '');
                    if ($want_act === 'active' && class_exists('UAPM_Payments')) {
                        UAPM_Payments::confirm_payment($pay_id, true);
                        $applied++;
                    } elseif ($want_act === 'revoked' && class_exists('UAPM_Payments')) {
                        UAPM_Payments::revoke_payment($pay_id);
                        $applied++;
                    }
                } else {
                    $email = sanitize_email($pay['customer_email'] ?? '');
                    $target = sanitize_text_field($pay['activation_target'] ?? $email);
                    $method = sanitize_key($pay['method'] ?? 'other');
                    $act = sanitize_key($pay['activation_status'] ?? 'pending');
                    if ($method === 'freemius') {
                        $conflicts[] = array('source' => 'uapm_payment', 'id' => 0, 'message' => 'Freemius payments must arrive through the signed Freemius webhook.');
                        continue;
                    }
                    if ($target !== '' && class_exists('UAPM_Payments')) {
                        $activation_type = sanitize_key($pay['activation_type'] ?? (strpos($target, '@') !== false ? 'email' : 'domain'));
                        $payment_method = ($method === 'konvert') ? 'privat_envelope' : 'manual';
                        $create_data = array(
                            'project_id' => absint($pay['project_id'] ?? 0),
                            'customer_email' => $email,
                            'activation_target' => $target,
                            'activation_type' => $activation_type,
                            'amount' => (float) ($pay['amount'] ?? 0),
                            'currency' => sanitize_text_field($pay['currency'] ?? 'UAH'),
                            'payment_method' => $payment_method,
                            'activate_immediately' => ($method === 'konvert' && $act === 'active'),
                        );
                        $created_payment = UAPM_Payments::create_request($create_data);
                        if (is_wp_error($created_payment)) {
                            $conflicts[] = array('source' => 'uapm_payment', 'id' => 0, 'message' => $created_payment->get_error_message());
                            continue;
                        }
                        $new_payment_id = absint($created_payment);
                        if ($new_payment_id && $act === 'revoked') {
                            UAPM_Payments::revoke_payment($new_payment_id);
                        } elseif ($new_payment_id && $act === 'active' && $method !== 'konvert') {
                            if (current_user_can('uapm_manage_payments') || current_user_can('manage_options')) {
                                UAPM_Payments::confirm_payment($new_payment_id, true);
                            } else {
                                $conflicts[] = array('source' => 'uapm_payment', 'id' => $new_payment_id, 'message' => 'Немає прав для підтвердження платежу.');
                            }
                        }
                        if ($new_payment_id) $applied++;
                    }
                }
            }
        }

        // 5. Pay Box service records: sync non-secret configuration while retaining credentials on the server.
        if (isset($payload['paybox_services']) && is_array($payload['paybox_services']) && class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            $all_services = \UAPM\PayBox\UPB_Services::all();
            $project_map = get_option('uapm_paybox_project_map', array());
            if (!is_array($project_map)) $project_map = array();
            foreach ($payload['paybox_services'] as $incoming_service) {
                if (!is_array($incoming_service)) continue;
                $service_id = absint($incoming_service['server_id'] ?? $incoming_service['id'] ?? 0);
                $existing_service = ($service_id && isset($all_services[$service_id]) && is_array($all_services[$service_id])) ? $all_services[$service_id] : array();
                $raw_service = array_merge(\UAPM\PayBox\UPB_Services::defaults(), $existing_service, $incoming_service);
                // Credentials are server-only and cannot be overwritten by mobile sync.
                $raw_service['freemius_secret_key'] = (string) ($existing_service['freemius_secret_key'] ?? '');
                $raw_service['freemius_api_token'] = (string) ($existing_service['freemius_api_token'] ?? '');
                $raw_service['name'] = sanitize_text_field($incoming_service['name'] ?? ($existing_service['name'] ?? ''));
                if ($raw_service['name'] === '') {
                    $conflicts[] = array('source' => 'paybox_services', 'id' => $service_id, 'message' => 'Для послуги PayBox потрібна назва.');
                    continue;
                }
                if (empty($raw_service['slug'])) $raw_service['slug'] = sanitize_title($raw_service['name']);
                $service_data = \UAPM\PayBox\UPB_Services::sanitize($raw_service);
                $service_data['freemius_secret_key'] = (string) ($existing_service['freemius_secret_key'] ?? '');
                $service_data['freemius_api_token'] = (string) ($existing_service['freemius_api_token'] ?? '');
                $saved_service_id = \UAPM\PayBox\UPB_Services::save($existing_service ? $service_id : 0, $service_data);
                if ($saved_service_id) {
                    $all_services[$saved_service_id] = \UAPM\PayBox\UPB_Services::get($saved_service_id);
                    $project_id = absint($incoming_service['project_id'] ?? 0);
                    if ($project_id) $project_map[$project_id] = $saved_service_id;
                    do_action('uapm_paybox_service_saved', $saved_service_id, $all_services[$saved_service_id]);
                    $applied++;
                }
            }
            update_option('uapm_paybox_project_map', $project_map, false);
        }

        // 6. Pay Box defaults: preserve all existing service credentials and update only shared toggles.
        if (isset($payload['paybox_settings']) && is_array($payload['paybox_settings'])) {
            $pb = $payload['paybox_settings'];
            $services = class_exists('\\UAPM\\PayBox\\UPB_Services') ? \UAPM\PayBox\UPB_Services::all() : array();
            // Per-service values sent in paybox_services are authoritative; shared toggles
            // must not overwrite individual payment modes or enabled states in the same sync.
            if (empty($payload['paybox_services'])) {
                foreach ($services as $sid => $service) {
                    if (($service['service_type'] ?? 'license') !== 'license') continue;
                    $want_fs = !empty($pb['freemius_enabled']);
                    $want_pk = !empty($pb['konvert_enabled']);
                    $service['payment_mode'] = ($want_fs && $want_pk) ? 'both' : ($want_pk ? 'privat' : 'freemius');
                    $service['enabled'] = ($want_fs || $want_pk) ? 1 : 0;
                    $service['privat_konvert_enabled'] = $want_pk ? 1 : 0;
                    $services[$sid] = $service;
                }
                if (class_exists('\\UAPM\\PayBox\\UPB_Services')) update_option('upb_services', $services, false);
            }
            $pb_options = class_exists('\\UAPM\\PayBox\\UPB_Settings') ? \UAPM\PayBox\UPB_Settings::all() : array();
            $pb_options['privat_default_url'] = esc_url_raw($pb['konvert_default_url'] ?? ($pb_options['privat_default_url'] ?? ''));
            $pb_options['privat_default_payee'] = sanitize_text_field($pb['konvert_payee'] ?? ($pb_options['privat_default_payee'] ?? ''));
            $pb_options['default_currency'] = in_array(($pb['default_currency'] ?? 'UAH'), array('UAH', 'USD', 'EUR'), true) ? $pb['default_currency'] : 'UAH';
            update_option('upb_settings', $pb_options, false);
            $applied++;
        }

        // 7. SMS preferences only; the private API token is never accepted from or returned to REST.
        if (isset($payload['sms_settings']) && is_array($payload['sms_settings'])) {
            $sms = $payload['sms_settings'];
            $provider = sanitize_key($sms['provider'] ?? 'turbosms');
            if (!in_array($provider, array('turbosms', 'smsfly'), true)) $provider = 'turbosms';
            $phones = array_slice(array_values(array_filter(array_map(function($phone) {
                return preg_replace('/[^0-9]/', '', (string) $phone);
            }, (array) ($sms['phones'] ?? array())))), 0, 5);
            update_option('uapm_sms_settings', array(
                'enabled' => !empty($sms['enabled']) ? 1 : 0,
                'provider' => $provider,
                'senderName' => sanitize_text_field($sms['senderName'] ?? ''),
                'phones' => $phones,
                'notifyFreemius' => !empty($sms['notifyFreemius']) ? 1 : 0,
                'notifyKonvert' => !empty($sms['notifyKonvert']) ? 1 : 0,
            ), false);
            $applied++;
        }

        // 8. Email templates
        $tpl_table = $wpdb->prefix . 'cmsf_templates';
        if (!empty($payload['email_templates']) && is_array($payload['email_templates']) && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($tpl_table))) === $tpl_table) {
            foreach ($payload['email_templates'] as $tpl) {
                if (!is_array($tpl)) continue;
                $tid = absint($tpl['server_id'] ?? $tpl['id'] ?? 0);
                $name = sanitize_text_field($tpl['name'] ?? '');
                if ($name === '') continue;
                $data = array(
                    'name' => $name,
                    'topic' => sanitize_text_field($tpl['topic'] ?? 'Mobile'),
                    'subject' => sanitize_text_field($tpl['subject'] ?? ''),
                    'body' => wp_kses_post($tpl['body'] ?? ''),
                    'is_html' => !empty($tpl['is_html']) ? 1 : 0,
                    'updated_at' => $now,
                );
                if ($tid > 0) {
                    $wpdb->update($tpl_table, $data, array('id' => $tid));
                    $applied++;
                } else {
                    $data['created_at'] = $now;
                    $wpdb->insert($tpl_table, $data);
                    $applied++;
                }
            }
        }

        $resp = self::mobile_snapshot();
        $resp['applied'] = $applied;
        $resp['conflicts'] = $conflicts;
        return rest_ensure_response($resp);
    }

    public static function mailings_launch($request) {
        global $wpdb;
        $payload = $request->get_json_params();
        $campaigns = isset($payload['campaigns']) && is_array($payload['campaigns']) ? $payload['campaigns'] : array();
        if (!$campaigns) return new WP_Error('uapm_mailing_empty', 'Немає кампаній для запуску.', array('status' => 400));

        $contact_lists = $wpdb->prefix . 'cmsfc_lists';
        $contacts = $wpdb->prefix . 'cmsfc_contacts';
        $site_lists = $wpdb->prefix . 'cmsf_lists';
        $sites = $wpdb->prefix . 'cmsf_sites';
        $blacklist = $wpdb->prefix . 'cmsfc_blacklist';
        $campaign_table = $wpdb->prefix . 'cmsfc_campaigns';
        $recipients = $wpdb->prefix . 'cmsfc_recipients';
        $templates = $wpdb->prefix . 'cmsf_templates';

        foreach (array($campaign_table, $recipients, $templates) as $table) {
            if (!self::mobile_table_exists($table)) return new WP_Error('uapm_mailing_tables', 'Таблиці Web Finder для розсилок недоступні.', array('status' => 503));
        }
        $has_blacklist = self::mobile_table_exists($blacklist);
        $has_contact_lists = self::mobile_table_exists($contact_lists) && self::mobile_table_exists($contacts);
        $has_site_lists = self::mobile_table_exists($site_lists) && self::mobile_table_exists($sites);

        $local_map = get_option('uapm_cmsfc_local_campaign_map', array());
        if (!is_array($local_map)) $local_map = array();
        $source_map = get_option('uapm_cmsfc_campaign_sources', array());
        if (!is_array($source_map)) $source_map = array();
        $errors = get_option('uapm_cmsfc_campaign_errors', array());
        if (!is_array($errors)) $errors = array();

        // Validate offline queue entries before creating any campaigns.
        foreach ($campaigns as $item) {
            if (!is_array($item)) continue;
            $local_id = sanitize_text_field($item['local_id'] ?? '');
            if ($local_id !== '' && !empty($local_map[$local_id])) continue;
            $list_source = sanitize_key($item['list_source'] ?? 'contact_list');
            $list_id = absint($item['list_id'] ?? 0);
            $template_id = absint($item['template_id'] ?? 0);
            if ($list_source === 'site_list') {
                $list = ($has_site_lists && $list_id) ? $wpdb->get_row($wpdb->prepare("SELECT id FROM {$site_lists} WHERE id=%d", $list_id), ARRAY_A) : null;
            } else {
                $list = ($has_contact_lists && $list_id) ? $wpdb->get_row($wpdb->prepare("SELECT id FROM {$contact_lists} WHERE id=%d", $list_id), ARRAY_A) : null;
            }
            $template = function_exists('\\UAPM\\WebFinder\\cmsf_template_get') ? \UAPM\WebFinder\cmsf_template_get($template_id) : null;
            if (!$list || !$template) {
                return new WP_Error('uapm_mailing_invalid', 'Не знайдено список сайтів/контактів або шаблон для однієї з офлайн-розсилок.', array('status' => 400));
            }
        }

        $result = array();
        foreach ($campaigns as $item) {
            if (!is_array($item)) continue;
            $local_id = sanitize_text_field($item['local_id'] ?? '');
            if ($local_id !== '' && !empty($local_map[$local_id])) {
                $existing_id = absint($local_map[$local_id]);
                $result[] = array('id' => $existing_id, 'local_id' => $local_id);
                continue;
            }

            $list_source = sanitize_key($item['list_source'] ?? 'contact_list');
            if ($list_source !== 'site_list') $list_source = 'contact_list';
            $list_id = absint($item['list_id'] ?? 0);
            $template_id = absint($item['template_id'] ?? 0);
            $list_table = $list_source === 'site_list' ? $site_lists : $contact_lists;
            $list = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$list_table} WHERE id=%d", $list_id), ARRAY_A);
            $template = function_exists('\\UAPM\\WebFinder\\cmsf_template_get') ? \UAPM\WebFinder\cmsf_template_get($template_id) : null;
            if (!$list || !$template) continue;

            $list_name = sanitize_text_field($list['name'] ?? '');
            $name = sanitize_text_field($item['name'] ?? '');
            if ($name === '') $name = $list_name . ' — ' . sanitize_text_field($template['name'] ?? 'Розсилка');
            $now = current_time('mysql');
            $inserted = $wpdb->insert($campaign_table, array(
                'list_id' => $list_id, 'template_id' => $template_id, 'name' => $name,
                'status' => 'running', 'sent' => 0, 'failed' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ));
            $campaign_id = (int) $wpdb->insert_id;
            if (!$inserted || !$campaign_id) continue;

            $source_map[$campaign_id] = array('list_source' => $list_source, 'list_id' => $list_id, 'list_name' => $list_name);
            $recipient_rows = array();
            if ($list_source === 'site_list') {
                $site_rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT domain,url,title,email,emails FROM {$sites} WHERE list_id=%d ORDER BY id ASC",
                    $list_id
                ), ARRAY_A);
                $unique = array();
                foreach ((array) $site_rows as $site_row) {
                    $raw_emails = trim((string) ($site_row['emails'] ?? '')) . ',' . trim((string) ($site_row['email'] ?? ''));
                    foreach (preg_split('/[,;\\s]+/', $raw_emails, -1, PREG_SPLIT_NO_EMPTY) as $candidate) {
                        $email = strtolower(sanitize_email($candidate));
                        if (!is_email($email) || isset($unique[$email])) continue;
                        if ($has_blacklist && $wpdb->get_var($wpdb->prepare("SELECT id FROM {$blacklist} WHERE email=%s LIMIT 1", $email))) continue;
                        $unique[$email] = array('email' => $email, 'source_url' => esc_url_raw($site_row['url'] ?? ''));
                    }
                }
                $recipient_rows = array_values($unique);
            } else {
                $recipient_rows = $wpdb->get_results($wpdb->prepare(
                    $has_blacklist
                        ? "SELECT c.email,c.source_url FROM {$contacts} c LEFT JOIN {$blacklist} b ON b.email=c.email WHERE c.list_id=%d AND b.id IS NULL ORDER BY c.id ASC"
                        : "SELECT c.email,c.source_url FROM {$contacts} c WHERE c.list_id=%d ORDER BY c.id ASC",
                    $list_id
                ), ARRAY_A);
            }

            $added = 0;
            foreach ((array) $recipient_rows as $row) {
                $email = strtolower(sanitize_email($row['email'] ?? ''));
                if (!is_email($email)) continue;
                $token = function_exists('\\UAPM\\WebFinder\\cmsf_contact_make_token') ? \UAPM\WebFinder\cmsf_contact_make_token() : wp_generate_password(32, false, false);
                $ok = $wpdb->insert($recipients, array(
                    'campaign_id' => $campaign_id, 'email' => $email, 'token' => $token,
                    'source_url' => esc_url_raw($row['source_url'] ?? ''), 'status' => 'queued', 'created_at' => $now,
                ));
                if ($ok) $added++;
            }

            if ($added < 1) {
                $wpdb->update($campaign_table, array('status' => 'failed', 'updated_at' => $now), array('id' => $campaign_id));
                $errors[$campaign_id] = 'У вибраному списку немає коректних email-адрес поза чорним списком.';
            } else {
                if ($local_id !== '') $local_map[$local_id] = $campaign_id;
                if (!wp_next_scheduled('uapm_cmsfc_cron_step', array($campaign_id))) {
                    wp_schedule_single_event(time() + 3, 'uapm_cmsfc_cron_step', array($campaign_id));
                }
            }
            $result[] = array('id' => $campaign_id, 'local_id' => $local_id, 'list_source' => $list_source, 'total' => $added);
        }

        update_option('uapm_cmsfc_local_campaign_map', $local_map, false);
        update_option('uapm_cmsfc_campaign_sources', $source_map, false);
        update_option('uapm_cmsfc_campaign_errors', $errors, false);
        if (function_exists('spawn_cron')) spawn_cron(time());
        return rest_ensure_response(array('success' => true, 'campaigns' => $result, 'message' => 'Кампанії додано до черги.'));
    }

    public static function mailings_progress($request) {
        global $wpdb;
        $campaign_table = $wpdb->prefix . 'cmsfc_campaigns';
        $lists = $wpdb->prefix . 'cmsfc_lists';
        $recipients = $wpdb->prefix . 'cmsfc_recipients';
        $templates = $wpdb->prefix . 'cmsf_templates';
        if (!self::mobile_table_exists($campaign_table) || !self::mobile_table_exists($recipients)) {
            return rest_ensure_response(array('success' => true, 'campaigns' => array()));
        }
        $has_lists = self::mobile_table_exists($lists);
        $has_templates = self::mobile_table_exists($templates);
        $list_join = $has_lists ? "LEFT JOIN {$lists} l ON l.id=c.list_id" : '';
        $template_join = $has_templates ? "LEFT JOIN {$templates} t ON t.id=c.template_id" : '';
        $list_name = $has_lists ? 'l.name' : "''";
        $template_name = $has_templates ? 't.name' : "''";
        $rows = $wpdb->get_results("SELECT c.*, {$list_name} AS list_name, {$template_name} AS template_name, (SELECT COUNT(*) FROM {$recipients} r WHERE r.campaign_id=c.id) AS total FROM {$campaign_table} c {$list_join} {$template_join} ORDER BY c.id DESC LIMIT 50", ARRAY_A);
        $errors = get_option('uapm_cmsfc_campaign_errors', array());
        $out = array();
        $source_map = get_option('uapm_cmsfc_campaign_sources', array());
        if (!is_array($source_map)) $source_map = array();
        $site_lists = $wpdb->prefix . 'cmsf_lists';
        foreach ((array) $rows as $row) {
            $campaign_id = (int) $row['id'];
            $source_info = isset($source_map[$campaign_id]) && is_array($source_map[$campaign_id]) ? $source_map[$campaign_id] : array();
            $list_source = sanitize_key($source_info['list_source'] ?? 'contact_list');
            $list_name = (string) ($row['list_name'] ?? '');
            if ($list_source === 'site_list' && self::mobile_table_exists($site_lists)) {
                $site_list_name = $wpdb->get_var($wpdb->prepare("SELECT name FROM {$site_lists} WHERE id=%d", (int) $row['list_id']));
                if ($site_list_name !== null) $list_name = (string) $site_list_name;
            }
            $status = (string) ($row['status'] ?? 'queued');
            if ($status === 'done') $status = 'completed';
            if ($status === 'paused') $status = 'running';
            $out[] = array(
                'id' => $campaign_id, 'name' => (string) $row['name'],
                'list_id' => (int) $row['list_id'], 'list_source' => $list_source, 'list_name' => $list_name,
                'template_id' => (int) $row['template_id'], 'template_name' => (string) ($row['template_name'] ?? ''),
                'status' => $status, 'total' => (int) ($row['total'] ?? 0),
                'sent' => (int) ($row['sent'] ?? 0), 'failed' => (int) ($row['failed'] ?? 0),
                'error_message' => (string) ($errors[$campaign_id] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''), 'updated_at' => (string) ($row['updated_at'] ?? ''),
            );
        }
        return rest_ensure_response(array('success' => true, 'campaigns' => $out));
    }

    public static function render_mailings_admin_progress() {
        if (!is_admin() || !current_user_can('uapm_manage_projects') || !in_array(sanitize_key($_GET['page'] ?? ''), array('uapm-finder-contacts', 'uapm-mailings'), true)) return;
        $endpoint = esc_url_raw(rest_url(self::NAMESPACE . '/mailings/progress'));
        $nonce = wp_create_nonce('wp_rest');
        ?>
        <div class="wrap" id="uapm-mobile-mailings-progress" style="margin-top:24px">
            <h2>Стан мобільних email-розсилок</h2>
            <p class="description">Прогрес оновлюється автоматично кожні 5 секунд, поки є активні кампанії.</p>
            <table class="widefat striped">
                <thead><tr><th>Статус</th><th>Назва розсилки</th><th>Дата запуску</th><th>Список</th><th>Шаблон</th><th>Прогрес</th></tr></thead>
                <tbody id="uapm-mobile-mailings-rows"><tr><td colspan="6">Завантаження…</td></tr></tbody>
            </table>
        </div>
        <style>
            #uapm-mobile-mailings-progress .uapm-dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:7px;vertical-align:middle}
            #uapm-mobile-mailings-progress .uapm-dot--running,#uapm-mobile-mailings-progress .uapm-dot--queued{background:#eab308;animation:uapmMailPulse 1.2s infinite}
            #uapm-mobile-mailings-progress .uapm-dot--completed{background:#16a34a}
            #uapm-mobile-mailings-progress .uapm-dot--failed{background:#dc2626}
            @keyframes uapmMailPulse{50%{opacity:.3}}
            #uapm-mobile-mailings-progress .uapm-progress{height:8px;background:#e5e7eb;border-radius:8px;overflow:hidden;min-width:110px}
            #uapm-mobile-mailings-progress .uapm-progress span{display:block;height:100%;background:#16a34a}
        </style>
        <script>
        (function(){
            const box=document.getElementById('uapm-mobile-mailings-progress');
            if(!box)return;
            const body=document.getElementById('uapm-mobile-mailings-rows');
            const url=<?php echo wp_json_encode($endpoint); ?>;
            const nonce=<?php echo wp_json_encode($nonce); ?>;
            let timer=null;
            function cell(tr,value){const td=document.createElement('td');td.textContent=value||'—';tr.appendChild(td);return td;}
            async function refresh(){
                try{
                    const response=await fetch(url,{headers:{'X-WP-Nonce':nonce,'Accept':'application/json'},credentials:'same-origin'});
                    if(!response.ok)throw new Error('HTTP '+response.status);
                    const data=await response.json();
                    const campaigns=Array.isArray(data.campaigns)?data.campaigns:[];
                    body.replaceChildren();
                    if(!campaigns.length){const tr=document.createElement('tr');cell(tr,'Кампаній поки немає.');tr.firstChild.colSpan=6;body.appendChild(tr);}
                    let active=false;
                    campaigns.forEach(c=>{
                        const tr=document.createElement('tr');
                        const status=String(c.status||'queued');
                        if(status==='running'||status==='queued')active=true;
                        const statusCell=document.createElement('td');
                        const dot=document.createElement('span');dot.className='uapm-dot uapm-dot--'+status;statusCell.appendChild(dot);
                        statusCell.appendChild(document.createTextNode(status==='completed'?'Завершено':status==='failed'?'Помилка':status==='running'?'Виконується':'У черзі'));
                        tr.appendChild(statusCell);
                        cell(tr,c.name);
                        cell(tr,c.created_at);
                        cell(tr,c.list_name);
                        cell(tr,c.template_name);
                        const progress=document.createElement('td');
                        const total=Math.max(0,Number(c.total||0)),sent=Math.max(0,Number(c.sent||0)),failed=Math.max(0,Number(c.failed||0));
                        const percent=total?Math.min(100,Math.round((sent+failed)*100/total)):0;
                        const bar=document.createElement('div');bar.className='uapm-progress';
                        const fill=document.createElement('span');fill.style.width=percent+'%';bar.appendChild(fill);
                        progress.appendChild(bar);
                        const label=document.createElement('small');label.textContent=sent+' / '+total+' надіслано · помилок: '+failed;progress.appendChild(label);
                        if(c.error_message){const error=document.createElement('div');error.textContent=String(c.error_message);error.style.color='#b91c1c';progress.appendChild(error);}
                        tr.appendChild(progress);body.appendChild(tr);
                    });
                    if(active&&!timer)timer=window.setInterval(refresh,5000);
                    if(!active&&timer){window.clearInterval(timer);timer=null;}
                }catch(e){
                    if(!body.children.length){const tr=document.createElement('tr');cell(tr,'Не вдалося отримати стан розсилок.');tr.firstChild.colSpan=6;body.appendChild(tr);}
                }
            }
            refresh();
        })();
        </script>
        <?php
    }

    public static function process_mailing_cron($campaign_id) {
        global $wpdb;
        $campaign_id = absint($campaign_id);
        $campaign_table = $wpdb->prefix . 'cmsfc_campaigns';
        $recipients_table = $wpdb->prefix . 'cmsfc_recipients';
        if (!$campaign_id || !self::mobile_table_exists($campaign_table) || !self::mobile_table_exists($recipients_table)) return;

        $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$campaign_table} WHERE id=%d", $campaign_id), ARRAY_A);
        if (!$campaign || in_array((string) $campaign['status'], array('done', 'failed', 'cancelled'), true)) return;
        if (!function_exists('\\UAPM\\WebFinder\\cmsf_template_get') || !function_exists('\\UAPM\\WebFinder\\cmsf_render') || !function_exists('\\UAPM\\WebFinder\\cmsf_mail_headers')) return;
        $template = \UAPM\WebFinder\cmsf_template_get((int) $campaign['template_id']);
        if (!$template) {
            $wpdb->update($campaign_table, array('status' => 'failed', 'updated_at' => current_time('mysql')), array('id' => $campaign_id));
            $errors = get_option('uapm_cmsfc_campaign_errors', array());
            $errors[$campaign_id] = 'Шаблон розсилки не знайдено.';
            update_option('uapm_cmsfc_campaign_errors', $errors, false);
            return;
        }

        @set_time_limit(60);
        $stale_before = date('Y-m-d H:i:s', strtotime('-15 minutes', current_time('timestamp')));
        $wpdb->query($wpdb->prepare(
            "UPDATE {$recipients_table} SET status='queued', sent_at=NULL WHERE campaign_id=%d AND status='sending' AND sent_at < %s",
            $campaign_id,
            $stale_before
        ));
        $batch = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$recipients_table} WHERE campaign_id=%d AND status='queued' ORDER BY id ASC LIMIT 20",
            $campaign_id
        ), ARRAY_A);
        $sent = (int) ($campaign['sent'] ?? 0);
        $failed = (int) ($campaign['failed'] ?? 0);

        foreach ((array) $batch as $recipient) {
            $email = sanitize_email($recipient['email'] ?? '');
            if (!is_email($email) || (function_exists('\\UAPM\\WebFinder\\cmsf_contact_is_blocked') && \UAPM\WebFinder\cmsf_contact_is_blocked($email))) {
                $wpdb->update($recipients_table, array('status' => 'blocked', 'error' => 'Адреса заблокована або некоректна'), array('id' => (int) $recipient['id']));
                $failed++;
                continue;
            }

            if (function_exists('\\UAPM\\WebFinder\\cmsf_rate_limit_check')) {
                $limit = \UAPM\WebFinder\cmsf_rate_limit_check();
                if (is_wp_error($limit)) {
                    $code = $limit->get_error_code();
                    $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
                    $usage = get_option('uapm_mail_rate_usage', array());
                    if (!is_array($usage)) $usage = array();
                    $delay = 60;
                    if ($code === 'uapm_mail_day_limit' || $code === 'rate_limit_day') {
                        $delay = max(60, strtotime('tomorrow', current_time('timestamp')) - current_time('timestamp'));
                    } elseif ($code === 'uapm_mail_hour_limit' || $code === 'rate_limit_hour') {
                        $delay = max(60, 3600 - ((int) wp_date('i') * 60 + (int) wp_date('s')));
                    } elseif ($code === 'uapm_mail_interval') {
                        $interval = min(3600, max(10, absint($settings['mail_interval_seconds'] ?? 60)));
                        $last_sent = absint($usage['last_sent'] ?? 0);
                        $delay = max(10, $interval - max(0, time() - $last_sent));
                    }
                    if (!wp_next_scheduled('uapm_cmsfc_cron_step', array($campaign_id))) {
                        wp_schedule_single_event(time() + min(86400, max(10, $delay)), 'uapm_cmsfc_cron_step', array($campaign_id));
                    }
                    $wpdb->update($campaign_table, array('sent' => $sent, 'failed' => $failed, 'status' => 'running', 'updated_at' => current_time('mysql')), array('id' => $campaign_id));
                    if (function_exists('spawn_cron')) spawn_cron(time());
                    return;
                }
            }

            $claimed = $wpdb->update($recipients_table, array('status' => 'sending', 'sent_at' => current_time('mysql')), array('id' => (int) $recipient['id'], 'status' => 'queued'));
            if (1 !== (int) $claimed) continue;

            $source_url = (string) ($recipient['source_url'] ?? '');
            $site = array(
                'url' => $source_url, 'domain' => (string) wp_parse_url($source_url, PHP_URL_HOST),
                'title' => '', 'cms' => '', 'version' => '', 'latest' => '', 'email' => $email,
            );
            $campaign_sources = get_option('uapm_cmsfc_campaign_sources', array());
            $campaign_source = isset($campaign_sources[$campaign_id]) && is_array($campaign_sources[$campaign_id]) ? $campaign_sources[$campaign_id] : array();
            if (($campaign_source['list_source'] ?? '') === 'site_list') {
                $sites_table = $wpdb->prefix . 'cmsf_sites';
                if (self::mobile_table_exists($sites_table)) {
                    $site_domain = (string) ($site['domain'] ?? '');
                    $site_row = $wpdb->get_row($wpdb->prepare(
                        "SELECT domain,url,title,cms,version,latest FROM {$sites_table} WHERE list_id=%d AND domain=%s ORDER BY id ASC LIMIT 1",
                        absint($campaign_source['list_id'] ?? 0), $site_domain
                    ), ARRAY_A);
                    if ($site_row) {
                        $site['domain'] = (string) ($site_row['domain'] ?? $site['domain']);
                        $site['url'] = (string) ($site_row['url'] ?? $source_url);
                        $site['title'] = (string) ($site_row['title'] ?? '');
                        $site['cms'] = (string) ($site_row['cms'] ?? '');
                        $site['version'] = (string) ($site_row['version'] ?? '');
                        $site['latest'] = (string) ($site_row['latest'] ?? '');
                    }
                }
            }
            $subject = preg_replace('/[\r\n]+/', ' ', \UAPM\WebFinder\cmsf_render((string) ($template['subject'] ?? ''), $site));
            $body = \UAPM\WebFinder\cmsf_render((string) ($template['body'] ?? ''), $site, !empty($template['is_html']));
            $token = (string) ($recipient['token'] ?? '');
            $unsubscribe = function_exists('\\UAPM\\WebFinder\\cmsf_contact_unsubscribe_url') ? \UAPM\WebFinder\cmsf_contact_unsubscribe_url($token) : '';
            if ($unsubscribe !== '') {
                if (!empty($template['is_html'])) {
                    $body .= '<p style="font-size:12px;color:#777;margin-top:25px"><a href="' . esc_url($unsubscribe) . '">Відписатися від розсилки</a></p>';
                } else {
                    $body .= "\n\nВідписатися від розсилки:\n" . $unsubscribe;
                }
            }

            $GLOBALS['cmsfc_last_mail_error'] = '';
            $error_callback = function($wp_error) {
                if (is_wp_error($wp_error)) $GLOBALS['cmsfc_last_mail_error'] = $wp_error->get_error_message();
            };
            add_action('wp_mail_failed', $error_callback);
            $ok = (bool) wp_mail($email, $subject, $body, \UAPM\WebFinder\cmsf_mail_headers(!empty($template['is_html'])));
            remove_action('wp_mail_failed', $error_callback);
            if ($ok && function_exists('\\UAPM\\WebFinder\\cmsf_rate_limit_record')) \UAPM\WebFinder\cmsf_rate_limit_record(1);

            $wpdb->update($recipients_table, array(
                'status' => $ok ? 'sent' : 'failed',
                'error' => $ok ? '' : substr((string) ($GLOBALS['cmsfc_last_mail_error'] ?: 'Помилка wp_mail'), 0, 250),
                'sent_at' => current_time('mysql'),
            ), array('id' => (int) $recipient['id']));
            if ($ok) $sent++; else $failed++;
        }

        $pending = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$recipients_table} WHERE campaign_id=%d AND status IN ('queued','sending')",
            $campaign_id
        ));
        $done = $pending < 1;
        $wpdb->update($campaign_table, array(
            'sent' => $sent, 'failed' => $failed,
            'status' => $done ? 'done' : 'running',
            'updated_at' => current_time('mysql'),
        ), array('id' => $campaign_id));

        if (!$done && !wp_next_scheduled('uapm_cmsfc_cron_step', array($campaign_id))) {
            wp_schedule_single_event(time() + 20, 'uapm_cmsfc_cron_step', array($campaign_id));
            if (function_exists('spawn_cron')) spawn_cron(time());
        }
    }

    public static function status() {
        return rest_ensure_response(array(
            'success' => true,
            'name' => 'UA Project Manager',
            'version' => defined('UAPM_VERSION') ? UAPM_VERSION : '',
            'api_version' => '1.0',
            'namespace' => self::NAMESPACE,
            'timestamp' => current_time('mysql'),
        ));
    }

    public static function projects($request) {
        if (!class_exists('UAPM_Projects')) {
            return new WP_Error(
                'uapm_projects_unavailable',
                'Модуль проєктів недоступний.',
                array('status' => 503)
            );
        }

        $items = UAPM_Projects::get_all(array(
            'status' => 'active',
            'limit' => 100,
            'offset' => 0,
            'orderby' => 'name',
            'order' => 'ASC',
        ));

        $result = array();

        foreach ((array) $items as $item) {
            $result[] = self::public_project_data($item);
        }

        return rest_ensure_response(array(
            'success' => true,
            'count' => count($result),
            'projects' => $result,
        ));
    }

    public static function project($request) {
        if (!class_exists('UAPM_Projects')) {
            return new WP_Error(
                'uapm_projects_unavailable',
                'Модуль проєктів недоступний.',
                array('status' => 503)
            );
        }

        $slug = sanitize_title($request->get_param('slug'));
        $project = UAPM_Projects::get_by_slug($slug);

        if (!$project || $project->status !== 'active') {
            return new WP_Error(
                'uapm_project_not_found',
                'Активний проєкт не знайдено.',
                array('status' => 404)
            );
        }

        return rest_ensure_response(array(
            'success' => true,
            'project' => self::public_project_data($project),
        ));
    }

    private static function public_project_data($project) {
        $project_id = absint($project->id);
        $plans = array();
        if (class_exists('UAPM_Projects') && method_exists('UAPM_Projects', 'get_plans')) {
            foreach ((array) UAPM_Projects::get_plans($project_id, true) as $plan) {
                $plans[] = array(
                    'type' => sanitize_key((string) ($plan->plan_type ?? '')),
                    'name' => sanitize_text_field((string) ($plan->name ?? '')),
                    'description' => sanitize_textarea_field((string) ($plan->description ?? '')),
                    'price' => (float) ($plan->price ?? 0),
                    'currency' => strtoupper(sanitize_text_field((string) ($plan->currency ?? 'UAH'))),
                    'features' => json_decode((string) ($plan->features ?? ''), true) ?: array(),
                    'limits' => json_decode((string) ($plan->limits_data ?? ''), true) ?: array(),
                );
            }
        }

        $product_page_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        $product_page_url = (string) UAPM_Projects::get_meta($project_id, 'product_page_url', '');
        if ($product_page_url === '' && $product_page_id) { $product_page_url = get_permalink($product_page_id); }

        return array(
            'id' => $project_id,
            'name' => sanitize_text_field($project->name),
            'slug' => sanitize_title($project->slug),
            'description' => isset($project->description) ? sanitize_textarea_field($project->description) : '',
            'promo_short' => sanitize_textarea_field((string) UAPM_Projects::get_meta($project_id, 'promo_short', '')),
            'product_description' => wp_kses_post((string) UAPM_Projects::get_meta($project_id, 'product_description', '')),
            'free_benefits' => sanitize_textarea_field((string) UAPM_Projects::get_meta($project_id, 'free_benefits', UAPM_Projects::get_meta($project_id, 'free_description', ''))),
            'pro_benefits' => sanitize_textarea_field((string) UAPM_Projects::get_meta($project_id, 'pro_benefits', '')),
            'plans' => $plans,
            'product_page_url' => $product_page_url ? esc_url_raw($product_page_url) : '',
            'type' => isset($project->project_type) ? sanitize_key($project->project_type) : '',
            'version' => isset($project->version) ? sanitize_text_field($project->version) : '',
            'status' => sanitize_key($project->status),
            'author' => isset($project->author) ? sanitize_text_field($project->author) : '',
            'website' => isset($project->website_url) ? esc_url_raw($project->website_url) : '',
            'documentation_url' => isset($project->documentation_url) ? esc_url_raw($project->documentation_url) : '',
        );
    }

    /**
     * Translate UA Multilang content through the central UAPM OpenAI key.
     * Access is limited to domains with an active UA Multilang PayBox license.
     */
    public static function translate_ua_multilang($request) {
        if (!class_exists('UAPM_Projects') || !class_exists('UAPM_Settings')
            || !class_exists('\\UAPM\\PayBox\\UPB_Services')
            || !class_exists('\\UAPM\\PayBox\\UPB_Freemius')) {
            return new WP_Error('uapm_multilang_unavailable', 'Центральний сервіс перекладу тимчасово недоступний.', array('status' => 503));
        }

        $project = UAPM_Projects::get_by_slug('ua-multilang');
        if (!$project || sanitize_key((string) $project->status) !== 'active') {
            return new WP_Error('uapm_multilang_project', 'Проєкт UA Multilang неактивний або не знайдений.', array('status' => 404));
        }

        $domain_input = sanitize_text_field((string) $request->get_param('domain'));
        $domain = \\UAPM\\PayBox\\UPB_Freemius::normalize_domain($domain_input);
        if (!$domain || $domain !== strtolower($domain_input)) {
            return new WP_Error('uapm_multilang_domain', 'Не вказано коректний домен сайту.', array('status' => 400));
        }

        $service = \\UAPM\\PayBox\\UPB_Services::by_slug('ua-multilang');
        if (!is_array($service) || empty($service['id']) || empty($service['enabled'])) {
            return new WP_Error('uapm_multilang_service', 'Послугу UA Multilang вимкнено або не знайдено в Pay Box.', array('status' => 403));
        }

        $license = \\UAPM\\PayBox\\UPB_Freemius::get_domain_license((int) $service['id'], $domain);
        if (!$license) {
            return new WP_Error('uapm_multilang_license', 'Для цього домену немає активної ліцензії UA Multilang PRO.', array('status' => 403));
        }

        $title = sanitize_text_field((string) $request->get_param('title'));
        $excerpt = sanitize_textarea_field((string) $request->get_param('excerpt'));
        $content = wp_kses_post((string) $request->get_param('content'));
        if ($title === '' || $content === '') {
            return new WP_Error('uapm_multilang_empty', 'Немає вмісту для перекладу.', array('status' => 400));
        }
        if (strlen($title . $excerpt . $content) > 50000) {
            return new WP_Error('uapm_multilang_too_large', 'Обсяг вмісту для одного перекладу перевищує 50 000 символів.', array('status' => 413));
        }

        $rate_key = 'uapm_multilang_translate_' . hash('sha256', $domain . '|' . gmdate('Y-m-d'));
        $used = absint(get_transient($rate_key));
        if ($used >= 250) {
            return new WP_Error('uapm_multilang_rate_limit', 'Досягнуто денний ліміт AI-перекладів для цього домену. Спробуйте завтра.', array('status' => 429));
        }
        set_transient($rate_key, $used + 1, DAY_IN_SECONDS);

        $api_key = UAPM_Settings::get_openai_key();
        if (is_wp_error($api_key) || trim((string) $api_key) === '') {
            return new WP_Error('uapm_multilang_ai_key', 'У центральних налаштуваннях UA Project Manager не налаштований OpenAI API key.', array('status' => 503));
        }
        $settings = UAPM_Settings::get_all();
        $model = !empty($settings['openai_model']) ? sanitize_text_field($settings['openai_model']) : 'gpt-4o-mini';
        $payload = array(
            'model' => $model,
            'response_format' => array('type' => 'json_object'),
            'messages' => array(
                array('role' => 'system', 'content' => 'Translate the supplied Ukrainian WordPress content into natural English. Preserve HTML structure, shortcodes and links. Return JSON with exactly title, excerpt, content string properties. Do not add commentary.'),
                array('role' => 'user', 'content' => wp_json_encode(array('title' => $title, 'excerpt' => $excerpt, 'content' => $content), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            ),
        );
        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
            'timeout' => 100,
            'redirection' => 0,
            'headers' => array(
                'Authorization' => 'Bearer ' . trim((string) $api_key),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ),
            'body' => wp_json_encode($payload),
        ));
        if (is_wp_error($response)) {
            return new WP_Error('uapm_multilang_ai_http', 'Не вдалося з’єднатися з OpenAI: ' . sanitize_text_field($response->get_error_message()), array('status' => 502));
        }
        $http_code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        $message = $body['choices'][0]['message']['content'] ?? '';
        $translation = is_string($message) ? json_decode($message, true) : null;
        if ($http_code < 200 || $http_code >= 300 || !is_array($translation)
            || empty($translation['title']) || empty($translation['content'])) {
            $error = !empty($body['error']['message']) ? sanitize_text_field($body['error']['message']) : 'OpenAI повернув некоректну відповідь.';
            return new WP_Error('uapm_multilang_ai_response', $error, array('status' => 502));
        }

        return rest_ensure_response(array(
            'success' => true,
            'translation' => array(
                'title' => sanitize_text_field($translation['title']),
                'excerpt' => sanitize_textarea_field($translation['excerpt'] ?? ''),
                'content' => wp_kses_post($translation['content']),
            ),
        ));
    }

    /**
     * Check activation state for an authorized integration.
     *
     * Required header:
     * X-UAPM-Token: integration access token
     *
     * Required parameters:
     * project_id, target, type
     */
    public static function activation_status($request) {

        if (!class_exists('UAPM_Integrations')) {
            return new WP_Error(
                'uapm_integrations_unavailable',
                'Модуль інтеграцій недоступний.',
                array('status' => 503)
            );
        }

        if (!class_exists('UAPM_Payments')) {
            return new WP_Error(
                'uapm_payments_unavailable',
                'Модуль платежів недоступний.',
                array('status' => 503)
            );
        }

        /*
         * Перевіряємо токен інтеграції.
         * Без нього перевірка PRO недоступна.
         */
        $integration = UAPM_Integrations::authenticate($request);

        if (is_wp_error($integration)) {
            return $integration;
        }

        $project_id = absint($request->get_param('project_id'));
        $target = trim((string) $request->get_param('target'));
        $type = sanitize_key($request->get_param('type'));

        if (!$project_id) {
            return new WP_Error(
                'uapm_invalid_project_id',
                'Не вказано ID проєкту.',
                array('status' => 400)
            );
        }

        if (!$target) {
            return new WP_Error(
                'uapm_missing_target',
                'Не вказано домен або email.',
                array('status' => 400)
            );
        }

        if (!in_array($type, array('domain', 'email'), true)) {
            return new WP_Error(
                'uapm_invalid_activation_type',
                'Тип активації має бути domain або email.',
                array('status' => 400)
            );
        }

        /*
         * Перевіряємо існування проєкту.
         */
        if (!class_exists('UAPM_Projects')) {
            return new WP_Error(
                'uapm_projects_unavailable',
                'Модуль проєктів недоступний.',
                array('status' => 503)
            );
        }

        $project = UAPM_Projects::get($project_id);

        if (!$project || $project->status !== 'active') {
            return new WP_Error(
                'uapm_project_not_found',
                'Активний проєкт не знайдено.',
                array('status' => 404)
            );
        }

        /*
         * Нормалізація цілі активації.
         */
        if ($type === 'email') {
            $target = sanitize_email($target);

            if (!is_email($target)) {
                return new WP_Error(
                    'uapm_invalid_email',
                    'Вкажіть коректну електронну адресу.',
                    array('status' => 400)
                );
            }

            $target = strtolower($target);
        }

        if ($type === 'domain') {
            $target = self::normalize_domain($target);

            if (!$target) {
                return new WP_Error(
                    'uapm_invalid_domain',
                    'Вкажіть коректний домен.',
                    array('status' => 400)
                );
            }
        }

        /*
         * Важливо: Payments очікує три аргументи:
         * project_id, target, type.
         */
        $result = UAPM_Payments::get_activation_status(
            $project_id,
            $target,
            $type
        );

        if (is_wp_error($result)) {
            return $result;
        }

        /*
         * Не повертаємо назовні суму платежу,
         * отримані кошти, номер платежу або інші
         * фінансові дані клієнта.
         */
        return rest_ensure_response(array(
            'success' => true,
            'project_id' => $project_id,
            'project_slug' => sanitize_title($project->slug),
            'target_type' => $type,
            'activation' => array(
                'active' => !empty($result['active']),
                'confirmed' => !empty($result['confirmed']),
                'status' => isset($result['status'])
                    ? sanitize_key($result['status'])
                    : 'unknown',
            ),
            'checked_at' => current_time('mysql'),
        ));
    }

    private static function normalize_domain($value) {
        $value = trim((string) $value);

        if (!$value) {
            return '';
        }

        if (strpos($value, '://') === false) {
            $value = 'https://' . $value;
        }

        $host = wp_parse_url($value, PHP_URL_HOST);

        if (!$host) {
            return '';
        }

        $host = strtolower(trim($host, '.'));

        if (!preg_match(
            '/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/',
            $host
        )) {
            return '';
        }

        return $host;
    }
}

UAPM_REST_API::init();
