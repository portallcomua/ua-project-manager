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
        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE;
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name))) !== $table_name) {
            self::install_schema();
        }
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name))) === $table_name) {
            update_option('uapm_cloud_agent_schema', '1', false);
        }
        add_action('admin_menu', array(__CLASS__, 'admin_menu'), 40);
        add_action('admin_post_uapm_cloud_agent_save', array(__CLASS__, 'save_settings'));
        add_action('admin_post_uapm_cloud_agent_generate_token', array(__CLASS__, 'generate_token'));
        add_action('admin_post_uapm_cloud_agent_add_site', array(__CLASS__, 'add_site'));
        add_action('admin_post_uapm_cloud_agent_remove_site', array(__CLASS__, 'remove_site'));
        add_action('admin_post_uapm_cloud_agent_process_now', array(__CLASS__, 'process_now'));
        add_action('admin_post_uapm_cloud_agent_add_test_task', array(__CLASS__, 'add_test_task'));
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
            <?php if (!empty($_GET['processed'])) : ?><div class="notice notice-success"><p>Чергу оброблено. Перевір статуси нижче.</p></div><?php endif; ?>
            <?php if (!empty($_GET['task_added'])) : ?><div class="notice notice-success"><p>Тестове завдання додано до черги. Натисни «Обробити чергу зараз».</p></div><?php endif; ?>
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
                <h2>Формат запиту до агента</h2>
                <p>Надсилай POST із заголовком <code>Authorization: Bearer YOUR_KEY</code> та JSON-тілом. Поле <code>target</code> — URL підключеного сайту; без нього працює основний сайт.</p>
                <pre style="white-space:pre-wrap;background:#f6f7f7;padding:12px">{
  "target": "https://bookmarket.pp.ua",
  "task": {
    "action": "list_posts",
    "params": { "per_page": 10, "status": "publish" }
  }
}</pre>
                <p><strong>Доступні дії:</strong> <code>site_info</code>, <code>list_posts</code>, <code>list_pages</code>, <code>get_post</code> (параметр <code>id</code>). Запити обмежені читанням. Запис, видалення, публікація, платежі та пошта ще не дозволені.</p>
            </div>
            <div class="uapm-panel" style="max-width:1000px;padding:20px;margin:18px 0">
                <h2>Підключені сайти</h2>
                <p>Підключи кожен WordPress-сайт через його HTTPS-адресу та Application Password. Після підключення агент зможе виконувати дозволені операції через стандартний WordPress REST API.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('uapm_cloud_agent_add_site'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_add_site">
                    <input type="url" name="site_url" placeholder="https://example.com" required class="regular-text">
                    <input type="text" name="site_label" placeholder="Назва сайту" class="regular-text">
                    <p><label>WordPress username<br><input type="text" name="site_username" class="regular-text" autocomplete="off"></label></p>
                    <p><label>Application Password (створи в Користувачі → Профіль на підключеному сайті)<br><input type="password" name="site_app_password" class="regular-text" autocomplete="new-password"></label></p>
                    <p class="description">Для віддаленого доступу потрібні HTTPS та окремий Application Password. Пароль зберігається зашифрованим у налаштуваннях цього сайту.</p>
                    <?php submit_button('Додати / оновити підключення', 'secondary', 'submit', false); ?>
                </form>
                <?php if ($sites) : ?><ul><?php foreach ($sites as $site_id => $site) : ?>
                    <li><strong><?php echo esc_html($site['label']); ?></strong> — <a href="<?php echo esc_url($site['url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($site['url']); ?></a> <span class="description"><?php echo !empty($site['app_password']) ? 'Підключення налаштовано' : 'Лише адреса — без доступу'; ?></span>
                    <form style="display:inline" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php wp_nonce_field('uapm_cloud_agent_remove_site'); ?>
                        <input type="hidden" name="action" value="uapm_cloud_agent_remove_site"><input type="hidden" name="site_id" value="<?php echo esc_attr($site_id); ?>">
                        <button class="button-link-delete" type="submit">Видалити</button>
                    </form></li>
                <?php endforeach; ?></ul><?php else : ?><p>Поки немає підключених сайтів.</p><?php endif; ?>
            </div>
            <div class="uapm-panel" style="max-width:1000px;padding:20px;margin:18px 0">
                <h2>Тестове завдання</h2>
                <p>Створи перевірочний запит site_info. Він лише читає назву й адресу вибраного сайту.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('uapm_cloud_agent_add_test_task'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_add_test_task">
                    <select name="target_site_id">
                        <option value="main">Основний сайт (цей WordPress)</option>
                        <?php foreach ($sites as $site_id => $site) : ?>
                            <?php if (!empty($site['username']) && !empty($site['app_password'])) : ?>
                                <option value="<?php echo esc_attr($site_id); ?>"><?php echo esc_html($site['label'] . ' — ' . $site['url']); ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <?php submit_button('Створити тестове завдання', 'primary', 'submit', false); ?>
                </form>
            </div>
            <div class="uapm-panel" style="max-width:1000px;padding:20px;margin:18px 0">
                <h2>Керування чергою</h2>
                <p>WP-Cron обробляє чергу автоматично. Також можна запустити обробку вручну.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('uapm_cloud_agent_process_now'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_process_now">
                    <?php submit_button('Обробити чергу зараз', 'secondary', 'submit', false); ?>
                </form>
            </div>
            <div class="uapm-panel" style="max-width:1000px;padding:20px;margin:18px 0">
                <h2>Останні завдання</h2>
                <?php if ($tasks) : ?><table class="widefat striped"><thead><tr><th>ID</th><th>Завдання</th><th>Сайт</th><th>Статус</th><th>Створено</th></tr></thead><tbody>
                <?php foreach ($tasks as $task) : ?><tr><td><?php echo (int) $task->id; ?></td><td><?php echo esc_html(wp_trim_words($task->task, 18)); ?></td><td><?php echo esc_html($task->target); ?></td><td><?php echo esc_html($task->status); ?></td><td><?php echo esc_html($task->created_at); ?></td></tr><?php endforeach; ?>
                </tbody></table><?php else : ?><p>Черга поки порожня.</p><?php endif; ?>
            </div>
            <p><strong>Доступні безпечні дії:</strong> site_info, list_posts, list_pages, get_post. Завдання надсилаються як JSON через REST API, виконуються чергою WP-Cron. Створення, редагування, видалення, публікації, платежі та відправлення листів поки заблоковані.</p>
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
        $username = sanitize_text_field(wp_unslash($_POST['site_username'] ?? ''));
        $app_password = preg_replace('/\\s+/', '', (string) wp_unslash($_POST['site_app_password'] ?? ''));
        $settings = self::settings();
        $sites = isset($settings['sites']) && is_array($settings['sites']) ? $settings['sites'] : array();
        $id = substr(hash('sha256', untrailingslashit($url)), 0, 16);
        $site = isset($sites[$id]) && is_array($sites[$id]) ? $sites[$id] : array();
        $site['url'] = untrailingslashit($url);
        $site['label'] = sanitize_text_field(wp_unslash($_POST['site_label'] ?? '')) ?: (string) $parts['host'];
        $site['added_at'] = current_time('mysql');
        if ($username !== '' && $app_password !== '') {
            $encrypted = self::encrypt_secret($app_password);
            if (is_wp_error($encrypted)) { wp_die(esc_html($encrypted->get_error_message())); }
            $site['username'] = $username;
            $site['app_password'] = $encrypted;
        } elseif ($username !== '' || $app_password !== '') {
            wp_die('Вкажи і username, і Application Password.');
        }
        $sites[$id] = $site;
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
        $raw_task = $request->get_param('task');
        if (is_array($raw_task)) { $task = wp_json_encode($raw_task); }
        else { $task = sanitize_textarea_field((string) $raw_task); }
        $target = esc_url_raw((string) $request->get_param('target'));
        if (!$task) { return new WP_Error('uapm_agent_empty_task', 'Task is required', array('status' => 400)); }
        if (strlen($task) > 12000) { return new WP_Error('uapm_agent_task_too_large', 'Task payload is too large.', array('status' => 413)); }
        $decoded_task = json_decode($task, true);
        if (!is_array($decoded_task) || empty($decoded_task['action'])) { return new WP_Error('uapm_agent_task_format', 'Send task as JSON with an action field.', array('status' => 400)); }
        if ($target && !self::is_registered_target($target)) { return new WP_Error('uapm_agent_unknown_target', 'Target site is not registered', array('status' => 400)); }
        $table = $wpdb->prefix . self::TABLE;
        $now = current_time('mysql');
        $ok = $wpdb->insert($table, array('task' => $task, 'target' => $target, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now), array('%s','%s','%s','%s','%s'));
        if (!$ok) { return new WP_Error('uapm_agent_db_error', 'Could not queue task', array('status' => 500)); }
        wp_schedule_single_event(time() + 5, 'uapm_cloud_agent_process');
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

    private static function encryption_key() {
        return hash('sha256', wp_salt('auth') . wp_salt('secure_auth'), true);
    }

    private static function encrypt_secret($plain) {
        if (!function_exists('openssl_encrypt')) {
            return new WP_Error('uapm_agent_crypto', 'На сервері не увімкнено OpenSSL.');
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt((string) $plain, 'aes-256-gcm', self::encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false || strlen($tag) !== 16) {
            return new WP_Error('uapm_agent_crypto', 'Не вдалося зашифрувати пароль.');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    private static function decrypt_secret($encoded) {
        if (!function_exists('openssl_decrypt')) {
            return new WP_Error('uapm_agent_crypto', 'На сервері не увімкнено OpenSSL.');
        }
        $raw = base64_decode((string) $encoded, true);
        if ($raw === false || strlen($raw) < 29) {
            return new WP_Error('uapm_agent_crypto', 'Некоректний зашифрований пароль.');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::encryption_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? new WP_Error('uapm_agent_crypto', 'Не вдалося розшифрувати пароль. Перевір salts WordPress.') : $plain;
    }

    private static function find_site($url) {
        $settings = self::settings();
        foreach ((array) ($settings['sites'] ?? array()) as $site) {
            if (!empty($site['url']) && untrailingslashit($site['url']) === untrailingslashit($url)) {
                return $site;
            }
        }
        return false;
    }

    private static function remote_request($site, $path) {
        if (empty($site['username']) || empty($site['app_password'])) {
            return new WP_Error('uapm_agent_site_auth', 'Для цього сайту не задано Application Password.');
        }
        $password = self::decrypt_secret($site['app_password']);
        if (is_wp_error($password)) { return $password; }
        $url = untrailingslashit($site['url']) . '/wp-json/' . ltrim($path, '/');
        $response = wp_safe_remote_get($url, array(
            'timeout' => 20,
            'redirection' => 0,
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode($site['username'] . ':' . $password),
                'Accept' => 'application/json',
            ),
        ));
        if (is_wp_error($response)) { return $response; }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            $message = is_array($body) && !empty($body['message']) ? sanitize_text_field($body['message']) : 'HTTP ' . $code;
            return new WP_Error('uapm_agent_remote_http', $message, array('status' => $code));
        }
        return is_array($body) ? $body : array();
    }

    private static function execute_task($task_json, $target) {
        $payload = json_decode((string) $task_json, true);
        if (!is_array($payload) || empty($payload['action'])) {
            return new WP_Error('uapm_agent_task_format', 'Завдання має бути JSON-об’єктом з полем action.');
        }
        $action = sanitize_key($payload['action']);
        $params = isset($payload['params']) && is_array($payload['params']) ? $payload['params'] : array();

        $site = null;
        if ($target !== '') {
            $site = self::find_site($target);
            if (!$site) { return new WP_Error('uapm_agent_unknown_target', 'Сайт не зареєстрований.'); }
        }

        // Initial executor deliberately exposes read-only operations only.
        if ($action === 'site_info') {
            if ($site) {
                $data = self::remote_request($site, '');
                if (is_wp_error($data)) { return $data; }
                return array('name' => sanitize_text_field($data['name'] ?? ''), 'url' => esc_url_raw($data['url'] ?? $site['url']), 'description' => sanitize_text_field($data['description'] ?? ''), 'home' => esc_url_raw($data['home'] ?? $site['url']), 'agent' => 'connected');
            }
            return array('name' => get_bloginfo('name'), 'url' => home_url('/'), 'wp_version' => get_bloginfo('version'), 'php_version' => PHP_VERSION, 'timezone' => wp_timezone_string());
        }

        if ($action === 'list_posts') {
            $limit = min(20, max(1, absint($params['per_page'] ?? 10)));
            $status = sanitize_key($params['status'] ?? 'publish');
            if (!in_array($status, array('publish', 'draft', 'pending', 'private'), true)) { $status = 'publish'; }
            $path = 'wp/v2/posts?context=edit&per_page=' . $limit . '&status=' . rawurlencode($status) . '&_fields=id,date,slug,status,link,title';
            if ($site) {
                $data = self::remote_request($site, $path);
                if (is_wp_error($data)) { return $data; }
            } else {
                $posts = get_posts(array('numberposts' => $limit, 'post_status' => $status, 'post_type' => 'post'));
                $data = array();
                foreach ($posts as $post) {
                    $data[] = array('id' => (int) $post->ID, 'date' => $post->post_date, 'slug' => $post->post_name, 'status' => $post->post_status, 'link' => get_permalink($post), 'title' => get_the_title($post));
                }
            }
            return array('count' => count($data), 'posts' => $data);
        }

        if ($action === 'list_pages') {
            $limit = min(20, max(1, absint($params['per_page'] ?? 10)));
            if ($site) {
                $data = self::remote_request($site, 'wp/v2/pages?context=edit&per_page=' . $limit . '&_fields=id,date,slug,status,link,title');
                if (is_wp_error($data)) { return $data; }
            } else {
                $pages = get_pages(array('number' => $limit, 'post_status' => 'publish'));
                $data = array();
                foreach ($pages as $page) {
                    $data[] = array('id' => (int) $page->ID, 'date' => $page->post_date, 'slug' => $page->post_name, 'status' => $page->post_status, 'link' => get_permalink($page), 'title' => get_the_title($page));
                }
            }
            return array('count' => count($data), 'pages' => $data);
        }

        if ($action === 'get_post') {
            $id = absint($params['id'] ?? 0);
            if (!$id) { return new WP_Error('uapm_agent_post_id', 'Для get_post потрібен params.id.'); }
            if ($site) {
                $data = self::remote_request($site, 'wp/v2/posts/' . $id . '?context=edit');
                if (is_wp_error($data)) { return $data; }
                return array('id' => absint($data['id'] ?? 0), 'title' => sanitize_text_field($data['title']['rendered'] ?? ''), 'status' => sanitize_key($data['status'] ?? ''), 'link' => esc_url_raw($data['link'] ?? ''), 'content' => wp_kses_post($data['content']['rendered'] ?? ''));
            }
            $post = get_post($id);
            if (!$post || $post->post_type !== 'post') { return new WP_Error('uapm_agent_post_missing', 'Запис не знайдено.'); }
            return array('id' => (int) $post->ID, 'title' => get_the_title($post), 'status' => $post->post_status, 'link' => get_permalink($post), 'content' => $post->post_content);
        }

        return new WP_Error('uapm_agent_action_denied', 'Ця дія ще не дозволена. Доступні: site_info, list_posts, list_pages, get_post.');
    }

    public static function add_test_task() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_add_test_task');

        $selected = sanitize_key(wp_unslash($_POST['target_site_id'] ?? 'main'));
        $target = '';
        if ($selected !== 'main') {
            $settings = self::settings();
            $sites = isset($settings['sites']) && is_array($settings['sites']) ? $settings['sites'] : array();
            if (!isset($sites[$selected]) || empty($sites[$selected]['username']) || empty($sites[$selected]['app_password'])) {
                wp_die('Вибраний сайт не підключений або не має облікових даних.', 400);
            }
            $target = untrailingslashit($sites[$selected]['url']);
        }

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $now = current_time('mysql');
        $task = wp_json_encode(array('action' => 'site_info', 'params' => array()));
        $ok = $wpdb->insert($table, array(
            'task' => $task,
            'target' => $target,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ), array('%s', '%s', '%s', '%s', '%s'));
        if (!$ok) { wp_die('Не вдалося додати тестове завдання до черги.', 500); }

        wp_schedule_single_event(time() + 5, 'uapm_cloud_agent_process');
        wp_safe_redirect(add_query_arg('task_added', '1', admin_url('admin.php?page=uapm-cloud-agent')));
        exit;
    }

    public static function process_now() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_process_now');
        self::process_queue();
        wp_safe_redirect(add_query_arg('processed', '1', admin_url('admin.php?page=uapm-cloud-agent')));
        exit;
    }

    public static function process_queue() {
        if (get_transient('uapm_cloud_agent_worker_lock')) { return; }
        set_transient('uapm_cloud_agent_worker_lock', 1, 50);
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        // Recover tasks left in processing after a PHP timeout or interrupted request.
        $wpdb->query("UPDATE {$table} SET status = 'pending', updated_at = '" . esc_sql(current_time('mysql')) . "' WHERE status = 'processing' AND updated_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
        for ($i = 0; $i < 3; $i++) {
            $row = $wpdb->get_row("SELECT id, task, target FROM {$table} WHERE status = 'pending' ORDER BY id ASC LIMIT 1");
            if (!$row) { break; }
            $now = current_time('mysql');
            $wpdb->update($table, array('status' => 'processing', 'updated_at' => $now), array('id' => (int) $row->id), array('%s','%s'), array('%d'));
            $result = self::execute_task($row->task, $row->target);
            if (is_wp_error($result)) {
                $wpdb->update($table, array('status' => 'failed', 'error' => $result->get_error_message(), 'updated_at' => current_time('mysql')), array('id' => (int) $row->id), array('%s','%s','%s'), array('%d'));
            } else {
                $wpdb->update($table, array('status' => 'completed', 'result' => wp_json_encode($result), 'error' => null, 'updated_at' => current_time('mysql')), array('id' => (int) $row->id), array('%s','%s','%s','%s'), array('%d'));
            }
        }
        delete_transient('uapm_cloud_agent_worker_lock');
        do_action('uapm_cloud_agent_queue_tick');
    }
}

UAPM_Cloud_Agent::init();
