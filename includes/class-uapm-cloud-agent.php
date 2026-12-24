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

    private static $read_actions = array('site_info','site_capabilities','list_sites','list_posts','list_pages','get_post','get_page','list_plugins','wp_rest_get','wp_rest_index','github_get','mailings_progress','uapm_snapshot','file_list','file_read','custom_css_get','site_audit','browser_check');
    private static $write_actions = array('create_post','update_post','delete_post','create_page','update_page','delete_page','activate_plugin','deactivate_plugin','wp_rest_write','github_write','mailings_launch','uapm_sync','file_write','file_rollback','custom_css_set');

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
        $schedules['uapm_agent_one_minute'] = array('interval' => 60, 'display' => __('Every minute (UA Cloud Agent)', 'ua-project-manager'));
        $schedules['uapm_agent_five_minutes'] = array('interval' => 300, 'display' => __('Every five minutes (UA Cloud Agent)', 'ua-project-manager'));
        return $schedules;
    }

    public static function schedule() {
        if (!wp_next_scheduled('uapm_cloud_agent_process')) { wp_schedule_event(time() + 60, 'uapm_agent_one_minute', 'uapm_cloud_agent_process'); }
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
            'mailings_launch'=>'Запуск email-кампаній','uapm_snapshot'=>'Дані UA Project Manager','uapm_sync'=>'Оновлення даних UA Project Manager','file_list'=>'Перелік файлів wp-content','file_read'=>'Читання файлу wp-content','file_write'=>'Редагування файлу wp-content','file_rollback'=>'Відкат файлу з резервної копії','custom_css_get'=>'Читання додаткового CSS','custom_css_set'=>'Оновлення додаткового CSS','site_audit'=>'Технічний і SEO-аудит сторінки','browser_check'=>'Перевірка рендерінгу та мобільної верстки'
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
            <p><strong>Не створюй тут окреме Cron-завдання.</strong> Єдиний рекомендований розклад для UA Cloud Agent AI налаштовується на сторінці «UA Cloud Agent AI» — там уже формується захищена команда запуску щохвилини.</p>
            <p>Цей URL залишено як резервний ручний запуск і для діагностики. Він не потребує окремого запису в Cron Jobs.</p>
            <p><a class="button button-secondary" href="<?php echo esc_url(admin_url('admin.php?page=uapm-cloud-agent-ai')); ?>">Відкрити єдині налаштування Cron</a></p>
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
            <h2>Перевірка з'єднання та прав доступу</h2>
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
        register_rest_route(self::REST_NS,'/bridge/files',array(
            array('methods'=>'GET','callback'=>array(__CLASS__,'rest_bridge_files'),'permission_callback'=>array(__CLASS__,'rest_bridge_permission')),
            array('methods'=>'POST','callback'=>array(__CLASS__,'rest_bridge_files'),'permission_callback'=>array(__CLASS__,'rest_bridge_permission')),
        ));
        register_rest_route(self::REST_NS,'/bridge/custom-css',array(
            array('methods'=>'GET','callback'=>array(__CLASS__,'rest_bridge_custom_css'),'permission_callback'=>array(__CLASS__,'rest_bridge_permission')),
            array('methods'=>'POST','callback'=>array(__CLASS__,'rest_bridge_custom_css'),'permission_callback'=>array(__CLASS__,'rest_bridge_permission')),
        ));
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
        if ($path === '' || strpos($path, '..') !== false || strpos($path, '://') !== false || strpos($path, '\\') !== false || !in_array($method, array('GET','POST','PUT','PATCH','DELETE'), true)) {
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
            'wp/v2/media', 'wp/v2/comments', 'wp/v2/settings',
            'wp/v2/navigation', 'wp/v2/templates', 'wp/v2/template-parts', 'wp/v2/global-styles',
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
        if (in_array($action, array('file_list','file_read','file_write','file_rollback'), true)) {
            return self::execute_file_action($site, $action, $p);
        }
        if ($action === 'custom_css_get' || $action === 'custom_css_set') {
            return self::execute_custom_css($site, $action, $p);
        }
        if ($action === 'site_audit') {
            return self::execute_site_audit($site, $p);
        }
        if ($action === 'browser_check') {
            return self::execute_browser_check($site, $p);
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
        $ok=$wpdb->insert($table,array('task'=>wp_json_encode(array('action'=>'site_capabilities','params'=>array())),'target'=>$target,'status'=>'pending','created_at'=>$now,'updated_at'=>$now),array('%s','%s','%s','%s','%s'));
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

    public static function process_queue($max_tasks = 3) {
        $max_tasks = max(1, min(5, is_numeric($max_tasks) ? (int) $max_tasks : 3));
        if (get_transient('uapm_cloud_agent_worker_lock')) {
            return array('ok' => true, 'locked' => true, 'processed' => 0, 'recovered_stale' => 0, 'poison_failed' => 0);
        }
        set_transient('uapm_cloud_agent_worker_lock', 1, 300);
        if (function_exists('set_time_limit')) { @set_time_limit(180); }
        if (function_exists('ignore_user_abort')) { @ignore_user_abort(true); }

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $processed = 0;
        $recovered_stale = 0;
        $poison_failed = 0;

        try {
            $stale_before = wp_date('Y-m-d H:i:s', time() - 900);
            $stale_ids = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$table} WHERE status='processing' AND updated_at < %s ORDER BY id ASC LIMIT 20",
                $stale_before
            ));
            foreach ((array) $stale_ids as $stale_id) {
                $stale_id = (int) $stale_id;
                if ($stale_id <= 0) { continue; }
                $attempts_key = 'uapm_ca_attempts_' . $stale_id;
                $attempt_record = get_option($attempts_key, false);
                if (!is_array($attempt_record)) {
                    $attempt_record = array('count'=>absint(get_transient($attempts_key)), 'updated'=>time());
                }
                if (empty($attempt_record['updated']) || time() - (int) $attempt_record['updated'] > DAY_IN_SECONDS) {
                    $attempt_record = array('count'=>0, 'updated'=>time());
                }
                $attempts = absint($attempt_record['count'] ?? 0) + 1;
                if ($attempts >= 3) {
                    $updated = $wpdb->update(
                        $table,
                        array('status'=>'failed','error'=>'Перевищено ліміт спроб (3) після переривання/таймауту PHP. Перевірте php error_log і стан сайту перед повтором.','updated_at'=>current_time('mysql')),
                        array('id'=>$stale_id,'status'=>'processing'),
                        array('%s','%s','%s'),
                        array('%d','%s')
                    );
                    delete_option($attempts_key);
                    delete_transient($attempts_key);
                    if ($updated) { $poison_failed++; }
                } else {
                    update_option($attempts_key, array('count'=>$attempts,'updated'=>time()), false);
                    delete_transient($attempts_key);
                    $updated = $wpdb->update(
                        $table,
                        array('status'=>'pending','updated_at'=>current_time('mysql')),
                        array('id'=>$stale_id,'status'=>'processing'),
                        array('%s','%s'),
                        array('%d','%s')
                    );
                    if ($updated) { $recovered_stale++; }
                }
            }

            for ($i = 0; $i < $max_tasks; $i++) {
                $row = $wpdb->get_row("SELECT id,task,target,approved_by FROM {$table} WHERE status='pending' ORDER BY id ASC LIMIT 1");
                if (!$row) {
                    break;
                }

                $claimed = $wpdb->update(
                    $table,
                    array('status' => 'processing', 'updated_at' => current_time('mysql')),
                    array('id' => (int) $row->id, 'status' => 'pending'),
                    array('%s', '%s'),
                    array('%d', '%s')
                );
                if (!$claimed) {
                    continue;
                }

                $processed++;
                $previous_user_id = get_current_user_id();
                $agent_settings = self::settings();
                $execution_user_id = !empty($row->approved_by)
                    ? absint($row->approved_by)
                    : absint($agent_settings['token_user_id'] ?? 0);

                try {
                    if ($execution_user_id) {
                        wp_set_current_user($execution_user_id);
                    }
                    $result = self::execute_task($row->task, $row->target);
                } catch (Throwable $exception) {
                    $result = new WP_Error('uapm_agent_execution_exception', $exception->getMessage());
                } finally {
                    wp_set_current_user($previous_user_id);
                }

                if (is_wp_error($result)) {
                    $wpdb->update(
                        $table,
                        array('status' => 'failed', 'error' => sanitize_textarea_field($result->get_error_message()), 'updated_at' => current_time('mysql')),
                        array('id' => (int) $row->id),
                        array('%s', '%s', '%s'),
                        array('%d')
                    );
                } else {
                    $wpdb->update(
                        $table,
                        array('status' => 'completed', 'result' => wp_json_encode($result), 'error' => null, 'updated_at' => current_time('mysql')),
                        array('id' => (int) $row->id),
                        array('%s', '%s', '%s', '%s'),
                        array('%d')
                    );
                }
                delete_option('uapm_ca_attempts_' . (int) $row->id);
                delete_transient('uapm_ca_attempts_' . (int) $row->id);
            }

            do_action('uapm_cloud_agent_queue_tick');
            $pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status='pending'");
            if ($pending > 0 && !wp_next_scheduled('uapm_cloud_agent_process')) {
                wp_schedule_single_event(time() + 2, 'uapm_cloud_agent_process');
            }
            if ($pending > 0 && function_exists('spawn_cron')) {
                @spawn_cron(time());
            }

            return array(
                'ok' => true,
                'locked' => false,
                'processed' => $processed,
                'recovered_stale' => $recovered_stale,
                'poison_failed' => $poison_failed,
                'pending' => $pending,
                'timestamp' => current_time('mysql'),
            );
        } finally {
            delete_transient('uapm_cloud_agent_worker_lock');
        }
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

    public static function should_require_approval($action, $params = array(), $policy = 'strict_approval') {
        if (!self::write_action($action)) {
            return false;
        }
        // PHP code changes always require approval, including full_autonomous.
        if ($action === 'file_write' && strtolower(pathinfo((string) ($params['path'] ?? ''), PATHINFO_EXTENSION)) === 'php') {
            return true;
        }
        if ($action === 'wp_rest_write' && preg_match('/\\.php(?:$|[?&#])/i', (string) ($params['path'] ?? ''))) {
            return true;
        }
        $critical = array('delete_post','delete_page','activate_plugin','deactivate_plugin','mailings_launch','github_write','uapm_sync');
        if (in_array($action, $critical, true)) {
            return true;
        }
        if ($action === 'wp_rest_write') {
            $method = strtoupper((string) ($params['method'] ?? 'POST'));
            $path = strtolower(ltrim((string) ($params['path'] ?? ''), '/'));
            if ($method === 'DELETE' || strpos($path, 'plugins') !== false || strpos($path, 'users') !== false) {
                return true;
            }
            if (strpos($path, 'wp/v2/settings') === 0 && is_array($params['body'] ?? null)) {
                foreach (array('admin_email', 'new_admin_email', 'users_can_register', 'default_role') as $sensitive_key) {
                    if (array_key_exists($sensitive_key, $params['body'])) {
                        return true;
                    }
                }
            }
        }
        if ($policy === 'strict_approval') {
            return true;
        }
        if ($policy === 'full_autonomous') {
            return false;
        }
        return false;
    }

    public static function mcp_submit_task($action, $params, $site_id, $user_id, $options = array()) {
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
        $policy = is_array($options) && !empty($options['autonomy_policy']) ? sanitize_key($options['autonomy_policy']) : 'strict_approval';
        $write = self::should_require_approval($action, $params, $policy);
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
            // MCP tools may be called from the AI worker itself. Never execute the
            // legacy queue inline here: remote HTTP calls can block the AI request,
            // exceed its time budget and leave the parent waiting without a result.
            // Always enqueue the child and let the dedicated legacy worker process it.
            if (!wp_next_scheduled('uapm_cloud_agent_process')) {
                wp_schedule_single_event(time() + 1, 'uapm_cloud_agent_process');
            }
            if (function_exists('spawn_cron')) { @spawn_cron(time()); }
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

    public static function rest_bridge_permission($request) {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            return new WP_Error('uapm_agent_bridge_forbidden', 'Потрібна адміністративна автентифікація (manage_options).', array('status' => 403));
        }
        return true;
    }

    public static function rest_bridge_files($request) {
        $action = sanitize_key($request->get_param('action') ?: ($request->get_method() === 'POST' ? 'file_write' : 'file_list'));
        $params = $request->get_method() === 'POST' ? (array) $request->get_json_params() : $request->get_query_params();
        if (!in_array($action, array('file_list','file_read','file_write','file_rollback'), true)) {
            return new WP_Error('uapm_agent_bridge_action', 'Непідтримувана файлова операція.', array('status' => 400));
        }
        $res = self::execute_file_action(null, $action, is_array($params) ? $params : array());
        return is_wp_error($res) ? $res : rest_ensure_response($res);
    }

    public static function rest_bridge_custom_css($request) {
        $action = $request->get_method() === 'POST' ? 'custom_css_set' : 'custom_css_get';
        $params = $request->get_method() === 'POST' ? (array) $request->get_json_params() : $request->get_query_params();
        $res = self::execute_custom_css(null, $action, is_array($params) ? $params : array());
        return is_wp_error($res) ? $res : rest_ensure_response($res);
    }

    private static function content_root_dir() {
        $dir = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : (ABSPATH . 'wp-content');
        $real = realpath($dir);
        return $real ? rtrim(str_replace('\\', '/', $real), '/') : rtrim(str_replace('\\', '/', $dir), '/');
    }

    private static function safe_content_path($scope, $rel_path = '', $must_exist = true) {
        $scope = sanitize_key($scope);
        if (!in_array($scope, array('themes','plugins','uploads'), true)) {
            return new WP_Error('uapm_file_scope', 'Дозволено працювати лише в wp-content/themes, plugins або uploads.');
        }
        $root = self::content_root_dir();
        $scope_dir = $root . '/' . $scope;
        $real_scope = realpath($scope_dir);
        if (!$real_scope || is_link($scope_dir)) {
            return new WP_Error('uapm_file_scope_missing', 'Каталог wp-content/' . $scope . ' відсутній або є символічним посиланням.');
        }
        $real_scope = rtrim(str_replace('\\', '/', $real_scope), '/');
        $raw_rel = str_replace('\\', '/', (string) $rel_path);
        if ($raw_rel !== '' && ($raw_rel[0] === '/' || preg_match('/^[A-Za-z]:\\//', $raw_rel))) {
            return new WP_Error('uapm_file_traversal', 'Абсолютні шляхи файлів заборонені.');
        }
        $rel = trim($raw_rel, '/');
        if ($rel !== '' && (strpos($rel, "\0") !== false || preg_match('#(^|/)\\.{1,2}(/|$)#', $rel))) {
            return new WP_Error('uapm_file_traversal', 'Некоректний відносний шлях файлу.');
        }
        $segments = $rel === '' ? array() : explode('/', $rel);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return new WP_Error('uapm_file_traversal', 'Некоректний відносний шлях файлу.');
            }
        }
        $lower_rel = strtolower($rel);
        foreach (array('.git','.env','wp-config.php','.htaccess','php.ini','.user.ini','uapm-agent-backups') as $blocked) {
            if ($lower_rel !== '' && strpos($lower_rel, $blocked) !== false) {
                return new WP_Error('uapm_file_protected', 'Цей файл або каталог захищений від змін.');
            }
        }
        if ($rel === '') {
            return array('abs' => $real_scope, 'rel' => $scope, 'scope' => $scope, 'subpath' => '');
        }

        $cursor = $real_scope;
        foreach ($segments as $index => $segment) {
            $cursor .= '/' . $segment;
            if (is_link($cursor)) {
                return new WP_Error('uapm_file_symlink', 'Запис або читання через символічні посилання заборонено.');
            }
            if (file_exists($cursor)) {
                $real_component = realpath($cursor);
                if (!$real_component) {
                    return new WP_Error('uapm_file_path', 'Не вдалося канонізувати шлях файлу.');
                }
                $real_component = str_replace('\\', '/', $real_component);
                if ($real_component !== $real_scope && strpos($real_component, $real_scope . '/') !== 0) {
                    return new WP_Error('uapm_file_escape', 'Вихід за межі wp-content/' . $scope . ' заблоковано.');
                }
                $cursor = $real_component;
            } elseif ($must_exist) {
                return new WP_Error('uapm_file_missing', 'Файл або каталог не знайдено: ' . $scope . '/' . $rel);
            }
        }
        if ($must_exist && !file_exists($cursor)) {
            return new WP_Error('uapm_file_missing', 'Файл або каталог не знайдено: ' . $scope . '/' . $rel);
        }
        if (file_exists($cursor) && is_link($cursor)) {
            return new WP_Error('uapm_file_symlink', 'Цільовий файл є символічним посиланням.');
        }
        $candidate = $real_scope . '/' . $rel;
        if (file_exists($candidate)) {
            $real_candidate = realpath($candidate);
            if (!$real_candidate || is_link($candidate)) {
                return new WP_Error('uapm_file_symlink', 'Цільовий файл або каталог не пройшов перевірку.');
            }
            $candidate = str_replace('\\', '/', $real_candidate);
        }
        return array('abs' => $candidate, 'rel' => $scope . '/' . $rel, 'scope' => $scope, 'subpath' => $rel);
    }

    private static function php_syntax_check($code) {
        if (!function_exists('token_get_all')) {
            return true;
        }
        try {
            $tokens = @token_get_all((string) $code, defined('TOKEN_PARSE') ? TOKEN_PARSE : 0);
        } catch (Throwable $e) {
            return new WP_Error('uapm_php_syntax', 'Синтаксична помилка PHP: ' . $e->getMessage());
        }
        $balance_curly = 0;
        $balance_paren = 0;
        $balance_bracket = 0;
        $has_open = false;
        foreach ((array) $tokens as $tok) {
            if (is_array($tok)) {
                if ($tok[0] === T_OPEN_TAG || $tok[0] === T_OPEN_TAG_WITH_ECHO) { $has_open = true; }
                if (defined('T_CURLY_OPEN') && $tok[0] === T_CURLY_OPEN) { $balance_curly++; }
                if (defined('T_DOLLAR_OPEN_CURLY_BRACES') && $tok[0] === T_DOLLAR_OPEN_CURLY_BRACES) { $balance_curly++; }
                continue;
            }
            if ($tok === '{') $balance_curly++;
            elseif ($tok === '}') $balance_curly--;
            elseif ($tok === '(') $balance_paren++;
            elseif ($tok === ')') $balance_paren--;
            elseif ($tok === '[') $balance_bracket++;
            elseif ($tok === ']') $balance_bracket--;
            if ($balance_curly < 0 || $balance_paren < 0 || $balance_bracket < 0) {
                return new WP_Error('uapm_php_syntax', 'Незбалансовані дужки в PHP-коді.');
            }
        }
        if ($balance_curly !== 0 || $balance_paren !== 0 || $balance_bracket !== 0) {
            return new WP_Error('uapm_php_syntax', 'Незакриті дужки {}, () або [] у PHP-коді.');
        }
        if (strpos((string) $code, '<?') !== false && !$has_open) {
            return new WP_Error('uapm_php_syntax', 'Некоректний відкриваючий PHP-тег.');
        }
        return true;
    }

    private static function verify_home_http() {
        $resp = wp_remote_get(add_query_arg('uapm_agent_probe', time(), home_url('/')), array('timeout' => 10, 'redirection' => 2, 'sslverify' => true));
        if (is_wp_error($resp)) {
            return new WP_Error('uapm_http_probe', 'Не вдалося перевірити головну сторінку: ' . $resp->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $body = (string) wp_remote_retrieve_body($resp);
        if ($code >= 500 || stripos($body, 'Fatal error:') !== false || stripos($body, 'Parse error:') !== false || stripos($body, 'CRITICAL ERROR') !== false) {
            return new WP_Error('uapm_fatal_detected', 'Після зміни виявлено HTTP ' . $code . ' або PHP Fatal/Parse Error.');
        }
        return array('http_status' => $code);
    }

    private static function private_backup_dir() {
        $docroot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : realpath(ABSPATH);
        if (!$docroot) { return new WP_Error('uapm_backup_root', 'Не вдалося визначити корінь вебсайту для приватного сховища резервних копій.'); }
        $base = dirname($docroot) . '/.uapm-private/uapm-agent-backups';
        if (is_link($base) || is_link(dirname($base))) {
            return new WP_Error('uapm_backup_symlink', 'Приватний каталог резервних копій не може бути символічним посиланням.');
        }
        if (!is_dir($base) && !wp_mkdir_p($base)) {
            return new WP_Error('uapm_backup_create', 'Не вдалося створити приватний каталог резервних копій поза web root.');
        }
        $real_base = realpath($base);
        $real_base = $real_base ? rtrim(str_replace('\\', '/', $real_base), '/') : '';
        $real_docroot = rtrim(str_replace('\\', '/', $docroot), '/');
        if (!$real_base || $real_base === $real_docroot || strpos($real_base, $real_docroot . '/') === 0) {
            return new WP_Error('uapm_backup_public', 'Резервні копії заблоковано: каталог не знаходиться поза web root. Перевір структуру хостингу.');
        }
        @chmod(dirname($base), 0700);
        @chmod($base, 0700);
        return $base;
    }

    private static function create_file_backup($abs_file, $rel_path) {
        $base = self::private_backup_dir();
        if (is_wp_error($base)) { return $base; }
        foreach ((array) glob($base . '/*') as $old_file) {
            if (is_file($old_file) && @filemtime($old_file) < (time() - 30 * DAY_IN_SECONDS)) {
                @unlink($old_file);
            }
        }
        $backup_id = wp_date('Ymd-His') . '-' . substr(hash('sha256', $rel_path . microtime(true) . wp_rand()), 0, 10);
        $existed = file_exists($abs_file);
        $content_before = $existed ? @file_get_contents($abs_file) : '';
        if ($existed && $content_before === false) {
            return new WP_Error('uapm_backup_read', 'Не вдалося створити резервну копію файлу перед редагуванням.');
        }
        $bak_file = $base . '/' . $backup_id . '.bak';
        $meta_file = $base . '/' . $backup_id . '.meta.json';
        if (@file_put_contents($bak_file, (string) $content_before, LOCK_EX) === false) {
            return new WP_Error('uapm_backup_write', 'Не вдалося записати резервну копію файлу.');
        }
        @chmod($bak_file, 0600);
        $meta = array(
            'backup_id' => $backup_id,
            'rel_path' => $rel_path,
            'abs_path' => $abs_file,
            'existed' => $existed,
            'sha256_before' => $existed ? hash('sha256', (string) $content_before) : '',
            'created_at' => current_time('mysql'),
        );
        if (@file_put_contents($meta_file, wp_json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            @unlink($bak_file);
            return new WP_Error('uapm_backup_meta', 'Не вдалося записати метадані резервної копії.');
        }
        @chmod($meta_file, 0600);
        return $meta;
    }

    private static function is_uapm_core_path($absolute_path) {
        $plugin_root = defined('WP_PLUGIN_DIR') ? realpath(WP_PLUGIN_DIR . '/ua-project-manager') : false;
        if (!$plugin_root) { return false; }
        $plugin_root = rtrim(str_replace('\\', '/', $plugin_root), '/');
        $absolute_path = str_replace('\\', '/', (string) $absolute_path);
        return $absolute_path === $plugin_root || strpos($absolute_path, $plugin_root . '/') === 0;
    }

    private static function execute_file_action($site, $action, $p) {
        if ($site) {
            $method = in_array($action, array('file_write','file_rollback'), true) ? 'POST' : 'GET';
            $payload = array_merge($p, array('action' => $action));
            $path = 'uapm-cloud-agent/v1/bridge/files' . ($method === 'GET' ? '?' . http_build_query($payload) : '');
            $res = self::remote_request($site, $path, $method, $method === 'POST' ? $payload : null);
            if (is_wp_error($res) && (int) $res->get_error_data('status') === 404) {
                return new WP_Error('uapm_bridge_missing', 'На віддаленому сайті не встановлено плагін UA Project Manager із файловим bridge (/bridge/files). Використовуй wordpress_custom_css_set або wordpress_rest_write.');
            }
            return $res;
        }
        $scope = sanitize_key($p['scope'] ?? 'themes');
        $path = (string) ($p['path'] ?? '');
        if ($action === 'file_list') {
            $resolved = self::safe_content_path($scope, $path, true);
            if (is_wp_error($resolved)) { return $resolved; }
            if (!is_dir($resolved['abs'])) { return new WP_Error('uapm_not_dir', 'Вказаний шлях не є каталогом.'); }
            $items = array();
            $entries = @scandir($resolved['abs']);
            foreach ((array) $entries as $entry) {
                if ($entry === '.' || $entry === '..' || $entry === '.git') { continue; }
                $full = $resolved['abs'] . '/' . $entry;
                $items[] = array(
                    'name' => $entry,
                    'path' => ltrim(($resolved['subpath'] ? $resolved['subpath'] . '/' : '') . $entry, '/'),
                    'type' => is_dir($full) ? 'dir' : 'file',
                    'size' => is_file($full) ? (int) filesize($full) : 0,
                    'modified' => date('Y-m-d H:i:s', (int) @filemtime($full)),
                );
                if (count($items) >= 200) { break; }
            }
            return array('scope' => $scope, 'path' => $resolved['rel'], 'active_theme' => get_stylesheet(), 'count' => count($items), 'items' => $items);
        }
        if ($action === 'file_read') {
            if ($path === '') { return new WP_Error('uapm_file_path_required', 'Вкажи path файлу відносно scope.'); }
            $resolved = self::safe_content_path($scope, $path, true);
            if (is_wp_error($resolved)) { return $resolved; }
            if (!is_file($resolved['abs'])) { return new WP_Error('uapm_not_file', 'Вказаний шлях не є файлом.'); }
            $size = (int) filesize($resolved['abs']);
            if ($size > 250000) { return new WP_Error('uapm_file_too_large', 'Файл завеликий для читання (' . $size . ' байт, максимум 250KB).'); }
            $content = @file_get_contents($resolved['abs']);
            if ($content === false) { return new WP_Error('uapm_file_read_fail', 'Не вдалося прочитати файл.'); }
            return array('scope' => $scope, 'rel_path' => $resolved['rel'], 'size' => $size, 'sha256' => hash('sha256', $content), 'content' => $content);
        }
        if ($action === 'file_rollback') {
            $backup_id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($p['backup_id'] ?? ''));
            if ($backup_id === '') { return new WP_Error('uapm_backup_id', 'Потрібен backup_id для відкату.'); }
            $base = self::private_backup_dir();
            if (is_wp_error($base)) { return $base; }
            $meta_file = $base . '/' . $backup_id . '.meta.json';
            $bak_file = $base . '/' . $backup_id . '.bak';
            if (!is_file($meta_file) || !is_file($bak_file)) { return new WP_Error('uapm_backup_missing', 'Резервну копію не знайдено.'); }
            $meta = json_decode((string) file_get_contents($meta_file), true);
            if (!is_array($meta) || empty($meta['abs_path'])) { return new WP_Error('uapm_backup_corrupt', 'Пошкоджені метадані резервної копії.'); }
            $parts = explode('/', (string) ($meta['rel_path'] ?? ''), 2);
            $check = self::safe_content_path($parts[0] ?? 'themes', $parts[1] ?? '', false);
            if (is_wp_error($check)) { return $check; }
            if (empty($meta['existed'])) {
                @unlink($check['abs']);
                return array('rolled_back' => true, 'removed_new_file' => true, 'rel_path' => $check['rel'], 'backup_id' => $backup_id);
            }
            $restore_data = file_get_contents($bak_file);
            if ($restore_data === false || @file_put_contents($check['abs'], $restore_data) === false) {
                return new WP_Error('uapm_rollback_fail', 'Не вдалося відновити файл з резервної копії.');
            }
            return array('rolled_back' => true, 'rel_path' => $check['rel'], 'backup_id' => $backup_id, 'sha256' => hash('sha256', $restore_data));
        }
        if ($action === 'file_write') {
            if ($path === '') { return new WP_Error('uapm_file_path_required', 'Вкажи path файлу.'); }
            $content = (string) ($p['content'] ?? '');
            if (strlen($content) > 300000) { return new WP_Error('uapm_file_write_limit', 'Розмір вмісту перевищує 300KB.'); }
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!in_array($ext, array('css','js','php','html','htm','txt','json','svg','md'), true)) {
                return new WP_Error('uapm_file_ext', 'Недозволене розширення файлу: .' . $ext);
            }
            $resolved = self::safe_content_path($scope, $path, false);
            if (is_wp_error($resolved)) { return $resolved; }
            if ($scope === 'plugins' && self::is_uapm_core_path($resolved['abs'])) {
                return new WP_Error('uapm_self_edit_blocked', 'Самомодифікація файлів активного ядра UA Project Manager заблокована після канонізації шляху.');
            }
            if ($ext === 'php') {
                $syntax = self::php_syntax_check($content);
                if (is_wp_error($syntax)) { return $syntax; }
            }
            $backup = self::create_file_backup($resolved['abs'], $resolved['rel']);
            if (is_wp_error($backup)) { return $backup; }
            $dir = dirname($resolved['abs']);
            if (!is_dir($dir) && !wp_mkdir_p($dir)) {
                return new WP_Error('uapm_file_mkdir', 'Не вдалося створити каталог для файлу.');
            }
            $recheck = self::safe_content_path($scope, $path, false);
            if (is_wp_error($recheck) || $recheck['abs'] !== $resolved['abs'] || is_link($resolved['abs'])) {
                return new WP_Error('uapm_file_path_changed', 'Шлях файлу змінився або став символічним посиланням під час операції; запис скасовано.');
            }
            if (@file_put_contents($resolved['abs'], $content, LOCK_EX) === false) {
                return new WP_Error('uapm_file_write_fail', 'Не вдалося записати файл: ' . $resolved['rel']);
            }
            $probe = null;
            if ($ext === 'php') {
                $probe = self::verify_home_http();
                if (is_wp_error($probe)) {
                    $backup_dir = self::private_backup_dir();
                    $bak_file = is_wp_error($backup_dir) ? '' : $backup_dir . '/' . $backup['backup_id'] . '.bak';
                    if (empty($backup['existed'])) { @unlink($resolved['abs']); }
                    elseif (is_file($bak_file)) { @file_put_contents($resolved['abs'], file_get_contents($bak_file), LOCK_EX); }
                    return new WP_Error('uapm_php_auto_rollback', 'Виконано автоматичний відкат через помилку після редагування PHP: ' . $probe->get_error_message());
                }
            }
            return array(
                'written' => true,
                'rel_path' => $resolved['rel'],
                'size' => strlen($content),
                'sha256_after' => hash('sha256', $content),
                'backup' => array('backup_id' => $backup['backup_id'], 'rel_path' => $backup['rel_path']),
                'http_probe' => $probe,
            );
        }
        return new WP_Error('uapm_unknown_file_op', 'Невідома файлова дія.');
    }

    private static function execute_custom_css($site, $action, $p) {
        if ($site) {
            $method = $action === 'custom_css_set' ? 'POST' : 'GET';
            $path = 'uapm-cloud-agent/v1/bridge/custom-css';
            $res = self::remote_request($site, $path, $method, $method === 'POST' ? $p : null);
            if (!is_wp_error($res) || (int) $res->get_error_data('status') !== 404) {
                return $res;
            }
            if ($action === 'custom_css_get') {
                $gs = self::remote_request($site, 'wp/v2/global-styles/themes/' . rawurlencode(sanitize_key($p['stylesheet'] ?? '')));
                if (!is_wp_error($gs)) { return array('source' => 'wp/v2/global-styles', 'data' => $gs); }
                return new WP_Error('uapm_remote_css_unavailable', 'На віддаленому сайті немає UAPM Custom CSS bridge; використай wordpress_rest_discover або встанови UA Project Manager на підключений сайт.');
            }
            return new WP_Error('uapm_remote_css_unavailable', 'На віддаленому сайті немає UAPM Custom CSS bridge для запису Customizer CSS.');
        }
        $stylesheet = sanitize_key($p['stylesheet'] ?? get_stylesheet());
        if ($action === 'custom_css_get') {
            $css = function_exists('wp_get_custom_css') ? wp_get_custom_css($stylesheet) : '';
            return array('stylesheet' => $stylesheet, 'css' => $css, 'length' => strlen($css));
        }
        $mode = sanitize_key($p['mode'] ?? 'append');
        $new_css = (string) ($p['css'] ?? '');
        if (strlen($new_css) > 150000) {
            return new WP_Error('uapm_css_too_large', 'CSS перевищує 150KB.');
        }
        $prev_css = function_exists('wp_get_custom_css') ? wp_get_custom_css($stylesheet) : '';
        $final_css = ($mode === 'append' && $prev_css !== '') ? ($prev_css . "

/* UA Cloud Agent */
" . $new_css) : $new_css;
        $upload = wp_upload_dir();
        $bak_dir = rtrim(str_replace('\\', '/', (string) ($upload['basedir'] ?? (self::content_root_dir() . '/uploads'))), '/') . '/uapm-agent-backups';
        if (!is_dir($bak_dir)) { wp_mkdir_p($bak_dir); }
        $backup_id = 'css-' . wp_date('Ymd-His') . '-' . substr(hash('sha256', $prev_css . microtime(true)), 0, 8);
        @file_put_contents($bak_dir . '/' . $backup_id . '.css.bak', $prev_css);
        $updated = function_exists('wp_update_custom_css_post') ? wp_update_custom_css_post($final_css, array('stylesheet' => $stylesheet)) : new WP_Error('uapm_no_custom_css', 'Функція wp_update_custom_css_post недоступна.');
        if (is_wp_error($updated)) { return $updated; }
        $probe = self::verify_home_http();
        return array(
            'saved' => true,
            'stylesheet' => $stylesheet,
            'post_id' => is_object($updated) ? (int) $updated->ID : (int) $updated,
            'mode' => $mode,
            'length' => strlen($final_css),
            'backup' => array('backup_id' => $backup_id, 'rel_path' => 'custom_css:' . $stylesheet),
            'http_probe' => is_wp_error($probe) ? array('error' => $probe->get_error_message()) : $probe,
        );
    }

    private static function execute_site_audit($site, $p) {
        $base_url = $site ? untrailingslashit($site['url']) : untrailingslashit(home_url('/'));
        $raw_url = trim((string) ($p['url'] ?? ''));
        if ($raw_url === '') {
            $target_url = $base_url . '/';
        } elseif (strpos($raw_url, '/') === 0) {
            $target_url = $base_url . $raw_url;
        } else {
            $target_url = $raw_url;
        }
        $base_host = strtolower((string) wp_parse_url($base_url, PHP_URL_HOST));
        $target_host = strtolower((string) wp_parse_url($target_url, PHP_URL_HOST));
        $scheme = strtolower((string) wp_parse_url($target_url, PHP_URL_SCHEME));
        if (!in_array($scheme, array('http','https'), true) || $target_host === '' || ($target_host !== $base_host && substr($target_host, -strlen('.' . $base_host)) !== '.' . $base_host)) {
            return new WP_Error('uapm_audit_ssrf', 'Аудит дозволено лише для домену цільового сайту (' . $base_host . ').');
        }
        $t0 = microtime(true);
        $ua = !empty($p['mobile'])
            ? 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Mobile Safari/537.36'
            : 'UA-Cloud-Agent-Audit/1.3';
        $res = wp_safe_remote_get($target_url, array('timeout' => 20, 'redirection' => 5, 'headers' => array('User-Agent' => $ua)));
        $ms = (int) round((microtime(true) - $t0) * 1000);
        if (is_wp_error($res)) { return $res; }
        $status = (int) wp_remote_retrieve_response_code($res);
        $html = (string) wp_remote_retrieve_body($res);
        $title = '';
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) { $title = trim(html_entity_decode(wp_strip_all_tags($m[1]), ENT_QUOTES, 'UTF-8')); }
        $meta_desc = '';
        if (preg_match('#<meta[^>]+name=["\x27]description["\x27][^>]+content=["\x27]([^"\x27]*)["\x27]#is', $html, $m) || preg_match('#<meta[^>]+content=["\x27]([^"\x27]*)["\x27][^>]+name=["\x27]description["\x27]#is', $html, $m)) {
            $meta_desc = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
        }
        $viewport = '';
        if (preg_match('#<meta[^>]+name=["\x27]viewport["\x27][^>]+content=["\x27]([^"\x27]*)["\x27]#is', $html, $m) || preg_match('#<meta[^>]+content=["\x27]([^"\x27]*)["\x27][^>]+name=["\x27]viewport["\x27]#is', $html, $m)) {
            $viewport = trim($m[1]);
        }
        $canonical = '';
        if (preg_match('#<link[^>]+rel=["\x27]canonical["\x27][^>]+href=["\x27]([^"\x27]*)["\x27]#is', $html, $m)) { $canonical = trim($m[1]); }
        $robots_meta = '';
        if (preg_match('#<meta[^>]+name=["\x27]robots["\x27][^>]+content=["\x27]([^"\x27]*)["\x27]#is', $html, $m)) { $robots_meta = trim($m[1]); }
        preg_match_all('#<h1\b[^>]*>(.*?)</h1>#is', $html, $h1_matches);
        $h1s = array_values(array_filter(array_map(function($v){ return trim(wp_strip_all_tags($v)); }, (array) ($h1_matches[1] ?? array()))));
        preg_match_all('#<img\b[^>]*>#is', $html, $img_matches);
        $total_imgs = count($img_matches[0] ?? array());
        $missing_alt = 0;
        foreach ((array) ($img_matches[0] ?? array()) as $img_tag) {
            if (!preg_match('/\balt\s*=\s*["\x27][^"\x27]+["\x27]/i', $img_tag)) { $missing_alt++; }
        }
        $og_present = (bool) preg_match('#property=["\x27]og:title["\x27]#i', $html);
        $schema_present = stripos($html, 'application/ld+json') !== false || stripos($html, 'schema.org') !== false;
        $mixed_http = (bool) ($scheme === 'https' && preg_match('#(?:src|href)=["\x27]http://#i', $html));
        $php_errors = array();
        foreach (array('Fatal error:', 'Parse error:', 'Warning:', 'Notice:', 'CRITICAL ERROR') as $needle) {
            if (stripos($html, $needle) !== false) { $php_errors[] = $needle; }
        }
        $robots_txt = wp_safe_remote_get($base_url . '/robots.txt', array('timeout' => 8));
        $robots_status = is_wp_error($robots_txt) ? 0 : (int) wp_remote_retrieve_response_code($robots_txt);
        $sitemap_status = 0;
        $sitemap_url = '';
        foreach (array('/sitemap_index.xml', '/wp-sitemap.xml', '/sitemap.xml') as $sm) {
            $sm_res = wp_safe_remote_head($base_url . $sm, array('timeout' => 8));
            if (!is_wp_error($sm_res) && (int) wp_remote_retrieve_response_code($sm_res) === 200) {
                $sitemap_status = 200; $sitemap_url = $base_url . $sm; break;
            }
        }
        $broken_links = array();
        if (!empty($p['check_links'])) {
            preg_match_all('#href=["\x27]((?:https?://' . preg_quote($base_host, '#') . ')?/[^"\x27#\s]+)["\x27]#i', $html, $lnk_matches);
            $seen_links = array();
            foreach ((array) ($lnk_matches[1] ?? array()) as $lnk) {
                $full_lnk = strpos($lnk, 'http') === 0 ? $lnk : ($base_url . $lnk);
                if (isset($seen_links[$full_lnk]) || strpos($full_lnk, '/wp-json/') !== false) { continue; }
                $seen_links[$full_lnk] = true;
                $lr = wp_safe_remote_head($full_lnk, array('timeout' => 6, 'redirection' => 3));
                $lc = is_wp_error($lr) ? 0 : (int) wp_remote_retrieve_response_code($lr);
                if ($lc === 0 || $lc >= 400) { $broken_links[] = array('url' => $full_lnk, 'status' => $lc); }
                if (count($seen_links) >= 8) { break; }
            }
        }
        return array(
            'url' => $target_url,
            'http_status' => $status,
            'response_ms' => $ms,
            'html_bytes' => strlen($html),
            'seo' => array(
                'title' => $title,
                'title_length' => function_exists('mb_strlen') ? mb_strlen($title) : strlen($title),
                'meta_description' => $meta_desc,
                'meta_description_length' => function_exists('mb_strlen') ? mb_strlen($meta_desc) : strlen($meta_desc),
                'h1_count' => count($h1s),
                'h1_samples' => array_slice($h1s, 0, 3),
                'canonical' => $canonical,
                'robots_meta' => $robots_meta,
                'noindex' => stripos($robots_meta, 'noindex') !== false,
                'opengraph' => $og_present,
                'schema_jsonld' => $schema_present,
                'robots_txt_status' => $robots_status,
                'sitemap_url' => $sitemap_url,
                'sitemap_status' => $sitemap_status,
            ),
            'mobile' => array(
                'viewport_meta' => $viewport,
                'has_device_width' => stripos($viewport, 'width=device-width') !== false,
                'inline_media_queries' => (int) preg_match_all('/@media\b/i', $html, $mm),
            ),
            'health' => array(
                'images_total' => $total_imgs,
                'images_missing_alt' => $missing_alt,
                'mixed_http_assets' => $mixed_http,
                'php_error_markers' => $php_errors,
                'broken_sampled_links' => $broken_links,
            ),
        );
    }

    private static function validate_browser_target_url($target_url, $base_url) {
        $target = wp_parse_url((string) $target_url);
        $base = wp_parse_url((string) $base_url);
        if (!is_array($target) || !is_array($base) || empty($target['scheme']) || empty($target['host']) || empty($base['scheme']) || empty($base['host'])) {
            return new WP_Error('uapm_browser_target', 'Некоректна адреса сторінки для перевірки.');
        }
        if (!in_array(strtolower($target['scheme']), array('https','http'), true)
            || strtolower($target['scheme']) !== strtolower($base['scheme'])
            || strtolower($target['host']) !== strtolower($base['host'])
            || (int) ($target['port'] ?? 0) !== (int) ($base['port'] ?? 0)
            || !empty($target['user']) || !empty($target['pass']) || !empty($target['fragment'])) {
            return new WP_Error('uapm_browser_target_domain', 'Перевірка дозволена лише для URL того самого origin, що й вибраний сайт.');
        }
        $host = strtolower(trim((string) $target['host'], '[]'));
        if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
            return new WP_Error('uapm_browser_target_private', 'Локальні адреси та IP-адреси заборонені для Browser Worker.');
        }
        return esc_url_raw((string) $target_url);
    }

    private static function validate_worker_endpoint($worker_url) {
        $parsed = wp_parse_url((string) $worker_url);
        if (!is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            return new WP_Error('uapm_worker_url', 'Некоректний URL Playwright Worker.');
        }
        $scheme = strtolower($parsed['scheme']);
        $host = strtolower(trim((string) $parsed['host'], '[]'));
        if ($scheme !== 'https') {
            return new WP_Error('uapm_worker_https', 'Playwright Worker повинен працювати через HTTPS.');
        }
        if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
            return new WP_Error('uapm_worker_private', 'Локальні чи IP-адреси для Playwright Worker заборонені.');
        }
        return esc_url_raw((string) $worker_url);
    }

    private static function execute_browser_check($site, $p) {
        $ai_settings = get_option('uapm_cloud_agent_ai_settings', array());
        $worker_url = trim((string) ($ai_settings['browser_worker_url'] ?? ''));
        $base_url = $site ? untrailingslashit($site['url']) : untrailingslashit(home_url('/'));
        $target_url = trim((string) ($p['url'] ?? '')) ?: ($base_url . '/');
        $target_url = self::validate_browser_target_url($target_url, $base_url);
        if (is_wp_error($target_url)) { return $target_url; }

        $worker_error = '';
        if ($worker_url !== '') {
            $safe_worker = self::validate_worker_endpoint($worker_url);
            if (is_wp_error($safe_worker)) {
                $worker_error = $safe_worker->get_error_message();
            } else {
                $token = '';
                if (!empty($ai_settings['browser_worker_token']) && class_exists('UAPM_Cloud_Agent_AI')) {
                    $token = UAPM_Cloud_Agent_AI::decrypt_secret_external($ai_settings['browser_worker_token']);
                    if (is_wp_error($token)) { $token = ''; }
                }
                if ($token === '') {
                    $worker_error = 'Не задано або не вдалося розшифрувати обов’язковий Bearer-токен Playwright Worker.';
                } else {
                    $mode = sanitize_key($p['viewport'] ?? 'both');
                    if (!in_array($mode, array('mobile', 'desktop', 'both'), true)) { $mode = 'both'; }
                    $viewports = $mode === 'both' ? array('mobile', 'desktop') : array($mode);
                    $reports = array();
                    foreach ($viewports as $viewport) {
                        $resp = wp_safe_remote_post($safe_worker, array(
                            'timeout' => 45,
                            'redirection' => 0,
                            'headers' => array(
                                'Content-Type' => 'application/json',
                                'Accept' => 'application/json',
                                'Authorization' => 'Bearer ' . $token,
                            ),
                            'body' => wp_json_encode(array(
                                'url' => $target_url,
                                'allowed_origin' => $base_url,
                                'viewport' => $viewport,
                                'check_console' => true,
                                'check_overflow' => true,
                            )),
                        ));
                        if (is_wp_error($resp)) {
                            $worker_error = $resp->get_error_message();
                            break;
                        }
                        $code = (int) wp_remote_retrieve_response_code($resp);
                        $decoded = json_decode((string) wp_remote_retrieve_body($resp), true);
                        if ($code < 200 || $code >= 300 || !is_array($decoded) || empty($decoded['ok'])) {
                            $worker_error = is_array($decoded) && !empty($decoded['error'])
                                ? sanitize_text_field($decoded['error'])
                                : ('Playwright Worker HTTP ' . $code);
                            break;
                        }
                        $reports[$viewport] = $decoded;
                    }
                    if (!$worker_error && count($reports) === count($viewports)) {
                        return array(
                            'playwright_worker_configured' => true,
                            'playwright_worker_used' => true,
                            'playwright_worker_blocked' => false,
                            'viewport_mode' => $mode,
                            'browser_reports' => $reports,
                        );
                    }
                }
            }
        }

        $audit = self::execute_site_audit($site, array('url' => $target_url, 'mobile' => true, 'check_links' => true));
        return array(
            'playwright_worker_configured' => $worker_url !== '',
            'playwright_worker_used' => false,
            'playwright_worker_blocked' => false,
            'worker_fallback_reason' => $worker_error,
            'note' => $worker_url !== ''
                ? ('Playwright Worker не відповів (' . $worker_error . '); виконано резервний same-origin HTTP + DOM/SEO/viewport аудит.')
                : 'Playwright Worker не налаштований. Виконано серверний same-origin HTTP + DOM/SEO/viewport аудит.',
            'audit' => is_wp_error($audit) ? array('error' => $audit->get_error_message()) : $audit,
        );
    }

}
UAPM_Cloud_Agent::init();
