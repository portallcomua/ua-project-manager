<?php
/**
 * UA Project Manager — Cloud Agent foundation.
 *
 * @package UA_Project_Manager
 */

if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_Cloud_Agent {
    const OPTION = 'uapm_cloud_agent_settings';
    const TABLE = 'uapm_cloud_agent_tasks';
    const REST_NS = 'uapm-cloud-agent/v1';

    public static function init() {
        if (get_option('uapm_cloud_agent_schema') !== '1') {
            self::install_schema();
            update_option('uapm_cloud_agent_schema', '1', false);
        }
        add_action('admin_menu', array(__CLASS__, 'admin_menu'), 40);
        add_action('admin_post_uapm_cloud_agent_save', array(__CLASS__, 'save_settings'));
        add_action('admin_post_uapm_cloud_agent_generate_token', array(__CLASS__, 'generate_token'));
        add_action('admin_post_uapm_cloud_agent_add_site', array(__CLASS__, 'add_site'));
        add_action('admin_post_uapm_cloud_agent_remove_site', array(__CLASS__, 'remove_site'));
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action('uapm_cloud_agent_process', array(__CLASS__, 'process_queue'));
        add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
        add_action('init', array(__CLASS__, 'schedule'));
    }

    public static function install_schema() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            task text NOT NULL,
            target varchar(500) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            result longtext NULL,
            error text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY status_created (status, created_at)
        ) {$charset};");
    }

    public static function cron_schedules($schedules) {
        $schedules['uapm_agent_five_minutes'] = array(
            'interval' => 300,
            'display' => __('Every five minutes (UA Cloud Agent)', 'ua-project-manager'),
        );
        return $schedules;
    }

    public static function schedule() {
        if (!wp_next_scheduled('uapm_cloud_agent_process')) {
            wp_schedule_event(time() + 120, 'uapm_agent_five_minutes', 'uapm_cloud_agent_process');
        }
    }

    private static function settings() {
        $settings = get_option(self::OPTION, array());
        return is_array($settings) ? $settings : array();
    }

    public static function admin_menu() {
        add_submenu_page(
            'uapm',
            __('UA Cloud Agent', 'ua-project-manager'),
            __('UA Cloud Agent', 'ua-project-manager'),
            'manage_options',
            'uapm-cloud-agent',
            array(__CLASS__, 'render_page')
        );
    }

    public static function render_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Недостатньо прав доступу.', 'ua-project-manager'));
        }
        $settings = self::settings();
        $sites = isset($settings['sites']) && is_array($settings['sites']) ? $settings['sites'] : array();
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $tasks = $wpdb->get_results("SELECT id, task, target, status, created_at, error FROM {$table} ORDER BY id DESC LIMIT 30");
        ?>
        <div class="wrap uapm-wrap">
            <h1>UA Cloud Agent</h1>
            <p>Центральний захищений шлюз для завдань, черги та підключених WordPress-сайтів.</p>
            <?php if (!empty($_GET['token_created'])) : ?>
                <div class="notice notice-warning"><p><strong>Новий ключ доступу:</strong> <code><?php echo esc_html(get_transient('uapm_cloud_agent_new_token_' . get_current_user_id())); ?></code><br>Скопіюй його зараз. Повторно ключ не показуватиметься.</p></div>
            <?php endif; ?>
            <?php if (!empty($_GET['saved'])) : ?><div class="notice notice-success"><p>Налаштування збережено.</p></div><?php endif; ?>
            <div class="uapm-panel" style="max-width:1000px;padding:20px;margin:18px 0">
                <h2>Захищений доступ</h2>
                <p>Ключ використовується зовнішнім клієнтом для передавання завдань. У базі зберігається лише його хеш.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('uapm_cloud_agent_generate_token'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_generate_token">
                    <?php submit_button('Створити / перевипустити ключ', 'secondary', 'submit', false); ?>
                </form>
                <p><strong>REST endpoint:</strong> <code><?php echo esc_html(rest_url(self::REST_NS . '/tasks')); ?></code></p>
            </div>
            <div class="uapm-panel" style="max-width:1000px;padding:20px;margin:18px 0">
                <h2>Підключені сайти</h2>
                <p>На цьому етапі додаємо адресу сайту. Для приватних операцій кожен віддалений WordPress потребуватиме окремого відкликаного за потреби Application Password або спеціального конектора.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('uapm_cloud_agent_add_site'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_add_site">
                    <input type="url" name="site_url" placeholder="https://example.com" required class="regular-text">
                    <input type="text" name="site_label" placeholder="Назва сайту" class="regular-text">
                    <?php submit_button('Додати сайт', 'secondary', 'submit', false); ?>
                </form>
                <?php if ($sites) : ?><ul><?php foreach ($sites as $site_id => $site) : ?>
                    <li><strong><?php echo esc_html($site['label']); ?></strong> — <a href="<?php echo esc_url($site['url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($site['url']); ?></a>
                    <form style="display:inline" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php wp_nonce_field('uapm_cloud_agent_remove_site'); ?>
                        <input type="hidden" name="action" value="uapm_cloud_agent_remove_site"><input type="hidden" name="site_id" value="<?php echo esc_attr($site_id); ?>">
                        <button class="button-link-delete" type="submit">Видалити</button>
                    </form></li>
                <?php endforeach; ?></ul><?php else : ?><p>Поки немає підключених сайтів.</p><?php endif; ?>
            </div>
            <div class="uapm-panel" style="max-width:1000px;padding:20px;margin:18px 0">
                <h2>Останні завдання</h2>
                <?php if ($tasks) : ?><table class="widefat striped"><thead><tr><th>ID</th><th>Завдання</th><th>Сайт</th><th>Статус</th><th>Створено</th></tr></thead><tbody>
                <?php foreach ($tasks as $task) : ?><tr><td><?php echo (int) $task->id; ?></td><td><?php echo esc_html(wp_trim_words($task->task, 18)); ?></td><td><?php echo esc_html($task->target); ?></td><td><?php echo esc_html($task->status); ?></td><td><?php echo esc_html($task->created_at); ?></td></tr><?php endforeach; ?>
                </tbody></table><?php else : ?><p>Черга поки порожня.</p><?php endif; ?>
            </div>
            <p><em>Початковий етап: шлюз, реєстр сайтів і журнал завдань. Виконання довільних команд та підключення AI-провайдера не активовані, доки не буде налаштовано безпечні дозволи.</em></p>
        </div>
        <?php
    }

    public static function generate_token() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_generate_token');
        $token = bin2hex(random_bytes(32));
        $settings = self::settings();
        $settings['token_hash'] = hash_hmac('sha256', $token, wp_salt('auth'));
        update_option(self::OPTION, $settings, false);
        set_transient('uapm_cloud_agent_new_token_' . get_current_user_id(), $token, 300);
        wp_safe_redirect(add_query_arg('token_created', '1', admin_url('admin.php?page=uapm-cloud-agent')));
        exit;
    }

    public static function add_site() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_add_site');
        $url = esc_url_raw(wp_unslash($_POST['site_url'] ?? ''));
        $parts = wp_parse_url($url);
        if (!$url || empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https' || empty($parts['host'])) {
            wp_die('Дозволені лише коректні HTTPS-адреси сайтів.', 400);
        }
        $settings = self::settings();
        $sites = isset($settings['sites']) && is_array($settings['sites']) ? $settings['sites'] : array();
        $id = substr(hash('sha256', untrailingslashit($url)), 0, 16);
        $sites[$id] = array(
            'url' => untrailingslashit($url),
            'label' => sanitize_text_field(wp_unslash($_POST['site_label'] ?? '')) ?: (string) $parts['host'],
            'added_at' => current_time('mysql'),
        );
        $settings['sites'] = $sites;
        update_option(self::OPTION, $settings, false);
        wp_safe_redirect(add_query_arg('saved', '1', admin_url('admin.php?page=uapm-cloud-agent')));
        exit;
    }

    public static function remove_site() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_remove_site');
        $settings = self::settings();
        $id = sanitize_key(wp_unslash($_POST['site_id'] ?? ''));
        if (isset($settings['sites'][$id])) {
            unset($settings['sites'][$id]);
            update_option(self::OPTION, $settings, false);
        }
        wp_safe_redirect(add_query_arg('saved', '1', admin_url('admin.php?page=uapm-cloud-agent')));
        exit;
    }

    public static function register_routes() {
        register_rest_route(self::REST_NS, '/tasks', array(
            array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_create_task'), 'permission_callback' => array(__CLASS__, 'rest_auth')),
            array('methods' => 'GET', 'callback' => array(__CLASS__, 'rest_list_tasks'), 'permission_callback' => array(__CLASS__, 'rest_auth')),
        ));
        register_rest_route(self::REST_NS, '/tasks/(?P<id>\d+)', array(
            'methods' => 'GET', 'callback' => array(__CLASS__, 'rest_get_task'), 'permission_callback' => array(__CLASS__, 'rest_auth'),
        ));
        register_rest_route(self::REST_NS, '/health', array(
            'methods' => 'GET', 'callback' => function () { return rest_ensure_response(array('ok' => true, 'module' => 'UA Cloud Agent')); },
            'permission_callback' => '__return_true',
        ));
    }

    public static function rest_auth($request) {
        $settings = self::settings();
        $stored = isset($settings['token_hash']) ? (string) $settings['token_hash'] : '';
        $header = (string) $request->get_header('authorization');
        if (!$stored || !preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) { return new WP_Error('uapm_agent_unauthorized', 'Unauthorized', array('status' => 401)); }
        $given = hash_hmac('sha256', trim($matches[1]), wp_salt('auth'));
        return hash_equals($stored, $given) ? true : new WP_Error('uapm_agent_unauthorized', 'Unauthorized', array('status' => 401));
    }

    public static function rest_create_task($request) {
        global $wpdb;
        $task = sanitize_textarea_field((string) $request->get_param('task'));
        $target = esc_url_raw((string) $request->get_param('target'));
        if (!$task) { return new WP_Error('uapm_agent_empty_task', 'Task is required', array('status' => 400)); }
        if ($target && !self::is_registered_target($target)) { return new WP_Error('uapm_agent_unknown_target', 'Target site is not registered', array('status' => 400)); }
        $table = $wpdb->prefix . self::TABLE;
        $now = current_time('mysql');
        $ok = $wpdb->insert($table, array('task' => $task, 'target' => $target, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now), array('%s','%s','%s','%s','%s'));
        if (!$ok) { return new WP_Error('uapm_agent_db_error', 'Could not queue task', array('status' => 500)); }
        return rest_ensure_response(array('id' => (int) $wpdb->insert_id, 'status' => 'pending'));
    }

    public static function rest_list_tasks($request) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $limit = min(50, max(1, absint($request->get_param('limit') ?: 20)));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, task, target, status, result, error, created_at, updated_at FROM {$table} ORDER BY id DESC LIMIT %d", $limit), ARRAY_A);
        return rest_ensure_response($rows);
    }

    public static function rest_get_task($request) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, task, target, status, result, error, created_at, updated_at FROM {$table} WHERE id = %d", absint($request['id'])), ARRAY_A);
        if (!$row) { return new WP_Error('uapm_agent_not_found', 'Task not found', array('status' => 404)); }
        return rest_ensure_response($row);
    }

    private static function is_registered_target($url) {
        $settings = self::settings();
        foreach ((array) ($settings['sites'] ?? array()) as $site) {
            if (!empty($site['url']) && untrailingslashit($site['url']) === untrailingslashit($url)) { return true; }
        }
        return false;
    }

    public static function process_queue() {
        // Task execution is intentionally disabled until an explicit executor and per-action permissions are configured.
        do_action('uapm_cloud_agent_queue_tick');
    }
}

UAPM_Cloud_Agent::init();
