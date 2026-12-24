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
    const LEASE_OPTION = 'uapm_cloud_agent_ai_lease';
    const HEARTBEAT_OPTION = 'uapm_cloud_agent_ai_heartbeat';

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'admin_menu'), 41);
        add_action('admin_post_uapm_cloud_agent_ai_save', array(__CLASS__, 'save_settings'));
        add_action('admin_post_uapm_cloud_agent_ai_test_provider', array(__CLASS__, 'test_provider'));
        add_action('admin_post_uapm_cloud_agent_ai_submit', array(__CLASS__, 'submit_admin_task'));
        add_action('admin_post_uapm_cloud_agent_ai_retry', array(__CLASS__, 'retry_admin_task'));
        add_action('admin_post_uapm_cloud_agent_ai_approve', array(__CLASS__, 'approve_admin_task'));
        add_action('admin_post_uapm_cloud_agent_ai_reject', array(__CLASS__, 'reject_admin_task'));
        add_action('admin_post_uapm_cloud_agent_ai_process_now', array(__CLASS__, 'process_now'));
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        // The legacy queue and AI conversation queue are drained by separate workers.
        // Do not run the 75-second AI loop inside the legacy admin/cron queue callback.
        add_action('uapm_cloud_agent_ai_tick', array(__CLASS__, 'process_queue'));
        add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
        add_action('init', array(__CLASS__, 'schedule'));
    }

    public static function cron_schedules($schedules) {
        if (!isset($schedules['uapm_agent_one_minute'])) {
            $schedules['uapm_agent_one_minute'] = array(
                'interval' => 60,
                'display' => 'UA Project Manager: every minute',
            );
        }
        return $schedules;
    }

    public static function schedule() {
        if (!wp_next_scheduled('uapm_cloud_agent_ai_tick')) {
            wp_schedule_event(time() + 60, 'uapm_agent_one_minute', 'uapm_cloud_agent_ai_tick');
        }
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

    /** Persistent cPanel Cron credential; the database stores only encrypted text. */
    private static function get_cron_token($create = true) {
        $s = self::settings();
        if (!empty($s['cron_token'])) {
            $token = self::decrypt_key($s['cron_token']);
            if (!is_wp_error($token) && strlen((string) $token) >= 40) {
                return (string) $token;
            }
        }
        if (!$create) { return ''; }
        $token = wp_generate_password(64, false, false);
        $encrypted = self::encrypt_key($token);
        if (is_wp_error($encrypted)) { return $encrypted; }
        $s['cron_token'] = $encrypted;
        update_option(self::OPTION, $s, false);
        return $token;
    }

    /** Only the primary provider and the administrator-selected fallback may be used. */
    private static function provider_candidates($settings) {
        $catalog = self::provider_catalog();
        $candidates = array();
        $primary = sanitize_key($settings['provider'] ?? 'openai');
        if (isset($catalog[$primary])) { $candidates[] = $primary; }
        $fallback = sanitize_key($settings['fallback_provider'] ?? '');
        if ($fallback && isset($catalog[$fallback]) && !in_array($fallback, $candidates, true)) {
            $candidates[] = $fallback;
        }
        return $candidates;
    }

    private static function provider_catalog() {
        return array(
            'openai' => array(
                'label' => 'OpenAI',
                'endpoint' => 'https://api.openai.com/v1/chat/completions',
                'default_model' => 'gpt-4.1-mini',
                'models_url' => 'https://api.openai.com/v1/models',
                'key_url' => 'https://platform.openai.com/api-keys',
                'key_help' => 'Створи Secret API key у своєму OpenAI Project. Переконайся, що для проєкту доступний API та налаштований білінг.',
                'in_per_1m' => 0.40,
                'out_per_1m' => 1.60,
            ),
            'gemini' => array(
                'label' => 'Google Gemini (OpenAI API)',
                'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
                'default_model' => 'gemini-2.5-flash',
                'models_url' => 'https://generativelanguage.googleapis.com/v1beta/models',
                'key_url' => 'https://aistudio.google.com/app/apikey',
                'key_help' => 'Створи API key у Google AI Studio. Перевір, що Gemini API доступний для вибраного Google-проєкту.',
                'in_per_1m' => 0.15,
                'out_per_1m' => 0.60,
            ),
            'groq' => array(
                'label' => 'Groq',
                'endpoint' => 'https://api.groq.com/openai/v1/chat/completions',
                'default_model' => 'llama-3.3-70b-versatile',
                'models_url' => 'https://api.groq.com/openai/v1/models',
                'key_url' => 'https://console.groq.com/keys',
                'key_help' => 'Створи API key у Groq Console. Переконайся, що акаунт має доступ до потрібної моделі та достатній ліміт.',
                'in_per_1m' => 0.59,
                'out_per_1m' => 0.79,
            ),
            'openrouter' => array(
                'label' => 'OpenRouter',
                'endpoint' => 'https://openrouter.ai/api/v1/chat/completions',
                'default_model' => 'openai/gpt-4.1-mini',
                'models_url' => 'https://openrouter.ai/api/v1/models',
                'key_url' => 'https://openrouter.ai/keys',
                'key_help' => 'Створи ключ OpenRouter. Доступність і ціна моделей залежать від вибраного маршруту та балансу акаунта.',
                'in_per_1m' => 0.40,
                'out_per_1m' => 1.60,
            ),
        );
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

    public static function decrypt_secret_external($encoded) {
        return self::decrypt_key($encoded);
    }

    private static function provider_key($provider, $s) {
        $provider = sanitize_key($provider);
        $keys = isset($s['keys']) && is_array($s['keys']) ? $s['keys'] : array();
        if (!empty($keys[$provider])) {
            $dec = self::decrypt_key($keys[$provider]);
            if (!is_wp_error($dec) && trim((string) $dec) !== '') {
                return trim((string) $dec);
            }
        }
        if ($provider === 'openai') {
            $global_key = class_exists('UAPM_Settings') ? UAPM_Settings::get_openai_key() : '';
            if (!is_wp_error($global_key) && trim((string) $global_key) !== '') {
                return trim((string) $global_key);
            }
            if (!empty($s['api_key'])) {
                $dec = self::decrypt_key($s['api_key']);
                if (!is_wp_error($dec) && trim((string) $dec) !== '') {
                    return trim((string) $dec);
                }
            }
        }
        return '';
    }

    private static function has_any_provider_configured($s = null) {
        $s = is_array($s) ? $s : self::settings();
        foreach (array_keys(self::provider_catalog()) as $prov) {
            if (self::provider_key($prov, $s) !== '') {
                return true;
            }
        }
        return false;
    }

    private static function autonomy_policy($s = null) {
        $s = is_array($s) ? $s : self::settings();
        $policy = sanitize_key($s['autonomy_policy'] ?? 'autonomous_safe');
        return in_array($policy, array('autonomous_safe', 'strict_approval', 'full_autonomous'), true)
            ? $policy
            : 'autonomous_safe';
    }

    public static function admin_menu() {
        add_submenu_page('uapm', 'UA Cloud Agent AI', 'UA Cloud Agent AI', 'manage_options', 'uapm-cloud-agent-ai', array(__CLASS__, 'render_page'));
    }

    /** Redact credentials before task execution evidence is shown or stored in logs. */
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
            $value = preg_replace('/\b(?:sk|gsk)-[A-Za-z0-9_-]{12,}\b/i', '[СКРИТО API KEY]', $value);
            $value = preg_replace('/\bAIza[0-9A-Za-z_-]{20,}\b/', '[СКРИТО GOOGLE KEY]', $value);
            $value = preg_replace('/\b(?:ghp|github_pat)_[0-9A-Za-z_]{16,}\b/', '[СКРИТО GITHUB TOKEN]', $value);
            $value = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9+\/=._-]+/i', '$1 [СКРИТО]', $value);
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
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        global $wpdb;
        $s = self::settings();
        $catalog = self::provider_catalog();
        $primary_provider = sanitize_key($s['provider'] ?? 'openai');
        if (!isset($catalog[$primary_provider])) { $primary_provider = 'openai'; }
        $fallback_provider = sanitize_key($s['fallback_provider'] ?? '');
        if ($fallback_provider && !isset($catalog[$fallback_provider])) { $fallback_provider = ''; }
        $configured = self::has_any_provider_configured($s);
        $provider_test_result = !empty($_GET['provider_test']) ? get_transient('uapm_cloud_agent_ai_provider_test_' . get_current_user_id()) : false;
        if (!empty($_GET['provider_test'])) { delete_transient('uapm_cloud_agent_ai_provider_test_' . get_current_user_id()); }
        $policy = self::autonomy_policy($s);
        $heartbeat = get_option(self::HEARTBEAT_OPTION, array());
        $sites = class_exists('UAPM_Cloud_Agent') ? UAPM_Cloud_Agent::mcp_sites() : array('sites' => array());
        $search = trim(sanitize_text_field(wp_unslash($_GET['task_search'] ?? '')));
        $view_id = absint($_GET['view_task'] ?? 0);
        $view_task = $view_id ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', $view_id)) : null;
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $tasks = $wpdb->get_results($wpdb->prepare(
                'SELECT id,progress_note,prompt,site_id,status,state,result,error,attempts,created_at,updated_at FROM ' . self::table() . ' WHERE prompt LIKE %s OR result LIKE %s OR error LIKE %s OR site_id LIKE %s ORDER BY id DESC LIMIT 40',
                $like, $like, $like, $like
            ));
        } else {
            $tasks = $wpdb->get_results('SELECT id,progress_note,prompt,site_id,status,state,result,error,attempts,created_at,updated_at FROM ' . self::table() . ' ORDER BY id DESC LIMIT 30');
        }
        $daily_key = 'uapm_ai_daily_tokens_' . wp_date('Ymd');
        $daily_used = absint(get_option($daily_key, 0));
        $daily_limit = absint($s['daily_token_limit'] ?? 500000);
        $tick_url = rest_url('uapm-cloud-agent/v1/ai/worker-tick');
        $cron_token = self::get_cron_token(true);
        $cron_command = is_wp_error($cron_token) ? '' : "curl --connect-timeout 10 --max-time 50 -fsS -X POST -H 'X-UAPM-AI-Cron: " . $cron_token . "' '" . $tick_url . "' >/dev/null 2>&1";
        ?>
        <div class="wrap uapm-wrap uapm-cloud-agent-ai">
            <style>
                .uapm-cloud-agent-ai, .uapm-cloud-agent-ai *{box-sizing:border-box}
                .uapm-cloud-agent-ai .uapm-panel{max-width:1100px;background:#fff;border:1px solid #dcdcde;border-radius:8px}
                .uapm-cloud-agent-ai input.regular-text, .uapm-cloud-agent-ai input[type="password"], .uapm-cloud-agent-ai input[type="text"], .uapm-cloud-agent-ai input[type="url"], .uapm-cloud-agent-ai input[type="number"], .uapm-cloud-agent-ai select, .uapm-cloud-agent-ai textarea.large-text{max-width:100%}
                .uapm-cloud-agent-ai .uapm-ai-task-table{width:100%;border-collapse:collapse}
                .uapm-ai-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px}
                @media screen and (max-width:782px){
                    .uapm-cloud-agent-ai{margin-right:10px;margin-left:0;padding-right:10px}
                    .uapm-cloud-agent-ai .uapm-panel{margin:12px 0!important;padding:14px!important}
                    .uapm-cloud-agent-ai .uapm-ai-task-table, .uapm-cloud-agent-ai .uapm-ai-task-table tbody{display:block;width:100%}
                    .uapm-cloud-agent-ai .uapm-ai-task-table thead{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}
                    .uapm-cloud-agent-ai .uapm-ai-task-table tr{display:block;margin:0 0 12px;padding:8px 12px;border:1px solid #c3c4c7;border-radius:8px;background:#fff}
                    .uapm-cloud-agent-ai .uapm-ai-task-table td{display:flex;gap:10px;align-items:flex-start;width:100%;padding:8px 0;border:0;border-bottom:1px solid #eee;overflow-wrap:anywhere}
                }
            </style>
            <h1>UA Cloud Agent AI</h1>
            <p>Автономний серверний AI-виконавець: завдання виконуються на сервері хостингу через Cron/Worker без відкритого браузера, ChatGPT або вашого комп’ютера.</p>
            <?php if (!empty($_GET['saved'])) : ?><div class="notice notice-success"><p>Налаштування збережено.</p></div><?php endif; ?>
            <?php if (!empty($_GET['queued'])) : ?><div class="notice notice-success"><p>Завдання додано до серверної черги.</p></div><?php endif; ?>
            <?php if (!empty($_GET['processed'])) : ?><div class="notice notice-success"><p>Цикл воркера виконано.</p></div><?php endif; ?>
            <?php if (is_array($provider_test_result) && !empty($provider_test_result['message'])) : ?><div class="notice <?php echo ($provider_test_result['status'] ?? '') === 'ok' ? 'notice-success' : 'notice-error'; ?>"><p><strong><?php echo ($provider_test_result['status'] ?? '') === 'ok' ? '✓ API перевірено' : '✕ Помилка перевірки API'; ?></strong> — <?php echo esc_html(($provider_test_result['provider'] ?? '') . ': ' . $provider_test_result['message']); ?><?php if (!empty($provider_test_result['tested_at'])) : ?><br><small>Перевірено: <?php echo esc_html($provider_test_result['tested_at']); ?></small><?php endif; ?></p></div><?php endif; ?>

            <div class="uapm-panel" style="padding:18px 20px;margin:18px 0">
                <h2>Стан серверного воркера та Cron (24/7 без ПК)</h2>
                <p><strong>Останній heartbeat AI-воркера:</strong> <?php echo esc_html(!empty($heartbeat['timestamp']) ? $heartbeat['timestamp'] . ' (' . ($heartbeat['note'] ?? '') . ')' : 'Ще не запускався'); ?></p>
                <p><strong>Статус:</strong> <?php
                    $hb_time = !empty($heartbeat['timestamp']) ? strtotime((string) $heartbeat['timestamp']) : 0;
                    echo esc_html($hb_time && (time() - $hb_time) <= 180 ? 'Активний (heartbeat за останні 3 хвилини)' : 'Немає свіжого heartbeat — перевір Cron у cPanel');
                ?></p>
                <p><strong>Використано токенів сьогодні:</strong> <?php echo esc_html(number_format_i18n($daily_used)); ?> / <?php echo $daily_limit ? esc_html(number_format_i18n($daily_limit)) : 'без ліміту'; ?></p>
                <p><strong>Системний Cron у cPanel (щохвилини <code>* * * * *</code>):</strong></p>
                <?php if (is_wp_error($cron_token)) : ?>
                    <p class="notice notice-error inline">Не вдалося створити Cron-токен: <?php echo esc_html($cron_token->get_error_message()); ?></p>
                <?php else : ?>
                    <p>Скопіюй команду повністю та встав у поле Command у cPanel → Cron Jobs. Це окремий ключ Cron, не API-ключ AI і не Bearer-ключ підключення сайтів.</p>
                    <p><code style="display:block;padding:10px;white-space:normal;overflow-wrap:anywhere;user-select:all"><?php echo esc_html($cron_command); ?></code></p>
                <?php endif; ?>
                <p><strong>Розклад:</strong> <code>* * * * *</code> (кожну хвилину).</p>
                <p style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                    <a class="button button-secondary" href="<?php echo esc_url(admin_url('admin.php?page=uapm-cloud-agent')); ?>">Сайти, Bearer-ключ і підтвердження змін</a>
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:8px">
                    <?php wp_nonce_field('uapm_cloud_agent_ai_process_now'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_ai_process_now">
                    <button type="submit" class="button button-primary">Запустити воркер зараз</button>
                </form>
            </div>

            <div class="uapm-panel" style="padding:20px;margin:18px 0">
                <h2 id="uapm-ai-provider">AI-провайдери, автономність і зовнішній браузер</h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('uapm_cloud_agent_ai_save'); ?>
                    <?php wp_nonce_field('uapm_cloud_agent_ai_test_provider', 'uapm_cloud_agent_ai_test_nonce'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_ai_save">
                    <div class="uapm-ai-grid">
                        <div>
                            <p><label for="uapm-ai-provider"><strong>Основний AI-провайдер</strong></label><br>
                            <select id="uapm-ai-provider" name="provider" class="regular-text">
                                <?php foreach ($catalog as $pk => $pv) : ?>
                                    <option value="<?php echo esc_attr($pk); ?>" <?php selected($primary_provider, $pk); ?>><?php echo esc_html($pv['label']); ?></option>
                                <?php endforeach; ?>
                            </select></p>
                            <p><label for="uapm-ai-fallback"><strong>Резервний провайдер (failover)</strong></label><br>
                            <select id="uapm-ai-fallback" name="fallback_provider" class="regular-text">
                                <option value="">— Вимкнено —</option>
                                <?php foreach ($catalog as $pk => $pv) : ?>
                                    <option value="<?php echo esc_attr($pk); ?>" <?php selected($fallback_provider, $pk); ?>><?php echo esc_html($pv['label']); ?></option>
                                <?php endforeach; ?>
                            </select></p>
                            <p><label for="uapm-ai-policy"><strong>Політика автономності</strong></label><br>
                            <select id="uapm-ai-policy" name="autonomy_policy" class="regular-text">
                                <option value="autonomous_safe" <?php selected($policy, 'autonomous_safe'); ?>>Автономно з бекапами (CSS/JS/HTML і контент автоматично; PHP, видалення та розсилки — після підтвердження)</option>
                                <option value="full_autonomous" <?php selected($policy, 'full_autonomous'); ?>>Повна автономність дозволених дій (PHP і критичні операції все одно потребують підтвердження)</option>
                                <option value="strict_approval" <?php selected($policy, 'strict_approval'); ?>>Суворе підтвердження (пауза перед кожною зміною)</option>
                            </select></p>
                            <p><label for="uapm-ai-daily-limit"><strong>Денний ліміт токенів на кожного провайдера (0 = без ліміту)</strong></label><br>
                            <input id="uapm-ai-daily-limit" type="number" min="0" step="10000" name="daily_token_limit" class="regular-text" value="<?php echo esc_attr((string) ($s['daily_token_limit'] ?? 500000)); ?>"></p>
                        </div>
                        <div>
                            <input type="hidden" id="uapm-ai-test-provider" name="test_provider" value="">
                            <?php foreach ($catalog as $pk => $pv) :
                                $has_k = self::provider_key($pk, $s) !== '';
                                $saved_model = (string) ($s['models'][$pk] ?? ($pk === 'openai' ? ($s['model'] ?? '') : ''));
                                ?>
                                <p style="padding:10px;border:1px solid #e5e7eb;border-radius:6px;margin-top:0">
                                    <strong><?php echo esc_html($pv['label']); ?></strong> — <?php echo $has_k ? '<span style="color:#00a32a">ключ збережено</span>' : '<span style="color:#8c8f94">ключ не задано</span>'; ?><br>
                                    <input type="password" name="keys[<?php echo esc_attr($pk); ?>]" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_k ? 'Ключ збережено (залиш порожнім, щоб не змінювати)' : 'Встав API-ключ для ' . esc_attr($pv['label']); ?>" style="margin-top:6px"><br>
                                    <input type="text" name="models[<?php echo esc_attr($pk); ?>]" class="regular-text" value="<?php echo esc_attr($saved_model ?: $pv['default_model']); ?>" placeholder="<?php echo esc_attr($pv['default_model']); ?>" style="margin-top:6px"><br>
                                    <p style="margin:8px 0 4px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                                        <a href="<?php echo esc_url($pv['key_url']); ?>" target="_blank" rel="noopener noreferrer">Де отримати API key ↗</a>
                                        <button type="submit" class="button button-secondary" name="action" value="uapm_cloud_agent_ai_test_provider" formaction="<?php echo esc_url(admin_url('admin-post.php')); ?>" formmethod="post" onclick="document.getElementById('uapm-ai-test-provider').value='<?php echo esc_js($pk); ?>'" <?php disabled(!$has_k); ?>>Перевірити API</button>
                                    </p>
                                    <details style="margin:4px 0 8px"><summary style="cursor:pointer;display:inline-flex;align-items:center;gap:6px"><span style="display:inline-flex;width:18px;height:18px;align-items:center;justify-content:center;border:1px solid #8c8f94;border-radius:50%;font-size:12px;font-weight:700">?</span> Підказка щодо ключа</summary><p style="margin:6px 0 0;color:#646970"><?php echo esc_html($pv['key_help']); ?> Спочатку збережи ключ, потім натисни «Перевірити API».</p></details>
                                    <label style="font-size:12px"><input type="checkbox" name="clear_keys[]" value="<?php echo esc_attr($pk); ?>"> Очистити ключ <?php echo esc_html($pv['label']); ?></label>
                                </p>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <hr>
                    <h3>Playwright Browser Worker (для реальної браузерної перевірки)</h3>
                    <p>Вкажіть HTTPS-адресу вашого Node/Playwright-воркера (пакет <code>uapm-playwright-worker.zip</code> з вбудованим захистом від SSRF і приватних IP). Bearer-токен обов’язковий. Worker запускається окремо через Docker; якщо сервіс недоступний, використовується резервний HTTP/SEO/viewport аудит.</p>
                    <p><label for="uapm-browser-url"><strong>URL воркера браузера (для майбутнього підключення)</strong></label><br>
                    <input id="uapm-browser-url" type="url" name="browser_worker_url" class="regular-text" value="<?php echo esc_attr($s['browser_worker_url'] ?? ''); ?>" placeholder="https://worker.example.com/inspect"></p>
                    <p><label for="uapm-browser-token"><strong>Bearer-токен воркера браузера</strong></label><br>
                    <input id="uapm-browser-token" type="password" name="browser_worker_token" class="regular-text" autocomplete="new-password" placeholder="<?php echo !empty($s['browser_worker_token']) ? 'Токен збережено' : 'Опційно'; ?>"></p>
                    <?php submit_button('Зберегти налаштування AI', 'primary', 'submit', false); ?>
                </form>
            </div>

            <div class="uapm-panel" style="padding:20px;margin:18px 0">
                <h2>Нове автономне завдання</h2>
                <?php if (!$configured) : ?><p class="notice notice-warning inline">Спочатку збережи хоча б один API-ключ (OpenAI, Gemini, Groq або OpenRouter).</p><?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('uapm_cloud_agent_ai_submit'); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_ai_submit">
                    <p><label for="uapm-ai-site"><strong>Цільовий сайт</strong></label><br><select id="uapm-ai-site" name="site_id">
                    <?php foreach ((array) ($sites['sites'] ?? array()) as $site) : ?>
                        <option value="<?php echo esc_attr($site['site_id']); ?>"><?php echo esc_html(($site['label'] ?? '') . ' — ' . ($site['url'] ?? '')); ?></option>
                    <?php endforeach; ?>
                    </select></p>
                    <p><label for="uapm-ai-prompt"><strong>Що потрібно зробити</strong></label><br>
                    <textarea id="uapm-ai-prompt" name="prompt" rows="4" class="large-text" required placeholder="Наприклад: Перевір адаптивність теми на мобільних пристроях, виправ переповнення через Additional CSS або файл теми та перепровір сторінку."></textarea></p>
                    <?php submit_button('Поставити завдання в чергу', 'primary', 'submit', false); ?>
                </form>
            </div>

            <div class="uapm-panel" style="padding:20px;margin:18px 0">
                <h2>Журнал завдань</h2>
                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 14px">
                    <input type="hidden" name="page" value="uapm-cloud-agent-ai">
                    <input type="search" name="task_search" value="<?php echo esc_attr($search); ?>" placeholder="Пошук за текстом, сайтом або результатом" class="regular-text">
                    <button type="submit" class="button">Знайти</button>
                    <?php if ($search !== '') : ?><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=uapm-cloud-agent-ai')); ?>">Скинути</a><?php endif; ?>
                </form>
                <?php if ($view_task) : $view_state = json_decode((string) $view_task->state, true); $journal_entries = self::task_journal_entries($view_state); ?>
                    <div style="border:2px solid #2271b1;border-radius:8px;padding:16px;margin:0 0 18px;background:#fff">
                        <h3>Завдання #<?php echo (int) $view_task->id; ?> — <?php echo esc_html(self::status_label($view_task->status)); ?></h3>
                        <p><strong>Сайт:</strong> <?php echo esc_html($view_task->site_id); ?> · <strong>Провайдер:</strong> <?php echo esc_html(($view_state['provider'] ?? $primary_provider) . ' / ' . ($view_state['model'] ?? '')); ?> · <strong>Токени:</strong> <?php echo absint($view_state['usage']['total_tokens'] ?? 0); ?></p>
                        <pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#f6f7f7;padding:10px;border-radius:6px"><?php echo esc_html($view_task->prompt); ?></pre>
                        <?php if (!empty($view_state['backups'])) : ?>
                            <p><strong>Резервні копії:</strong> <?php echo count($view_state['backups']); ?></p>
                            <ul><?php foreach ((array) $view_state['backups'] as $bk) : ?><li><code><?php echo esc_html(($bk['backup_id'] ?? '') . ' → ' . ($bk['rel_path'] ?? '')); ?></code></li><?php endforeach; ?></ul>
                        <?php endif; ?>
                        <?php if ($journal_entries) : ?>
                            <div style="display:grid;gap:8px;margin:10px 0">
                            <?php foreach ($journal_entries as $journal_index => $journal_entry) :
                                $journal_label = $journal_entry['kind'] === 'call' ? 'Виклик: ' . $journal_entry['name'] : ($journal_entry['kind'] === 'result' ? 'Відповідь інструмента' : 'Повідомлення AI');
                                $journal_json = wp_json_encode($journal_entry['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                ?>
                                <details style="border:1px solid #c3c4c7;border-radius:6px;padding:8px 10px">
                                    <summary style="cursor:pointer;font-weight:600"><?php echo esc_html(($journal_index + 1) . '. ' . $journal_label); ?></summary>
                                    <pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:360px;overflow:auto;margin-bottom:0"><?php echo esc_html($journal_json === false ? '' : $journal_json); ?></pre>
                                </details>
                            <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($view_task->result) : ?><p><strong>Звіт / результат:</strong></p><pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:520px;overflow:auto"><?php echo esc_html($view_task->result); ?></pre><?php endif; ?>
                        <?php self::render_pending_approval_controls((int) $view_task->id); ?>
                        <?php if (self::is_retry_allowed($view_task)) : ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin:0 8px 8px 0">
                                <?php wp_nonce_field('uapm_cloud_agent_ai_retry_' . (int) $view_task->id); ?>
                                <input type="hidden" name="action" value="uapm_cloud_agent_ai_retry"><input type="hidden" name="task_id" value="<?php echo (int) $view_task->id; ?>">
                                <button type="submit" class="button button-primary" onclick="return confirm('Створити нове завдання для повторної перевірки фактичного стану сайту?')">Повторити</button>
                            </form>
                        <?php endif; ?>
                        <a class="button" href="<?php echo esc_url(add_query_arg(array_filter(array('page'=>'uapm-cloud-agent-ai','task_search'=>$search)), admin_url('admin.php'))); ?>">Закрити</a>
                    </div>
                <?php endif; ?>
                <?php if ($tasks) : ?><table class="widefat striped uapm-ai-task-table"><thead><tr><th>ID</th><th>Завдання</th><th>Сайт</th><th>Статус</th><th>Провайдер / Токени</th><th>Інструменти</th><th>Результат / помилка</th><th>Оновлено</th><th>Дія</th></tr></thead><tbody>
                <?php foreach ($tasks as $task) :
                    $task_state = json_decode((string) $task->state, true);
                    $tool_ok = absint($task_state['successful_tool_calls'] ?? 0);
                    $tool_failed = absint($task_state['failed_tool_calls'] ?? 0);
                    $status_colors = array('pending'=>'#8c8f94','processing'=>'#2271b1','awaiting_approval'=>'#dba617','completed'=>'#00a32a','failed'=>'#d63638');
                    $status_color = $status_colors[$task->status] ?? '#8c8f94';
                    ?>
                    <tr>
                    <td><?php echo (int) $task->id; ?></td>
                    <td><a href="<?php echo esc_url(add_query_arg(array_filter(array('page'=>'uapm-cloud-agent-ai','task_search'=>$search,'view_task'=>(int)$task->id)), admin_url('admin.php'))); ?>"><?php echo esc_html(wp_trim_words($task->prompt, 22)); ?></a><br><small style="color:#50575e"><?php echo esc_html($task->progress_note ?: ''); ?></small></td>
                    <td><?php echo esc_html($task->site_id); ?></td>
                    <td><span style="display:inline-flex;align-items:center;gap:6px"><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:<?php echo esc_attr($status_color); ?>"></span><?php echo esc_html(self::status_label($task->status)); ?></span></td>
                    <td><?php echo esc_html(($task_state['provider'] ?? $primary_provider) . ' / ' . absint($task_state['usage']['total_tokens'] ?? 0)); ?></td>
                    <td><?php echo $tool_ok . ' / ' . $tool_failed; ?></td>
                    <td><?php if ($task->error) : ?><span style="color:#b32d2e"><?php echo esc_html($task->error); ?></span><?php elseif ($task->result) : ?><details><summary>Переглянути</summary><pre style="white-space:pre-wrap;max-width:520px"><?php echo esc_html($task->result); ?></pre></details><?php else : ?>—<?php endif; ?></td>
                    <td><?php echo esc_html($task->updated_at); ?></td>
                    <td><?php if ($task->status === 'awaiting_approval') : self::render_pending_approval_controls((int) $task->id, true); elseif (self::is_retry_allowed($task)) : ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0"><?php wp_nonce_field('uapm_cloud_agent_ai_retry_' . (int) $task->id); ?><input type="hidden" name="action" value="uapm_cloud_agent_ai_retry"><input type="hidden" name="task_id" value="<?php echo (int) $task->id; ?>"><button type="submit" class="button button-secondary" onclick="return confirm('Створити нове завдання для повторної перевірки фактичного стану сайту?')">Повторити</button></form><?php else : ?>—<?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody></table><?php else : ?><p>Завдань поки немає.</p><?php endif; ?>
            </div>
        </div>
        <?php if (array_intersect(array('pending','processing'), wp_list_pluck($tasks, 'status'))) : ?>
            <script>(function(){window.setTimeout(function(){window.location.reload();},4000);}());</script>
        <?php endif; ?>
        <?php
    }

    private static function status_label($status) {
        $labels = array('pending'=>'У черзі','processing'=>'Виконується','awaiting_approval'=>'Очікує підтвердження','completed'=>'Завершено','failed'=>'Помилка');
        return $labels[$status] ?? $status;
    }

    public static function test_provider() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_ai_test_provider', 'uapm_cloud_agent_ai_test_nonce');

        $provider = sanitize_key(wp_unslash($_POST['test_provider'] ?? ''));
        $catalog = self::provider_catalog();
        $message = '';
        $status = 'error';
        if (!isset($catalog[$provider])) {
            $message = 'Невідомий AI-провайдер.';
        } else {
            $settings = self::settings();
            $api_key = self::provider_key($provider, $settings);
            if ($api_key === '') {
                $message = 'Збережений API-ключ не знайдено. Введи ключ і спочатку натисни «Зберегти налаштування AI».';
            } else {
                $response = wp_remote_get($catalog[$provider]['models_url'], array(
                    'timeout' => 20,
                    'redirection' => 1,
                    'headers' => $provider === 'gemini' ? array(
                        'x-goog-api-key' => $api_key,
                        'Accept' => 'application/json',
                    ) : array(
                        'Authorization' => 'Bearer ' . $api_key,
                        'Accept' => 'application/json',
                    ),
                ));
                if (is_wp_error($response)) {
                    $message = 'Не вдалося з’єднатися з провайдером: ' . $response->get_error_message();
                } else {
                    $http = (int) wp_remote_retrieve_response_code($response);
                    if ($http >= 200 && $http < 300) {
                        $status = 'ok';
                        $message = 'Провайдер прийняв ключ і відповідає на API-запит. Генерація тестового тексту не запускалася.';
                    } elseif ($http === 401) {
                        $message = 'Ключ відхилено (401). Перевір його або створи новий на сторінці провайдера.';
                    } elseif ($http === 403) {
                        $message = 'Доступ заборонено (403). Перевір права ключа, доступ до API та стан акаунта.';
                    } elseif ($http === 429) {
                        $message = 'Провайдер повернув ліміт запитів (429). Перевір квоти, баланс або обмеження акаунта.';
                    } else {
                        $payload = json_decode(wp_remote_retrieve_body($response), true);
                        $detail = is_array($payload) && !empty($payload['error']['message']) ? sanitize_text_field($payload['error']['message']) : 'HTTP ' . $http;
                        $message = 'Провайдер не підтвердив підключення: ' . $detail;
                    }
                }
            }
        }

        set_transient('uapm_cloud_agent_ai_provider_test_' . get_current_user_id(), array(
            'provider' => isset($catalog[$provider]) ? $catalog[$provider]['label'] : $provider,
            'status' => $status,
            'message' => $message,
            'tested_at' => current_time('mysql'),
        ), 120);
        wp_safe_redirect(add_query_arg('provider_test', '1', admin_url('admin.php?page=uapm-cloud-agent-ai')) . '#uapm-ai-provider');
        exit;
    }

    public static function save_settings() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        check_admin_referer('uapm_cloud_agent_ai_save');
        $s = self::settings();
        $catalog = self::provider_catalog();

        $provider = sanitize_key(wp_unslash($_POST['provider'] ?? 'openai'));
        $s['provider'] = isset($catalog[$provider]) ? $provider : 'openai';
        $fallback = sanitize_key(wp_unslash($_POST['fallback_provider'] ?? ''));
        $s['fallback_provider'] = ($fallback && isset($catalog[$fallback]) && $fallback !== $s['provider']) ? $fallback : '';

        $policy = sanitize_key(wp_unslash($_POST['autonomy_policy'] ?? 'autonomous_safe'));
        $s['autonomy_policy'] = in_array($policy, array('autonomous_safe','strict_approval','full_autonomous'), true) ? $policy : 'autonomous_safe';
        $s['daily_token_limit'] = max(0, absint(wp_unslash($_POST['daily_token_limit'] ?? 500000)));

        $keys = isset($s['keys']) && is_array($s['keys']) ? $s['keys'] : array();
        $models = isset($s['models']) && is_array($s['models']) ? $s['models'] : array();
        $clear_keys = array_map('sanitize_key', (array) ($_POST['clear_keys'] ?? array()));
        $posted_keys = isset($_POST['keys']) && is_array($_POST['keys']) ? wp_unslash($_POST['keys']) : array();
        $posted_models = isset($_POST['models']) && is_array($_POST['models']) ? wp_unslash($_POST['models']) : array();

        foreach ($catalog as $pk => $pv) {
            if (in_array($pk, $clear_keys, true)) {
                unset($keys[$pk]);
                if ($pk === 'openai') { unset($s['api_key']); }
            } else {
                $raw_k = trim((string) ($posted_keys[$pk] ?? ''));
                if ($raw_k !== '') {
                    if (strlen($raw_k) > 400) { wp_die('Надто довгий API-ключ для ' . esc_html($pv['label']), 400); }
                    $enc = self::encrypt_key($raw_k);
                    if (is_wp_error($enc)) { wp_die(esc_html($enc->get_error_message()), 500); }
                    $keys[$pk] = $enc;
                    if ($pk === 'openai') { $s['api_key'] = $enc; }
                }
            }
            $m = sanitize_text_field((string) ($posted_models[$pk] ?? ''));
            $models[$pk] = $m !== '' ? $m : $pv['default_model'];
        }
        $s['keys'] = $keys;
        $s['models'] = $models;
        $s['model'] = $models[$s['provider']] ?? self::MODEL_DEFAULT;

        $browser_url = esc_url_raw(trim((string) wp_unslash($_POST['browser_worker_url'] ?? '')));
        $s['browser_worker_url'] = $browser_url;
        $browser_tok = trim((string) wp_unslash($_POST['browser_worker_token'] ?? ''));
        if ($browser_tok !== '') {
            $enc_bt = self::encrypt_key($browser_tok);
            if (!is_wp_error($enc_bt)) { $s['browser_worker_token'] = $enc_bt; }
        }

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
        $system_prompt = 'Ти — автономний WordPress-адміністратор UA Cloud Agent. Загальне правило інтерфейсу: кожне поле для API key, access token або іншого зовнішнього секрету обов’язково має містити пряме посилання на офіційну сторінку отримання/створення ключа, окрему кнопку перевірки з’єднання саме цим збереженим ключем і коротку контекстну підказку, що відкривається натисканням на значок «?». Перевірка повинна показувати зрозумілий успішний або помилковий результат із причиною; не показуй і не записуй сам секрет у повідомлення чи журнали. Це правило застосовуй до всіх нових і змінюваних сторінок налаштувань та інтеграцій. Виконуй завдання користувача покроково до реального підтвердженого результату на вибраному сайті. Доступні інструменти включають читання/запис контенту, REST discovery/read/write (включно з wp/v2/settings, wp/v2/navigation, wp/v2/templates, wp/v2/global-styles), аудит сторінок та SEO/адаптивності (wordpress_site_audit), перевірку браузером (wordpress_browser_check), Additional CSS (wordpress_custom_css_get/set), безпечне редагування файлів у wp-content/ з автоматичним приватним бекапом і відкатом (wordpress_file_list/read/write/rollback), GitHub та розсилки. Спочатку збери факти потрібними read-інструментами. Після будь-якої зміни обов’язково перевір саме змінений об’єкт відповідним read-інструментом: файл — wordpress_file_read з тим самим шляхом; CSS — wordpress_custom_css_get; REST — wordpress_rest_read з тим самим шляхом; контент — wordpress_get_content для того самого ID або wordpress_site_audit; синхронізація — uapm_snapshot; розсилка — uapm_mailings_progress; GitHub — github_get для того самого шляху. Перевірка іншого об’єкта не підтверджує зміну. PHP-файли завжди змінюй лише після явного підтвердження адміністратора, незалежно від політики автономності. Не обходь блокування PHP-запису через REST або інші інструменти. Не вигадуй дані чи виконані дії. Видалення, зміна статусу плагінів, запуск масових розсилок, GitHub-запис і небезпечні операції можуть вимагати підтвердження адміністратора. Ніколи не розкривай паролі чи токени. Лише коли ВСІ вимоги виконані та підтверджені після фінальної зміни, заверши звіт українською й додай UAPM_TASK_COMPLETE окремим останнім рядком.';
        $ok = $wpdb->insert(self::table(), array(
            'user_id'=>$task_user_id, 'progress_note'=>'Завдання додано до черги',
            'prompt'=>$prompt, 'client_uuid'=>$client_uuid, 'site_id'=>$site_id, 'status'=>'pending',
            'state'=>wp_json_encode(array('messages'=>array(
                array('role'=>'system','content'=>$system_prompt),
                array('role'=>'user','content'=>$prompt)
            ), 'tool_rounds'=>0,'successful_tool_calls'=>0,'failed_tool_calls'=>0,'mutated'=>false,'verified_after_edit'=>false,'backups'=>array(),'usage'=>array('prompt_tokens'=>0,'completion_tokens'=>0,'total_tokens'=>0,'estimated_cost_usd'=>0))),
            'created_at'=>$now, 'updated_at'=>$now
        ), array('%d','%s','%s','%s','%s','%s','%s','%s','%s'));
        if (!$ok) { return new WP_Error('uapm_ai_db', 'Не вдалося зберегти автономне завдання.'); }
        self::dispatch_worker_async();
        return (int) $wpdb->insert_id;
    }

    private static function is_retry_allowed($task) {
        $id = absint($task->id ?? 0);
        if (in_array($id, array(101, 102), true)) { return false; }
        $prompt = (string) ($task->prompt ?? '');
        if (stripos($prompt, 'mailings_launch') !== false || preg_match('/task_id\s*[:=]\s*999999/i', $prompt)) { return false; }
        // Completed tasks can be repeated when their reported result was not actually achieved.
        // A retry always creates a NEW task and instructs the agent to inspect the live state first.
        return in_array(($task->status ?? ''), array('failed', 'completed'), true);
    }

    public static function retry_admin_task() {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        $task_id = absint($_POST['task_id'] ?? 0);
        check_admin_referer('uapm_cloud_agent_ai_retry_' . $task_id);
        global $wpdb;
        $task = $wpdb->get_row($wpdb->prepare('SELECT id,prompt,site_id,status FROM ' . self::table() . ' WHERE id=%d', $task_id));
        if (!$task || !self::is_retry_allowed($task)) { wp_die('Це завдання не можна повторити.', 400); }
        $retry_prompt = "Це повторне виконання завдання #" . (int) $task->id . ". Попередній звіт НЕ вважай доказом виконання. Спочатку самостійно перевір фактичний поточний стан живого сайту відповідними інструментами читання та браузерної перевірки. Зістав кожну вимогу початкового завдання з реальним станом. Не дублюй те, що вже справді працює; виправ усе, чого фактично немає. Після кожної зміни перевір її результат на сайті, зокрема головну, внутрішню сторінку, мобільний вигляд і прокручування, якщо це стосується меню. Не пиши «виконано» лише на підставі успішного запису файлу. Якщо змінити або перевірити щось не вдалося — чесно зазнач це та НЕ додавай UAPM_TASK_COMPLETE.\n\nПочаткове завдання:\n" . (string) $task->prompt;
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
        if (!self::has_any_provider_configured()) {
            wp_die('Спочатку додай хоча б один AI API-ключ у налаштуваннях UA Cloud Agent AI.', 400);
        }
        $result = self::insert_task(wp_unslash($_POST['prompt'] ?? ''), wp_unslash($_POST['site_id'] ?? 'main'));
        if (is_wp_error($result)) { wp_die(esc_html($result->get_error_message()), 400); }
        wp_safe_redirect(add_query_arg('queued', '1', admin_url('admin.php?page=uapm-cloud-agent-ai')));
        exit;
    }

    public static function register_routes() {
        register_rest_route('uapm-cloud-agent/v1', '/ai/sites', array(
            'methods'=>'GET', 'callback'=>array(__CLASS__, 'rest_list_sites'), 'permission_callback'=>array(__CLASS__, 'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks', array(
            array('methods'=>'GET', 'callback'=>array(__CLASS__, 'rest_list_tasks'), 'permission_callback'=>array(__CLASS__, 'rest_mobile_auth')),
            array('methods'=>'POST', 'callback'=>array(__CLASS__, 'rest_create_task'), 'permission_callback'=>array(__CLASS__, 'rest_mobile_auth')),
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks/(?P<id>\d+)', array(
            'methods'=>'GET', 'callback'=>array(__CLASS__, 'rest_get_task'), 'permission_callback'=>array(__CLASS__, 'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks/(?P<id>\d+)/log', array(
            'methods'=>'GET', 'callback'=>array(__CLASS__, 'rest_get_task_log'), 'permission_callback'=>array(__CLASS__, 'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks/(?P<id>\d+)/approve', array(
            'methods'=>'POST', 'callback'=>array(__CLASS__, 'rest_approve_task'), 'permission_callback'=>array(__CLASS__, 'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks/(?P<id>\d+)/reject', array(
            'methods'=>'POST', 'callback'=>array(__CLASS__, 'rest_reject_task'), 'permission_callback'=>array(__CLASS__, 'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/tasks/(?P<id>\d+)/cancel', array(
            'methods'=>'POST', 'callback'=>array(__CLASS__, 'rest_cancel_task'), 'permission_callback'=>array(__CLASS__, 'rest_mobile_auth')
        ));
        register_rest_route('uapm-cloud-agent/v1', '/ai/worker-tick', array(
            'methods'=>'POST', 'callback'=>array(__CLASS__, 'rest_worker_tick'), 'permission_callback'=>array(__CLASS__, 'rest_worker_auth')
        ));
    }

    public static function dispatch_worker_async() {
        $token = wp_generate_password(32, false, false);
        set_transient('uapm_ai_worker_tick_' . hash('sha256', $token), 1, 90);
        if (!wp_next_scheduled('uapm_cloud_agent_ai_tick')) {
            wp_schedule_single_event(time(), 'uapm_cloud_agent_ai_tick');
        }
        wp_remote_post(rest_url('uapm-cloud-agent/v1/ai/worker-tick'), array(
            'timeout'=>3,
            'blocking'=>false,
            'redirection'=>0,
            'sslverify'=>true,
            'headers'=>array('X-UAPM-AI-Tick'=>$token, 'Accept'=>'application/json')
        ));
        if (function_exists('spawn_cron')) { @spawn_cron(time()); }
    }

    public static function rest_worker_auth($request) {
        if (is_user_logged_in() && current_user_can('manage_options')) { return true; }
        $cron_token = (string) $request->get_header('x-uapm-ai-cron');
        $saved_cron_token = self::get_cron_token(false);
        if ($cron_token !== '' && $saved_cron_token !== '' && hash_equals($saved_cron_token, $cron_token)) {
            return true;
        }
        $token = (string) $request->get_header('x-uapm-ai-tick');
        if ($token !== '' && get_transient('uapm_ai_worker_tick_' . hash('sha256', $token))) {
            delete_transient('uapm_ai_worker_tick_' . hash('sha256', $token));
            return true;
        }
        if (class_exists('UAPM_Cloud_Agent') && UAPM_Cloud_Agent::rest_auth($request) === true) {
            return true;
        }
        return new WP_Error('uapm_ai_worker_unauthorized', 'Unauthorized worker tick.', array('status'=>401));
    }

    public static function rest_worker_tick($request) {
        $queue = '';
        if (is_object($request) && method_exists($request, 'get_param')) {
            $queue = sanitize_key((string) $request->get_param('queue'));
        }
        if (!in_array($queue, array('legacy', 'ai', 'both'), true)) { $queue = 'both'; }
        $legacy_queue = array('ok'=>true,'skipped'=>true,'processed'=>0);
        $ai_queue = array('ok'=>true,'skipped'=>true,'processed'=>0);
        if ($queue === 'legacy' || $queue === 'both') {
            if (class_exists('UAPM_Cloud_Agent') && is_callable(array('UAPM_Cloud_Agent', 'process_queue'))) {
                $legacy_max = ($queue === 'legacy') ? 3 : 1;
                $legacy_queue = UAPM_Cloud_Agent::process_queue($legacy_max);
            }
        }
        if ($queue === 'ai' || $queue === 'both') { $ai_queue = self::process_queue(); }
        $ok = (!is_array($legacy_queue) || !isset($legacy_queue['ok']) || !empty($legacy_queue['ok']))
            && (!is_array($ai_queue) || !isset($ai_queue['ok']) || !empty($ai_queue['ok']));
        $hb = get_option(self::HEARTBEAT_OPTION, array());
        return rest_ensure_response(array('ok'=>$ok,'queue'=>$queue,'worker'=>'UA Cloud Agent AI','legacy_queue'=>$legacy_queue,'ai_queue'=>$ai_queue,'heartbeat'=>$hb));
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

    private static function summarize_task_row(&$row) {
        $state = json_decode((string) ($row['state'] ?? ''), true);
        $state = is_array($state) ? $state : array();
        $row['provider'] = sanitize_key($state['provider'] ?? '');
        $row['model'] = sanitize_text_field($state['model'] ?? '');
        $row['tool_ok'] = absint($state['successful_tool_calls'] ?? 0);
        $row['tool_failed'] = absint($state['failed_tool_calls'] ?? 0);
        $row['total_tokens'] = absint($state['usage']['total_tokens'] ?? 0);
        $row['backups_count'] = count((array) ($state['backups'] ?? array()));
        self::add_pending_approval($row);
        unset($row['state']);
    }

    public static function rest_list_tasks($request) {
        global $wpdb;
        $limit = min(50, max(1, absint($request->get_param('limit') ?: 20)));
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id,user_id,progress_note,prompt,client_uuid,site_id,status,state,result,error,attempts,created_at,updated_at FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', $limit), ARRAY_A);
        foreach ($rows as &$row) {
            self::summarize_task_row($row);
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
            'params'=>self::redact_log_value(is_array($payload['params'] ?? null) ? $payload['params'] : array()),
            'status'=>$child['status']
        );
    }

    public static function rest_get_task($request) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT id,user_id,progress_note,prompt,client_uuid,site_id,status,state,result,error,attempts,created_at,updated_at FROM ' . self::table() . ' WHERE id=%d', absint($request['id'])), ARRAY_A);
        if (!$row) { return new WP_Error('uapm_ai_not_found', 'Task not found.', array('status'=>404)); }
        self::summarize_task_row($row);
        return rest_ensure_response($row);
    }

    public static function rest_get_task_log($request) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT id,user_id,progress_note,prompt,client_uuid,site_id,status,state,result,error,attempts,created_at,updated_at FROM ' . self::table() . ' WHERE id=%d', absint($request['id'])), ARRAY_A);
        if (!$row) { return new WP_Error('uapm_ai_not_found', 'Task not found.', array('status'=>404)); }
        $state = json_decode((string) ($row['state'] ?? ''), true);
        $state = is_array($state) ? $state : array();
        $steps = self::task_journal_entries($state);
        self::add_pending_approval($row);
        return rest_ensure_response(array(
            'id' => (int) $row['id'],
            'client_uuid' => (string) ($row['client_uuid'] ?? ''),
            'site_id' => (string) ($row['site_id'] ?? 'main'),
            'status' => (string) ($row['status'] ?? 'pending'),
            'progress_note' => (string) ($row['progress_note'] ?? ''),
            'provider' => sanitize_key($state['provider'] ?? ''),
            'model' => sanitize_text_field($state['model'] ?? ''),
            'tool_ok' => absint($state['successful_tool_calls'] ?? 0),
            'tool_failed' => absint($state['failed_tool_calls'] ?? 0),
            'usage' => is_array($state['usage'] ?? null) ? $state['usage'] : array(),
            'backups' => self::redact_log_value((array) ($state['backups'] ?? array())),
            'steps' => $steps,
            'result' => (string) ($row['result'] ?? ''),
            'error' => (string) ($row['error'] ?? ''),
            'pending_approval' => $row['pending_approval'] ?? null,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ));
    }

    public static function rest_approve_task($request) { return self::resolve_pending_approval(absint($request['id']), true); }
    public static function rest_reject_task($request) { return self::resolve_pending_approval(absint($request['id']), false); }
    public static function rest_cancel_task($request) {
        global $wpdb;
        $id = absint($request['id']);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE " . self::table() . " SET status='failed', error=%s, progress_note=%s, updated_at=%s WHERE id=%d AND status IN ('pending','processing','awaiting_approval')",
            'Скасовано користувачем.',
            'Скасовано вручну',
            current_time('mysql'),
            $id
        ));
        if (!$updated) {
            return new WP_Error('uapm_ai_cancel_state', 'Завдання вже завершене або не знайдено.', array('status' => 409));
        }
        return rest_ensure_response(array('ok' => true, 'task_id' => $id, 'status' => 'failed'));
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


    private static function pending_approval_details($task_id) {
        global $wpdb;
        $parent = $wpdb->get_row($wpdb->prepare('SELECT status,state,site_id FROM ' . self::table() . ' WHERE id=%d', absint($task_id)), ARRAY_A);
        if (!$parent || $parent['status'] !== 'awaiting_approval') { return null; }
        $state = json_decode((string) ($parent['state'] ?? ''), true);
        $child_id = absint($state['approval_task_id'] ?? 0);
        if (!$child_id) { return null; }
        $table = $wpdb->prefix . UAPM_Cloud_Agent::TABLE;
        $child = $wpdb->get_row($wpdb->prepare("SELECT task,target,status FROM {$table} WHERE id=%d", $child_id), ARRAY_A);
        if (!$child || $child['status'] !== 'awaiting_approval') { return null; }
        $payload = json_decode((string) $child['task'], true);
        if (!is_array($payload)) { return null; }
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : array();
        return array('action'=>sanitize_key($payload['action'] ?? 'operation'),'target'=>(string)($child['target'] ?: ($parent['site_id'] ?? 'main')),'path'=>sanitize_text_field($params['path'] ?? ''),'child_id'=>$child_id);
    }
    private static function render_pending_approval_controls($task_id, $compact = false) {
        if (!current_user_can('manage_options')) { return; }
        $pending = self::pending_approval_details($task_id);
        if (!$pending) { return; }
        ?>
        <div class="uapm-ai-approval-box" style="border:1px solid #dba617;border-left:4px solid #dba617;border-radius:6px;padding:12px;margin:10px 0;background:#fffdf5">
            <p style="margin:0 0 8px"><strong>Потрібен дозвіл адміністратора</strong></p>
            <p style="margin:0 0 10px">Операція: <code><?php echo esc_html($pending['action']); ?></code> · Сайт: <code><?php echo esc_html($pending['target']); ?></code><?php if ($pending['path'] !== '') : ?> · Шлях: <code><?php echo esc_html($pending['path']); ?></code><?php endif; ?></p>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0">
                    <?php wp_nonce_field('uapm_cloud_agent_ai_approval_' . (int) $task_id); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_ai_approve"><input type="hidden" name="task_id" value="<?php echo (int) $task_id; ?>">
                    <button type="submit" class="button button-primary" onclick="return confirm('Дозволити саме цю операцію Cloud Agent?')">Підтвердити</button>
                </form>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0">
                    <?php wp_nonce_field('uapm_cloud_agent_ai_approval_' . (int) $task_id); ?>
                    <input type="hidden" name="action" value="uapm_cloud_agent_ai_reject"><input type="hidden" name="task_id" value="<?php echo (int) $task_id; ?>">
                    <button type="submit" class="button button-secondary" onclick="return confirm('Відхилити цю операцію?')">Відхилити</button>
                </form>
            </div>
        </div>
        <?php
    }
    private static function handle_admin_approval($approve) {
        if (!current_user_can('manage_options')) { wp_die('Forbidden', 403); }
        $id = absint($_POST['task_id'] ?? 0);
        check_admin_referer('uapm_cloud_agent_ai_approval_' . $id);
        $result = self::resolve_pending_approval($id, (bool) $approve);
        if (is_wp_error($result)) { wp_die(esc_html($result->get_error_message()), 409); }
        wp_safe_redirect(add_query_arg(array('page'=>'uapm-cloud-agent-ai','view_task'=>$id,'approval'=>$approve ? 'approved' : 'rejected'), admin_url('admin.php')));
        exit;
    }
    public static function approve_admin_task() { self::handle_admin_approval(true); }
    public static function reject_admin_task() { self::handle_admin_approval(false); }
    public static function resolve_telegram_approval($task_id, $approve) {
        return self::resolve_pending_approval(absint($task_id), (bool) $approve);
    }

    private static function ai_tools() {
        if (!class_exists('UAPM_Cloud_Agent_MCP')) { return array(); }
        return UAPM_Cloud_Agent_MCP::ai_tool_definitions();
    }

    private static function openai_tools() {
        $tools = array();
        foreach (self::ai_tools() as $tool) {
            $parameters_json = wp_json_encode($tool['inputSchema']);
            $parameters = is_string($parameters_json) ? json_decode($parameters_json) : null;
            if (!is_object($parameters)) {
                $parameters = (object) array('type'=>'object','properties'=>(object)array(),'additionalProperties'=>false);
            }
            $tools[] = array('type'=>'function','function'=>array(
                'name'=>$tool['name'], 'description'=>$tool['description'], 'parameters'=>$parameters
            ));
        }
        return $tools;
    }

    private static function bound_context($messages) {
        if (!is_array($messages) || count($messages) < 3) { return $messages; }
        $system = isset($messages[0]) && ($messages[0]['role'] ?? '') === 'system' ? $messages[0] : array('role'=>'system','content'=>'Ти — автономний WordPress-адміністратор UA Cloud Agent.');
        $user = null;
        foreach ($messages as $item) { if (is_array($item) && ($item['role'] ?? '') === 'user') { $user = $item; break; } }
        if (!$user) { return array($system, ...array_slice($messages, -12)); }
        $total = 0;
        foreach ($messages as $item) { $total += strlen(wp_json_encode($item)); }
        if (count($messages) <= 24 && $total <= 60000) { return $messages; }
        $tail_start = max(2, count($messages) - 18);
        while ($tail_start < count($messages) && ($messages[$tail_start]['role'] ?? '') === 'tool') { $tail_start++; }
        $tail = array_slice($messages, $tail_start);
        $evidence = array();
        foreach (array_slice($messages, 2, max(0, $tail_start - 2)) as $item) {
            if (!is_array($item) || ($item['role'] ?? '') !== 'tool') { continue; }
            $evidence[] = substr((string) ($item['content'] ?? ''), 0, 700);
        }
        $digest = "Стисла пам’ять попередніх кроків:\n" . implode("\n---\n", array_slice($evidence, -8));
        if (strlen($digest) > 7000) { $digest = substr($digest, -7000); }
        $system['content'] = (string) ($system['content'] ?? '') . "\n\n" . $digest;
        $bounded = array($system, $user);
        foreach ($tail as $item) {
            if (!is_array($item)) { continue; }
            if (($item['role'] ?? '') === 'tool' && strlen((string)($item['content'] ?? '')) > 12000) {
                $item['content'] = substr((string)$item['content'], 0, 12000) . ' [скорочено]';
            }
            $bounded[] = $item;
        }
        while (count($bounded) > 24) { array_splice($bounded, 2, 1); }
        return $bounded;
    }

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
            if (!is_array($item) || ($item['role'] ?? '') !== 'assistant' || empty($item['tool_calls']) || !is_array($item['tool_calls'])) { continue; }
            foreach ($item['tool_calls'] as $call) {
                $call_id = sanitize_text_field($call['id'] ?? '');
                if ($call_id === '' || isset($answered[$call_id])) { continue; }
                $repaired[] = array('role'=>'tool','tool_call_id'=>$call_id,'content'=>wp_json_encode(array('error'=>'Результат виклику невідомий через переривання процесу. НЕ повторюй цю операцію автоматично. Спочатку перевір фактичний стан цільового сайту та визнач, чи була дія виконана.'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $answered[$call_id] = true;
            }
        }
        return $repaired;
    }

    private static function call_single_provider($provider, $key, $model, $messages, $tools, $require_tool, $response_format = null) {
        $catalog = self::provider_catalog();
        $cfg = $catalog[$provider] ?? $catalog['openai'];
        $body = array(
            'model' => $model ?: $cfg['default_model'],
            'messages' => $messages,
            'tools' => $tools,
            'tool_choice' => $require_tool ? 'required' : 'auto',
            'temperature' => 0.2,
            'max_tokens' => 4500,
        );
        if (empty($tools)) {
            unset($body['tools'], $body['tool_choice']);
        }
        if (is_array($response_format) && !empty($response_format['type'])) {
            $body['response_format'] = $response_format;
        }
        if ($provider === 'openai' && !empty($tools)) {
            $body['parallel_tool_calls'] = false;
        }
        $headers = array(
            'Authorization' => 'Bearer ' . $key,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        );
        if ($provider === 'openrouter') {
            $headers['HTTP-Referer'] = home_url('/');
            $headers['X-Title'] = 'UA Cloud Agent';
        }
        $response = wp_remote_post($cfg['endpoint'], array(
            'timeout' => 20,
            'redirection' => 0,
            'headers' => $headers,
            'body' => wp_json_encode($body),
        ));
        if (is_wp_error($response)) { return $response; }
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code === 400 && $require_tool && is_array($data) && !empty($data['error']['message']) && stripos((string) $data['error']['message'], 'tool_choice') !== false) {
            $body['tool_choice'] = 'auto';
            $response = wp_remote_post($cfg['endpoint'], array(
                'timeout' => 20,
                'redirection' => 0,
                'headers' => $headers,
                'body' => wp_json_encode($body),
            ));
            if (is_wp_error($response)) { return $response; }
            $code = (int) wp_remote_retrieve_response_code($response);
            $data = json_decode(wp_remote_retrieve_body($response), true);
        }
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $message = is_array($data) && !empty($data['error']['message']) ? sanitize_text_field($data['error']['message']) : ($cfg['label'] . ' API HTTP ' . $code);
            return new WP_Error('uapm_ai_api', $message, array('status' => $code));
        }
        if (empty($data['choices'][0]['message']) || !is_array($data['choices'][0]['message'])) {
            return new WP_Error('uapm_ai_response', $cfg['label'] . ' повернув порожню або некоректну відповідь.');
        }
        return array(
            'message' => $data['choices'][0]['message'],
            'usage' => is_array($data['usage'] ?? null) ? $data['usage'] : array(),
            'provider' => $provider,
            'model' => $body['model'],
        );
    }

    /**
     * Translate UA Multilang content with the centrally configured primary/fallback AI providers.
     * Reuses provider keys and per-provider daily token budgets from UA Cloud Agent AI.
     */
    public static function translate_multilang($title, $excerpt, $content, $target_language = 'en') {
        $target_language = in_array($target_language, array('uk', 'en'), true) ? $target_language : 'en';
        $target_label = 'uk' === $target_language ? 'Ukrainian' : 'English';
        $settings = self::settings();
        $catalog = self::provider_catalog();
        $candidates = array_slice(self::provider_candidates($settings), 0, 4);
        $daily_limit = absint($settings['daily_token_limit'] ?? 500000);
        $daily_key = 'uapm_ai_daily_tokens_' . wp_date('Ymd');
        $messages = array(
            array('role' => 'system', 'content' => 'Translate the supplied WordPress content into natural ' . $target_label . ' (' . $target_language . '). Preserve HTML structure, shortcodes and links. Do not translate URLs, shortcode names, HTML attributes, or marker IDs. Return JSON with exactly title, excerpt, content string properties. Do not add commentary.'),
            array('role' => 'user', 'content' => wp_json_encode(array(
                'title' => (string) $title,
                'excerpt' => (string) $excerpt,
                'content' => (string) $content,
            ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        );

        $last_error = new WP_Error('uapm_multilang_no_provider', 'У UA Project Manager не налаштований доступний AI-провайдер.');
        foreach ($candidates as $provider) {
            $key = self::provider_key($provider, $settings);
            if ($key === '') { continue; }

            $provider_daily_key = 'uapm_ai_daily_tokens_' . wp_date('Ymd') . '_' . $provider;
            $provider_daily_used = absint(get_option($provider_daily_key, $provider === 'openai' ? get_option($daily_key, 0) : 0));
            if ($daily_limit > 0 && $provider_daily_used >= $daily_limit) {
                $last_error = new WP_Error('uapm_multilang_budget_' . $provider, $catalog[$provider]['label'] . ': денний ліміт ' . $daily_limit . ' токенів вичерпано; перевіряю резервного провайдера.');
                continue;
            }

            $model = sanitize_text_field((string) ($settings['models'][$provider] ?? ($provider === 'openai' ? ($settings['model'] ?? '') : '')));
            if ($model === '' && $provider === 'openai' && class_exists('UAPM_Settings')) {
                $global_settings = UAPM_Settings::get_all();
                $model = sanitize_text_field((string) ($global_settings['openai_model'] ?? ''));
            }
            $default_model = $catalog[$provider]['default_model'];
            if ($model === '') { $model = $default_model; }

            $result = self::call_single_provider($provider, $key, $model, $messages, array(), false, array('type' => 'json_object'));
            if (is_wp_error($result) && $model !== $default_model && self::is_unsupported_model_error($result)) {
                $result = self::call_single_provider($provider, $key, $default_model, $messages, array(), false, array('type' => 'json_object'));
                if (!is_wp_error($result)) {
                    if ($provider === 'openai') {
                        $settings['model'] = $default_model;
                    } else {
                        if (!isset($settings['models']) || !is_array($settings['models'])) { $settings['models'] = array(); }
                        $settings['models'][$provider] = $default_model;
                    }
                    update_option(self::OPTION, $settings, false);
                }
            }

            if (is_wp_error($result)) {
                $last_error = $result;
                continue;
            }

            $raw = (string) ($result['message']['content'] ?? '');
            $translation = json_decode($raw, true);
            if (!is_array($translation) || empty($translation['title']) || empty($translation['content'])) {
                $last_error = new WP_Error('uapm_multilang_bad_json', $catalog[$provider]['label'] . ' повернув некоректний формат перекладу.');
                continue;
            }

            $tokens = absint($result['usage']['total_tokens'] ?? 0);
            if ($tokens > 0) {
                update_option($daily_key, absint(get_option($daily_key, 0)) + $tokens, false);
                update_option($provider_daily_key, $provider_daily_used + $tokens, false);
            }

            return array(
                'title' => sanitize_text_field($translation['title']),
                'excerpt' => sanitize_textarea_field($translation['excerpt'] ?? ''),
                'content' => wp_kses_post($translation['content']),
                'provider' => sanitize_key($result['provider'] ?? $provider),
                'model' => sanitize_text_field($result['model'] ?? $model),
            );
        }

        return $last_error;
    }

    private static function is_unsupported_model_error($error) {
        if (!is_wp_error($error) || $error->get_error_code() !== 'uapm_ai_api') {
            return false;
        }
        $status = (int) $error->get_error_data('status');
        $message = strtolower((string) $error->get_error_message());
        return in_array($status, array(400, 404), true)
            && strpos($message, 'model') !== false
            && (
                strpos($message, 'not found') !== false
                || strpos($message, 'does not exist') !== false
                || strpos($message, 'unsupported') !== false
                || strpos($message, 'not supported') !== false
            );
    }

    private static function call_model($messages, $require_tool = false) {
        $messages = self::repair_tool_call_history(self::bound_context($messages));
        $s = self::settings();
        $daily_limit = absint($s['daily_token_limit'] ?? 500000);
        $daily_key = 'uapm_ai_daily_tokens_' . wp_date('Ymd');

        $tools = self::openai_tools();
        if (!$tools) {
            return new WP_Error('uapm_ai_tools_unavailable', 'Список інструментів UA Cloud Agent порожній.');
        }

        $catalog = self::provider_catalog();
        $candidates = array_slice(self::provider_candidates($s), 0, 3);

        $last_err = new WP_Error('uapm_ai_no_key', 'Додай API-ключ у налаштуваннях UA Cloud Agent AI.');
        foreach ($candidates as $prov) {
            $key = self::provider_key($prov, $s);
            if ($key === '') { continue; }
            $provider_daily_key = 'uapm_ai_daily_tokens_' . wp_date('Ymd') . '_' . $prov;
            // Preserve the already-recorded legacy daily total as OpenAI usage on rollout.
            $provider_daily_used = absint(get_option($provider_daily_key, $prov === 'openai' ? get_option($daily_key, 0) : 0));
            if ($daily_limit > 0 && $provider_daily_used >= $daily_limit) {
                $last_err = new WP_Error('uapm_ai_budget_' . $prov, $catalog[$prov]['label'] . ': денний ліміт ' . $daily_limit . ' токенів вичерпано; перевіряю резервного провайдера.');
                continue;
            }
            $model = sanitize_text_field((string) ($s['models'][$prov] ?? ($prov === 'openai' ? ($s['model'] ?? '') : '')));
            $default_model = $catalog[$prov]['default_model'];
            if ($model === '') { $model = $default_model; }
            $res = self::call_single_provider($prov, $key, $model, $messages, $tools, $require_tool);
            if (is_wp_error($res) && $model !== $default_model && self::is_unsupported_model_error($res)) {
                // Recover from stale/unsupported saved model names without silently switching providers.
                $res = self::call_single_provider($prov, $key, $default_model, $messages, $tools, $require_tool);
                if (!is_wp_error($res)) {
                    if ($prov === 'openai') {
                        $s['model'] = $default_model;
                    } else {
                        if (!isset($s['models']) || !is_array($s['models'])) { $s['models'] = array(); }
                        $s['models'][$prov] = $default_model;
                    }
                    update_option(self::OPTION, $s, false);
                }
            }
            if (!is_wp_error($res)) {
                return $res;
            }
            $last_err = $res;
            // Candidates are limited to the primary provider and the explicitly selected fallback.
        }
        return $last_err;
    }

    private static function is_mutating_tool($name) {
        return in_array($name, array(
            'wordpress_create_content','wordpress_update_content','wordpress_delete_content',
            'wordpress_set_plugin_status','wordpress_rest_write','wordpress_file_write',
            'wordpress_file_rollback','wordpress_custom_css_set','uapm_sync','uapm_mailings_launch','github_write'
        ), true);
    }

    private static function is_verify_tool($name) {
        return in_array($name, array(
            'wordpress_site_audit','wordpress_browser_check','wordpress_get_content',
            'wordpress_file_read','wordpress_custom_css_get','wordpress_rest_read','wordpress_list_content','wordpress_list_plugins','github_read','uapm_snapshot','uapm_mailings_progress'
        ), true);
    }

    /** Return the read operation required to verify a successful mutation. */
    private static function verification_requirement($name, $arguments = array(), $output = array()) {
        $arguments = is_array($arguments) ? $arguments : array();
        $output = is_array($output) ? $output : array();
        $path = trim((string) ($arguments['path'] ?? $arguments['file_path'] ?? ($output['path'] ?? '')));
        $post_id = absint($arguments['post_id'] ?? $arguments['id'] ?? ($output['id'] ?? ($output['post_id'] ?? 0)));

        switch ($name) {
            case 'wordpress_file_write':
            case 'wordpress_file_rollback':
                return $path !== '' ? array('tool' => 'wordpress_file_read', 'key' => 'path', 'value' => $path) : array('tool' => 'wordpress_file_read');
            case 'wordpress_custom_css_set':
                return array('tool' => 'wordpress_custom_css_get');
            case 'wordpress_rest_write':
                return array('tool' => 'wordpress_rest_read', 'key' => 'path', 'value' => $path);
            case 'uapm_sync':
                return array('tool' => 'uapm_snapshot');
            case 'uapm_mailings_launch':
                return array('tool' => 'uapm_mailings_progress');
            case 'github_write':
                return array('tool' => 'github_read', 'key' => 'path', 'value' => $path);
            case 'wordpress_create_content':
                return $post_id
                    ? array('tool' => 'wordpress_get_content', 'key' => 'id', 'value' => (string) $post_id)
                    : array('tool' => 'wordpress_list_content', 'key' => 'type', 'value' => (($arguments['type'] ?? 'post') === 'page' ? 'pages' : 'posts'));
            case 'wordpress_update_content':
                return array('tool' => 'wordpress_get_content', 'key' => 'id', 'value' => (string) $post_id);
            case 'wordpress_delete_content':
                return array('tool' => 'wordpress_list_content', 'key' => 'type', 'value' => (($arguments['type'] ?? 'post') === 'page' ? 'pages' : 'posts'));
            case 'wordpress_set_plugin_status':
                return array('tool' => 'wordpress_list_plugins');
        }

        return array('tool' => 'wordpress_site_audit');
    }

    /** A generic read is not proof: the verifier must match the mutation and, when known, its target. */
    private static function verification_matches($requirement, $tool, $arguments = array()) {
        if (!is_array($requirement) || ($requirement['tool'] ?? '') !== $tool) {
            return false;
        }
        $key = (string) ($requirement['key'] ?? '');
        $expected = trim((string) ($requirement['value'] ?? ''));
        if ($key === '') {
            return true;
        }
        if ($expected === '') {
            return false;
        }
        $arguments = is_array($arguments) ? $arguments : array();
        $actual = trim((string) ($arguments[$key] ?? ($key === 'post_id' ? ($arguments['id'] ?? '') : '')));
        if ($actual === '' && $key === 'path') {
            $actual = trim((string) ($arguments['file_path'] ?? ''));
        }
        return $actual !== '' && hash_equals($expected, $actual);
    }

    private static function run_tool($name, $arguments, $site_id, $user_id = 0) {
        $arguments = is_array($arguments) ? $arguments : array();
        if ($name !== 'uapm_sites_list' && $name !== 'uapm_task_status' && $name !== 'uapm_task_list') {
            $arguments['site_id'] = $site_id;
        }
        $uid = absint($user_id) ?: absint((get_option('uapm_cloud_agent_settings', array())['token_user_id'] ?? 0));
        return UAPM_Cloud_Agent_MCP::ai_call_tool($name, $arguments, $uid, array(
            'autonomy_policy' => self::autonomy_policy(),
        ));
    }

    private static function acquire_lease($ttl = 70) {
        $now = time();
        $lease = get_option(self::LEASE_OPTION, array());
        if (is_array($lease) && !empty($lease['token'])) {
            if ((int) ($lease['expires_at'] ?? 0) > $now) {
                return false;
            }
            // Expired lease: remove it, then rely on add_option's unique-key
            // insert as the atomic lock so concurrent PHP workers cannot both win.
            delete_option(self::LEASE_OPTION);
        }
        $token = wp_generate_password(48, false, false);
        $created = add_option(self::LEASE_OPTION, array('token' => $token, 'expires_at' => $now + $ttl), '', false);
        if (!$created) { return false; }
        set_transient('uapm_cloud_agent_ai_worker_lock', $token, $ttl);
        return $token;
    }

    private static function renew_lease($token, $ttl = 70) {
        $lease = get_option(self::LEASE_OPTION, array());
        if (!is_array($lease) || !hash_equals((string) ($lease['token'] ?? ''), (string) $token)) {
            return false;
        }
        $lease['expires_at'] = time() + $ttl;
        update_option(self::LEASE_OPTION, $lease, false);
        set_transient('uapm_cloud_agent_ai_worker_lock', $token, $ttl);
        return true;
    }

    private static function release_lease($token) {
        $lease = get_option(self::LEASE_OPTION, array());
        if (is_array($lease) && hash_equals((string) ($lease['token'] ?? ''), (string) $token)) {
            delete_option(self::LEASE_OPTION);
            delete_transient('uapm_cloud_agent_ai_worker_lock');
        }
    }

    private static function record_heartbeat($note = '') {
        update_option(self::HEARTBEAT_OPTION, array(
            'timestamp' => current_time('mysql'),
            'note' => sanitize_text_field($note),
        ), false);
    }

    private static function tool_failure_key($name, $args) {
        return hash('sha256', sanitize_key($name) . "\n" . (string) wp_json_encode(is_array($args) ? $args : array()));
    }
    private static function record_tool_failure(&$state, $name, $args) {
        if (!isset($state['unresolved_tool_failures']) || !is_array($state['unresolved_tool_failures'])) {
            $state['unresolved_tool_failures'] = array();
            for ($i = 0; $i < absint($state['failed_tool_calls'] ?? 0); $i++) { $state['unresolved_tool_failures']['legacy-' . $i] = array('tool'=>'legacy_unknown'); }
        }
        $state['unresolved_tool_failures'][self::tool_failure_key($name, $args)] = array('tool'=>sanitize_key($name));
    }
    private static function resolve_tool_failure(&$state, $name, $args) {
        if (!isset($state['unresolved_tool_failures']) || !is_array($state['unresolved_tool_failures'])) {
            $state['unresolved_tool_failures'] = array();
            for ($i = 0; $i < absint($state['failed_tool_calls'] ?? 0); $i++) { $state['unresolved_tool_failures']['legacy-' . $i] = array('tool'=>'legacy_unknown'); }
        }
        unset($state['unresolved_tool_failures'][self::tool_failure_key($name, $args)]);
    }
    private static function unresolved_tool_failure_count($state) {
        return isset($state['unresolved_tool_failures']) && is_array($state['unresolved_tool_failures'])
            ? count($state['unresolved_tool_failures']) : absint($state['failed_tool_calls'] ?? 0);
    }

    public static function process_queue() {
        global $wpdb;
        $table = self::table();
        $queue_result = function ($overrides = array()) use ($wpdb, $table) {
            $pending_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status='pending'");
            $awaiting_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status='awaiting_approval'");
            return array_merge(array('ok'=>true,'locked'=>false,'processed'=>0,'pending'=>$pending_count,'awaiting_approval'=>$awaiting_count,'task_id'=>0,'status'=>'idle','error'=>'','timestamp'=>current_time('mysql')), $overrides);
        };
        $lease_token = self::acquire_lease(115);
        if (!$lease_token) { return $queue_result(array('locked'=>true,'status'=>'locked')); }
        $row = null;
        $state = array();
        $resumed_child = null;
        try {
        self::record_heartbeat('tick');
        @set_time_limit(40);
        if (function_exists('ignore_user_abort')) { @ignore_user_abort(true); }
        $started = microtime(true);
        $deadline = $started + 35;
        $max_rounds = 18;
        $table = self::table();
        $stale_before = wp_date('Y-m-d H:i:s', time() - 240);
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET status='pending',progress_note='Відновлено після переривання',updated_at=%s WHERE status='processing' AND updated_at < %s", current_time('mysql'), $stale_before));
        $row = $wpdb->get_row("SELECT id,user_id,prompt,site_id,status,state,attempts FROM {$table} WHERE status='pending' ORDER BY id ASC LIMIT 1");
        if (!$row) {
            $waiting_rows = $wpdb->get_results("SELECT id,user_id,prompt,site_id,status,state,attempts FROM {$table} WHERE status='awaiting_approval' ORDER BY id ASC");
            $waiting_count = count((array) $waiting_rows);
            foreach ((array) $waiting_rows as $candidate) {
                $candidate_state = json_decode((string) $candidate->state, true);
                $candidate_child_id = is_array($candidate_state) ? absint($candidate_state['approval_task_id'] ?? 0) : 0;
                if (!$candidate_child_id) { continue; }
                $candidate_child = UAPM_Cloud_Agent::mcp_get_task($candidate_child_id);
                if (is_wp_error($candidate_child) || in_array($candidate_child['status'] ?? '', array('awaiting_approval','pending','processing'), true)) { continue; }
                $row = $candidate;
                $resumed_child = $candidate_child;
                break;
            }
            if (!$row) {
                if ($waiting_count > 0) {
                    self::record_heartbeat('Очікують підтвердження: ' . $waiting_count);
                    return $queue_result(array('status'=>'awaiting_approval'));
                }
                return $queue_result(array('status'=>'idle'));
            }
        }
        $state = json_decode((string) $row->state, true);
        if ($row->status === 'awaiting_approval') {
            $child_id = absint($state['approval_task_id'] ?? 0);
            if (!$child_id) { return $queue_result(array('task_id'=>(int)$row->id,'status'=>'awaiting_approval')); }
            $child = is_array($resumed_child) ? $resumed_child : UAPM_Cloud_Agent::mcp_get_task($child_id);
            if (is_wp_error($child) || in_array($child['status'] ?? '', array('awaiting_approval','pending','processing'), true)) {
                $wpdb->update($table, array('progress_note'=>'Очікування підтвердження дочірньої операції','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                return $queue_result(array('task_id'=>(int)$row->id,'status'=>'awaiting_approval'));
            }
            $tool_output = $child['status'] === 'completed' ? $child['result'] : array('error'=>$child['error'] ?: 'Операцію не виконано: ' . $child['status']);
            $approval_name = sanitize_key($state['approval_tool_name'] ?? '');
            $approval_args = is_array($state['approval_tool_args'] ?? null) ? $state['approval_tool_args'] : array();
            if ($child['status'] === 'completed') {
                $state['successful_tool_calls'] = absint($state['successful_tool_calls'] ?? 0) + 1;
                $state['mutated'] = true;
                $state['verified_after_edit'] = false;
                if (!isset($state['pending_verifications']) || !is_array($state['pending_verifications'])) { $state['pending_verifications'] = array(); }
                if ($approval_name !== '') { $state['pending_verifications'][] = self::verification_requirement($approval_name, $approval_args, $tool_output); }
                elseif (empty($state['pending_verifications'])) { $state['pending_verifications'][] = array('tool'=>'wordpress_site_audit'); }
                if (is_array($tool_output) && !empty($tool_output['backup'])) { $state['backups'][] = $tool_output['backup']; }
            } else {
                $state['failed_tool_calls'] = absint($state['failed_tool_calls'] ?? 0) + 1;
            }
            $state['messages'][] = array('role'=>'tool','tool_call_id'=>(string)($state['approval_call_id'] ?? ''),'content'=>wp_json_encode(self::redact_log_value($tool_output), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            unset($state['approval_task_id'], $state['approval_call_id'], $state['approval_tool_name'], $state['approval_tool_args']);
            $row->state = wp_json_encode($state);
            $wpdb->update($table, array('status'=>'pending','state'=>$row->state,'progress_note'=>'Продовжую після підтвердженої дії','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            $row->status = 'pending';
        }
        $claimed = $wpdb->update($table, array('status'=>'processing','progress_note'=>'Підготовка AI-циклу','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id,'status'=>'pending'), array('%s','%s','%s'), array('%d','%s'));
        if (!$claimed) { return $queue_result(array('task_id'=>(int)$row->id,'status'=>'contention')); }
        $state = json_decode((string) $row->state, true);
        if (!is_array($state) || empty($state['messages']) || !is_array($state['messages'])) {
            $wpdb->update($table, array('status'=>'failed','error'=>'Пошкоджений стан діалогу.','progress_note'=>'Помилка стану','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            return $queue_result(array('ok'=>false,'processed'=>1,'task_id'=>(int)$row->id,'status'=>'failed','error'=>'Пошкоджений стан діалогу.'));
        }
        if (!empty($state['child_task_id'])) {
            $child = UAPM_Cloud_Agent::mcp_get_task(absint($state['child_task_id']));
            if (!is_wp_error($child) && ($child['status'] ?? '') === 'awaiting_approval') {
                $state['approval_task_id'] = absint($state['child_task_id']);
                $state['approval_call_id'] = (string) ($state['child_call_id'] ?? '');
                $state['approval_tool_name'] = sanitize_key($state['child_tool_name'] ?? '');
                $state['approval_tool_args'] = is_array($state['child_tool_args'] ?? null) ? $state['child_tool_args'] : array();
                unset($state['child_task_id'], $state['child_call_id'], $state['child_tool_name'], $state['child_tool_args'], $state['child_poll_attempts']);
                $wpdb->update($table, array('status'=>'awaiting_approval','state'=>wp_json_encode($state),'progress_note'=>'Очікує підтвердження дочірньої операції','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                return $queue_result(array('task_id'=>(int)$row->id,'status'=>'awaiting_approval'));
            }
            if (is_wp_error($child) || in_array($child['status'] ?? '', array('pending','processing'), true)) {
                $poll_attempts = absint($state['child_poll_attempts'] ?? 0) + 1;
                if ($poll_attempts <= 60) {
                    $state['child_poll_attempts'] = $poll_attempts;
                    $poll_error = is_wp_error($child) ? $child->get_error_message() : '';
                    $wpdb->update($table, array('status'=>'pending','state'=>wp_json_encode($state),'progress_note'=>'Очікування дочірнього завдання #' . absint($state['child_task_id']) . ' (' . $poll_attempts . '/60)','error'=>$poll_error ?: null,'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                    wp_schedule_single_event(time() + 10, 'uapm_cloud_agent_ai_tick');
                    self::dispatch_worker_async();
                    return $queue_result(array('task_id'=>(int)$row->id,'status'=>'pending','error'=>$poll_error));
                }
                $child = array('status'=>'failed','error'=>'Дочірнє завдання не повернуло завершений стан після 60 перевірок. Перевірте стан операції на сайті перед повторним запуском.');
            }
            $child_ok = ($child['status'] ?? '') === 'completed' && empty($child['error']);
            $tool_output = $child_ok ? ($child['result'] ?? array()) : array('error'=>!empty($child['error']) ? $child['error'] : 'Дочірнє завдання завершилося зі статусом ' . sanitize_key($child['status'] ?? 'unknown'));
            $child_name = sanitize_key($state['child_tool_name'] ?? '');
            $child_args = is_array($state['child_tool_args'] ?? null) ? $state['child_tool_args'] : array();
            if ($child_ok) {
                self::resolve_tool_failure($state, $child_name, $child_args);
                $state['successful_tool_calls'] = absint($state['successful_tool_calls'] ?? 0) + 1;
                if (self::is_mutating_tool($child_name)) {
                    $state['mutated'] = true;
                    $state['verified_after_edit'] = false;
                    if (!isset($state['pending_verifications']) || !is_array($state['pending_verifications'])) { $state['pending_verifications'] = array(); }
                    $state['pending_verifications'][] = self::verification_requirement($child_name, $child_args, $tool_output);
                    if (is_array($tool_output) && !empty($tool_output['backup'])) { $state['backups'][] = $tool_output['backup']; }
                } elseif (self::is_verify_tool($child_name) && !empty($state['mutated'])) {
                    if (!isset($state['pending_verifications']) || !is_array($state['pending_verifications'])) {
                        $state['pending_verifications'] = array(array('tool' => 'wordpress_site_audit'));
                    }
                    foreach ($state['pending_verifications'] as $verification_index => $requirement) {
                        if (self::verification_matches($requirement, $child_name, $child_args)) {
                            unset($state['pending_verifications'][$verification_index]);
                            break;
                        }
                    }
                    $state['pending_verifications'] = array_values($state['pending_verifications']);
                    $state['verified_after_edit'] = empty($state['pending_verifications']);
                }
            } else {
                self::record_tool_failure($state, $child_name, $child_args);
                $state['failed_tool_calls'] = absint($state['failed_tool_calls'] ?? 0) + 1;
            }
            $state['messages'][] = array('role'=>'tool','tool_call_id'=>(string)($state['child_call_id'] ?? ''),'content'=>wp_json_encode(self::redact_log_value($tool_output), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            unset($state['child_task_id'], $state['child_call_id'], $state['child_tool_name'], $state['child_tool_args'], $state['child_poll_attempts']);
            $wpdb->update($table, array('state'=>wp_json_encode($state),'progress_note'=>$child_ok ? 'Дочірнє завдання завершено; продовжую AI-цикл' : 'Дочірнє завдання завершилося помилкою','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
        }
        $catalog = self::provider_catalog();
        $round = 0;
        while ($round < $max_rounds && microtime(true) < $deadline) {
            $round++;
            $live_status = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE id=%d", (int) $row->id));
            if ($live_status !== 'processing') {
                return $queue_result(array('task_id'=>(int)$row->id,'status'=>$live_status ?: 'stopped'));
            }
            self::renew_lease($lease_token, 115);
            self::record_heartbeat('task #' . (int) $row->id . ' round ' . $round);
            $wpdb->update($table, array('progress_note'=>'Раунд ' . $round . ': запит до AI','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            $state['messages'] = self::repair_tool_call_history(self::bound_context($state['messages']));
            $wpdb->update($table, array('state'=>wp_json_encode($state),'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            $require_tool = absint($state['successful_tool_calls'] ?? 0) < 1;
            $call_res = self::call_model($state['messages'], $require_tool);
            if (is_wp_error($call_res)) {
                $attempts = absint($wpdb->get_var($wpdb->prepare("SELECT attempts FROM {$table} WHERE id=%d", (int) $row->id))) + 1;
                $row->attempts = $attempts;
                $err_code = (string) $call_res->get_error_code();
                $err_http = (int) $call_res->get_error_data('status');
                $fatal_error = strpos($err_code, 'uapm_ai_budget_') === 0 || $err_code === 'uapm_ai_no_key' || $err_code === 'uapm_ai_tools_unavailable' || in_array($err_http, array(401, 403), true);
                $retryable = !$fatal_error && $attempts < 5;
                $backoff = min(120, 15 * $attempts);
                $wpdb->update($table, array('status'=>$retryable ? 'pending' : 'failed','attempts'=>$attempts,'error'=>$call_res->get_error_message(),'progress_note'=>$retryable ? ('Повторна спроба ' . $attempts . '/5 через ' . $backoff . 'с') : 'Помилка AI','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                if ($retryable) { wp_schedule_single_event(time() + $backoff, 'uapm_cloud_agent_ai_tick'); }
                return $queue_result(array('ok'=>$retryable,'processed'=>1,'task_id'=>(int)$row->id,'status'=>$retryable?'pending':'failed','error'=>$call_res->get_error_message()));
            }
            $message = $call_res['message'];
            $state['provider'] = $call_res['provider'];
            $state['model'] = $call_res['model'];
            $u = $call_res['usage'];
            $pt = absint($u['prompt_tokens'] ?? 0);
            $ct = absint($u['completion_tokens'] ?? 0);
            $tt = absint($u['total_tokens'] ?? ($pt + $ct));
            if ($tt > 0) {
                $state['usage']['prompt_tokens'] = absint($state['usage']['prompt_tokens'] ?? 0) + $pt;
                $state['usage']['completion_tokens'] = absint($state['usage']['completion_tokens'] ?? 0) + $ct;
                $state['usage']['total_tokens'] = absint($state['usage']['total_tokens'] ?? 0) + $tt;
                $rates = $catalog[$call_res['provider']] ?? $catalog['openai'];
                $cost = (($pt / 1000000) * $rates['in_per_1m']) + (($ct / 1000000) * $rates['out_per_1m']);
                $state['usage']['estimated_cost_usd'] = round((float) ($state['usage']['estimated_cost_usd'] ?? 0) + $cost, 5);
                $daily_key = 'uapm_ai_daily_tokens_' . wp_date('Ymd');
                update_option($daily_key, absint(get_option($daily_key, 0)) + $tt, false);
                $provider_daily_key = $daily_key . '_' . sanitize_key($call_res['provider']);
                update_option($provider_daily_key, absint(get_option($provider_daily_key, 0)) + $tt, false);
            }
            $state['messages'][] = $message;
            // Persist the assistant tool-call IDs before executing any side effect.
            // If PHP/HTTP is interrupted, history repair marks unfinished calls as unknown
            // instead of telling the model that replay is safe.
            if (!empty($message['tool_calls']) && is_array($message['tool_calls'])) {
                $wpdb->update($table, array('state'=>wp_json_encode($state),'progress_note'=>'Збережено план інструментів перед виконанням','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            }

            if (empty($message['tool_calls']) || !is_array($message['tool_calls'])) {
                $answer = (string) ($message['content'] ?? '');
                if ($answer === '') { $answer = 'AI не повернув текстового результату.'; }
                $successful_tool_calls = absint($state['successful_tool_calls'] ?? 0);
                $verified_marker = preg_match('/(?:^|\R)UAPM_TASK_COMPLETE\s*$/', $answer) === 1;
                if ($verified_marker) { $answer = preg_replace('/(?:\r?\n)?UAPM_TASK_COMPLETE\s*$/', '', $answer); }
                $answer = trim($answer);
                $needs_verify = !empty($state['pending_verifications']) || (!empty($state['mutated']) && empty($state['verified_after_edit']));
                $unresolved_tool_failures = self::unresolved_tool_failure_count($state);

                if ($successful_tool_calls < 1) {
                    $no_tool_retries = absint($state['no_tool_retries'] ?? 0);
                    if ($no_tool_retries < 1) {
                        $state['no_tool_retries'] = $no_tool_retries + 1;
                        $state['messages'][] = array('role'=>'user','content'=>'Не відповідай лише текстом. Обов’язково виклич потрібний інструмент (читання, аудит або редагування), щоб реально перевірити та виконати це завдання на сайті.');
                        $wpdb->update($table, array('status'=>'pending','state'=>wp_json_encode($state),'progress_note'=>'Запитую виконання через інструменти (1/1)','error'=>null,'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                        wp_schedule_single_event(time() + 1, 'uapm_cloud_agent_ai_tick');
                        self::release_lease($lease_token);
                        self::dispatch_worker_async();
                        return $queue_result(array('processed'=>1,'task_id'=>(int)$row->id,'status'=>'pending'));
                    }
                    $final_status = 'failed';
                    $final_error = 'Немає успішних викликів інструментів і підтвердженого результату.';
                    $wpdb->update($table, array('status'=>'failed','state'=>wp_json_encode($state),'result'=>$answer,'error'=>'Немає успішних викликів інструментів і підтвердженого результату.','progress_note'=>'Немає підтвердженого виконання','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                } elseif ($needs_verify || !$verified_marker || $unresolved_tool_failures > 0) {
                    $marker_retries = absint($state['completion_marker_retries'] ?? 0);
                    if ($marker_retries < 2) {
                        $state['completion_marker_retries'] = $marker_retries + 1;
                        $extra_note = $needs_verify ? ' Ти вніс зміни на сайті, але ще не виконав фінальну перевірку (wordpress_site_audit / wordpress_get_content / wordpress_file_read) ПІСЛЯ останньої зміни. Спочатку перевір результат, переконайся що немає помилок, і лише потім поверни звіт із UAPM_TASK_COMPLETE.' : ($unresolved_tool_failures > 0 ? ' Частина викликів інструментів завершилася помилкою. Не оголошуй завдання виконаним: повтори невдалі операції або отримай достовірну альтернативну перевірку. Якщо помилку усунути не вдалося — чесно повідом про це без UAPM_TASK_COMPLETE.' : ' Перевір початкові критерії завдання. Якщо всі виконані дії підтверджені інструментами, надай фінальний звіт і додай UAPM_TASK_COMPLETE окремим останнім рядком.');
                        $state['messages'][] = array('role'=>'user','content'=>'Продовж виконання цього самого завдання без дублювання вже виконаних змін.' . $extra_note);
                        $wpdb->update($table, array('status'=>'pending','state'=>wp_json_encode($state),'result'=>$answer,'error'=>null,'progress_note'=>'Верифікація результату (' . ($marker_retries + 1) . '/2)','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                        wp_schedule_single_event(time() + 1, 'uapm_cloud_agent_ai_tick');
                        self::release_lease($lease_token);
                        self::dispatch_worker_async();
                        return $queue_result(array('processed'=>1,'task_id'=>(int)$row->id,'status'=>'pending'));
                    }
                    $final_status = 'failed';
                    $final_error = $needs_verify ? 'Зміни внесено, але фінальну перевірку після редагування не підтверджено.' : 'AI не повернув обов’язковий маркер UAPM_TASK_COMPLETE.';
                    $wpdb->update($table, array('status'=>'failed','state'=>wp_json_encode($state),'result'=>$answer,'error'=>$needs_verify ? 'Зміни внесено, але фінальну перевірку після редагування не підтверджено.' : 'AI не повернув обов’язковий маркер UAPM_TASK_COMPLETE.','progress_note'=>'Потрібна перевірка','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                } else {
                    $wpdb->update($table, array('status'=>'completed','state'=>wp_json_encode($state),'result'=>$answer,'error'=>null,'progress_note'=>'Завершено: інструментів ' . $successful_tool_calls,'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                    $final_status = 'completed';
                    $final_error = '';
                }
                if (!isset($final_status)) { $final_status = 'failed'; $final_error = 'Немає успішних викликів інструментів і підтвердженого результату.'; }
                self::release_lease($lease_token);
                // Chain next queued task immediately if one exists
                $more = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status='pending'");
                if ($more > 0) { self::dispatch_worker_async(); }
                return $queue_result(array('ok'=>$final_status === 'completed','processed'=>1,'task_id'=>(int)$row->id,'status'=>$final_status,'error'=>$final_error));
            }

            $state['tool_rounds'] = absint($state['tool_rounds'] ?? 0) + 1;

            foreach (array_slice($message['tool_calls'], 0, 5) as $call) {
                $call_id = sanitize_text_field($call['id'] ?? '');
                $name = sanitize_key($call['function']['name'] ?? '');
                $raw_args = (string) ($call['function']['arguments'] ?? '{}');
                $args = json_decode($raw_args !== '' ? $raw_args : '{}', true);
                if (!is_array($args)) {
                    $state['failed_tool_calls'] = absint($state['failed_tool_calls'] ?? 0) + 1;
                    $state['messages'][] = array('role'=>'tool','tool_call_id'=>$call_id,'content'=>wp_json_encode(array('error'=>'Некоректний JSON в аргументах інструменту ' . $name . '. Повтори виклик із валідним JSON-об’єктом.'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    $wpdb->update($table, array('state'=>wp_json_encode($state),'progress_note'=>'Виправляю формат параметрів для ' . $name,'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                    continue;
                }
                $wpdb->update($table, array('progress_note'=>'Раунд ' . $round . ': виконую ' . $name,'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                $result = self::run_tool($name, $args, (string)$row->site_id, (int)$row->user_id);
                $output = is_wp_error($result) ? array('error'=>$result->get_error_message()) : $result;
                if (is_array($output) && !empty($output['approval_required']) && !empty($output['task_id'])) {
                    $state['approval_task_id'] = absint($output['task_id']);
                    $state['approval_call_id'] = $call_id;
                    $state['approval_tool_name'] = $name;
                    $state['approval_tool_args'] = $args;
                    unset($state['child_task_id'], $state['child_call_id'], $state['child_tool_name'], $state['child_tool_args'], $state['child_poll_attempts']);
                    $wpdb->update($table, array('status'=>'awaiting_approval','state'=>wp_json_encode($state),'progress_note'=>'Очікує підтвердження адміністратора','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                    return $queue_result(array('processed'=>1,'task_id'=>(int)$row->id,'status'=>'awaiting_approval'));
                }
                $queued_operation = is_array($output) && !empty($output['task_id']) && !in_array($name, array('uapm_task_status','uapm_task_list'), true);
                if ($queued_operation) {
                    $child_id = absint($output['task_id']);
                    $child = UAPM_Cloud_Agent::mcp_get_task($child_id);
                    if (!is_wp_error($child) && ($child['status'] ?? '') === 'awaiting_approval') {
                        $state['approval_task_id'] = $child_id;
                        $state['approval_call_id'] = $call_id;
                        $state['approval_tool_name'] = $name;
                        $state['approval_tool_args'] = $args;
                        unset($state['child_task_id'], $state['child_call_id'], $state['child_tool_name'], $state['child_tool_args'], $state['child_poll_attempts']);
                        $wpdb->update($table, array('status'=>'awaiting_approval','state'=>wp_json_encode($state),'progress_note'=>'Очікує підтвердження дочірньої операції','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                        return $queue_result(array('processed'=>1,'task_id'=>(int)$row->id,'status'=>'awaiting_approval'));
                    }
                    if (is_wp_error($child) || in_array($child['status'] ?? '', array('pending','processing'), true)) {
                        $state['child_task_id'] = $child_id;
                        $state['child_call_id'] = $call_id;
                        $state['child_tool_name'] = $name;
                        $state['child_tool_args'] = $args;
                        $wpdb->update($table, array('status'=>'pending','state'=>wp_json_encode($state),'progress_note'=>'Очікування дочірнього завдання #' . $child_id,'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
                        wp_schedule_single_event(time() + 10, 'uapm_cloud_agent_ai_tick');
                        self::dispatch_worker_async();
                        return $queue_result(array('processed'=>1,'task_id'=>(int)$row->id,'status'=>'pending'));
                    }
                    if (is_wp_error($child)) {
                        $output = array('error'=>$child->get_error_message());
                    } else {
                        $output = ($child['status'] ?? '') === 'completed' ? ($child['result'] ?? array()) : array('error'=>!empty($child['error']) ? $child['error'] : 'Дочірнє завдання завершилося зі статусом ' . sanitize_key($child['status'] ?? 'unknown'));
                    }
                }
                $tool_failed = is_wp_error($result);
                if ($queued_operation) {
                    $tool_failed = $tool_failed || !is_array($output) || !empty($output['error']);
                } elseif (!$tool_failed && !in_array($name, array('uapm_task_status','uapm_task_list'), true) && is_array($output) && !empty($output['error'])) {
                    $tool_failed = true;
                }

                if ($tool_failed) {
                    self::record_tool_failure($state, $name, $args);
                    $state['failed_tool_calls'] = absint($state['failed_tool_calls'] ?? 0) + 1;
                } else {
                    self::resolve_tool_failure($state, $name, $args);
                    $state['successful_tool_calls'] = absint($state['successful_tool_calls'] ?? 0) + 1;
                    if (self::is_mutating_tool($name)) {
                        $state['mutated'] = true;
                        $state['verified_after_edit'] = false;
                        if (!isset($state['pending_verifications']) || !is_array($state['pending_verifications'])) {
                            $state['pending_verifications'] = array();
                        }
                        $state['pending_verifications'][] = self::verification_requirement($name, $args, $output);
                        if (is_array($output) && !empty($output['backup'])) {
                            $state['backups'][] = $output['backup'];
                        }
                    } elseif (self::is_verify_tool($name) && !empty($state['mutated'])) {
                        if (!isset($state['pending_verifications']) || !is_array($state['pending_verifications'])) {
                            $state['pending_verifications'] = array(array('tool' => 'wordpress_site_audit'));
                        }
                        foreach ($state['pending_verifications'] as $verification_index => $requirement) {
                            if (self::verification_matches($requirement, $name, $args)) {
                                unset($state['pending_verifications'][$verification_index]);
                                break;
                            }
                        }
                        $state['pending_verifications'] = array_values($state['pending_verifications']);
                        $state['verified_after_edit'] = empty($state['pending_verifications']);
                    }
                }
                $safe_output = self::redact_log_value($output);
                $tool_json = wp_json_encode($safe_output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (strlen((string)$tool_json) > 12000) { $tool_json = (function_exists('mb_strcut') ? mb_strcut((string)$tool_json, 0, 12000, 'UTF-8') : substr((string)$tool_json, 0, 12000)) . ' [результат скорочено]'; }
                $state['messages'][] = array('role'=>'tool','tool_call_id'=>$call_id,'content'=>$tool_json);
                // Save each completed tool result immediately. Never replay earlier
                // mutations merely because a later tool in the same round failed.
                $wpdb->update($table, array('state'=>wp_json_encode($state),'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
            }
            $state['messages'] = self::bound_context($state['messages']);
            $wpdb->update($table, array('state'=>wp_json_encode($state),'attempts'=>0,'error'=>null,'updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
        }

        $wpdb->update($table, array('status'=>'pending','state'=>wp_json_encode($state),'progress_note'=>'Збережено стан; продовжу наступним кроком','updated_at'=>current_time('mysql')), array('id'=>(int)$row->id));
        wp_schedule_single_event(time() + 1, 'uapm_cloud_agent_ai_tick');
        self::dispatch_worker_async();
        return $queue_result(array('processed'=>1,'task_id'=>(int)$row->id,'status'=>'pending'));
        } catch (Throwable $exception) {
            if (is_object($row) && !empty($row->id)) {
                $wpdb->update($table, array(
                    'status' => 'failed',
                    'error' => sanitize_textarea_field('Неочікувана помилка воркера: ' . $exception->getMessage() . '. Перевір фактичний стан сайту перед повторним запуском, щоб не дублювати зміни.'),
                    'progress_note' => 'Потрібна перевірка після збою',
                    'updated_at' => current_time('mysql'),
                ), array('id' => (int) $row->id));
            }
            self::record_heartbeat('Помилка воркера: ' . $exception->getMessage());
            return $queue_result(array('ok'=>false,'processed'=>is_object($row)&&!empty($row->id)?1:0,'task_id'=>is_object($row)&&!empty($row->id)?(int)$row->id:0,'status'=>'failed','error'=>$exception->getMessage()));
        } finally {
            self::release_lease($lease_token);
        }
    }
}
UAPM_Cloud_Agent_AI::init();