<?php
/**
 * UA Project Manager — Cloud Agent.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) { exit; }

final class UAPM_Cloud_Agent {
    const OPTION = 'uapm_cloud_agent_settings';
    const TABLE = 'uapm_cloud_agent_tasks';
    const REST_NS = 'uapm-cloud-agent/v1';

    private static $read_actions = array('site_info','site_capabilities','list_sites','list_posts','list_pages','get_post','get_page','list_plugins','wp_rest_get','wp_rest_index','github_get','mailings_progress','uapm_snapshot');
    private static $write_actions = array('create_post','update_post','delete_post','create_page','update_page','delete_page','activate_plugin','deactivate_plugin','wp_rest_write','github_write','mailings_launch','uapm_sync');

    public static function init() {
        $agent_settings = self::settings();
        if (empty($agent_settings['token_user_id'])) {
            $agent_admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
            if (!empty($agent_admins[0])) {
                $agent_settings['token_user_id'] = absint($agent_admins[0]);
                update_option(self::OPTION, $agent_settings, false);
            }
        }
        add_action('admin_menu', array(__CLASS__, 'admin_menu'), 40);
        add_action('admin_post_uapm_cloud_agent_generate_token', array(__CLASS__, 'generate_token'));
        add_action('admin_post_uapm_cloud_agent_add_site', array(__CLASS__, 'add_site'));
        add_action('admin_post_uapm_cloud_agent_remove_site', array(__CLASS__, 'remove_site'));
        add_action('admin_post_uapm_cloud_agent_process_now', array(__CLASS__, 'process_now'));
        add_action('admin_post_uapm_cloud_agent_add_test_task', array(__CLASS__, 'add_test_task'));
        add_action('admin_post_uapm_cloud_agent_approve_task', array(__CLASS__, 'approve_task'));
        add_action('admin_post_uapm_cloud_agent_reject_task', array(__CLASS__, 'reject_task'));
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action('uapm_cloud_agent_process', array(__CLASS__, 'process_queue'));
        add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
        add_action('init', array(__CLASS__, 'schedule'));
    }

    public static function install_schema() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . self::TABLE;
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            task text NOT NULL,
            target varchar(500) NOT NULL DEFAULT '',
            status varchar(24) NOT NULL DEFAULT 'pending',
            result longtext NULL,
            error text NULL,
            approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY status_created (status, created_at)
        ) " . $wpdb->get_charset_collate() . ";");
    }

    public static function cron_schedules($schedules) {
        $schedules['uapm_agent_five_minutes'] = array('interval' => 300, 'display' => __('Every five minutes (UA Cloud Agent)', 'ua-project-manager'));
        return $schedules;
    }

    public static function schedule() {
        if (!wp_next_scheduled('uapm_cloud_agent_process')) { wp_schedule_event(time() + 120, 'uapm_agent_five_minutes', 'uapm_cloud_agent_process'); }
    }

    private static function settings() {
        $settings = get_option(self::OPTION, array());
        return is_array($settings) ? $settings : array();
    }

    public static function admin_menu() {
        // Keep the compatibility/security screen available from UA Cloud Agent AI settings,
        // but remove the separate legacy menu entry from the Project Manager navigation.
        add_submenu_page(null, __('Підключення та безпека агента', 'ua-project-manager'), __('Підключення та безпека агента', 'ua-project-manager'), 'manage_options', 'uapm-cloud-agent', array(__CLASS__, 'render_page'));
    }

    private static function action_label($task_json) {
        $task = json_decode((string) $task_json, true);
        if (!is_array($task)) { return 'Некоректне завдання'; }
        $action = sanitize_key($task['action'] ?? '');
        $p = isset($task['params']) && is_array($task['params']) ? $task['params'] : array();
        $id = absint($p['id'] ?? 0);
        $labels = array(
            'site_info'=>'Інформація про сайт','list_sites'=>'Список сайтів','list_posts'=>'Список записів','list_pages'=>'Список сторінок',
            'get_post'=>'Перегляд запису #' . $id,'get_page'=>'Перегляд сторінки #' . $id,'list_plugins'=>'Список плагінів',
            'create_post'=>'Створити запис','update_post'=>'Редагувати запис #' . $id,'delete_post'=>'Видалити запис #' . $id,
            'create_page'=>'Створити сторінку','update_page'=>'Редагувати сторінку #' . $id,'delete_page'=>'Видалити сторінку #' . $id,
            'activate_plugin'=>'Активувати плагін','deactivate_plugin'=>'Деактивувати плагін',
            'wp_rest_get'=>'Читання WordPress REST API','wp_rest_index'=>'Перелік REST-маршрутів WordPress і плагінів','wp_rest_write'=>'Зміна через WordPress REST API',
            'github_get'=>'Читання GitHub','github_write'=>'Зміна GitHub','mailings_progress'=>'Стан email-кампаній',
            'mailings_launch'=>'Запуск email-кампаній','uapm_snapshot'=>'Дані UA Project Manager','uapm_sync'=>'Оновлення даних UA Project Manager'
        );
        return $labels[$action] ?? $action;
    }

    private static function status_label($status) {
        $labels = array('pending'=>'У черзі','processing'=>'Виконується','awaiting_approval'=>'Очікує підтвердження','completed'=>'Виконано','failed'=>'Помилка','rejected'=>'Відхилено');
        return $labels[$status] ?? $status;
    }

    public static function render_page() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Недостатньо прав доступу.', 'ua-project-manager')); }
        $settings = self::settings();
        $sites = isset($settings['sites']) && is_array($settings['sites']) ? $settings['sites'] : array();
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $tasks = $wpdb->get_results("SELECT id,task,target,status,result,error,created_at FROM {$table} ORDER BY id DESC LIMIT 50");
        ?>
        <div class="wrap uapm-wrap">
        <h1>Підключення сайтів та безпека UA Cloud Agent AI</h1>
        <p>Службові налаштування для AI-завдань: підключені WordPress-сайти, захищений API та підтвердження змін. Основне керування завданнями доступне в додатку в розділі «Завдання».</p>
        <?php if (!empty($_GET['token_created'])) : ?><div class="notice notice-warning"><p><strong>Новий ключ:</strong> <code><?php echo esc_html(get_transient('uapm_cloud_agent_new_token_' . get_current_user_id())); ?></code><br>Скопіюй його зараз — повторно він не показуватиметься.</p></div><?php endif; ?>
        <?php if (!empty($_GET['saved'])) : ?><div class="notice notice-success"><p>Налаштування збережено.</p></div><?php endif; ?>
        <?php if (!empty($_GET['processed'])) : ?><div class="notice notice-success"><p>Чергу оброблено.</p></div><?php endif; ?>
        <?php if (!empty($_GET['task_added'])) : ?><div class="notice notice-success"><p>Перевірку додано до черги.</p></div><?php endif; ?>
        <?php if (!empty($_GET['approved'])) : ?><div class="notice notice-success"><p>Завдання підтверджено та виконано/передано на виконання.</p></div><?php endif; ?>
        <?php if (!empty($_GET['rejected'])) : ?><div class="notice notice-success"><p>Завдання відхилено.</p></div><?php endif; ?>

        <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0">
            <h2>Захищений API</h2>
            <p>У базі зберігається лише HMAC-хеш ключа. Заголовок запиту: <code>Authorization: Bearer YOUR_KEY</code>.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('uapm_cloud_agent_generate_token'); ?><input type="hidden" name="action" value="uapm_cloud_agent_generate_token"><?php submit_button('Створити / перевипустити ключ', 'secondary', 'submit', false); ?></form>
            <p><strong>REST API endpoint:</strong> <code><?php echo esc_html(rest_url(self::REST_NS . '/tasks')); ?></code></p>
            <p>POST /tasks — нове завдання; GET /tasks — список; GET /tasks/ID — результат. Цей API залишено для сумісних зовнішніх інтеграцій.
            <p><strong>Автономний серверний запуск:</strong> <code><?php echo esc_html(rest_url(self::REST_NS . '/worker/run')); ?></code></p>
            <p>Додай у Cron Jobs панелі хостингу запуск кожні 5 хвилин. Команда (заміни YOUR_KEY ключем, створеним вище):</p>
            <p><code>curl -fsS -X POST -H 'Authorization: Bearer YOUR_KEY' '<?php echo esc_url(rest_url(self::REST_NS . '/worker/run')); ?>' &gt;/dev/null 2&gt;&amp;1</code></p>
            <p>Цей запуск виконує чергу на WordPress-хостингу й не залежить від відкритого браузера, програми ChatGPT або твого комп’ютера. WP-Cron залишається резервним механізмом.</p></p>
        </div>

        <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0;border-left:4px solid #2271b1">
            <h2>Підключення ChatGPT — MCP</h2>
            <p>Це окремий стандартний MCP-інтерфейс для підключення UA Cloud Agent до ChatGPT. Він використовує OAuth 2.1 із PKCE та вхід адміністратора WordPress. Не потрібні OpenAI API key, Claude API, Auth0 або окрема реєстрація в сторонньому сервісі.</p>
            <p><strong>MCP Server URL:</strong> <code><?php echo esc_html(class_exists('UAPM_Cloud_Agent_MCP') ? UAPM_Cloud_Agent_MCP::mcp_url() : rest_url(self::REST_NS . '/mcp')); ?></code></p>
            <p><strong>OAuth discovery:</strong> <code><?php echo esc_html(home_url('/.well-known/oauth-authorization-server')); ?></code></p>
            <p><strong>Protected resource:</strong> <code><?php echo esc_html(home_url('/.well-known/oauth-protected-resource')); ?></code></p>
            <ol>
                <li>У ChatGPT у вебверсії відкрий Plugins → Add custom MCP server.</li>
                <li>Встав MCP Server URL та вибери OAuth.</li>
                <li>Під час авторизації увійди на цей WordPress-сайт під адміністратором і підтвердь підключення.</li>
                <li>Після підключення ChatGPT отримає інструменти для читання сайтів, контенту, плагінів, UA Project Manager і GitHub.</li>
            </ol>
            <p><strong>Безпека:</strong> усі зміни контенту, плагінів, налаштувань, розсилок і GitHub спочатку потрапляють у чергу та потребують окремого підтвердження в цій адмінці. OAuth-токени мають обмежений строк дії та прив'язані до адміністратора WordPress.</p>
            <p><strong>Відкликати доступ:</strong> ця дія завершує всі активні MCP-сеанси ChatGPT.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('uapm_mcp_revoke_all'); ?><input type="hidden" name="action" value="uapm_mcp_revoke_all"><button type="submit" class="button button-secondary" onclick="return confirm('Відкликати всі підключення ChatGPT до UA Cloud Agent?')">Відкликати всі MCP-підключення</button></form>
            <?php if (!empty($_GET['mcp_revoked'])) : ?><p class="notice notice-success inline">Усі MCP-підключення відкликано.</p><?php endif; ?>
            <p><strong>Підключення через Free:</strong> відкрий програму ChatGPT для Windows → Settings → MCP servers → Add server. Вибери Streamable HTTP, встав URL MCP-сервера вище, збережи та натисни Authenticate. Авторизуйся на цьому WordPress-сайті як адміністратор. Підключення працює в Codex у настільній програмі ChatGPT; у вебверсії ChatGPT власні MCP-конектори мають окремі вимоги тарифу.</p>
            <p><strong>Безпека:</strong> Codex отримує лише перелічені нижче інструменти. Будь-які зміни на сайтах, у розсилках, Pay Box чи GitHub спочатку потрапляють у чергу та потребують окремого підтвердження адміністратора в UA Cloud Agent.</p>
        </div>

        <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0">
            <h2>Підключені сайти</h2>
            <p>Віддалені сайти підключаються через HTTPS та Application Password. Пароль зберігається зашифрованим AES-256-GCM.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('uapm_cloud_agent_add_site'); ?><input type="hidden" name="action" value="uapm_cloud_agent_add_site">
                <p><input type="url" name="site_url" placeholder="https://example.com" required class="regular-text"> <input type="text" name="site_label" placeholder="Назва сайту" class="regular-text"></p>
                <p><label>WordPress username<br><input type="text" name="site_username" class="regular-text" autocomplete="off"></label></p>
                <p><label>Application Password<br><input type="password" name="site_app_password" class="regular-text" autocomplete="new-password"></label></p>
                <?php submit_button('Додати / оновити підключення', 'secondary', 'submit', false); ?>
            </form>
            <?php if ($sites) : ?><table class="widefat striped"><thead><tr><th>Сайт</th><th>Адреса</th><th>Доступ</th><th></th></tr></thead><tbody>
            <?php foreach ($sites as $site_id=>$site) : ?><tr><td><?php echo esc_html($site['label'] ?? ''); ?></td><td><a href="<?php echo esc_url($site['url'] ?? ''); ?>" target="_blank" rel="noopener"><?php echo esc_html($site['url'] ?? ''); ?></a></td><td><?php echo !empty($site['app_password']) ? 'Підключено' : 'Лише адреса'; ?></td><td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('uapm_cloud_agent_remove_site'); ?><input type="hidden" name="action" value="uapm_cloud_agent_remove_site"><input type="hidden" name="site_id" value="<?php echo esc_attr($site_id); ?>"><button class="button-link-delete" type="submit" onclick="return confirm('Видалити підключення?')">Видалити</button></form></td></tr><?php endforeach; ?>
            </tbody></table><?php else : ?><p>Підключених сайтів поки немає.</p><?php endif; ?>
        </div>

        <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0">
            <h2>Перевірка з'єднання</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('uapm_cloud_agent_add_test_task'); ?><input type="hidden" name="action" value="uapm_cloud_agent_add_test_task">
                <select name="target_site_id"><option value="main">Основний сайт</option>
                <?php foreach ($sites as $site_id=>$site) : if (!empty($site['username']) && !empty($site['app_password'])) : ?><option value="<?php echo esc_attr($site_id); ?>"><?php echo esc_html(($site['label'] ?? '') . ' — ' . ($site['url'] ?? '')); ?></option><?php endif; endforeach; ?>
                </select> <?php submit_button('Перевірити з’єднання', 'primary', 'submit', false); ?>
            </form>
        </div>

        <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0">
            <h2>Черга та журнал</h2>
            <p>Читання виконується автоматично. Зміни зупиняються зі статусом «Очікує підтвердження» до схвалення адміністратором.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('uapm_cloud_agent_process_now'); ?><input type="hidden" name="action" value="uapm_cloud_agent_process_now"><?php submit_button('Обробити чергу зараз', 'secondary', 'submit', false); ?></form>
            <?php if ($tasks) : ?><table class="widefat striped" style="margin-top:14px"><thead><tr><th>ID</th><th>Завдання / результат</th><th>Сайт</th><th>Статус</th><th>Створено</th><th>Підтвердження</th></tr></thead><tbody>
            <?php foreach ($tasks as $task) : ?><tr>
                <td><?php echo (int)$task->id; ?></td>
                <td><strong><?php echo esc_html(self::action_label($task->task)); ?></strong>
                    <details><summary>Параметри</summary><pre style="white-space:pre-wrap;max-width:520px"><?php echo esc_html(wp_json_encode(json_decode($task->task,true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?></pre></details>
                    <?php if ($task->error) : ?><p style="color:#b32d2e"><?php echo esc_html($task->error); ?></p><?php endif; ?>
                    <?php if ($task->result) : ?><details><summary>Результат</summary><pre style="white-space:pre-wrap;max-width:620px;max-height:320px;overflow:auto"><?php echo esc_html(wp_json_encode(json_decode($task->result,true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?></pre></details><?php endif; ?>
                </td>
                <td><?php echo esc_html($task->target ?: home_url('/')); ?></td><td><?php echo esc_html(self::status_label($task->status)); ?></td><td><?php echo esc_html($task->created_at); ?></td>
                <td><?php if ($task->status === 'awaiting_approval') : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:6px"><?php wp_nonce_field('uapm_cloud_agent_approve_task_' . (int)$task->id); ?><input type="hidden" name="action" value="uapm_cloud_agent_approve_task"><input type="hidden" name="task_id" value="<?php echo (int)$task->id; ?>"><button class="button button-primary" type="submit" onclick="return confirm('Підтвердити цю зміну на вибраному сайті?')">Підтвердити</button></form>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('uapm_cloud_agent_reject_task_' . (int)$task->id); ?><input type="hidden" name="action" value="uapm_cloud_agent_reject_task"><input type="hidden" name="task_id" value="<?php echo (int)$task->id; ?>"><button class="button" type="submit">Відхилити</button></form>
                <?php else : ?>—<?php endif; ?></td>
            </tr><?php endforeach; ?></tbody></table><?php else : ?><p>Завдань поки немає.</p><?php endif; ?>
        </div>

        <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0">
            <h2>Доступні операції</h2>
            <p><strong>Читання:</strong> сайти, записи/сторінки, плагіни, проєкти, завдання, реклама, платіжні стани, контактні списки, шаблони й кампанії, дозволені SEO REST-маршрути та GitHub-репозиторії portallcomua.</p>
            <p><strong>Після підтвердження:</strong> зміни записів/сторінок і плагінів; дозволені WordPress REST-запити; синхронізація проєктів, завдань, реклами, платежів, Pay Box, SMS-налаштувань і шаблонів; запуск email-кампаній; зміни коду, файлів, issues та releases у GitHub.</p>
            <p>GitHub використовує вже збережений токен UA Project Manager. Підтвердження обов’язкове для будь-яких змін, включно з платежами та масовими розсилками. Freemius webhook-записи ліцензій залишаються лише для читання. Доступ до користувачів, паролів, GitHub secrets, довільного PHP та файлової системи заблокований.</p>
            <p><a href="https://github.com/portallcomua/ua-project-manager/blob/main/docs/ua-cloud-agent-api.md" target="_blank" rel="noopener">Документація API</a></p>
        </div>
        </div>
        <?php
    }

    public static function generate_token() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden',403); }
        check_admin_referer('uapm_cloud_agent_generate_token');
        $token = bin2hex(random_bytes(32));
        $settings = self::settings();
        $settings['token_hash'] = hash_hmac('sha256',$token,wp_salt('auth'));
        $settings['token_user_id'] = get_current_user_id();
        update_option(self::OPTION,$settings,false);
        set_transient('uapm_cloud_agent_new_token_' . get_current_user_id(),$token,300);
        wp_safe_redirect(add_query_arg('token_created','1',admin_url('admin.php?page=uapm-cloud-agent'))); exit;
    }

    public static function add_site() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden',403); }
        check_admin_referer('uapm_cloud_agent_add_site');
        $url = esc_url_raw(wp_unslash($_POST['site_url'] ?? ''));
        $parts = wp_parse_url($url);
        if (!$url || empty($parts['scheme']) || strtolower($parts['scheme']) !== 'https' || empty($parts['host'])) { wp_die('Дозволені лише коректні HTTPS-адреси.',400); }
        $username = sanitize_text_field(wp_unslash($_POST['site_username'] ?? ''));
        $password = preg_replace('/\s+/', '', (string)wp_unslash($_POST['site_app_password'] ?? ''));
        $settings = self::settings();
        $sites = isset($settings['sites']) && is_array($settings['sites']) ? $settings['sites'] : array();
        $id = substr(hash('sha256',untrailingslashit($url)),0,16);
        $site = isset($sites[$id]) && is_array($sites[$id]) ? $sites[$id] : array();
        $site['url'] = untrailingslashit($url);
        $site['label'] = sanitize_text_field(wp_unslash($_POST['site_label'] ?? '')) ?: (string)$parts['host'];
        $site['added_at'] = current_time('mysql');
        if ($username !== '' && $password !== '') {
            $encrypted = self::encrypt_secret($password);
            if (is_wp_error($encrypted)) { wp_die(esc_html($encrypted->get_error_message())); }
            $site['username'] = $username; $site['app_password'] = $encrypted;
        } elseif ($username !== '' || $password !== '') { wp_die('Вкажи і username, і Application Password.'); }
        $sites[$id] = $site; $settings['sites'] = $sites; update_option(self::OPTION,$settings,false);
        wp_safe_redirect(add_query_arg('saved','1',admin_url('admin.php?page=uapm-cloud-agent'))); exit;
    }

    public static function remove_site() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden',403); }
        check_admin_referer('uapm_cloud_agent_remove_site');
        $settings = self::settings(); $id = sanitize_key(wp_unslash($_POST['site_id'] ?? ''));
        if (isset($settings['sites'][$id])) { unset($settings['sites'][$id]); update_option(self::OPTION,$settings,false); }
        wp_safe_redirect(add_query_arg('saved','1',admin_url('admin.php?page=uapm-cloud-agent'))); exit;
    }

    public static function register_routes() {
        register_rest_route(self::REST_NS,'/tasks',array(
            array('methods'=>'POST','callback'=>array(__CLASS__,'rest_create_task'),'permission_callback'=>array(__CLASS__,'rest_auth')),
            array('methods'=>'GET','callback'=>array(__CLASS__,'rest_list_tasks'),'permission_callback'=>array(__CLASS__,'rest_auth'))
        ));
        register_rest_route(self::REST_NS,'/tasks/(?P<id>\d+)',array('methods'=>'GET','callback'=>array(__CLASS__,'rest_get_task'),'permission_callback'=>array(__CLASS__,'rest_auth')));
        register_rest_route(self::REST_NS,'/worker/run',array('methods'=>'POST','callback'=>array(__CLASS__,'rest_worker_run'),'permission_callback'=>array(__CLASS__,'rest_auth')));
        register_rest_route(self::REST_NS,'/site-capabilities',array('methods'=>'GET','callback'=>array(__CLASS__,'rest_site_capabilities'),'permission_callback'=>array(__CLASS__,'rest_site_capabilities_permission')));
        register_rest_route(self::REST_NS,'/health',array('methods'=>'GET','callback'=>function(){return rest_ensure_response(array('ok'=>true,'module'=>'UA Cloud Agent','version'=>UAPM_VERSION));},'permission_callback'=>'__return_true'));
    }

    public static function rest_site_capabilities_permission($request) {
        if (!is_user_logged_in()) {
            return new WP_Error('uapm_agent_site_auth_required', 'Потрібна автентифікація WordPress Application Password.', array('status'=>401));
        }
        return true;
    }

    public static function rest_site_capabilities($request) {
        return rest_ensure_response(self::site_capabilities_data());
    }

    private static function site_capabilities_data() {
        $user = wp_get_current_user();
        $caps = array(
            'manage_options' => current_user_can('manage_options'),
            'activate_plugins' => current_user_can('activate_plugins'),
            'install_plugins' => current_user_can('install_plugins'),
            'update_plugins' => current_user_can('update_plugins'),
            'switch_themes' => current_user_can('switch_themes'),
            'edit_theme_options' => current_user_can('edit_theme_options'),
            'edit_posts' => current_user_can('edit_posts'),
            'edit_pages' => current_user_can('edit_pages'),
            'publish_posts' => current_user_can('publish_posts'),
            'publish_pages' => current_user_can('publish_pages'),
            'upload_files' => current_user_can('upload_files'),
            'manage_categories' => current_user_can('manage_categories'),
            'moderate_comments' => current_user_can('moderate_comments'),
        );
        $plugins = null;
        if ($caps['activate_plugins']) {
            $inventory = self::local_plugins();
            $plugins = $inventory['plugins'];
        }
        $themes = null;
        $active_theme = null;
        if ($caps['switch_themes']) {
            $themes = array();
            foreach (wp_get_themes() as $stylesheet => $theme) {
                $themes[] = array(
                    'stylesheet' => sanitize_key($stylesheet),
                    'name' => sanitize_text_field($theme->get('Name')),
                    'version' => sanitize_text_field($theme->get('Version')),
                    'active' => $stylesheet === get_stylesheet(),
                );
            }
            $theme = wp_get_theme();
            $active_theme = array(
                'stylesheet' => get_stylesheet(),
                'name' => sanitize_text_field($theme->get('Name')),
                'version' => sanitize_text_field($theme->get('Version')),
                'template' => get_template(),
            );
        }
        return array(
            'site' => array('name'=>get_bloginfo('name'),'url'=>home_url('/'),'wp_version'=>get_bloginfo('version'),'php_version'=>PHP_VERSION),
            'authenticated_user' => array('login'=>sanitize_user($user->user_login),'roles'=>array_values(array_map('sanitize_key',(array)$user->roles))),
            'capabilities' => $caps,
            'plugin_inventory_access' => (bool)$caps['activate_plugins'],
            'theme_inventory_access' => (bool)$caps['switch_themes'],
            'plugins' => $plugins,
            'themes' => $themes,
            'active_theme' => $active_theme,
            'recommendation' => (!$caps['activate_plugins'] || !$caps['switch_themes'] || !$caps['manage_options'])
                ? 'Для повного адміністративного керування підключи окремий WordPress Application Password користувача-адміністратора з правами manage_options, activate_plugins та switch_themes.'
                : 'Обліковий запис має основні адміністративні права для аудиту й керування сайтом.',
        );
    }

    public static function rest_auth($request) {
        $settings = self::settings(); $stored = (string)($settings['token_hash'] ?? '');
        $header = (string)$request->get_header('authorization');
        if (!$stored || !preg_match('/^Bearer\s+(.+)$/i',$header,$m)) { return new WP_Error('uapm_agent_unauthorized','Unauthorized',array('status'=>401)); }
        $given = hash_hmac('sha256',trim($m[1]),wp_salt('auth'));
        return hash_equals($stored,$given) ? true : new WP_Error('uapm_agent_unauthorized','Unauthorized',array('status'=>401));
    }

    /** Run queued tasks from a hosting cron, independently of visitor traffic. */
    public static function rest_worker_run($request) {
        return rest_ensure_response(self::process_queue());
    }

    private static function known_action($action) { return in_array($action,self::$read_actions,true) || in_array($action,self::$write_actions,true); }
    private static function write_action($action) { return in_array($action,self::$write_actions,true); }

    public static function rest_create_task($request) {
        global $wpdb;
        $raw = $request->get_param('task');
        $task = is_array($raw) ? wp_json_encode($raw) : sanitize_textarea_field((string)$raw);
        $target = esc_url_raw((string)$request->get_param('target'));
        if (!$task) { return new WP_Error('uapm_agent_empty_task','Task is required',array('status'=>400)); }
        if (strlen($task)>12000) { return new WP_Error('uapm_agent_task_too_large','Task payload is too large.',array('status'=>413)); }
        $payload = json_decode($task,true);
        if (!is_array($payload) || empty($payload['action'])) { return new WP_Error('uapm_agent_task_format','Task must contain an action.',array('status'=>400)); }
        $action = sanitize_key($payload['action']);
        if (!self::known_action($action)) { return new WP_Error('uapm_agent_action_denied','Unknown or disabled action.',array('status'=>400)); }
        if ($target && !self::is_registered_target($target)) { return new WP_Error('uapm_agent_unknown_target','Target site is not registered.',array('status'=>400)); }
        $status = self::write_action($action) ? 'awaiting_approval' : 'pending';
        $table = $wpdb->prefix . self::TABLE; $now = current_time('mysql');
        $ok = $wpdb->insert($table,array('task'=>$task,'target'=>$target,'status'=>$status,'created_at'=>$now,'updated_at'=>$now),array('%s','%s','%s','%s','%s'));
        if (!$ok) { return new WP_Error('uapm_agent_db_error','Could not queue task',array('status'=>500)); }
        $task_id = (int) $wpdb->insert_id;
        if ($status === 'awaiting_approval') {
            do_action('uapm_cloud_agent_approval_required', $task_id, $action, $target);
        } else {
            wp_schedule_single_event(time()+5,'uapm_cloud_agent_process');
        }
        return rest_ensure_response(array('id'=>$task_id,'status'=>$status,'approval_required'=>$status==='awaiting_approval'));
    }

    public static function rest_list_tasks($request) {
        global $wpdb; $table = $wpdb->prefix . self::TABLE;
        $limit = min(50,max(1,absint($request->get_param('limit') ?: 20)));
        return rest_ensure_response($wpdb->get_results($wpdb->prepare("SELECT id,task,target,status,result,error,created_at,updated_at FROM {$table} ORDER BY id DESC LIMIT %d",$limit),ARRAY_A));
    }

    public static function rest_get_task($request) {
        global $wpdb; $table = $wpdb->prefix . self::TABLE;
        $row = $wpdb->get_row($wpdb->prepare("SELECT id,task,target,status,result,error,created_at,updated_at FROM {$table} WHERE id=%d",absint($request['id'])),ARRAY_A);
        return $row ? rest_ensure_response($row) : new WP_Error('uapm_agent_not_found','Task not found',array('status'=>404));
    }

    private static function is_registered_target($url) {
        $settings = self::settings();
        foreach ((array)($settings['sites'] ?? array()) as $site) {
            if (!empty($site['url']) && untrailingslashit($site['url'])===untrailingslashit($url)) { return true; }
        }
        return false;
    }

    private static function encryption_key() { return hash('sha256',wp_salt('auth').wp_salt('secure_auth'),true); }
    private static function encrypt_secret($plain) {
        if (!function_exists('openssl_encrypt')) { return new WP_Error('uapm_agent_crypto','OpenSSL недоступний.'); }
        $iv=random_bytes(12); $tag='';
        $cipher=openssl_encrypt((string)$plain,'aes-256-gcm',self::encryption_key(),OPENSSL_RAW_DATA,$iv,$tag);
        if ($cipher===false || strlen($tag)!==16) { return new WP_Error('uapm_agent_crypto','Не вдалося зашифрувати пароль.'); }
        return base64_encode($iv.$tag.$cipher);
    }
    private static function decrypt_secret($encoded) {
        if (!function_exists('openssl_decrypt')) { return new WP_Error('uapm_agent_crypto','OpenSSL недоступний.'); }
        $raw=base64_decode((string)$encoded,true);
        if ($raw===false || strlen($raw)<29) { return new WP_Error('uapm_agent_crypto','Некоректний зашифрований пароль.'); }
        $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',self::encryption_key(),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
        return $plain===false ? new WP_Error('uapm_agent_crypto','Не вдалося розшифрувати пароль. Перевір salts WordPress.') : $plain;
    }
    private static function find_site($url) {
        $settings=self::settings();
        foreach ((array)($settings['sites'] ?? array()) as $site) { if (!empty($site['url']) && untrailingslashit($site['url'])===untrailingslashit($url)) { return $site; } }
        return false;
    }

    private static function remote_request($site,$path,$method='GET',$body=null) {
        if (empty($site['username']) || empty($site['app_password'])) { return new WP_Error('uapm_agent_site_auth','Для сайту не задано Application Password.'); }
        $password=self::decrypt_secret($site['app_password']); if (is_wp_error($password)) { return $password; }
        $url=untrailingslashit($site['url']).'/wp-json/'.ltrim($path,'/');
        $args=array('method'=>strtoupper($method),'timeout'=>25,'redirection'=>0,'headers'=>array('Authorization'=>'Basic '.base64_encode($site['username'].':'.$password),'Accept'=>'application/json','Content-Type'=>'application/json'));
        if ($body!==null) { $args['body']=wp_json_encode($body); }
        $response=wp_safe_remote_request($url,$args); if (is_wp_error($response)) { return $response; }
        $code=(int)wp_remote_retrieve_response_code($response); $raw=wp_remote_retrieve_body($response);
        $data=$raw!=='' ? json_decode($raw,true) : array();
        if ($code<200 || $code>=300) { $message=is_array($data)&&!empty($data['message']) ? sanitize_text_field($data['message']) : 'HTTP '.$code; return new WP_Error('uapm_agent_remote_http',$message,array('status'=>$code)); }
        if ($raw!=='' && json_last_error()!==JSON_ERROR_NONE) { return new WP_Error('uapm_agent_remote_json','Віддалений сайт повернув некоректну JSON-відповідь.'); }
        return is_array($data) ? $data : array();
    }

    private static function remote_site_capabilities($site) {
        $user=self::remote_request($site,'wp/v2/users/me?context=edit');
        if (is_wp_error($user)) {
            return array(
                'site'=>array('url'=>esc_url_raw($site['url'] ?? '')),
                'authenticated'=>false,
                'error'=>$user->get_error_message(),
                'recommendation'=>'Перевір HTTPS, username та Application Password адміністратора в підключенні сайту.',
            );
        }
        $roles=array_values(array_map('sanitize_key',(array)($user['roles'] ?? array())));
        $probe=function($path) use ($site) {
            $result=self::remote_request($site,$path);
            if (!is_wp_error($result)) { return true; }
            $status=(int)$result->get_error_data('status');
            if (in_array($status,array(401,403),true)) { return false; }
            return null;
        };
        // Probe permissions through standard WordPress REST endpoints. No custom
        // UA Project Manager code is required on the connected site.
        $plugin_access=$probe('wp/v2/plugins?context=edit&per_page=1');
        $theme_access=$probe('wp/v2/themes?context=edit&status=active&per_page=1');
        $settings_access=$probe('wp/v2/settings');
        $post_access=$probe('wp/v2/posts?context=edit&status=draft&per_page=1');
        $page_access=$probe('wp/v2/pages?context=edit&status=draft&per_page=1');
        $caps=array(
            'manage_options'=>$settings_access,
            'activate_plugins'=>$plugin_access,
            'switch_themes'=>$theme_access,
            'edit_posts'=>$post_access,
            'edit_pages'=>$page_access,
            'administrator_role'=>in_array('administrator',$roles,true),
        );
        $all_admin=($settings_access===true && $plugin_access===true && $theme_access===true);
        return array(
            'site'=>array('url'=>esc_url_raw($site['url'] ?? ''),'name'=>sanitize_text_field($site['label'] ?? '')),
            'authenticated'=>true,
            'authenticated_user'=>array('id'=>absint($user['id'] ?? 0),'login'=>sanitize_user($user['slug'] ?? $user['username'] ?? ''),'name'=>sanitize_text_field($user['name'] ?? ''),'roles'=>$roles),
            'capabilities'=>$caps,
            'plugin_inventory_access'=>$plugin_access===true,
            'theme_inventory_access'=>$theme_access===true,
            'permission_probe'=>'WordPress core REST API',
            'recommendation'=>$all_admin
                ? 'Підключення має підтверджені права керування налаштуваннями, плагінами й темами.'
                : 'Деякі права не підтверджені. Потрібен Application Password користувача-адміністратора; значення null означає, що WordPress не дозволив однозначно перевірити право.',
        );
    }

    private static function safe_status($status) {
        $status=sanitize_key($status ?: 'draft');
        return in_array($status,array('draft','pending','private','publish','future'),true) ? $status : 'draft';
    }
    private static function content_payload($p) {
        $out=array();
        if (array_key_exists('title',$p)) { $out['title']=sanitize_text_field($p['title']); }
        if (array_key_exists('content',$p)) { $out['content']=wp_kses_post($p['content']); }
        if (array_key_exists('excerpt',$p)) { $out['excerpt']=wp_kses_post($p['excerpt']); }
        if (array_key_exists('slug',$p)) { $out['slug']=sanitize_title($p['slug']); }
        if (array_key_exists('status',$p)) { $out['status']=self::safe_status($p['status']); }
        return $out;
    }

    private static function local_post_payload($params) {
        $source = self::content_payload($params);
        $map = array(
            'title' => 'post_title',
            'content' => 'post_content',
            'excerpt' => 'post_excerpt',
            'slug' => 'post_name',
            'status' => 'post_status',
        );
        $payload = array();
        foreach ($map as $source_key => $target_key) {
            if (array_key_exists($source_key, $source)) {
                $payload[$target_key] = $source[$source_key];
            }
        }
        return $payload;
    }

    private static function local_content($type,$op,$p) {
        $post_type=$type==='page' ? 'page' : 'post';
        if ($op==='list') {
            $limit=min(50,max(1,absint($p['per_page'] ?? 10))); $status=sanitize_key($p['status'] ?? 'publish');
            if (!in_array($status,array('publish','draft','pending','private','future','any'),true)) { $status='publish'; }
            $posts=get_posts(array('numberposts'=>$limit,'post_status'=>$status,'post_type'=>$post_type,'orderby'=>'date','order'=>'DESC')); $items=array();
            foreach ($posts as $post) { $items[]=array('id'=>(int)$post->ID,'date'=>$post->post_date,'slug'=>$post->post_name,'status'=>$post->post_status,'link'=>get_permalink($post),'title'=>get_the_title($post)); }
            return array('count'=>count($items),'items'=>$items);
        }
        $id=absint($p['id'] ?? 0);
        if ($op==='get') {
            $post=get_post($id); if (!$post || $post->post_type!==$post_type) { return new WP_Error('uapm_agent_content_missing','Матеріал не знайдено.'); }
            return array('id'=>(int)$post->ID,'title'=>get_the_title($post),'status'=>$post->post_status,'slug'=>$post->post_name,'link'=>get_permalink($post),'content'=>$post->post_content,'excerpt'=>$post->post_excerpt);
        }
        if ($op==='create') {
            $data=self::local_post_payload($p); if (empty($data['post_title'])) { return new WP_Error('uapm_agent_title_required','Потрібен title.'); }
            $data['post_type']=$post_type; $data['post_status']=$data['post_status'] ?? 'draft';
            $id=wp_insert_post($data,true);
        } elseif ($op==='update') {
            if (!$id) { return new WP_Error('uapm_agent_id_required','Потрібен params.id.'); }
            $existing=get_post($id); if (!$existing || $existing->post_type!==$post_type) { return new WP_Error('uapm_agent_content_missing','Матеріал не знайдено.'); }
            $data=self::local_post_payload($p); $data['ID']=$id;
            $id=wp_update_post($data,true);
        } elseif ($op==='delete') {
            if (!$id) { return new WP_Error('uapm_agent_id_required','Потрібен params.id.'); }
            $existing=get_post($id); if (!$existing || $existing->post_type!==$post_type) { return new WP_Error('uapm_agent_content_missing','Матеріал не знайдено.'); }
            if (!wp_delete_post($id,true)) { return new WP_Error('uapm_agent_delete_failed','Не вдалося видалити матеріал.'); }
            return array('deleted'=>true,'id'=>$id,'type'=>$type);
        } else { return new WP_Error('uapm_agent_invalid_content_action','Непідтримувана операція.'); }
        if (is_wp_error($id)) { return $id; }
        $saved=get_post($id);
        return array('saved'=>true,'id'=>(int)$id,'type'=>$type,'status'=>$saved ? $saved->post_status : '', 'link'=>$saved ? get_permalink($saved) : '', 'title'=>$saved ? get_the_title($saved) : '');
    }

    private static function remote_content($site,$type,$op,$p) {
        $endpoint=$type==='page' ? 'wp/v2/pages' : 'wp/v2/posts'; $id=absint($p['id'] ?? 0);
        if ($op==='list') {
            $limit=min(50,max(1,absint($p['per_page'] ?? 10))); $status=sanitize_key($p['status'] ?? 'publish');
            if (!in_array($status,array('publish','draft','pending','private','future','any'),true)) { $status='publish'; }
            $data=self::remote_request($site,$endpoint.'?context=edit&per_page='.$limit.'&status='.rawurlencode($status).'&_fields=id,date,slug,status,link,title');
            return is_wp_error($data) ? $data : array('count'=>count($data),'items'=>$data);
        }
        if ($op==='get') { if (!$id) { return new WP_Error('uapm_agent_id_required','Потрібен params.id.'); } $data=self::remote_request($site,$endpoint.'/'.$id.'?context=edit'); }
        elseif ($op==='create') { $body=self::content_payload($p); if (empty($body['title'])) { return new WP_Error('uapm_agent_title_required','Потрібен title.'); } $data=self::remote_request($site,$endpoint,'POST',$body); }
        elseif ($op==='update') { if (!$id) { return new WP_Error('uapm_agent_id_required','Потрібен params.id.'); } $data=self::remote_request($site,$endpoint.'/'.$id,'POST',self::content_payload($p)); }
        elseif ($op==='delete') { if (!$id) { return new WP_Error('uapm_agent_id_required','Потрібен params.id.'); } $data=self::remote_request($site,$endpoint.'/'.$id.'?force=true','DELETE'); return is_wp_error($data) ? $data : array('deleted'=>!empty($data['deleted']),'id'=>$id,'type'=>$type); }
        else { return new WP_Error('uapm_agent_invalid_content_action','Непідтримувана операція.'); }
        if (is_wp_error($data)) { return $data; }
        return array('id'=>absint($data['id'] ?? $id),'type'=>$type,'status'=>sanitize_key($data['status'] ?? ''),'link'=>esc_url_raw($data['link'] ?? ''),'title'=>sanitize_text_field($data['title']['rendered'] ?? $data['title'] ?? ''),'content'=>wp_kses_post($data['content']['rendered'] ?? ''));
    }

    private static function allowed_wp_rest_path($path, $method = 'GET') {
        $path = ltrim((string) $path, '/');
        $method = strtoupper((string) $method);
        if ($path === '' || strpos($path, '..') !== false || strpos($path, '://') !== false || strpos($path, '\\\\') !== false || !in_array($method, array('GET','POST','PUT','PATCH','DELETE'), true)) {
            return false;
        }
        // Read-only discovery and audits may use plugin REST namespaces too.
        // Sensitive identity, credentials and global settings endpoints stay blocked.
        if ($method === 'GET') {
            $blocked = array(
                'wp/v2/users', 'wp/v2/settings', 'wp/v2/application-passwords',
                'wp/v2/authorization', 'wp/v2/auth',
            );
            foreach ($blocked as $prefix) {
                if ($path === $prefix || strpos($path, $prefix . '/') === 0) { return false; }
            }
            $segments = explode('/', $path);
            $namespace = count($segments) >= 2 ? $segments[0] . '/' . $segments[1] : $segments[0];
            return (bool) preg_match('#^[a-z0-9_-]+(?:/[a-z0-9_-]+)?$#i', $namespace);
        }
        // Core content and SEO writes retain their explicit route allowlist.
        $prefixes = array(
            'wp/v2/posts', 'wp/v2/pages', 'wp/v2/categories', 'wp/v2/tags',
            'wp/v2/media', 'wp/v2/comments',
            'uapm/v1/', 'yoast/v1/', 'rankmath/v1/', 'aioseo/v1/',
        );
        foreach ($prefixes as $prefix) {
            if ($path === rtrim($prefix, '/') || strpos($path, rtrim($prefix, '/') . '/') === 0 || (substr($prefix, -1) === '/' && strpos($path, $prefix) === 0)) {
                return true;
            }
        }
        // Allow approval-gated POST/PUT/PATCH calls to custom plugin APIs so
        // scanners and maintenance tools can run. Destructive and secret-bearing
        // endpoints are deliberately excluded; DELETE is never opened here.
        if (in_array($method, array('POST','PUT','PATCH'), true)) {
            $blocked = array('/delete','/remove','/trash','/purge','/cleanup','/uninstall','/credentials','/password','/token','/users','/application-passwords','/secrets');
            foreach ($blocked as $fragment) {
                if (strpos('/' . strtolower($path), $fragment) !== false) { return false; }
            }
            $segments = explode('/', $path);
            $namespace = count($segments) >= 2 ? $segments[0] . '/' . $segments[1] : '';
            return $namespace !== '' && !in_array($namespace, array('wp/v2'), true)
                && (bool) preg_match('#^[a-z0-9_-]+/[a-z0-9_-]+$#i', $namespace);
        }
        return false;
    }

    private static function local_rest_request($path, $method = 'GET', $data = array()) {
        if (!class_exists('WP_REST_Request') || !function_exists('rest_do_request')) {
            return new WP_Error('uapm_agent_rest_unavailable', 'WordPress REST API недоступний.');
        }
        $request = new WP_REST_Request(strtoupper($method), '/' . ltrim($path, '/'));
        if (strtoupper($method) === 'GET') {
            $request->set_query_params(is_array($data) ? $data : array());
        } else {
            $body = is_array($data) ? $data : array();
            $request->set_header('content-type', 'application/json');
            $request->set_body(wp_json_encode($body));
            $request->set_body_params($body);
        }
        $response = rest_do_request($request);
        if (is_wp_error($response)) { return $response; }
        if (method_exists($response, 'is_error') && $response->is_error()) {
            $payload = $response->get_data();
            $message = is_array($payload) && !empty($payload['message']) ? sanitize_text_field($payload['message']) : 'WordPress REST API повернув помилку.';
            return new WP_Error('uapm_agent_rest_error', $message, array('status' => $response->get_status()));
        }
        return is_object($response) && method_exists($response, 'get_data') ? $response->get_data() : $response;
    }

    private static function github_request($path, $method = 'GET', $body = null) {
        $path = trim((string) $path);
        if (!preg_match('#^/repos/portallcomua/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.%+-]+)*(?:\\?[^\\s#]*)?$#', $path) || strpos($path, '..') !== false) {
            return new WP_Error('uapm_agent_github_path', 'Дозволені лише API-шляхи репозиторіїв portallcomua.');
        }
        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $token = sanitize_text_field($settings['github_token'] ?? '');
        if ($token === '') { return new WP_Error('uapm_agent_github_token', 'У налаштуваннях UA Project Manager не задано GitHub token.'); }
        $args = array(
            'method' => strtoupper($method),
            'timeout' => 25,
            'redirection' => 0,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'UA-Project-Manager-Cloud-Agent',
                'Content-Type' => 'application/json',
            ),
        );
        if ($body !== null) { $args['body'] = wp_json_encode($body); }
        $response = wp_safe_remote_request('https://api.github.com' . $path, $args);
        if (is_wp_error($response)) { return $response; }
        $code = (int) wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $data = $raw !== '' ? json_decode($raw, true) : array();
        if ($code < 200 || $code >= 300) {
            $message = is_array($data) && !empty($data['message']) ? sanitize_text_field($data['message']) : 'GitHub HTTP ' . $code;
            return new WP_Error('uapm_agent_github_http', $message, array('status' => $code));
        }
        return is_array($data) ? $data : array();
    }

    private static function local_plugins() {
        if (!function_exists('get_plugins')) { require_once ABSPATH.'wp-admin/includes/plugin.php'; }
        $items=array();
        foreach (get_plugins() as $file=>$plugin) { $items[]=array('plugin'=>$file,'name'=>sanitize_text_field($plugin['Name'] ?? $file),'version'=>sanitize_text_field($plugin['Version'] ?? ''),'active'=>is_plugin_active($file),'author'=>sanitize_text_field(wp_strip_all_tags($plugin['Author'] ?? ''))); }
        return array('count'=>count($items),'plugins'=>$items);
    }

    private static function execute_task($json,$target) {
        $task=json_decode((string)$json,true);
        if (!is_array($task) || empty($task['action'])) { return new WP_Error('uapm_agent_task_format','Некоректне JSON-завдання.'); }
        $action=sanitize_key($task['action']); $p=isset($task['params'])&&is_array($task['params']) ? $task['params'] : array();
        if (!self::known_action($action)) { return new WP_Error('uapm_agent_action_denied','Дія не дозволена.'); }
        $site=null;
        if ($target!=='') { $site=self::find_site($target); if (!$site) { return new WP_Error('uapm_agent_unknown_target','Сайт не зареєстрований.'); } }

        if ($action==='list_sites') {
            $s=self::settings(); $items=array(array('label'=>get_bloginfo('name'),'url'=>home_url('/'),'main'=>true));
            foreach ((array)($s['sites'] ?? array()) as $item) { $items[]=array('label'=>sanitize_text_field($item['label'] ?? ''),'url'=>esc_url_raw($item['url'] ?? ''),'connected'=>!empty($item['username'])&&!empty($item['app_password']),'main'=>false); }
            return array('count'=>count($items),'sites'=>$items);
        }
        if ($action==='site_info') {
            if ($site) { $d=self::remote_request($site,''); if (is_wp_error($d)) { return $d; } return array('name'=>sanitize_text_field($d['name'] ?? ''),'url'=>esc_url_raw($d['url'] ?? $site['url']),'description'=>sanitize_text_field($d['description'] ?? ''),'home'=>esc_url_raw($d['home'] ?? $site['url']),'agent'=>'connected'); }
            return array('name'=>get_bloginfo('name'),'url'=>home_url('/'),'description'=>get_bloginfo('description'),'wp_version'=>get_bloginfo('version'),'php_version'=>PHP_VERSION,'timezone'=>wp_timezone_string());
        }
        if (in_array($action,array('list_posts','list_pages','get_post','get_page','create_post','update_post','delete_post','create_page','update_page','delete_page'),true)) {
            $type=(strpos($action,'page')!==false) ? 'page' : 'post';
            $op=(strpos($action,'list_')===0) ? 'list' : ((strpos($action,'get_')===0) ? 'get' : str_replace('_'.$type,'',$action));
            return $site ? self::remote_content($site,$type,$op,$p) : self::local_content($type,$op,$p);
        }
        if ($action==='site_capabilities') {
            if (!$site) { return self::site_capabilities_data(); }
            return self::remote_site_capabilities($site);
        }
        if ($action==='list_plugins') {
            if (!$site) { return self::local_plugins(); }
            $plugins=self::remote_request($site,'wp/v2/plugins?context=edit&per_page=100');
            if (is_wp_error($plugins)) {
                $diagnostic=self::remote_site_capabilities($site);
                return array('count'=>0,'plugins'=>array(),'access_denied'=>true,'diagnostic'=>$diagnostic,'error'=>$plugins->get_error_message());
            }
            $items=array();
            foreach ((array)$plugins as $plugin) {
                if (!is_array($plugin)) { continue; }
                $items[]=array(
                    'plugin'=>sanitize_text_field($plugin['plugin'] ?? ''),
                    'name'=>sanitize_text_field($plugin['name'] ?? $plugin['plugin'] ?? ''),
                    'version'=>sanitize_text_field($plugin['version'] ?? ''),
                    'active'=>($plugin['status'] ?? '')==='active',
                    'status'=>sanitize_key($plugin['status'] ?? ''),
                    'author'=>sanitize_text_field(wp_strip_all_tags($plugin['author'] ?? '')),
                );
            }
            return array('count'=>count($items),'plugins'=>$items,'source'=>'WordPress core REST API');
        }
        if ($action==='activate_plugin' || $action==='deactivate_plugin') {
            $plugin=sanitize_text_field($p['plugin'] ?? '');
            if ($plugin==='' || strpos($plugin,'..')!==false) { return new WP_Error('uapm_agent_plugin_required','Потрібен params.plugin з точним шляхом плагіна.'); }
            $status=$action==='activate_plugin' ? 'active' : 'inactive';
            if ($site) {
                $d=self::remote_request($site,'wp/v2/plugins/'.rawurlencode($plugin),'POST',array('status'=>$status));
                return is_wp_error($d) ? $d : array('plugin'=>$plugin,'status'=>$status,'site'=>$site['url']);
            }
            if (!function_exists('get_plugins')) { require_once ABSPATH.'wp-admin/includes/plugin.php'; }
            if (!isset(get_plugins()[$plugin])) { return new WP_Error('uapm_agent_plugin_missing','Плагін не знайдено за plugin path.'); }
            if ($status==='active') { $r=activate_plugin($plugin,'',false,true); if (is_wp_error($r)) { return $r; } }
            else { deactivate_plugins($plugin,false,false); }
            return array('plugin'=>$plugin,'status'=>$status,'site'=>home_url('/'));
        }
        if ($action === 'wp_rest_index') {
            if ($site) {
                $index = self::remote_request($site, '');
                if (is_wp_error($index)) { return $index; }
            } else {
                // Do not dispatch an empty REST path ("/"), which is not the REST index.
                // Read the registered routes directly from WordPress' REST server.
                if (!function_exists('rest_get_server')) {
                    return new WP_Error('uapm_agent_rest_unavailable', 'WordPress REST server is not initialized.');
                }
                $server = rest_get_server();
                $index = array('routes'=>$server->get_routes(),'namespaces'=>$server->get_namespaces());
            }
            $routes = array();
            foreach ((array) ($index['routes'] ?? array()) as $route => $definition) {
                $lower = strtolower((string) $route);
                foreach (array('/users','/settings','application-passwords','/secrets','/credentials','/auth') as $blocked) {
                    if (strpos($lower, $blocked) !== false) { continue 2; }
                }
                $methods = array();
                foreach ((array) ($definition['endpoints'] ?? array()) as $endpoint) {
                    foreach ((array) ($endpoint['methods'] ?? array()) as $method => $enabled) {
                        if ($enabled) { $methods[] = strtoupper((string) $method); }
                    }
                }
                $routes[] = array('route'=>(string) $route,'methods'=>array_values(array_unique($methods)));
            }
            return array('site'=>$site ? $site['url'] : home_url('/'),'namespaces'=>(array) ($index['namespaces'] ?? array()),'route_count'=>count($routes),'routes'=>$routes);
        }
        if ($action === 'wp_rest_get' || $action === 'wp_rest_write') {
            $path = sanitize_text_field($p['path'] ?? '');
            $method = $action === 'wp_rest_get' ? 'GET' : strtoupper(sanitize_key($p['method'] ?? 'POST'));
            if (!self::allowed_wp_rest_path($path, $method)) { return new WP_Error('uapm_agent_rest_path_denied', $method === 'GET' ? 'REST-маршрут має некоректний формат або належить до захищених даних користувачів/налаштувань.' : 'Запис через цей WordPress REST-маршрут не дозволений політикою безпеки.'); }
            if (!in_array($method, array('GET','POST','PUT','PATCH','DELETE'), true)) { return new WP_Error('uapm_agent_rest_method','HTTP-метод не дозволений.'); }
            if ($action === 'wp_rest_write' && $method === 'DELETE' && strpos($path, 'wp/v2/plugins') === 0) {
                return new WP_Error('uapm_agent_plugin_delete_blocked','Видалення плагінів через Cloud Agent заблоковано.');
            }
            $data = $action === 'wp_rest_get' ? (array)($p['query'] ?? array()) : (array)($p['body'] ?? array());
            if ($site) {
                $query = $method === 'GET' && $data ? '?' . http_build_query($data) : '';
                return self::remote_request($site, $path . $query, $method, $method === 'GET' ? null : $data);
            }
            return self::local_rest_request($path, $method, $data);
        }
        if ($action === 'uapm_snapshot' || $action === 'uapm_sync' || $action === 'mailings_progress' || $action === 'mailings_launch') {
            $routes = array(
                'uapm_snapshot' => array('uapm/v1/mobile/sync','GET'),
                'uapm_sync' => array('uapm/v1/mobile/sync','POST'),
                'mailings_progress' => array('uapm/v1/mailings/progress','GET'),
                'mailings_launch' => array('uapm/v1/mailings/launch','POST'),
            );
            $route = $routes[$action][0]; $method = $routes[$action][1];
            $body = $action === 'uapm_sync' ? (array)($p['payload'] ?? array()) : (($action === 'mailings_launch') ? array('campaigns' => (array)($p['campaigns'] ?? array())) : null);
            if ($site) { return self::remote_request($site,$route,$method,$body); }
            return self::local_rest_request($route,$method,$body ?: array());
        }
        if ($action === 'github_get' || $action === 'github_write') {
            $path = (string)($p['path'] ?? '');
            $method = $action === 'github_get' ? 'GET' : strtoupper(sanitize_key($p['method'] ?? 'POST'));
            if (!in_array($method,array('GET','POST','PATCH','PUT','DELETE'),true)) { return new WP_Error('uapm_agent_github_method','HTTP-метод GitHub не дозволений.'); }
            $path_only = strtok($path,'?');
            $lower_path = strtolower((string)$path_only);
            foreach (array('/secrets','/actions/secrets','/hooks','/deploy_keys','/collaborators','/environments','/rulesets') as $blocked) {
                if (strpos($lower_path,$blocked)!==false) { return new WP_Error('uapm_agent_github_restricted','Цей адміністративний маршрут GitHub заблоковано.'); }
            }
            if ($method === 'DELETE' && (preg_match('#^/repos/portallcomua/[^/]+/?$#',$path_only) || preg_match('#^/repos/portallcomua/[^/]+/git/refs/heads/main$#',$path_only))) {
                return new WP_Error('uapm_agent_github_delete_blocked','Видалення репозиторію або його main-гілки заблоковано.');
            }
            return self::github_request($path,$method,$action==='github_get' ? null : ($p['body'] ?? array()));
        }
        return new WP_Error('uapm_agent_action_denied','Дія не дозволена.');
    }

    public static function add_test_task() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden',403); }
        check_admin_referer('uapm_cloud_agent_add_test_task');
        $selected=sanitize_key(wp_unslash($_POST['target_site_id'] ?? 'main')); $target='';
        if ($selected!=='main') {
            $s=self::settings(); $sites=$s['sites'] ?? array();
            if (!isset($sites[$selected]) || empty($sites[$selected]['username']) || empty($sites[$selected]['app_password'])) { wp_die('Сайт не підключений або не має облікових даних.',400); }
            $target=untrailingslashit($sites[$selected]['url']);
        }
        global $wpdb; $table=$wpdb->prefix.self::TABLE; $now=current_time('mysql');
        $ok=$wpdb->insert($table,array('task'=>wp_json_encode(array('action'=>'site_info','params'=>array())),'target'=>$target,'status'=>'pending','created_at'=>$now,'updated_at'=>$now),array('%s','%s','%s','%s','%s'));
        if (!$ok) { wp_die('Не вдалося додати перевірку.',500); }
        wp_schedule_single_event(time()+2,'uapm_cloud_agent_process');
        wp_safe_redirect(add_query_arg('task_added','1',admin_url('admin.php?page=uapm-cloud-agent'))); exit;
    }

    public static function approve_task() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden',403); }
        $id=absint($_POST['task_id'] ?? 0); check_admin_referer('uapm_cloud_agent_approve_task_'.$id);
        global $wpdb; $table=$wpdb->prefix.self::TABLE;
        $row=$wpdb->get_row($wpdb->prepare("SELECT task,status FROM {$table} WHERE id=%d",$id));
        $p=$row ? json_decode($row->task,true) : null;
        if (!$row || $row->status!=='awaiting_approval' || !is_array($p) || !self::write_action(sanitize_key($p['action'] ?? ''))) { wp_die('Завдання не очікує підтвердження або некоректне.',409); }
        $wpdb->update($table,array('status'=>'pending','approved_by'=>get_current_user_id(),'updated_at'=>current_time('mysql')),array('id'=>$id),array('%s','%d','%s'),array('%d'));
        self::process_queue();
        wp_safe_redirect(add_query_arg('approved','1',admin_url('admin.php?page=uapm-cloud-agent'))); exit;
    }

    public static function reject_task() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden',403); }
        $id=absint($_POST['task_id'] ?? 0); check_admin_referer('uapm_cloud_agent_reject_task_'.$id);
        global $wpdb; $table=$wpdb->prefix.self::TABLE;
        $wpdb->update($table,array('status'=>'rejected','updated_at'=>current_time('mysql')),array('id'=>$id,'status'=>'awaiting_approval'),array('%s','%s'),array('%d','%s'));
        if (class_exists('UAPM_Cloud_Agent_AI')) { UAPM_Cloud_Agent_AI::dispatch_worker_async(); }
        wp_safe_redirect(add_query_arg('rejected','1',admin_url('admin.php?page=uapm-cloud-agent'))); exit;
    }

    public static function process_now() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden',403); }
        check_admin_referer('uapm_cloud_agent_process_now'); self::process_queue();
        wp_safe_redirect(add_query_arg('processed','1',admin_url('admin.php?page=uapm-cloud-agent'))); exit;
    }

    public static function process_queue() {
        if (get_transient('uapm_cloud_agent_worker_lock')) { return array('ok'=>true,'locked'=>true,'processed'=>0); }
        set_transient('uapm_cloud_agent_worker_lock',1,60);
        global $wpdb; $table=$wpdb->prefix.self::TABLE;
        $processed = 0;
        $wpdb->query("UPDATE {$table} SET status='pending',updated_at='".esc_sql(current_time('mysql'))."' WHERE status='processing' AND updated_at < DATE_SUB(NOW(),INTERVAL 15 MINUTE)");
        for ($i=0;$i<3;$i++) {
            $row=$wpdb->get_row("SELECT id,task,target,approved_by FROM {$table} WHERE status='pending' ORDER BY id ASC LIMIT 1");
            if (!$row) { break; }
            $claimed=$wpdb->update($table,array('status'=>'processing','updated_at'=>current_time('mysql')),array('id'=>(int)$row->id,'status'=>'pending'),array('%s','%s'),array('%d','%s'));
            if (!$claimed) { continue; }
            $processed++;
            $previous_user_id = get_current_user_id();
            $agent_settings = self::settings();
            $execution_user_id = !empty($row->approved_by) ? absint($row->approved_by) : absint($agent_settings['token_user_id'] ?? 0);
            if ($execution_user_id) { wp_set_current_user($execution_user_id); }
            try {
                $result = self::execute_task($row->task, $row->target);
            } finally {
                wp_set_current_user($previous_user_id);
            }
            if (is_wp_error($result)) { $wpdb->update($table,array('status'=>'failed','error'=>$result->get_error_message(),'updated_at'=>current_time('mysql')),array('id'=>(int)$row->id),array('%s','%s','%s'),array('%d')); }
            else { $wpdb->update($table,array('status'=>'completed','result'=>wp_json_encode($result),'error'=>null,'updated_at'=>current_time('mysql')),array('id'=>(int)$row->id),array('%s','%s','%s','%s'),array('%d')); }
        }
        delete_transient('uapm_cloud_agent_worker_lock');
        do_action('uapm_cloud_agent_queue_tick');
        $pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status='pending'");
        return array('ok'=>true,'locked'=>false,'processed'=>$processed,'pending'=>$pending,'timestamp'=>current_time('mysql'));
    }

    /**
     * Public, authenticated MCP bridge helpers. These still use the existing
     * allowlisted task engine and administrator approval queue.
     */
    public static function mcp_sites() {
        $settings = self::settings();
        $items = array(array('site_id'=>'main','label'=>get_bloginfo('name'),'url'=>home_url('/'),'main'=>true,'connected'=>true));
        foreach ((array) ($settings['sites'] ?? array()) as $site) {
            if (empty($site['url'])) { continue; }
            $url = untrailingslashit($site['url']);
            $items[] = array(
                'site_id' => substr(hash('sha256', $url), 0, 16),
                'label' => sanitize_text_field($site['label'] ?? ''),
                'url' => esc_url_raw($url),
                'main' => false,
                'connected' => !empty($site['username']) && !empty($site['app_password']),
            );
        }
        return array('count'=>count($items),'sites'=>$items);
    }

    public static function mcp_submit_task($action, $params, $site_id, $user_id) {
        global $wpdb;
        $action = sanitize_key($action);
        if (!self::known_action($action)) {
            return new WP_Error('uapm_agent_action_denied', 'Дія не дозволена.');
        }
        if (!is_array($params)) { return new WP_Error('uapm_agent_params', 'Параметри завдання мають бути об’єктом.'); }
        $site_id = sanitize_text_field((string) $site_id);
        $target = '';
        if ($site_id !== '' && $site_id !== 'main') {
            $settings = self::settings();
            $matched = false;
            foreach ((array) ($settings['sites'] ?? array()) as $site) {
                if (empty($site['url'])) { continue; }
                $url = untrailingslashit($site['url']);
                if (hash_equals(substr(hash('sha256', $url), 0, 16), $site_id)) {
                    if (empty($site['username']) || empty($site['app_password'])) {
                        return new WP_Error('uapm_agent_site_auth', 'Для вибраного сайту не налаштовано WordPress Application Password.');
                    }
                    $target = $url;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) { return new WP_Error('uapm_agent_unknown_target', 'Вибраний сайт не зареєстрований у UA Cloud Agent. Спочатку виклич uapm_sites_list.'); }
        }
        $task = wp_json_encode(array('action'=>$action,'params'=>$params));
        if (!$task || strlen($task) > 12000) { return new WP_Error('uapm_agent_task_too_large', 'Завдання порожнє або перевищує дозволений розмір.'); }
        $write = self::write_action($action);
        $status = $write ? 'awaiting_approval' : 'pending';
        $table = $wpdb->prefix . self::TABLE;
        $now = current_time('mysql');
        $inserted = $wpdb->insert($table, array(
            'task'=>$task,
            'target'=>$target,
            'status'=>$status,
            'approved_by'=>$write ? 0 : absint($user_id),
            'created_at'=>$now,
            'updated_at'=>$now,
        ), array('%s','%s','%s','%d','%s','%s'));
        if (!$inserted) { return new WP_Error('uapm_agent_db_error', 'Не вдалося додати завдання до черги.'); }
        $id = (int) $wpdb->insert_id;
        if ($write) {
            do_action('uapm_cloud_agent_approval_required', $id, $action, $target);
        } else {
            self::process_queue();
        }
        return self::mcp_get_task($id);
    }

    public static function mcp_get_task($id) {
        global $wpdb;
        $id = absint($id);
        if (!$id) { return new WP_Error('uapm_agent_task_id', 'Потрібен коректний task_id.'); }
        $table = $wpdb->prefix . self::TABLE;
        $row = $wpdb->get_row($wpdb->prepare("SELECT id,task,target,status,result,error,created_at,updated_at FROM {$table} WHERE id=%d", $id), ARRAY_A);
        if (!$row) { return new WP_Error('uapm_agent_not_found', 'Завдання не знайдено.'); }
        $task = json_decode((string) $row['task'], true);
        $result = $row['result'] ? json_decode($row['result'], true) : null;
        return array(
            'task_id'=>(int) $row['id'],
            'action'=>sanitize_key($task['action'] ?? ''),
            'site'=>$row['target'] ?: home_url('/'),
            'status'=>sanitize_key($row['status']),
            'approval_required'=>$row['status'] === 'awaiting_approval',
            'result'=>$result,
            'error'=>$row['error'] ? sanitize_text_field($row['error']) : null,
            'created_at'=>$row['created_at'],
            'updated_at'=>$row['updated_at'],
        );
    }

    public static function mcp_list_tasks($limit = 20) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $limit = min(50, max(1, absint($limit)));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id FROM {$table} ORDER BY id DESC LIMIT %d", $limit), ARRAY_A);
        $items = array();
        foreach ((array) $rows as $row) {
            $item = self::mcp_get_task((int) $row['id']);
            if (!is_wp_error($item)) { $items[] = $item; }
        }
        return array('count'=>count($items),'tasks'=>$items);
    }
}
UAPM_Cloud_Agent::init();
