<?php
/**
 * UA Cloud Agent — autonomous server-side AI task runner.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) { exit; }

final class UAPM_Cloud_Agent_AI {
    const OPTION = 'uapm_cloud_agent_ai_settings';
    const TABLE = 'uapm_cloud_agent_ai_tasks';
    const MODEL_DEFAULT = 'gpt-4.1-mini';

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'admin_menu'), 41);
        add_action('admin_post_uapm_cloud_agent_ai_save', array(__CLASS__, 'save_settings'));
        add_action('admin_post_uapm_cloud_agent_ai_submit', array(__CLASS__, 'submit_admin_task'));
        add_action('admin_post_uapm_cloud_agent_ai_retry', array(__CLASS__, 'retry_admin_task'));
        add_action('admin_post_uapm_cloud_agent_ai_process_now', array(__CLASS__, 'process_now'));
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action('uapm_cloud_agent_queue_tick', array(__CLASS__, 'process_queue'));
        // Backward-compatible hook used by scheduled retries and continuation events.
        add_action('uapm_cloud_agent_process', array(__CLASS__, 'process_queue'));
    }

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function install_schema() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            progress_note varchar(255) NOT NULL DEFAULT '',
            prompt longtext NOT NULL,
            client_uuid varchar(64) NOT NULL DEFAULT '',
            site_id varchar(64) NOT NULL DEFAULT 'main',
            status varchar(24) NOT NULL DEFAULT 'pending',
            state longtext NULL,
            result longtext NULL,
            error text NULL,
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY status_created (status, created_at),
            KEY client_uuid (client_uuid)
        ) " . $wpdb->get_charset_collate() . ";");
    }

    private static function settings() {
        $s = get_option(self::OPTION, array());
        return is_array($s) ? $s : array();
    }

    private static function key_material() {
        return hash('sha256', wp_salt('auth') . wp_salt('secure_auth') . 'uapm-cloud-agent-ai', true);
    }

    private static function encrypt_key($plain) {
        if (!function_exists('openssl_encrypt')) { return new WP_Error('uapm_ai_crypto', 'OpenSSL недоступний на сервері.'); }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt((string) $plain, 'aes-256-gcm', self::key_material(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false || strlen($tag) !== 16) { return new WP_Error('uapm_ai_crypto', 'Не вдалося захистити API-ключ.'); }
        return base64_encode($iv . $tag . $cipher);
    }

    private static function decrypt_key($encoded) {
        $raw = base64_decode((string) $encoded, true);
        if ($raw === false || strlen($raw) < 29) { return new WP_Error('uapm_ai_crypto', 'Збережений API-ключ пошкоджений.'); }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key_material(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? new WP_Error('uapm_ai_crypto', 'Не вдалося розшифрувати API-ключ. Перевір salts WordPress.') : $plain;
    }

    public static function admin_menu() {
        add_submenu_page('uapm', 'UA Cloud Agent AI', 'UA Cloud Agent AI', 'manage_options', 'uapm-cloud-agent-ai', array(__CLASS__, 'render_page'));
    }

    /** Redact credentials before task execution evidence is shown in the admin journal. */
    private static function redact_log_value($value, $key = '') {
        if (preg_match('/password|token|secret|api[_-]?key|authorization|cookie|credential/i', (string) $key)) {
            return '[СКРИТО]';
        }
        if (is_array($value)) {
            $safe = array();
            foreach ($value as $child_key => $child_value) {
                $safe[$child_key] = self::redact_log_value($child_value, (string) $child_key);
            }
            return $safe;
        }
        if (is_object($value)) {
            return self::redact_log_value((array) $value, $key);
        }
        if (is_string($value)) {
            $value = preg_replace('/\\bsk-[A-Za-z0-9_-]{12,}\\b/i', '[СКРИТО API KEY]', $value);
            $value = preg_replace('/\\b(Bearer|Basic)\\s+[A-Za-z0-9+\\/=._-]+/i', '$1 [СКРИТО]', $value);
            return $value;
        }
        return $value;
    }

    /** Extract tool calls and their matching results from the persisted conversation. */
    private static function task_journal_entries($state) {
        $entries = array();
        foreach ((array) ($state['messages'] ?? array()) as $message) {
            if (!is_array($message)) { continue; }
            $role = (string) ($message['role'] ?? '');
            if ($role === 'assistant' && !empty($message['tool_calls']) && is_array($message['tool_calls'])) {
                foreach ($message['tool_calls'] as $call) {
                    $function = is_array($call['function'] ?? null) ? $call['function'] : array();
                    $arguments = json_decode((string) ($function['arguments'] ?? '{}'), true);
                    $entries[] = array(
                        'kind' => 'call',
                        'name' => sanitize_key($function['name'] ?? 'інструмент'),
                        'data' => self::redact_log_value(is_array($arguments) ? $arguments : (string) ($function['arguments'] ?? '')),
                    );
                }
            } elseif ($role === 'tool') {
                $raw = (string) ($message['content'] ?? '');
                $decoded = json_decode($raw, true);
                $entries[] = array(
                    'kind' => 'result',
                    'data' => self::redact_log_value(json_last_error() === JSON_ERROR_NONE ? $decoded : $raw),
                );
            } elseif ($role === 'assistant' && trim((string) ($message['content'] ?? '')) !== '') {
                $entries[] = array(
                    'kind' => 'assistant',
                    'data' => self::redact_log_value((string) $message['content']),
                );
            }
        }
        return array_slice($entries, -80);
    }

    public static function render_page() {
        if (!current_user_can('manage_options')) { return; }
        global $wpdb;
        $s = self::settings();
        $configured_key = class_exists('UAPM_Settings') ? UAPM_Settings::get_openai_key() : '';
        $configured = (!is_wp_error($configured_key) && trim((string) $configured_key) !== '') || !empty($s['api_key']);
        $search = sanitize_text_field(wp_unslash($_GET['task_search'] ?? ''));
        $view_id = absint($_GET['view_task'] ?? 0);
        $where = '';
        $query_args = array();
        if ($search !== '') {
            $where = ' WHERE prompt LIKE %s OR site_id LIKE %s OR result LIKE %s OR error LIKE %s';
            $like = '%' . $wpdb->esc_like($search) . '%';
            $query_args = array($like, $like, $like, $like);
        }
        $sql = 'SELECT id,user_id,progress_note,prompt,client_uuid,site_id,status,state,result,error,attempts,created_at,updated_at FROM ' . self::table() . $where . ' ORDER BY id DESC LIMIT 100';
        $tasks = $query_args ? $wpdb->get_results($wpdb->prepare($sql, $query_args)) : $wpdb->get_results($sql);
        $view_task = $view_id ? $wpdb->get_row($wpdb->prepare('SELECT id,user_id,progress_note,prompt,client_uuid,site_id,status,state,result,error,attempts,created_at,updated_at FROM ' . self::table() . ' WHERE id=%d', $view_id)) : null;
        $sites = class_exists('UAPM_Cloud_Agent') ? UAPM_Cloud_Agent::mcp_sites() : array('sites'=>array());
        $approval_table = $wpdb->prefix . UAPM_Cloud_Agent::TABLE;
        $pending_approvals = $wpdb->get_results("SELECT id,task,target,created_at FROM {$approval_table} WHERE status='awaiting_approval' ORDER BY id DESC LIMIT 50");
        ?>
        <div class="wrap uapm-wrap uapm-cloud-agent-ai">
            <style>
                .uapm-cloud-agent-ai{max-width:100%;box-sizing:border-box}
                .uapm-cloud-agent-ai *{box-sizing:border-box}
                .uapm-cloud-agent-ai .uapm-panel{width:100%;max-width:1100px;padding:clamp(14px,2.5vw,20px)!important}
                .uapm-cloud-agent-ai input.regular-text,
                .uapm-cloud-agent-ai input[type="password"],
                .uapm-cloud-agent-ai input[type="text"],
                .uapm-cloud-agent-ai select,
                .uapm-cloud-agent-ai textarea{max-width:100%}
                .uapm-cloud-agent-ai textarea.large-text{width:100%;min-height:130px}
                .uapm-cloud-agent-ai pre{max-width:100%;white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word}
                .uapm-cloud-agent-ai .uapm-ai-task-table{width:100%;border-collapse:collapse}
                @media screen and (max-width:782px){
                    .uapm-cloud-agent-ai{margin-right:10px;margin-left:0;padding-right:10px}
                    .uapm-cloud-agent-ai h1{font-size:23px;line-height:1.25}
                    .uapm-cloud-agent-ai h2{font-size:19px;line-height:1.3}
                    .uapm-cloud-agent-ai .uapm-panel{margin:12px 0!important;padding:14px!important}
                    .uapm-cloud-agent-ai .button,
                    .uapm-cloud-agent-ai input[type="submit"]{min-height:40px;display:inline-flex;align-items:center;justify-content:center;max-width:100%;white-space:normal;text-align:center}
                    .uapm-cloud-agent-ai input.regular-text,
                    .uapm-cloud-agent-ai input[type="password"],
                    .uapm-cloud-agent-ai input[type="text"],
                    .uapm-cloud-agent-ai select,
                    .uapm-cloud-agent-ai textarea.large-text{width:100%;min-width:0}
                    .uapm-cloud-agent-ai form[style*="display:flex"]{align-items:stretch!important}
                    .uapm-cloud-agent-ai form[style*="display:flex"] input[type="search"]{width:100%;min-width:0!important}
                    .uapm-cloud-agent-ai .uapm-ai-task-table,
                    .uapm-cloud-agent-ai .uapm-ai-task-table tbody{display:block;width:100%}
                    .uapm-cloud-agent-ai .uapm-ai-task-table thead{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
                    .uapm-cloud-agent-ai .uapm-ai-task-table tr{display:block;margin:0 0 12px;padding:8px 12px;border:1px solid #c3c4c7;border-radius:8px;background:#fff}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td{display:flex;gap:10px;align-items:flex-start;width:100%;padding:8px 0;border:0;border-bottom:1px solid #eee;overflow-wrap:anywhere}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:last-child{border-bottom:0}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:before{content:attr(data-label);display:block;flex:0 0 34%;max-width:34%;font-weight:600;color:#50575e}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:nth-child(1):before{content:"ID"}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:nth-child(2):before{content:"Завдання"}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:nth-child(3):before{content:"Сайт"}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:nth-child(4):before{content:"Статус"}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:nth-child(5):before{content:"Поточний крок"}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:nth-child(6):before{content:"Інструменти"}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:nth-child(7):before{content:"Результат / помилка"}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td:nth-child(8):before{content:"Оновлено"}
                    .uapm-cloud-agent-ai .uapm-ai-task-table details,
                    .uapm-cloud-agent-ai .uapm-ai-task-table pre{min-width:0;max-width:100%}
                }
            </style>
            <h1>UA Cloud Agent AI</h1>
            <p>Серверний AI-виконавець: завдання обробляються на хостингу через Cron і продовжуються між запусками. Відкрита програма ChatGPT або комп’ютер не потрібні.</p>
            <?php if (!empty($_GET['saved'])) : ?><div class="notice notice-success"><p>Налаштування збережено.</p></div><?php endif; ?>
            <?php if (!empty($_GET['queued'])) : ?><div class="notice notice-success"><p>Завдання додано до серверної черги.</p></div><?php endif; ?>
            <div class="uapm-panel" style="max-width:1100px;padding:16px 20px;margin:18px 0">
                <h2>Підключення сайтів та безпека</h2>
                <p>Керуйте підключеними WordPress-сайтами, захищеним API та підтвердженням операцій. Окремий пункт «UA Cloud Agent» прибрано з меню — службові налаштування залишилися тут.</p>
                <a class="button button-secondary" href="<?php echo esc_url(admin_url('admin.php?page=uapm-cloud-agent')); ?>">Підключення сайтів і підтвердження змін</a>
            </div>
            <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0">
                <h2>Підключення AI-провайдера</h2>
                <p>Використовується OpenAI API key із загальних Налаштувань UA Project Manager. За потреби можна зберегти тут резервний ключ. Підписка ChatGPT не включає API-виклики; витрати API оплачуються окремо. Резервний ключ зберігається зашифрованим.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('uapm_cloud_agent_ai_save'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_ai_save">
                    <p><label for="uapm-ai-key"><strong>OpenAI API key</strong></label><br>
                    <input id="uapm-ai-key" type="password" name="api_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $configured ? 'Ключ уже збережено — введи новий лише для заміни' : 'sk-…'; ?>"></p>
                    <p><label for="uapm-ai-model"><strong>Модель</strong></label><br>
                    <input id="uapm-ai-model" type="text" name="model" class="regular-text" value="<?php echo esc_attr($s['model'] ?? (class_exists('UAPM_Settings') ? UAPM_Settings::get('openai_model', self::MODEL_DEFAULT) : self::MODEL_DEFAULT)); ?>" placeholder="<?php echo esc_attr(self::MODEL_DEFAULT); ?>"></p>
                    <p><label><input type="checkbox" name="clear_key" value="1"> Видалити збережений API-ключ</label></p>
                    <p><strong>Стан:</strong> <?php echo $configured ? 'API-ключ збережено' : 'API-ключ ще не додано'; ?></p>
                    <?php submit_button('Зберегти налаштування', 'primary', 'submit', false); ?>
                </form>
            </div>
            <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0">
                <h2>Нове автономне завдання</h2>
                <?php if (!$configured) : ?><p class="notice notice-warning inline">Спочатку збережи OpenAI API key. Без нього серверний AI не запускатиметься.</p><?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('uapm_cloud_agent_ai_submit'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_ai_submit">
                    <p><label for="uapm-ai-site"><strong>Цільовий сайт</strong></label><br><select id="uapm-ai-site" name="site_id">
                    <?php foreach ((array) ($sites['sites'] ?? array()) as $site) : ?>
                        <option value="<?php echo esc_attr($site['site_id']); ?>"><?php echo esc_html(($site['label'] ?? '') . ' — ' . ($site['url'] ?? '')); ?></option>
                    <?php endforeach; ?>
                    </select></p>
                    <p><label for="uapm-ai-prompt"><strong>Завдання</strong></label><br><textarea id="uapm-ai-prompt" name="prompt" rows="5" class="large-text" required placeholder="Наприклад: перевір SEO-плагіни та підготуй звіт з рекомендаціями. Нічого не публікуй і не змінюй без підтвердження."></textarea></p>
                    <p><button type="submit" class="button button-primary">Додати в автономну чергу</button></p>
                </form>
            </div>
            <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0">
                <h2>Очікують підтвердження</h2>
                <?php if ($pending_approvals) : ?>
                    <?php foreach ($pending_approvals as $approval) : $approval_payload = json_decode((string) $approval->task, true); ?>
                        <div style="border:1px solid #dba617;border-radius:8px;padding:12px;margin:10px 0">
                            <p><strong>Дія:</strong> <?php echo esc_html($approval_payload['action'] ?? 'Невідома дія'); ?> · <strong>Сайт:</strong> <?php echo esc_html($approval->target ?: 'Основний сайт'); ?> · <strong>Завдання #<?php echo (int) $approval->id; ?></strong></p>
                            <pre style="white-space:pre-wrap;overflow-wrap:anywhere"><?php echo esc_html(wp_json_encode($approval_payload['params'] ?? array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); ?></pre>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
                                <?php wp_nonce_field('uapm_cloud_agent_approve_task_' . (int) $approval->id); ?>
                                <input type="hidden" name="action" value="uapm_cloud_agent_approve_task"><input type="hidden" name="task_id" value="<?php echo (int) $approval->id; ?>">
                                <button class="button button-primary" type="submit">Підтвердити</button>
                            </form>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
                                <?php wp_nonce_field('uapm_cloud_agent_reject_task_' . (int) $approval->id); ?>
                                <input type="hidden" name="action" value="uapm_cloud_agent_reject_task"><input type="hidden" name="task_id" value="<?php echo (int) $approval->id; ?>">
                                <button class="button" type="submit">Відхилити</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                <?php else : ?><p>Немає дій, що очікують підтвердження.</p><?php endif; ?>
            </div>
            <div class="uapm-panel" style="max-width:1100px;padding:20px;margin:18px 0">
                <h2>Журнал автономних завдань</h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:12px 0">
                    <?php wp_nonce_field('uapm_cloud_agent_ai_process_now'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_ai_process_now">
                    <button type="submit" class="button button-primary">Запустити чергу зараз</button>
                </form>
                <p>Статуси: у черзі, виконується, завершено, помилка. Запити на зміни WordPress створюють окремі записи у звичайній черзі UA Cloud Agent і залишаються на підтвердження адміністратора. Видалення, платіжні дії та запуск розсилок AI-інструментам не надаються.</p>
                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:14px 0">
                    <input type="hidden" name="page" value="uapm-cloud-agent-ai">                    <input type="search" name="task_search" value="<?php echo esc_attr($search); ?>" placeholder="Пошук у завданнях, сайтах і звітах…" class="regular-text" style="min-width:260px">                    <button type="submit" class="button">Знайти</button>
                    <?php if ($search !== '') : ?><a class="button button-secondary" href="<?php echo esc_url(admin_url('admin.php?page=uapm-cloud-agent-ai')); ?>">Очистити</a><?php endif; ?>
                </form>
                <?php if ($view_task) : ?>
                    <div class="notice notice-info" style="padding:12px 16px;margin:12px 0">
                        <p><strong>Завдання #<?php echo (int) $view_task->id; ?></strong> — <?php echo esc_html(self::status_label($view_task->status)); ?> · <?php echo esc_html($view_task->site_id); ?></p>
                        <?php $detail_state = json_decode((string) $view_task->state, true); $detail_success = absint($detail_state['successful_tool_calls'] ?? 0); $detail_failed = absint($detail_state['failed_tool_calls'] ?? 0); $detail_tools = array(); foreach ((array) ($detail_state['messages'] ?? array()) as $detail_message) { foreach ((array) ($detail_message['tool_calls'] ?? array()) as $detail_call) { $detail_name = sanitize_key($detail_call['function']['name'] ?? ''); if ($detail_name !== '') { $detail_tools[] = $detail_name; } } } ?>
                        <p><strong>Підтвердження виконання:</strong> успішні виклики інструментів — <?php echo (int) $detail_success; ?>; невдалі — <?php echo (int) $detail_failed; ?>.</p>
                        <?php if ($detail_tools) : ?><p><strong>Викликані інструменти:</strong> <?php echo esc_html(implode(', ', array_unique($detail_tools))); ?></p><?php endif; ?>
                        <p><strong>Повний текст завдання:</strong></p>
                        <pre style="white-space:pre-wrap;overflow-wrap:anywhere"><?php echo esc_html($view_task->prompt); ?></pre>
                        <?php if ($view_task->error) : ?><p><strong>Помилка:</strong> <?php echo esc_html($view_task->error); ?></p><?php endif; ?>
                        <?php $journal_entries = self::task_journal_entries($detail_state); ?>
                        <h3>Журнал викликів і відповідей інструментів (<?php echo count($journal_entries); ?> записів)</h3>
                        <?php if ($journal_entries) : ?>
                            <div style="display:grid;gap:8px;margin:10px 0">
                            <?php foreach ($journal_entries as $journal_index => $journal_entry) : ?>
                                <?php
                                    $journal_label = $journal_entry['kind'] === 'call' ? 'Виклик: ' . $journal_entry['name'] : ($journal_entry['kind'] === 'result' ? 'Відповідь інструмента' : 'Повідомлення AI');
                                    $journal_json = wp_json_encode($journal_entry['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                ?>
                                <details style="border:1px solid #c3c4c7;border-radius:6px;padding:8px 10px">
                                    <summary style="cursor:pointer;font-weight:600"><?php echo esc_html(($journal_index + 1) . '. ' . $journal_label); ?></summary>
                                    <pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:360px;overflow:auto;margin-bottom:0"><?php echo esc_html($journal_json === false ? '' : $journal_json); ?></pre>
                                </details>
                            <?php endforeach; ?>
                            </div>
                        <?php else : ?><p>Збережених викликів інструментів у цьому завданні немає.</p><?php endif; ?>
                        <?php if ($view_task->result) : ?><p><strong>Звіт / результат:</strong></p><pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:520px;overflow:auto"><?php echo esc_html($view_task->result); ?></pre><?php endif; ?>
                        <a class="button" href="<?php echo esc_url(add_query_arg(array_filter(array('page'=>'uapm-cloud-agent-ai','task_search'=>$search)), admin_url('admin.php'))); ?>">Закрити повний перегляд</a>
                    </div>
                <?php elseif ($view_id) : ?><div class="notice notice-warning"><p>Завдання не знайдено.</p></div><?php endif; ?>
                <?php if ($tasks) : ?><table class="widefat striped uapm-ai-task-table"><thead><tr><th>ID</th><th>Завдання</th><th>Сайт</th><th>Статус</th><th>Поточний крок</th><th>Інструменти (успішні / помилки)</th><th>Результат / помилка</th><th>Оновлено</th><th>Дія</th></tr></thead><tbody>
                <?php foreach ($tasks as $task) : ?>
                    <?php $status_colors = array('pending'=>'#8c8f94','processing'=>'#2271b1','awaiting_approval'=>'#dba617','completed'=>'#00a32a','failed'=>'#d63638'); $status_color = $status_colors[$task->status] ?? '#8c8f94'; ?>
                    <tr>
                    <td><?php echo (int) $task->id; ?></td>
                    <td><a href="<?php echo esc_url(add_query_arg(array_filter(array('page'=>'uapm-cloud-agent-ai','task_search'=>$search,'view_task'=>(int)$task->id)), admin_url('admin.php'))); ?>" title="Відкрити повний текст завдання"><?php echo esc_html(wp_trim_words($task->prompt, 24)); ?></a></td>
                    <td><?php echo esc_html($task->site_id); ?></td>
                    <td><span style="display:inline-flex;align-items:center;gap:7px;white-space:nowrap"><span aria-hidden="true" style="display:inline-block;width:11px;height:11px;border-radius:50%;background:<?php echo esc_attr($status_color); ?>;box-shadow:0 0 0 2px <?php echo esc_attr($status_color); ?>22"></span><?php echo esc_html(self::status_label($task->status)); ?></span></td>
                    <td><?php echo esc_html($task->progress_note ?: '—'); ?></td>
                    <?php $task_state = json_decode((string) $task->state, true); $tool_ok = absint($task_state['successful_tool_calls'] ?? 0); $tool_failed = absint($task_state['failed_tool_calls'] ?? 0); ?>
                    <td><?php echo $tool_ok . ' / ' . $tool_failed; ?></td>
                    <td><?php if ($task->error) : ?><span style="color:#b32d2e"><?php echo esc_html($task->error); ?></span><?php elseif ($task->result) : ?><details><summary>Переглянути</summary><pre style="white-space:pre-wrap;max-width:600px"><?php echo esc_html($task->result); ?></pre></details><?php else : ?>—<?php endif; ?></td>
                    <td><?php echo esc_html($task->updated_at); ?></td>
                    <td><?php if ($task->status === 'failed' && self::is_retry_allowed($task)) : ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Створити нове завдання на основі цього? Агент спочатку перевірить поточний стан, щоб не дублювати вже виконані зміни.');" style="margin:0"><?php wp_nonce_field('uapm_cloud_agent_ai_retry_' . (int) $task->id); ?><input type="hidden" name="action" value="uapm_cloud_agent_ai_retry"><input type="hidden" name="task_id" value="<?php echo (int) $task->id; ?>"><button type="submit" class="button button-secondary">Повторити</button></form><?php elseif ($task->status === 'failed') : ?><span title="Це завдання заблоковано від повторного запуску з міркувань безпеки.">Заблоковано</span><?php else : ?>—<?php endif; ?></td>
                </tr><?php endforeach; ?></tbody></table><?php else : ?><p><?php echo $search !== '' ? 'За цим запитом завдань не знайдено.' : 'Завдань поки немає.'; ?></p><?php endif; ?>
            </div>
        </div>
            <?php if (array_intersect(array('pending','processing'), wp_list_pluck($tasks, 'status'))) : ?>
                <script>(function(){window.setTimeout(function(){window.location.reload();},3000);}());</script>
            <?php endif; ?>
        <?php
    }

    private static function status_label($status) {
        $labels = array('pending'=>'У черзі','processing'=>'Виконується','awaiting_approval'=>'Очікує підтвердження','completed'=>'Завершено','failed'=>'Помилка');
        return $labels[$status] ?? $status;
    }

    public static function save_settings() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_ai_save');
        $s = self::settings();
        if (!empty($_POST['clear_key'])) {
            unset($s['api_key']);
        } else {
            $key = trim((string) wp_unslash($_POST['api_key'] ?? ''));
            if ($key !== '') {
                if (strlen($key) > 300 || strpos($key, 'sk-') !== 0) { wp_die('Перевір формат OpenAI API key.', 400); }
                $encrypted = self::encrypt_key($key);
                if (is_wp_error($encrypted)) { wp_die(esc_html($encrypted->get_error_message()), 500); }
                $s['api_key'] = $encrypted;
            }
        }
        $model = sanitize_text_field(wp_unslash($_POST['model'] ?? self::MODEL_DEFAULT));
        $s['model'] = $model !== '' ? $model : self::MODEL_DEFAULT;
        update_option(self::OPTION, $s, false);
        wp_safe_redirect(add_query_arg('saved', '1', admin_url('admin.php?page=uapm-cloud-agent-ai')));
        exit;
    }

    private static function insert_task($prompt, $site_id, $client_uuid = '') {
        global $wpdb;
        $client_uuid = sanitize_text_field((string) $client_uuid);
        if ($client_uuid !== '') {
            $existing_id = $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . self::table() . ' WHERE client_uuid=%s ORDER BY id DESC LIMIT 1', $client_uuid));
            if ($existing_id) { return (int) $existing_id; }
        }
        $prompt = sanitize_textarea_field($prompt);
        $site_id = sanitize_text_field($site_id);
        if ($prompt === '' || strlen($prompt) > 12000) { return new WP_Error('uapm_ai_prompt', 'Завдання порожнє або перевищує 12 000 символів.'); }
        $known = false;
        $agent_settings = get_option('uapm_cloud_agent_settings', array());
        $task_user_id = get_current_user_id() ? get_current_user_id() : absint($agent_settings['token_user_id'] ?? 0);
        foreach (UAPM_Cloud_Agent::mcp_sites()['sites'] as $site) {
            if (hash_equals((string) $site['site_id'], $site_id)) { $known = true; break; }
        }
        if (!$known) { return new WP_Error('uapm_ai_site', 'Вибраний сайт не зареєстрований у Cloud Agent.'); }
        $now = current_time('mysql');
        $ok = $wpdb->insert(self::table(), array(
            'user_id'=>$task_user_id, 'progress_note'=>'Завдання додано до черги',
            'prompt'=>$prompt, 'client_uuid'=>$client_uuid, 'site_id'=>$site_id, 'status'=>'pending',
            'state'=>wp_json_encode(array('messages'=>array(
                array('role'=>'system','content'=>'Ти — автономний WordPress-адміністратор UA Cloud Agent. Виконуй конкретне завдання користувача на вибраному сайті. Спочатку визнач, які саме факти та інструменти потрібні для цього завдання; не запускай повний аудит без потреби. Для читання використовуй доступні read-only інструменти. Перед будь-якою зміною перевір ціль, поточний стан і доступність потрібного інструмента. Не вигадуй дані, результати чи виконані дії. Якщо інструмент повернув помилку — зафіксуй її та, коли безпечно, спробуй альтернативу. Видалення, зміна стану плагінів, запуск розсилок, фінансові операції та GitHub-запис є критичними: викликай їх лише за прямою вказівкою користувача, і тільки через інструменти, що ставлять окрему дію на підтвердження адміністратора. Ніколи не змінюй секрети, паролі або облікові дані. Перед фіналізацією звір кожен пункт завдання з фактичними результатами інструментів. Якщо хоча б один обов’язковий критерій не виконано або не підтверджено, прямо вкажи це й НЕ додавай маркер UAPM_TASK_COMPLETE. Лише якщо всі критерії виконані та підтверджені результатами інструментів, додай UAPM_TASK_COMPLETE окремим останнім рядком. У фіналі дай українською структурований звіт: що перевірено, що реально змінено, що заблоковано або не вдалося, і чим підтверджено результат.') ,
                array('role'=>'user','content'=>$prompt)
            ), 'tool_rounds'=>0,'successful_tool_calls'=>0,'failed_tool_calls'=>0)),
            'created_at'=>$now, 'updated_at'=>$now
        ), array('%d','%s','%s','%s','%s','%s','%s','%s','%s'));
        if (!$ok) { return new WP_Error('uapm_ai_db', 'Не вдалося зберегти автономне завдання.'); }
        self::dispatch_worker_async();
        return (int) $wpdb->insert_id;
    }

    /**
     * Prevent retrying known unsafe legacy tasks and malformed bulk-action requests.
     */
    private static function is_retry_allowed($task) {
        $id = absint($task->id ?? 0);
        if (in_array($id, array(101, 102), true)) { return false; }
        $prompt = (string) ($task->prompt ?? '');
        if (stripos($prompt, 'mailings_launch') !== false || preg_match('/task_id\\s*[:=]\\s*999999/i', $prompt)) { return false; }
        return ($task->status ?? '') === 'failed';
    }

    /**
     * Retry by creating a fresh queue item; preserve the original record for audit.
     * The new prompt instructs the agent to inspect current state before changing anything.
     */
    public static function retry_admin_task() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        $task_id = absint($_POST['task_id'] ?? 0);
        check_admin_referer('uapm_cloud_agent_ai_retry_' . $task_id);
        global $wpdb;
        $task = $wpdb->get_row($wpdb->prepare(
            'SELECT id,prompt,site_id,status FROM ' . self::table() . ' WHERE id=%d',
            $task_id
        ));
        if (!$task || !self::is_retry_allowed($task)) {
            wp_die('Це завдання не можна повторити. Перевір його статус і безпеку перед створенням нового.', 400);
        }
        $retry_prompt = "Це обережний повтор завдання #" . (int) $task->id . ". Спочатку перевір фактичний поточний стан сайту та визнач, які частини попереднього завдання вже могли бути виконані. Не дублюй створення, публікацію, налаштування або інші зміни, які вже існують. Продовжуй лише невиконані пункти; неоднозначні або потенційно дубльовані зміни не виконуй без окремого підтвердження адміністратора.\n\nПочаткове завдання:\n" . (string) $task->prompt;
        $new_id = self::insert_task($retry_prompt, (string) $task->site_id);
        if (is_wp_error($new_id)) { wp_die(esc_html($new_id->get_error_message()), 500); }
        wp_safe_redirect(add_query_arg(array('queued'=>'1','retried'=>(int)$new_id), admin_url('admin.php?page=uapm-cloud-agent-ai')));
        exit;
    }

    public static function process_now() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_ai_process_now');
        self::process_queue();
        wp_safe_redirect(admin_url('admin.php?page=uapm-cloud-agent-ai&processed=1'));
        exit;
    }

    public static function submit_admin_task() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_ai_submit');
        $s = self::settings();
        $global_key = class_exists('UAPM_Settings') ? UAPM_Settings::get_openai_key() : '';
        if (is_wp_error($global_key)) { wp_die(esc_html($global_key->get_error_message()), 500); }
        $global_key = trim((string) $global_key);
        if ($global_key === '' && empty($s['api_key'])) {
            wp_die('Спочатку додай OpenAI API key у налаштуваннях UA Project Manager або UA Cloud Agent AI.', 400);
        }
        $result = self::insert_task(wp_unslash($_POST['prompt'] ?? ''), wp_unslash($_POST['site_id'] ?? 'main'));
        if (is_wp_error($result)) { wp_die(esc_html($result->get_error_message()), 400); }
        wp_safe_redirect(add_query_arg('queued', '1', admin_url('admin.php?page=uapm-cloud-agent-ai')));
        exit;
    }

    public static function register_routes() {
        register_rest_route('uapm-cloud-agent/v1', '/ai/sites', array(
            'methods'=>'GET','callback'=>array(__CLASS__,'rest_list_sites'),'permission_callback'=>array(__CLASS__,'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks', array(
            array('methods'=>'POST','callback'=>array(__CLASS__,'rest_create_task'),'permission_callback'=>array(__CLASS__,'rest_mobile_auth')),
            array('methods'=>'GET','callback'=>array(__CLASS__,'rest_list_tasks'),'permission_callback'=>array(__CLASS__,'rest_mobile_auth'))
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks/(?P<id>\\d+)', array(
            'methods'=>'GET','callback'=>array(__CLASS__,'rest_get_task'),'permission_callback'=>array(__CLASS__,'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks/(?P<id>\\d+)/approve', array(
            'methods'=>'POST','callback'=>array(__CLASS__,'rest_approve_task'),'permission_callback'=>array(__CLASS__,'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks/(?P<id>\\d+)/reject', array(
            'methods'=>'POST','callback'=>array(__CLASS__,'rest_reject_task'),'permission_callback'=>array(__CLASS__,'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/worker/tick', array(
            'methods'=>'POST','callback'=>array(__CLASS__,'rest_worker_tick'),'permission_callback'=>array(__CLASS__,'rest_worker_auth')
        ));
    }

    public static function dispatch_worker_async() {
        wp_schedule_single_event(time() + 1, 'uapm_cloud_agent_process');
        if (!defined('DOING_CRON') || !DOING_CRON) {
            $token = wp_generate_password(64, false, false);
            set_transient('uapm_ai_worker_tick_' . hash('sha256', $token), 1, 60);
            wp_remote_post(rest_url('uapm-cloud-agent/v1/ai/worker/tick'), array(
                'timeout'=>0.5,
                'blocking'=>false,
                'redirection'=>0,
                'sslverify'=>true,
                'headers'=>array('X-UAPM-AI-Tick'=>$token, 'Accept'=>'application/json')
            ));
            if (function_exists('spawn_cron')) { spawn_cron(time()); }
        }
    }

    public static function rest_worker_auth($request) {
        $token = (string) $request->get_header('x-uapm-ai-tick');
        if ($token === '' || !get_transient('uapm_ai_worker_tick_' . hash('sha256', $token))) {
            return new WP_Error('uapm_ai_worker_unauthorized', 'Unauthorized worker tick.', array('status'=>401));
        }
        delete_transient('uapm_ai_worker_tick_' . hash('sha256', $token));
        return true;
    }

    public static function rest_worker_tick($request) {
        self::process_queue();
        return rest_ensure_response(array('ok'=>true,'worker'=>'UA Cloud Agent AI'));
    }

    public static function rest_mobile_auth($request) {
        if (is_user_logged_in() && current_user_can('manage_options')) { return true; }
        return UAPM_Cloud_Agent::rest_auth($request);
    }

    public static function rest_list_sites($request) {
        return rest_ensure_response(UAPM_Cloud_Agent::mcp_sites());
    }

    public static function rest_create_task($request) {
        $prompt = (string) $request->get_param('prompt');
        $site_id = sanitize_text_field($request->get_param('site_id') ?: 'main');
        $client_uuid = sanitize_text_field((string) $request->get_param('client_uuid'));
        $id = self::insert_task($prompt, $site_id, $client_uuid);
        if (is_wp_error($id)) { return $id; }
        return rest_ensure_response(array('id'=>$id,'status'=>'pending','message'=>'Task queued for server-side AI execution.'));
    }

    public static function rest_list_tasks($request) {
        global $wpdb;
        $limit = min(50, max(1, absint($request->get_param('limit') ?: 20)));
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id,user_id,progress_note,prompt,client_uuid,site_id,status,state,result,error,attempts,created_at,updated_at FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', $limit), ARRAY_A);
        foreach ($rows as &$row) {
            self::add_pending_approval($row);
            unset($row['state']);
        }
        unset($row);
        return rest_ensure_response($rows);
    }

    private static function add_pending_approval(&$row) {
        if (!is_array($row) || ($row['status'] ?? '') !== 'awaiting_approval') { return; }
        $state = json_decode((string)($row['state'] ?? ''), true);
        $child_id = absint($state['approval_task_id'] ?? 0);
        if (!$child_id) { return; }
        global $wpdb;
        $table = $wpdb->prefix . UAPM_Cloud_Agent::TABLE;
        $child = $wpdb->get_row($wpdb->prepare("SELECT id,task,target,status FROM {$table} WHERE id=%d", $child_id), ARRAY_A);
        if (!$child) { return; }
        $payload = json_decode((string)$child['task'], true);
        $row['pending_approval'] = array(
            'child_task_id'=>$child_id,
            'action'=>sanitize_key($payload['action'] ?? ''),
            'action_label'=>sanitize_key($payload['action'] ?? 'Операція'),
            'site'=>$child['target'] ?: $row['site_id'],
            'params'=>is_array($payload['params'] ?? null) ? $payload['params'] : array(),            'status'=>$child['status']
        );    }

    public static function rest_get_task($request) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT id,user_id,progress_note,prompt,client_uuid,site_id,status,state,result,error,attempts,created_at,updated_at FROM ' . self::table() . ' WHERE id=%d', absint($request['id'])), ARRAY_A);
        if (!$row) { return new WP_Error('uapm_ai_not_found', 'Task not found.', array('status'=>404)); }
        self::add_pending_approval($row);
        unset($row['state']);
        return rest_ensure_response($row);
    }

    public static function rest_approve_task($request) {
        return self::resolve_pending_approval(absint($request['id']), true);
    }

    public static function rest_reject_task($request) {
        return self::resolve_pending_approval(absint($request['id']), false);
    }

    private static function resolve_pending_approval($id, $approve) {
        global $wpdb;
        $ai = $wpdb->get_row($wpdb->prepare('SELECT id,status,state FROM ' . self::table() . ' WHERE id=%d', $id), ARRAY_A);
        if (!$ai || $ai['status'] !== 'awaiting_approval') {
            return new WP_Error('uapm_ai_approval_state', 'Завдання не очікує підтвердження.', array('status'=>409));
        }
        $state = json_decode((string)$ai['state'], true);
        $child_id = absint($state['approval_task_id'] ?? 0);
        if (!$child_id) { return new WP_Error('uapm_ai_approval_missing', 'Не знайдено дочірнє завдання для підтвердження.', array('status'=>409)); }
        $child_table = $wpdb->prefix . UAPM_Cloud_Agent::TABLE;
        $child = $wpdb->get_row($wpdb->prepare("SELECT id,status FROM {$child_table} WHERE id=%d", $child_id));
        if (!$child || $child->status !== 'awaiting_approval') {
            return new WP_Error('uapm_ai_approval_state', 'Дочірнє завдання вже оброблено або не очікує підтвердження.', array('status'=>409));
        }
        if ($approve) {
            $settings = get_option(UAPM_Cloud_Agent::OPTION, array());
            $user_id = get_current_user_id() ?: absint($settings['token_user_id'] ?? 0);
            $wpdb->update($child_table, array('status'=>'pending','approved_by'=>$user_id,'updated_at'=>current_time('mysql')), array('id'=>$child_id,'status'=>'awaiting_approval'), array('%s','%d','%s'), array('%d','%s'));
        } else {
            $wpdb->update($child_table, array('status'=>'rejected','updated_at'=>current_time('mysql')), array('id'=>$child_id,'status'=>'awaiting_approval'), array('%s','%s'), array('%d','%s'));
        }
        self::dispatch_worker_async();
        return rest_ensure_response(array('ok'=>true,'task_id'=>$id,'child_task_id'=>$child_id,'status'=>$approve ? 'approved' : 'rejected'));
    }

    private static function ai_tools() {
        if (!class_exists('UAPM_Cloud_Agent_MCP')) { return array(); }
        return UAPM_Cloud_Agent_MCP::ai_tool_definitions();
    }

    private static function openai_tools() {
        $tools = array();
        foreach (self::ai_tools() as $tool) {
            // OpenAI requires parameters and every schema object (including an
            // empty properties map) to be JSON objects, never PHP [] arrays.
            $parameters_json = wp_json_encode($tool['inputSchema']);
            $parameters = is_string($parameters_json) ? json_decode($parameters_json) : null;
            if (!is_object($parameters)) {
                $parameters = (object) array(
                    'type' => 'object',
                    'properties' => (object) array(),
                    'additionalProperties' => false,
                );
            }
            $tools[] = array('type'=>'function','function'=>array(
                'name'=>$tool['name'],
                'description'=>$tool['description'],
                'parameters'=>$parameters
            ));
        }
        return $tools;
    }

    /**
     * Keep persisted conversations below a conservative context budget.
     * Tool outputs are evidence, but old raw payloads must not grow without bound.
     */
    private static function bound_context($messages) {
        if (!is_array($messages) || count($messages) < 3) { return $messages; }
        $system = isset($messages[0]) && ($messages[0]['role'] ?? '') === 'system' ? $messages[0] : array('role'=>'system','content'=>'Ти — автономний WordPress-адміністратор UA Cloud Agent.');
        $user = null;
        foreach ($messages as $item) {
            if (is_array($item) && ($item['role'] ?? '') === 'user') { $user = $item; break; }
        }
        if (!$user) { return array($system, ...array_slice($messages, -12)); }
        $total = 0;
        foreach ($messages as $item) { $total += strlen(wp_json_encode($item)); }
        if (count($messages) <= 24 && $total <= 60000) { return $messages; }

        $tail_start = max(2, count($messages) - 18);
        // Never begin a retained tail with a tool result whose assistant tool-call was discarded.
        while ($tail_start < count($messages) && ($messages[$tail_start]['role'] ?? '') === 'tool') { $tail_start++; }
        $tail = array_slice($messages, $tail_start);
        $evidence = array();
        foreach (array_slice($messages, 2, max(0, $tail_start - 2)) as $item) {
            if (!is_array($item) || ($item['role'] ?? '') !== 'tool') { continue; }
            $content = (string) ($item['content'] ?? '');
            $evidence[] = substr($content, 0, 700);
        }
        $digest = "Стисла пам’ять попередніх кроків (старі повні відповіді інструментів скорочено для контролю контексту):\n" . implode("\n---\n", array_slice($evidence, -8));
        if (strlen($digest) > 7000) { $digest = substr($digest, -7000); }
        $system['content'] = (string) ($system['content'] ?? '') . "\n\n" . $digest;
        $bounded = array($system, $user);
        foreach ($tail as $item) {
            if (!is_array($item)) { continue; }
            if (($item['role'] ?? '') === 'tool' && strlen((string)($item['content'] ?? '')) > 12000) {
                $item['content'] = substr((string)$item['content'], 0, 12000) . ' [скорочено: надто великий результат інструмента]';
            }
            $bounded[] = $item;
        }
        while (count($bounded) > 24) { array_splice($bounded, 2, 1); }
        return $bounded;
    }

    /**
     * Ensure every assistant tool call has exactly one matching tool response.
     * Older parallel runs could be interrupted while waiting for approval, leaving
     * sibling tool_call_ids unanswered and making the next API request invalid.
     */
    private static function repair_tool_call_history($messages) {
        if (!is_array($messages)) { return array(); }
        $answered = array();
        foreach ($messages as $item) {
            if (is_array($item) && ($item['role'] ?? '') === 'tool' && !empty($item['tool_call_id'])) {
                $answered[(string) $item['tool_call_id']] = true;
            }
        }
        $repaired = array();
        foreach ($messages as $item) {
            $repaired[] = $item;
            if (!is_array($item) || ($item['role'] ?? '') !== 'assistant' || empty($item['tool_calls']) || !is_array($item['tool_calls'])) {
                continue;
            }
            foreach ($item['tool_calls'] as $call) {
                $call_id = sanitize_text_field($call['id'] ?? '');
                if ($call_id === '' || isset($answered[$call_id])) { continue; }
                $repaired[] = array(
                    'role' => 'tool',
                    'tool_call_id' => $call_id,
                    'content' => wp_json_encode(array(
                        'error' => 'Виклик інструмента було перервано до отримання результату. Його не виконано; за потреби агент може безпечно повторити дію.'
                    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                );
                $answered[$call_id] = true;
            }
        }
        return $repaired;
    }

    private static function call_model($messages, $require_tool = false) {
        $messages = self::repair_tool_call_history(self::bound_context($messages));
        $s = self::settings();
        $key = class_exists('UAPM_Settings') ? UAPM_Settings::get_openai_key() : '';
        if (is_wp_error($key)) { return $key; }
        $key = trim((string) $key);
        if ($key === '' && !empty($s['api_key'])) { $key = self::decrypt_key($s['api_key']); if (is_wp_error($key)) { return $key; } }
        if ($key === '') { return new WP_Error('uapm_ai_no_key', 'Додай OpenAI API key у Налаштуваннях UA Project Manager або в налаштуваннях UA Cloud Agent AI.'); }
        $tools = self::openai_tools();
        if (!$tools) { return new WP_Error('uapm_ai_tools_unavailable', 'Список інструментів UA Cloud Agent порожній або MCP-модуль не завантажився. Перевір підключення модуля інструментів.'); }
        $body = array(
            'model'=>sanitize_text_field($s['model'] ?? (class_exists('UAPM_Settings') ? UAPM_Settings::get('openai_model', self::MODEL_DEFAULT) : self::MODEL_DEFAULT)),
            'messages'=>$messages,
            'tools'=>$tools,
            // The model must perform a real operation before it can finish a task.
            'tool_choice'=>$require_tool ? 'required' : 'auto',
            'parallel_tool_calls'=>false,
            'temperature'=>0.2,
            'max_tokens'=>5000
        );
        $request_args = array(
            'timeout'=>65,
            'redirection'=>0,
            'headers'=>array('Authorization'=>'Bearer ' . $key,'Content-Type'=>'application/json','Accept'=>'application/json'),
            'body'=>wp_json_encode($body)
        );
        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', $request_args);
        if (is_wp_error($response)) { return $response; }
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        $api_error = is_array($data) && is_array($data['error'] ?? null) ? $data['error'] : array();
        $api_error_text = strtolower((string) ($api_error['message'] ?? ''));
        $configured_model = (string) ($body['model'] ?? '');
        $unknown_model = in_array((string) ($api_error['code'] ?? ''), array('model_not_found','invalid_model'), true)
            || (strpos($api_error_text, 'model') !== false && (strpos($api_error_text, 'not found') !== false || strpos($api_error_text, 'does not exist') !== false));
        if ($code >= 400 && $unknown_model && $configured_model !== self::MODEL_DEFAULT) {
            // A stale/unsupported saved model must not permanently stop the task queue.
            $body['model'] = self::MODEL_DEFAULT;
            $request_args['body'] = wp_json_encode($body);
            $response = wp_remote_post('https://api.openai.com/v1/chat/completions', $request_args);
            if (is_wp_error($response)) { return $response; }
            $code = (int) wp_remote_retrieve_response_code($response);
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if ($code >= 200 && $code < 300 && is_array($data)) {
                $s['model'] = self::MODEL_DEFAULT;
                update_option(self::OPTION, $s, false);
            }
        }
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $message = is_array($data) && !empty($data['error']['message']) ? sanitize_text_field($data['error']['message']) : 'OpenAI API HTTP ' . $code;
            return new WP_Error('uapm_ai_api', $message, array('status'=>$code));
        }
        if (empty($data['choices'][0]['message']) || !is_array($data['choices'][0]['message'])) {
            return new WP_Error('uapm_ai_response', 'OpenAI повернув порожню або некоректну відповідь.');
        }
        return $data['choices'][0]['message'];
    }

    private static function run_tool($name, $arguments, $site_id, $user_id = 0) {
        $allowed = array('uapm_sites_list','uapm_site_info','wordpress_site_capabilities','wordpress_list_content','wordpress_get_content','wordpress_create_content','wordpress_update_content','wordpress_delete_content','wordpress_list_plugins','wordpress_set_plugin_status','wordpress_rest_discover','wordpress_rest_read','wordpress_rest_write','uapm_snapshot','uapm_sync','uapm_mailings_progress','uapm_mailings_launch','github_read','github_write','uapm_task_status','uapm_task_list');
        if (!in_array($name, $allowed, true)) { return new WP_Error('uapm_ai_tool_denied', 'Цей AI-інструмент не дозволений на першому етапі.'); }
        $arguments = is_array($arguments) ? $arguments : array();
        if ($name !== 'uapm_sites_list' && $name !== 'uapm_task_status' && $name !== 'uapm_task_list') { $arguments['site_id'] = $site_id; }
        return UAPM_Cloud_Agent_MCP::ai_call_tool($name, $arguments, absint($user_id) ?: absint((get_option('uapm_cloud_agent_settings', array())['token_user_id'] ?? 0)));
    }

    /**
     * Re-open legacy "completed" AI tasks that contain no recorded tool execution.
     * Their previous text-only reports are preserved in state for audit, but are not
     * treated as proof of work. This is a one-time migration and never repeats tasks
     * that already contain tool activity, avoiding duplicate write operations.
     */
    private static function reconcile_legacy_task_evidence() {
        $migration = 'uapm_cloud_agent_ai_evidence_migration_12105';
        if (get_option($migration)) { return; }
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results("SELECT id,state,result FROM {$table} WHERE status='completed' ORDER BY id ASC LIMIT 1000");
        foreach ((array) $rows as $legacy) {
            $state = json_decode((string) $legacy->state, true);
            $messages = is_array($state['messages'] ?? null) ? $state['messages'] : array();
            $tool_activity = false;
            $successful = 0;
            foreach ($messages as $message) {
                if (!is_array($message)) { continue; }
                if (($message['role'] ?? '') === 'assistant' && !empty($message['tool_calls'])) {
                    $tool_activity = true;
                }
                if (($message['role'] ?? '') !== 'tool') { continue; }
                $tool_activity = true;
                $payload = json_decode((string) ($message['content'] ?? ''), true);                if (is_array($payload) && (array_key_exists('error', $payload) || !empty($payload['isError']))) { continue; }                $successful++;
            }
            if (!$tool_activity) {
                if (!is_array($state)) { $state = array(); }
                if (!empty($legacy->result)) { $state['previous_unverified_result'] = (string) $legacy->result; }
                if (!empty($state['messages']) && is_array($state['messages'])) {
                    $last = end($state['messages']);
                    if (is_array($last) && ($last['role'] ?? '') === 'assistant' && empty($last['tool_calls'])) {
                        array_pop($state['messages']);
                        $state['messages'] = array_values($state['messages']);
                    }
                    if (isset($state['messages'][0]) && ($state['messages'][0]['role'] ?? '') === 'system') {
                        $state['messages'][0]['content'] .= "\n\nПеред фіналізацією звір кожен пункт завдання з фактичними результатами інструментів. Якщо хоча б один обов’язковий критерій не виконано або не підтверджено, НЕ додавай маркер UAPM_TASK_COMPLETE. Лише якщо всі критерії виконані та підтверджені, додай UAPM_TASK_COMPLETE окремим останнім рядком.";
                    }
                }
                $state['successful_tool_calls'] = 0;
                $state['failed_tool_calls'] = 0;
                $wpdb->update($table, array(
                    'status'=>'pending',
                    'state'=>wp_json_encode($state),
                    'result'=>null,
                    'error'=>null,
                    'attempts'=>0,
                    'progress_note'=>'Повторне виконання: попередній звіт не містив викликів інструментів',
                    'updated_at'=>current_time('mysql')
                ), array('id'=>(int) $legacy->id), array('%s','%s','%s','%s','%d','%s','%s'), array('%d'));
            } elseif ($successful > 0) {
                $wpdb->update($table, array(
                    'status'=>'failed',
                    'error'=>'Попередній запуск мав успішні виклики інструментів, але не містить формального підтвердження всіх критеріїв. Перевір результат вручну перед повторним запуском, щоб уникнути дублювання змін.',
                    'progress_note'=>'Потрібна перевірка попереднього виконання',
                    'updated_at'=>current_time('mysql')
                ), array('id'=>(int) $legacy->id), array('%s','%s','%s','%s'), array('%d'));
            } else {
                $wpdb->update($table, array(
                    'status'=>'failed',
                    'error'=>'Попереднє завдання мало виклики інструментів, але не має підтвердженого успішного результату. Потрібна перевірка перед повтором.',
                    'progress_note'=>'Потрібна перевірка попереднього виконання',
                    'updated_at'=>current_time('mysql')
                ), array('id'=>(int) $legacy->id), array('%s','%s','%s','%s'), array('%d'));
            }
        }
        // Retry the known legacy MCP schema failure after the empty-object schema fix.
        $schema_failures = $wpdb->get_results("SELECT id,state,result FROM {$table} WHERE status='failed' AND error LIKE 'Invalid schema for function%' ORDER BY id ASC LIMIT 100");
        foreach ((array) $schema_failures as $legacy) {
            $state = json_decode((string) $legacy->state, true);
            if (!is_array($state)) { $state = array(); }
            if (!empty($legacy->result)) { $state['previous_unverified_result'] = (string) $legacy->result; }
            if (!empty($state['messages']) && is_array($state['messages'])) {
                $last = end($state['messages']);
                if (is_array($last) && ($last['role'] ?? '') === 'assistant' && empty($last['tool_calls'])) {
                    array_pop($state['messages']);
                    $state['messages'] = array_values($state['messages']);
                }
                if (isset($state['messages'][0]) && ($state['messages'][0]['role'] ?? '') === 'system') {
                    $state['messages'][0]['content'] .= "\n\nПеревір кожен критерій завдання фактичними результатами інструментів. Якщо хоча б один критерій не виконано або не підтверджено, НЕ додавай UAPM_TASK_COMPLETE. Додавай UAPM_TASK_COMPLETE останнім рядком лише після повного підтвердження всіх критеріїв.";
                }
            }
            $state['successful_tool_calls'] = 0;
            $state['failed_tool_calls'] = 0;
            $wpdb->update($table, array(
                'status'=>'pending',
                'state'=>wp_json_encode($state),
                'result'=>null,
                'error'=>null,
                'attempts'=>0,
                'progress_note'=>'Повторний запуск після виправлення MCP JSON Schema',
                'updated_at'=>current_time('mysql')
            ), array('id'=>(int) $legacy->id), array('%s','%s','%s','%s','%d','%s','%s'), array('%d'));
        }
        update_option($migration, current_time('mysql'), false);
    }

    public static function process_queue() {
        if (get_transient('uapm_cloud_agent_ai_worker_lock')) { return; }
        self::reconcile_legacy_task_evidence();
        @set_time_limit(120);
        if (function_exists('ignore_user_abort')) { @ignore_user_abort(true); }
        $started = microtime(true);
        $deadline = $started + 45;
        $max_rounds = 15;
        set_transient('uapm_cloud_agent_ai_worker_lock', 1, 60);
        global $wpdb;
        $table = self::table();
        $wpdb->query("UPDATE {$table} SET status='pending',progress_note='Відновлено після переривання',updated_at='" . esc_sql(current_time('mysql')) . "' WHERE status='processing' AND updated_at < DATE_SUB(NOW(),INTERVAL 10 MINUTE)");
        $row = $wpdb->get_row("SELECT id,user_id,prompt,site_id,status,state,attempts FROM {$table} WHERE status='pending' ORDER BY id ASC LIMIT 1");
        if (!$row) {
            $row = $wpdb->get_row("SELECT id,user_id,prompt,site_id,status,state,attempts FROM {$table} WHERE status='awaiting_approval' ORDER BY id ASC LIMIT 1");
        }
        if (!$row) { delete_transient('uapm_cloud_agent_ai_worker_lock'); return; }
        $state = json_decode((string) $row->state, true);
        if ($row->status === 'awaiting_approval') {
            $child_id = absint($state['approval_task_id'] ?? 0);
            if (!$child_id) { delete_transient('uapm_cloud_agent_ai_worker_lock'); return; }
            $child = UAPM_Cloud_Agent::mcp_get_task($child_id);
            if (is_wp_error($child) || in_array($child['status'], array('awaiting_approval','pending','processing'), true)) { delete_transient('uapm_cloud_agent_ai_worker_lock'); return; }
            $tool_output = $child['status'] === 'completed' ? $child['result'] : array('error'=>$child['error'] ?: 'Операцію не виконано: ' . $child['status']);
            if ($child['status'] === 'completed') {
                $state['successful_tool_calls'] = absint($state['successful_tool_calls'] ?? 0) + 1;
            } else {
                $state['failed_tool_calls'] = absint($state['failed_tool_calls'] ?? 0) + 1;
            }
            $state['messages'][] = array('role'=>'tool','tool_call_id'=>$state['approval_call_id'],'content'=>wp_json_encode($tool_output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            unset($state['approval_task_id'], $state['approval_call_id']);
            $row->state = wp_json_encode($state);
            $wpdb->update($table, array('status'=>'pending','state'=>$row->state,'progress_note'=>'Продовжую після підтвердженої дії','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            $row->status = 'pending';
        }
        $claimed = $wpdb->update($table, array('status'=>'processing','progress_note'=>'Підготовка AI-циклу','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id,'status'=>'pending'), array('%s','%s','%s'), array('%d','%s'));
        if (!$claimed) { delete_transient('uapm_cloud_agent_ai_worker_lock'); return; }
        $state = json_decode((string) $row->state, true);
        if (!is_array($state) || empty($state['messages']) || !is_array($state['messages'])) {
            $wpdb->update($table, array('status'=>'failed','error'=>'Пошкоджений стан діалогу.','progress_note'=>'Помилка стану діалогу','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            delete_transient('uapm_cloud_agent_ai_worker_lock');
            return;
        }
        $round = 0;
        while ($round < $max_rounds && microtime(true) < $deadline) {
            $round++;
            set_transient('uapm_cloud_agent_ai_worker_lock', 1, 60);
            $wpdb->update($table, array('progress_note'=>'Раунд ' . $round . ': запит до AI','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            $state['messages'] = self::repair_tool_call_history(self::bound_context($state['messages']));
            $wpdb->update($table, array('state'=>wp_json_encode($state),'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            $require_tool = absint($state['successful_tool_calls'] ?? 0) < 1;
            $message = self::call_model($state['messages'], $require_tool);
            if (is_wp_error($message)) {
                $attempts = (int)$row->attempts + 1;
                $retryable = $attempts < 5;
                $wpdb->update($table, array('status'=>$retryable ? 'pending' : 'failed','attempts'=>$attempts,'error'=>$message->get_error_message(),'progress_note'=>$retryable ? 'Очікує повторної спроби' : 'Вичерпано повторні спроби','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                if ($retryable) { wp_schedule_single_event(time() + 30, 'uapm_cloud_agent_process'); }
                delete_transient('uapm_cloud_agent_ai_worker_lock');
                return;
            }
            $state['messages'][] = $message;
            if (empty($message['tool_calls']) || !is_array($message['tool_calls'])) {
                $answer = (string) ($message['content'] ?? '');
                if ($answer === '') { $answer = 'AI не повернув текстового результату.'; }
                $successful_tool_calls = absint($state['successful_tool_calls'] ?? 0);
                $verified_marker = preg_match('/(?:^|\R)UAPM_TASK_COMPLETE\s*$/', $answer) === 1;
                if ($verified_marker) {
                    $answer = preg_replace('/(?:\r?\n)?UAPM_TASK_COMPLETE\s*$/', '', $answer);
                }
                $answer = trim($answer);
                if ($successful_tool_calls < 1) {
                    $failure = 'Завдання не зараховано як виконане: немає успішних викликів інструментів і підтвердженого результату на сайті.';
                    $wpdb->update($table, array(
                        'status'=>'failed',
                        'state'=>wp_json_encode($state),
                        'result'=>$answer,
                        'error'=>$failure,
                        'progress_note'=>'Немає підтвердженого виконання',
                        'updated_at'=>current_time('mysql')
                    ), array('id'=>(int)$row->id));
                } elseif (!$verified_marker) {
                    // Do not fail immediately when the model forgot the completion marker.
                    // Resume from the existing tool evidence, without repeating completed actions.
                    $marker_retries = absint($state['completion_marker_retries'] ?? 0);
                    if ($marker_retries < 2) {
                        $state['completion_marker_retries'] = $marker_retries + 1;
                        $state['messages'][] = array(
                            'role'=>'user',
                            'content'=>"Продовж виконання цього самого завдання на основі вже зібраних результатів. Не повторюй уже успішно виконані дії та не дублюй зміни. Перевір початкові критерії завдання один за одним. Якщо якийсь критерій ще не перевірено, виконай лише потрібну безпечну перевірку доступними інструментами. Якщо критерій неможливо перевірити через права або помилку, зафіксуй це як невиконаний критерій і НЕ позначай завдання завершеним. Якщо всі критерії фактично підтверджені, поверни підсумковий звіт і додай UAPM_TASK_COMPLETE окремим останнім рядком. Це продовження, а не нове завдання."
                        );
                        $wpdb->update($table, array(
                            'status'=>'pending',
                            'state'=>wp_json_encode($state),
                            'result'=>$answer,
                            'error'=>null,
                            'progress_note'=>'Продовжую: перевірка критеріїв і маркера завершення (' . ($marker_retries + 1) . '/2)',
                            'updated_at'=>current_time('mysql')
                        ), array('id'=>(int)$row->id));
                        wp_schedule_single_event(time() + 2, 'uapm_cloud_agent_process');
                    } else {
                        $wpdb->update($table, array(
                            'status'=>'failed',
                            'state'=>wp_json_encode($state),
                            'result'=>$answer,
                            'error'=>'Завдання не зараховано: після двох циклів продовження AI не повернув маркер UAPM_TASK_COMPLETE. Перевір критерії та журнал інструментів.',
                            'progress_note'=>'Не підтверджено маркер завершення після продовження',
                            'updated_at'=>current_time('mysql')
                        ), array('id'=>(int)$row->id));
                    }
                } else {
                    $wpdb->update($table, array(
                        'status'=>'completed',
                        'state'=>wp_json_encode($state),
                        'result'=>$answer,
                        'error'=>null,
                        'progress_note'=>'Завершено: успішних викликів інструментів ' . $successful_tool_calls,
                        'updated_at'=>current_time('mysql')
                    ), array('id'=>(int)$row->id));
                }
                delete_transient('uapm_cloud_agent_ai_worker_lock');
                return;
            }
            $state['tool_rounds'] = absint($state['tool_rounds'] ?? 0) + 1;
            if ($state['tool_rounds'] > 15) {
                $wpdb->update($table, array('status'=>'failed','error'=>'Досягнуто ліміт 15 циклів інструментів.','state'=>wp_json_encode($state),'progress_note'=>'Перевищено ліміт циклів','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                delete_transient('uapm_cloud_agent_ai_worker_lock');
                return;
            }
            foreach (array_slice($message['tool_calls'], 0, 3) as $call) {
                $call_id = sanitize_text_field($call['id'] ?? '');
                $name = sanitize_key($call['function']['name'] ?? '');
                $args = json_decode((string)($call['function']['arguments'] ?? '{}'), true);
                if (!is_array($args)) { $args = array(); }
                $wpdb->update($table, array('progress_note'=>'Раунд ' . $round . ': виконую ' . $name,'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                $result = self::run_tool($name, $args, (string)$row->site_id, (int)$row->user_id);
                $output = is_wp_error($result) ? array('error'=>$result->get_error_message()) : $result;
                if (is_array($output) && !empty($output['approval_required']) && !empty($output['task_id'])) {
                    $state['approval_task_id'] = absint($output['task_id']);
                    $state['approval_call_id'] = $call_id;
                    $wpdb->update($table, array('status'=>'awaiting_approval','state'=>wp_json_encode($state),'progress_note'=>'Очікує підтвердження адміністратора','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                    delete_transient('uapm_cloud_agent_ai_worker_lock');
                    return;
                }
                // MCP task-status/list tools return task records that may contain an
                // "error" field even when the lookup itself succeeded. Only unwrap
                // newly queued operations; status/list are successful read operations.
                $queued_operation = is_array($output)
                    && !empty($output['task_id'])
                    && !in_array($name, array('uapm_task_status','uapm_task_list'), true);
                if ($queued_operation) {
                    $output = UAPM_Cloud_Agent::mcp_get_task(absint($output['task_id']));
                    if (is_wp_error($output)) { $output = array('error'=>$output->get_error_message()); }
                }
                $tool_failed = is_wp_error($result);
                if ($queued_operation) {
                    // A queued WordPress operation is not successful until the
                    // child task has actually completed and reports no error.
                    $tool_failed = $tool_failed
                        || !is_array($output)
                        || ($output['status'] ?? '') !== 'completed'
                        || !empty($output['error']);
                } elseif (!$tool_failed
                    && !in_array($name, array('uapm_task_status','uapm_task_list'), true)
                    && is_array($output)
                    && !empty($output['error'])) {
                    $tool_failed = true;
                }
                if ($tool_failed) {
                    $state['failed_tool_calls'] = absint($state['failed_tool_calls'] ?? 0) + 1;
                } else {
                    $state['successful_tool_calls'] = absint($state['successful_tool_calls'] ?? 0) + 1;
                }
                $tool_json = wp_json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (strlen((string)$tool_json) > 12000) { $tool_json = substr((string)$tool_json, 0, 12000) . ' [результат скорочено для захисту контексту]'; }
                $state['messages'][] = array('role'=>'tool','tool_call_id'=>$call_id,'content'=>$tool_json);
            }
            $state['messages'] = self::bound_context($state['messages']);
            $wpdb->update($table, array('state'=>wp_json_encode($state),'attempts'=>0,'error'=>null,'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
        }
        $wpdb->update($table, array('status'=>'pending','state'=>wp_json_encode($state),'progress_note'=>'Збережено стан; продовжу наступним запуском','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
        wp_schedule_single_event(time() + 1, 'uapm_cloud_agent_process');
        delete_transient('uapm_cloud_agent_ai_worker_lock');
        self::dispatch_worker_async();
    }
}
UAPM_Cloud_Agent_AI::init();