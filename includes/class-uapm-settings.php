<?php
/**
 * UA Project Manager — Settings.
 *
 * @package UA_Project_Manager
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('UAPM_Settings')) {

    final class UAPM_Settings {

        const OPTION_NAME = 'uapm_settings';

        public static function init() {
            add_action('admin_init', array(__CLASS__, 'register_settings'));
            add_action('admin_post_uapm_test_openai_key', array(__CLASS__, 'test_openai_key'));
            add_action('admin_post_uapm_test_mailing_email', array(__CLASS__, 'test_mailing_email'));
        }

        public static function defaults() {
            return array(
                'language' => 'auto',
                'email_notifications' => 1,
                'admin_email' => get_option('admin_email'),
                'public_contact_name' => 'UAServer',
                'public_contact_email' => get_option('admin_email'),
                'public_contact_phone' => '',
                'public_contact_url' => 'https://uaserver.pp.ua/',
                'mail_custom_from_enabled' => 0,
                'mail_from_email' => 'support@uaserver.pp.ua',
                'mail_from_name' => 'UAServer',
                'mail_reply_to' => 'support@uaserver.pp.ua',
                'mail_interval_seconds' => 10,
                'mail_hourly_limit' => 30,
                'mail_daily_limit' => 200,
                'openai_api_key' => '',
                'openai_model' => 'gpt-4o-mini',
                'github_username' => '',
                'github_token' => '',
                'github_api_enabled' => 1,
                'automatic_updates' => 1,
                'debug_mode' => 0,
                'activity_log' => 1,
                'retention_days' => 30,
                'projects_per_page' => 20,
                'currency' => 'USD',
                'date_format' => get_option('date_format'),
                'time_format' => get_option('time_format'),
            );
        }

        public static function get_all() {
            $saved = get_option(self::OPTION_NAME, array());

            if (!is_array($saved)) {
                $saved = array();
            }

            $settings = wp_parse_args($saved, self::defaults());
            // Keep bulk campaigns responsive while retaining hourly/daily safeguards.
            $settings['mail_interval_seconds'] = min(30, max(10, absint($settings['mail_interval_seconds'] ?? 10)));
            return $settings;
        }

        private static function openai_key_material() {
            return hash('sha256', wp_salt('auth') . wp_salt('secure_auth') . 'uapm-openai-settings', true);
        }

        private static function encrypt_openai_key($plain) {
            if (!function_exists('openssl_encrypt')) { return new WP_Error('uapm_openai_crypto', 'OpenSSL недоступний для шифрування API-ключа.'); }
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt((string) $plain, 'aes-256-gcm', self::openai_key_material(), OPENSSL_RAW_DATA, $iv, $tag);
            if ($cipher === false || strlen($tag) !== 16) { return new WP_Error('uapm_openai_crypto', 'Не вдалося зашифрувати OpenAI API key.'); }
            return 'enc:v1:' . base64_encode($iv . $tag . $cipher);
        }

        public static function get_openai_key() {
            $saved = get_option(self::OPTION_NAME, array());
            $value = is_array($saved) ? trim((string) ($saved['openai_api_key'] ?? '')) : '';
            if ($value === '') { return ''; }
            if (strpos($value, 'enc:v1:') !== 0) {
                $encrypted = self::encrypt_openai_key($value);
                if (!is_wp_error($encrypted)) {
                    $saved['openai_api_key'] = $encrypted;
                    update_option(self::OPTION_NAME, $saved, false);
                }
                return $value;
            }
            if (!function_exists('openssl_decrypt')) { return new WP_Error('uapm_openai_crypto', 'OpenSSL недоступний для розшифрування API-ключа.'); }
            $raw = base64_decode(substr($value, 7), true);
            if ($raw === false || strlen($raw) < 29) { return new WP_Error('uapm_openai_crypto', 'Збережений OpenAI API key пошкоджений.'); }
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::openai_key_material(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return $plain === false ? new WP_Error('uapm_openai_crypto', 'Не вдалося розшифрувати OpenAI API key. Перевір salts WordPress.') : $plain;
        }

        public static function get($key, $default = null) {
            if ($key === 'openai_api_key') {
                $value = self::get_openai_key();
                return is_wp_error($value) ? $default : $value;
            }
            $settings = self::get_all();
            if (array_key_exists($key, $settings)) { return $settings[$key]; }
            return $default;
        }

        public static function register_settings() {
            register_setting(
                'uapm_settings_group',
                self::OPTION_NAME,
                array(
                    'type' => 'array',
                    'sanitize_callback' => array(__CLASS__, 'sanitize'),
                    'default' => self::defaults(),
                )
            );
        }

        public static function sanitize($input) {
            $defaults = self::defaults();

            if (!is_array($input)) {
                return $defaults;
            }

            $output = array();

            $output['language'] = isset($input['language'])
                ? sanitize_key($input['language'])
                : $defaults['language'];

            if (!in_array($output['language'], array('auto', 'uk', 'en'), true)) {
                $output['language'] = 'auto';
            }

            $output['email_notifications'] = !empty($input['email_notifications']) ? 1 : 0;

            $output['admin_email'] = isset($input['admin_email'])
                ? sanitize_email($input['admin_email'])
                : $defaults['admin_email'];

            $output['public_contact_name'] = isset($input['public_contact_name']) ? sanitize_text_field($input['public_contact_name']) : $defaults['public_contact_name'];
            $output['public_contact_email'] = isset($input['public_contact_email']) ? sanitize_email($input['public_contact_email']) : $defaults['public_contact_email'];
            $output['public_contact_phone'] = isset($input['public_contact_phone']) ? sanitize_text_field($input['public_contact_phone']) : '';
            $output['public_contact_url'] = isset($input['public_contact_url']) ? esc_url_raw($input['public_contact_url']) : $defaults['public_contact_url'];
            $output['mail_custom_from_enabled'] = !empty($input['mail_custom_from_enabled']) ? 1 : 0;
            $output['mail_from_email'] = isset($input['mail_from_email']) ? sanitize_email($input['mail_from_email']) : $defaults['mail_from_email'];
            if (!is_email($output['mail_from_email'])) $output['mail_from_email'] = $defaults['mail_from_email'];
            $output['mail_from_name'] = isset($input['mail_from_name']) ? sanitize_text_field($input['mail_from_name']) : $defaults['mail_from_name'];
            $output['mail_reply_to'] = isset($input['mail_reply_to']) ? sanitize_email($input['mail_reply_to']) : $output['mail_from_email'];
            if (!is_email($output['mail_reply_to'])) $output['mail_reply_to'] = $output['mail_from_email'];
            $output['mail_interval_seconds'] = min(30, max(10, absint($input['mail_interval_seconds'] ?? $defaults['mail_interval_seconds'])));
            $output['mail_hourly_limit'] = min(500, max(1, absint($input['mail_hourly_limit'] ?? $defaults['mail_hourly_limit'])));
            $output['mail_daily_limit'] = min(5000, max(1, absint($input['mail_daily_limit'] ?? $defaults['mail_daily_limit'])));
            $saved_settings = get_option(self::OPTION_NAME, array());
            if (!empty($input['openai_api_key'])) {
                $encrypted_key = self::encrypt_openai_key(sanitize_text_field($input['openai_api_key']));
                $output['openai_api_key'] = is_wp_error($encrypted_key) ? (isset($saved_settings['openai_api_key']) ? $saved_settings['openai_api_key'] : '') : $encrypted_key;
            } else {
                $output['openai_api_key'] = isset($saved_settings['openai_api_key']) ? $saved_settings['openai_api_key'] : '';
            }
            $requested_model = isset($input['openai_model']) ? sanitize_text_field($input['openai_model']) : $defaults['openai_model'];
            $output['openai_model'] = $requested_model !== '' ? substr($requested_model, 0, 100) : $defaults['openai_model'];

            if (!is_email($output['admin_email'])) {
                $output['admin_email'] = $defaults['admin_email'];
            }

            $output['github_username'] = isset($input['github_username'])
                ? sanitize_text_field($input['github_username'])
                : '';

            $output['github_token'] = isset($input['github_token'])
                ? sanitize_text_field($input['github_token'])
                : '';

            $output['github_api_enabled'] = !empty($input['github_api_enabled']) ? 1 : 0;
            $output['automatic_updates'] = !empty($input['automatic_updates']) ? 1 : 0;
            $output['debug_mode'] = !empty($input['debug_mode']) ? 1 : 0;
            $output['activity_log'] = !empty($input['activity_log']) ? 1 : 0;

            $output['retention_days'] = isset($input['retention_days'])
                ? absint($input['retention_days'])
                : $defaults['retention_days'];

            $output['retention_days'] = min(
                max($output['retention_days'], 1),
                3650
            );

            $output['projects_per_page'] = isset($input['projects_per_page'])
                ? absint($input['projects_per_page'])
                : $defaults['projects_per_page'];

            $output['projects_per_page'] = min(
                max($output['projects_per_page'], 1),
                100
            );

            $output['currency'] = isset($input['currency'])
                ? sanitize_text_field($input['currency'])
                : $defaults['currency'];

            $output['date_format'] = isset($input['date_format'])
                ? sanitize_text_field($input['date_format'])
                : $defaults['date_format'];

            $output['time_format'] = isset($input['time_format'])
                ? sanitize_text_field($input['time_format'])
                : $defaults['time_format'];

            return $output;
        }


        public static function mail_rate_limit_check() {
            $settings = self::get_all();
            $usage = get_option('uapm_mail_rate_usage', array());
            if (!is_array($usage)) $usage = array();
            $hour = wp_date('Y-m-d-H');
            $day = wp_date('Y-m-d');
            $hour_count = ($usage['hour_key'] ?? '') === $hour ? absint($usage['hour_count'] ?? 0) : 0;
            $day_count = ($usage['day_key'] ?? '') === $day ? absint($usage['day_count'] ?? 0) : 0;
            if ($hour_count >= absint($settings['mail_hourly_limit'])) {
                return new WP_Error('uapm_mail_hour_limit', 'Досягнуто погодинний ліміт відправлення листів.');
            }
            if ($day_count >= absint($settings['mail_daily_limit'])) {
                return new WP_Error('uapm_mail_day_limit', 'Досягнуто денний ліміт відправлення листів.');
            }
            $last_sent = absint($usage['last_sent'] ?? 0);
            $interval = min(30, max(10, absint($settings['mail_interval_seconds'] ?? 10)));
            if ($last_sent && (time() - $last_sent) < $interval) {
                return new WP_Error('uapm_mail_interval', 'Ще не минув заданий інтервал між листами.');
            }
            return true;
        }

        public static function mail_rate_limit_record($count = 1) {
            $settings = self::get_all();
            $usage = get_option('uapm_mail_rate_usage', array());
            if (!is_array($usage)) $usage = array();
            $hour = wp_date('Y-m-d-H');
            $day = wp_date('Y-m-d');
            $hour_count = ($usage['hour_key'] ?? '') === $hour ? absint($usage['hour_count'] ?? 0) : 0;
            $day_count = ($usage['day_key'] ?? '') === $day ? absint($usage['day_count'] ?? 0) : 0;
            update_option('uapm_mail_rate_usage', array(
                'hour_key' => $hour, 'hour_count' => $hour_count + max(1, absint($count)),
                'day_key' => $day, 'day_count' => $day_count + max(1, absint($count)),
                'last_sent' => time(),
            ), false);
        }

        public static function filter_mail_from($original) {
            $settings = self::get_all();
            $from = sanitize_email($settings['mail_from_email'] ?? '');
            return is_email($from) ? $from : $original;
        }

        public static function filter_mail_from_name($original) {
            $settings = self::get_all();
            $name = sanitize_text_field($settings['mail_from_name'] ?? '');
            return $name !== '' ? $name : $original;
        }

        public static function campaign_mail_headers($is_html = true) {
            $headers = array('Content-Type: ' . ($is_html ? 'text/html' : 'text/plain') . '; charset=UTF-8');
            $settings = self::get_all();
            if (empty($settings['mail_custom_from_enabled'])) {
                return $headers;
            }
            $from = sanitize_email($settings['mail_from_email'] ?? '');
            if (!is_email($from)) {
                return $headers;
            }
            $name = trim(str_replace(array('<', '>', "\r", "\n"), '', (string) ($settings['mail_from_name'] ?? '')));
            $headers[] = $name !== '' ? 'From: ' . $name . ' <' . $from . '>' : 'From: ' . $from;
            return $headers;
        }

        public static function mail_headers($is_html = true) {
            $settings = self::get_all();
            $from = sanitize_email($settings['mail_from_email'] ?? 'support@uaserver.pp.ua');
            if (!is_email($from)) $from = 'support@uaserver.pp.ua';
            $name = trim(str_replace(array('<', '>', "\r", "\n"), '', (string) ($settings['mail_from_name'] ?? 'UAServer')));
            if ($name === '') $name = get_bloginfo('name') ?: 'UAServer';
            $reply = sanitize_email($settings['mail_reply_to'] ?? $from);
            if (!is_email($reply)) $reply = $from;
            return array(
                'Content-Type: ' . ($is_html ? 'text/html' : 'text/plain') . '; charset=UTF-8',
                'From: ' . $name . ' <' . $from . '>',
                'Reply-To: ' . $reply,
            );
        }

        public static function test_mailing_email() {
            if (!current_user_can('uapm_manage_settings') && !current_user_can('manage_options')) {
                wp_die('Недостатньо прав.');
            }
            check_admin_referer('uapm_test_mailing_email', 'uapm_test_mail_nonce');
            $settings = self::get_all();
            $to = sanitize_email($settings['admin_email'] ?? get_option('admin_email'));
            $custom_from = !empty($settings['mail_custom_from_enabled']);
            $from = sanitize_email($settings['mail_from_email'] ?? '');
            $status = 'error';
            $message = '';
            if (!is_email($to)) {
                $message = 'Не задана коректна адреса адміністратора для отримання тестового листа.';
            } elseif ($custom_from && !is_email($from)) {
                $message = 'Власного відправника увімкнено, але email відправника некоректний.';
            } else {
                $GLOBALS['uapm_test_mail_error'] = '';
                $callback = function ($error) {
                    if (is_wp_error($error)) $GLOBALS['uapm_test_mail_error'] = $error->get_error_message();
                };
                add_action('wp_mail_failed', $callback);
                $subject = 'Тест поштової розсилки — ' . (get_bloginfo('name') ?: 'UAServer');
                $sender_label = $custom_from
                    ? trim((string) ($settings['mail_from_name'] ?? '')) . ' <' . $from . '>'
                    : 'WordPress / SMTP (автоматично)';
                $body = '<div style="font-family:Arial,sans-serif;max-width:640px;margin:0 auto;padding:24px;color:#222"><h2>Тест поштової розсилки</h2><p>Цей лист перевіряє відправлення з UA Project Manager.</p><table style="border-collapse:collapse;width:100%"><tr><td style="padding:8px;border:1px solid #ddd">Режим відправника</td><td style="padding:8px;border:1px solid #ddd">' . esc_html($sender_label) . '</td></tr><tr><td style="padding:8px;border:1px solid #ddd">Час</td><td style="padding:8px;border:1px solid #ddd">' . esc_html(current_time('mysql')) . '</td></tr></table><p>Якщо цей лист надійшов і відображається коректно, базова відправка wp_mail працює. Перевірте також папку «Спам».</p></div>';
                $sent = wp_mail($to, $subject, $body, self::campaign_mail_headers(true));
                remove_action('wp_mail_failed', $callback);
                if ($sent) {
                    $status = 'ok';
                    $message = 'Тестовий лист передано поштовому серверу на ' . $to . '. Перевірте Вхідні та Спам.';
                } else {
                    $message = !empty($GLOBALS['uapm_test_mail_error']) ? $GLOBALS['uapm_test_mail_error'] : 'wp_mail повернув false. На хостингу не налаштовано або недоступний поштовий транспорт.';
                }
            }
            set_transient('uapm_test_mailing_email_' . get_current_user_id(), array('status' => $status, 'message' => $message, 'tested_at' => current_time('mysql')), 120);
            wp_safe_redirect(add_query_arg(array('page' => 'uapm-settings', 'mail_test' => 1), admin_url('admin.php')) . '#uapm-mail-settings');
            exit;
        }

        public static function test_openai_key() {
            if (!current_user_can('uapm_manage_settings')) {
                wp_die(esc_html__('Access denied.', 'ua-project-manager'));
            }
            check_admin_referer('uapm_test_openai_key', 'uapm_openai_nonce');

            $settings = self::get_all();
            $api_key = isset($settings['openai_api_key']) ? trim((string) $settings['openai_api_key']) : '';
            $message = '';
            $status = 'error';

            if ($api_key === '') {
                $message = 'OpenAI API key не збережений. Введи ключ і натисни «Зберегти налаштування».';
            } else {
                $response = wp_remote_get('https://api.openai.com/v1/models', array(
                    'timeout' => 20,
                    'redirection' => 1,
                    'headers' => array('Authorization' => 'Bearer ' . $api_key, 'Accept' => 'application/json'),
                ));
                if (is_wp_error($response)) {
                    $message = 'Не вдалося з’єднатися з OpenAI: ' . $response->get_error_message();
                } else {
                    $http = (int) wp_remote_retrieve_response_code($response);
                    if ($http >= 200 && $http < 300) {
                        $status = 'ok';
                        $message = 'OpenAI API key дійсний: OpenAI прийняв ключ.';
                    } elseif ($http === 401) {
                        $message = 'OpenAI відхилив ключ (401). Перевір правильність або створи новий API key.';
                    } elseif ($http === 403) {
                        $message = 'OpenAI заборонив доступ (403). Перевір права ключа та доступ до API-проєкту.';
                    } else {
                        $payload = json_decode(wp_remote_retrieve_body($response), true);
                        $detail = isset($payload['error']['message']) ? sanitize_text_field($payload['error']['message']) : 'HTTP ' . $http;
                        $message = 'OpenAI не підтвердив ключ: ' . $detail;
                    }
                }
            }

            set_transient('uapm_openai_test_' . get_current_user_id(), array(
                'status' => $status,
                'message' => $message,
                'tested_at' => current_time('mysql'),
            ), 60);
            $url = add_query_arg(array('page' => 'uapm-settings', 'openai_key_test' => 1), admin_url('admin.php')) . '#uapm-openai-api-settings';
            wp_safe_redirect($url);
            exit;
        }

        public static function render() {
            if (!current_user_can('uapm_manage_settings')) {
                wp_die(esc_html__('Access denied.', 'ua-project-manager'));
            }

            $settings = self::get_all();
            $openai_test_result = false;
            if (!empty($_GET['openai_key_test'])) {
                $openai_test_result = get_transient('uapm_openai_test_' . get_current_user_id());
                delete_transient('uapm_openai_test_' . get_current_user_id());
            }
            ?>
            <div class="uapm-wrap">

                <div class="uapm-header">
                    <div class="uapm-header-content">
                        <h1>Глобальні налаштування</h1>
                        <p>Керування параметрами UA Project Manager</p>
                        <span class="uapm-version-tag">Версія <?php echo esc_html(class_exists('UAPM_Admin') ? UAPM_Admin::plugin_version_label() : UAPM_VERSION); ?></span>
                    </div>
                </div>

                <form method="post" action="options.php" class="uapm-form">
                    <?php settings_fields('uapm_settings_group'); ?>

                    <div class="uapm-settings-section">
                        <h2><?php esc_html_e('General settings', 'ua-project-manager'); ?></h2>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Language', 'ua-project-manager'); ?>
                                <div class="uapm-settings-description">
                                    <?php esc_html_e('Choose plugin language.', 'ua-project-manager'); ?>
                                </div>
                            </div>

                            <div class="uapm-settings-field">
                                <select name="<?php echo esc_attr(self::OPTION_NAME); ?>[language]">
                                    <option value="auto" <?php selected($settings['language'], 'auto'); ?>>
                                        <?php esc_html_e('Automatic', 'ua-project-manager'); ?>
                                    </option>

                                    <option value="uk" <?php selected($settings['language'], 'uk'); ?>>
                                        <?php esc_html_e('Ukrainian', 'ua-project-manager'); ?>
                                    </option>

                                    <option value="en" <?php selected($settings['language'], 'en'); ?>>
                                        <?php esc_html_e('English', 'ua-project-manager'); ?>
                                    </option>
                                </select>
                            </div>
                        </div>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Admin email', 'ua-project-manager'); ?>
                                <div class="uapm-settings-description">
                                    <?php esc_html_e('Email address for system notifications.', 'ua-project-manager'); ?>
                                </div>
                            </div>

                            <div class="uapm-settings-field">
                                <input
                                    type="email"
                                    name="<?php echo esc_attr(self::OPTION_NAME); ?>[admin_email]"
                                    value="<?php echo esc_attr($settings['admin_email']); ?>"
                                >
                            </div>
                        </div>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Currency', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <select name="<?php echo esc_attr(self::OPTION_NAME); ?>[currency]">
                                    <option value="USD" <?php selected($settings['currency'], 'USD'); ?>>USD</option>
                                    <option value="EUR" <?php selected($settings['currency'], 'EUR'); ?>>EUR</option>
                                    <option value="UAH" <?php selected($settings['currency'], 'UAH'); ?>>UAH</option>
                                    <option value="GBP" <?php selected($settings['currency'], 'GBP'); ?>>GBP</option>
                                    <option value="PLN" <?php selected($settings['currency'], 'PLN'); ?>>PLN</option>
                                </select>
                            </div>
                        </div>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Projects per page', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <input
                                    type="number"
                                    min="1"
                                    max="100"
                                    name="<?php echo esc_attr(self::OPTION_NAME); ?>[projects_per_page]"
                                    value="<?php echo esc_attr($settings['projects_per_page']); ?>"
                                >
                            </div>
                        </div>
                    </div>

                    <div class="uapm-settings-section">
                        <h2>Публічні контакти для сторінок продуктів і розсилок</h2>
                        <p class="description">Ці контакти автоматично додаються до описів продуктів, оголошень і листів.</p>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Назва / автор</div><div class="uapm-settings-field"><input type="text" name="<?php echo esc_attr(self::OPTION_NAME); ?>[public_contact_name]" value="<?php echo esc_attr($settings['public_contact_name']); ?>"></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Публічний email</div><div class="uapm-settings-field"><input type="email" name="<?php echo esc_attr(self::OPTION_NAME); ?>[public_contact_email]" value="<?php echo esc_attr($settings['public_contact_email']); ?>"></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Телефон</div><div class="uapm-settings-field"><input type="text" name="<?php echo esc_attr(self::OPTION_NAME); ?>[public_contact_phone]" value="<?php echo esc_attr($settings['public_contact_phone']); ?>"></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Сайт контактів</div><div class="uapm-settings-field"><input type="url" name="<?php echo esc_attr(self::OPTION_NAME); ?>[public_contact_url]" value="<?php echo esc_attr($settings['public_contact_url']); ?>"></div></div>
                    </div>

                    <div class="uapm-settings-section" id="uapm-mail-settings">
                        <h2>Поштова розсилка</h2>
                        <p class="description">За замовчуванням відправника визначає WordPress або SMTP. Власні email та ім’я можна ввімкнути окремо для масових кампаній. Для фактичної доставки хостинг має дозволяти відправлення пошти.</p>
                        <?php if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON): ?>
                            <div class="notice notice-error inline"><p>WP-Cron вимкнено. Черга листів не надсилатиметься автоматично, доки на хостингу не налаштовано системний запуск wp-cron.php.</p></div>
                        <?php else: ?>
                            <p class="description">Черга надсилає по одному листу через WP-Cron. За низької відвідуваності сайту наступний лист може піти пізніше за заданий інтервал.</p>
                        <?php endif; ?>
                        <?php
                        $mail_test_result = !empty($_GET['mail_test']) ? get_transient('uapm_test_mailing_email_' . get_current_user_id()) : false;
                        if (!empty($_GET['mail_test'])) delete_transient('uapm_test_mailing_email_' . get_current_user_id());
                        ?>
                        <?php if (is_array($mail_test_result) && !empty($mail_test_result['message'])): ?>
                            <div class="notice inline <?php echo $mail_test_result['status'] === 'ok' ? 'notice-success' : 'notice-error'; ?>"><p><strong><?php echo $mail_test_result['status'] === 'ok' ? '✓ Тест виконано' : '✕ Помилка тесту'; ?></strong> — <?php echo esc_html($mail_test_result['message']); ?></p></div>
                        <?php endif; ?>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Власний відправник кампаній</div><div class="uapm-settings-field"><label><input type="checkbox" name="<?php echo esc_attr(self::OPTION_NAME); ?>[mail_custom_from_enabled]" value="1" <?php checked(!empty($settings['mail_custom_from_enabled'])); ?>> Використовувати задані нижче ім’я та email лише для масових розсилок</label><p class="description">Якщо вимкнено, відправника визначає WordPress або SMTP — рекомендований режим.</p></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Email відправника</div><div class="uapm-settings-field"><input type="email" name="<?php echo esc_attr(self::OPTION_NAME); ?>[mail_from_email]" value="<?php echo esc_attr($settings['mail_from_email']); ?>"><p class="description">Вкажіть лише якщо увімкнули власного відправника і ця адреса дозволена вашим SMTP.</p></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Ім'я відправника</div><div class="uapm-settings-field"><input type="text" name="<?php echo esc_attr(self::OPTION_NAME); ?>[mail_from_name]" value="<?php echo esc_attr($settings['mail_from_name']); ?>"></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Reply-To</div><div class="uapm-settings-field"><input type="email" name="<?php echo esc_attr(self::OPTION_NAME); ?>[mail_reply_to]" value="<?php echo esc_attr($settings['mail_reply_to']); ?>"></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Інтервал між листами (сек.)</div><div class="uapm-settings-field"><input type="number" min="10" max="30" name="<?php echo esc_attr(self::OPTION_NAME); ?>[mail_interval_seconds]" value="<?php echo esc_attr($settings['mail_interval_seconds']); ?>"></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Ліміт на годину</div><div class="uapm-settings-field"><input type="number" min="1" max="500" name="<?php echo esc_attr(self::OPTION_NAME); ?>[mail_hourly_limit]" value="<?php echo esc_attr($settings['mail_hourly_limit']); ?>"></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Ліміт на добу</div><div class="uapm-settings-field"><input type="number" min="1" max="5000" name="<?php echo esc_attr(self::OPTION_NAME); ?>[mail_daily_limit]" value="<?php echo esc_attr($settings['mail_daily_limit']); ?>"></div></div>
                        <?php wp_nonce_field('uapm_test_mailing_email', 'uapm_test_mail_nonce'); ?>
                        <p><button type="submit" class="button button-secondary" name="action" value="uapm_test_mailing_email" formaction="<?php echo esc_url(admin_url('admin-post.php')); ?>" formmethod="post">Надіслати тестовий лист</button> <span class="description">Лист надсилається на Email адміністратора з тестовим HTML-шаблоном.</span></p>
                    </div>

                    <div class="uapm-settings-section" id="uapm-openai-api-settings">
                        <h2>AI-генерація описів за кодом GitHub</h2>
                        <?php if (is_array($openai_test_result) && !empty($openai_test_result['message'])): ?>
                            <div id="uapm-openai-test-result" class="uapm-openai-test-result <?php echo isset($openai_test_result['status']) && $openai_test_result['status'] === 'ok' ? 'is-success' : 'is-error'; ?>" role="status" aria-live="polite">
                                <strong><?php echo isset($openai_test_result['status']) && $openai_test_result['status'] === 'ok' ? '✓ Перевірку пройдено' : '✕ Перевірка не пройдена'; ?></strong>
                                <span><?php echo esc_html($openai_test_result['message']); ?></span>
                                <?php if (!empty($openai_test_result['tested_at'])): ?><small>Перевірено: <?php echo esc_html($openai_test_result['tested_at']); ?></small><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">OpenAI API key</div><div class="uapm-settings-field"><input type="password" autocomplete="new-password" name="<?php echo esc_attr(self::OPTION_NAME); ?>[openai_api_key]" value="" placeholder="<?php echo esc_attr(!empty($settings['openai_api_key']) ? 'Ключ збережено — залиш порожнім, щоб не змінювати' : 'sk-...'); ?>"></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Модель OpenAI</div><div class="uapm-settings-field"><select name="<?php echo esc_attr(self::OPTION_NAME); ?>[openai_model]"><option value="gpt-4o-mini" <?php selected($settings['openai_model'], 'gpt-4o-mini'); ?>>GPT-4o mini — рекомендована, економна</option><option value="gpt-4o" <?php selected($settings['openai_model'], 'gpt-4o'); ?>>GPT-4o — потужніша</option></select><p class="description">Використовується для аналізу коду GitHub через OpenAI Responses API. Залишайте GPT-4o mini, якщо немає потреби у складнішій моделі.</p></div></div>
                        <?php wp_nonce_field('uapm_test_openai_key', 'uapm_openai_nonce'); ?>
                        <p class="uapm-openai-test-actions"><button type="submit" class="button button-secondary" name="action" value="uapm_test_openai_key" formaction="<?php echo esc_url(admin_url('admin-post.php')); ?>" formmethod="post">Перевірити збережений API key</button>
                        <span class="description">Перевіряється саме збережений ключ. Запит не генерує текст.</span></p>
                    </div>

                    <div class="uapm-settings-section">
                        <h2><?php esc_html_e('Notifications', 'ua-project-manager'); ?></h2>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Email notifications', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <label class="uapm-toggle">
                                    <input
                                        type="checkbox"
                                        name="<?php echo esc_attr(self::OPTION_NAME); ?>[email_notifications]"
                                        value="1"
                                        <?php checked($settings['email_notifications'], 1); ?>
                                    >

                                    <span class="uapm-toggle-switch"></span>

                                    <span class="uapm-toggle-label">
                                        <?php esc_html_e('Enable email notifications', 'ua-project-manager'); ?>
                                    </span>
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="uapm-settings-section">
                        <h2><?php esc_html_e('GitHub integration', 'ua-project-manager'); ?></h2>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('GitHub username', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <input
                                    type="text"
                                    name="<?php echo esc_attr(self::OPTION_NAME); ?>[github_username]"
                                    value="<?php echo esc_attr($settings['github_username']); ?>"
                                >
                            </div>
                        </div>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('GitHub access token', 'ua-project-manager'); ?>

                                <div class="uapm-settings-description">
                                    <?php esc_html_e('Used for authenticated GitHub API requests.', 'ua-project-manager'); ?>
                                </div>
                            </div>

                            <div class="uapm-settings-field">
                                <div class="uapm-password-wrapper">
                                    <input
                                        type="password"
                                        name="<?php echo esc_attr(self::OPTION_NAME); ?>[github_token]"
                                        value="<?php echo esc_attr($settings['github_token']); ?>"
                                        autocomplete="off"
                                    >

                                    <button
                                        type="button"
                                        class="button uapm-password-toggle"
                                    >
                                        <?php esc_html_e('Show', 'ua-project-manager'); ?>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('GitHub API', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <label class="uapm-toggle">
                                    <input
                                        type="checkbox"
                                        name="<?php echo esc_attr(self::OPTION_NAME); ?>[github_api_enabled]"
                                        value="1"
                                        <?php checked($settings['github_api_enabled'], 1); ?>
                                    >

                                    <span class="uapm-toggle-switch"></span>

                                    <span class="uapm-toggle-label">
                                        <?php esc_html_e('Enable GitHub API', 'ua-project-manager'); ?>
                                    </span>
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="uapm-settings-section">
                        <h2><?php esc_html_e('System settings', 'ua-project-manager'); ?></h2>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Automatic updates', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <label class="uapm-toggle">
                                    <input
                                        type="checkbox"
                                        name="<?php echo esc_attr(self::OPTION_NAME); ?>[automatic_updates]"
                                        value="1"
                                        <?php checked($settings['automatic_updates'], 1); ?>
                                    >

                                    <span class="uapm-toggle-switch"></span>

                                    <span class="uapm-toggle-label">
                                        <?php esc_html_e('Enable automatic updates', 'ua-project-manager'); ?>
                                    </span>
                                </label>
                            </div>
                        </div>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Activity log', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <label class="uapm-toggle">
                                    <input
                                        type="checkbox"
                                        name="<?php echo esc_attr(self::OPTION_NAME); ?>[activity_log]"
                                        value="1"
                                        <?php checked($settings['activity_log'], 1); ?>
                                    >

                                    <span class="uapm-toggle-switch"></span>

                                    <span class="uapm-toggle-label">
                                        <?php esc_html_e('Enable activity logging', 'ua-project-manager'); ?>
                                    </span>
                                </label>
                            </div>
                        </div>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Log retention', 'ua-project-manager'); ?>

                                <div class="uapm-settings-description">
                                    <?php esc_html_e('Number of days to keep logs.', 'ua-project-manager'); ?>
                                </div>
                            </div>

                            <div class="uapm-settings-field">
                                <input
                                    type="number"
                                    min="1"
                                    max="3650"
                                    name="<?php echo esc_attr(self::OPTION_NAME); ?>[retention_days]"
                                    value="<?php echo esc_attr($settings['retention_days']); ?>"
                                >
                            </div>
                        </div>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Debug mode', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <label class="uapm-toggle">
                                    <input
                                        type="checkbox"
                                        name="<?php echo esc_attr(self::OPTION_NAME); ?>[debug_mode]"
                                        value="1"
                                        <?php checked($settings['debug_mode'], 1); ?>
                                    >

                                    <span class="uapm-toggle-switch"></span>

                                    <span class="uapm-toggle-label">
                                        <?php esc_html_e('Enable debug mode', 'ua-project-manager'); ?>
                                    </span>
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="uapm-settings-section">
                        <h2><?php esc_html_e('Date and time', 'ua-project-manager'); ?></h2>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Date format', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <input
                                    type="text"
                                    name="<?php echo esc_attr(self::OPTION_NAME); ?>[date_format]"
                                    value="<?php echo esc_attr($settings['date_format']); ?>"
                                >
                            </div>
                        </div>

                        <div class="uapm-settings-row">
                            <div class="uapm-settings-label">
                                <?php esc_html_e('Time format', 'ua-project-manager'); ?>
                            </div>

                            <div class="uapm-settings-field">
                                <input
                                    type="text"
                                    name="<?php echo esc_attr(self::OPTION_NAME); ?>[time_format]"
                                    value="<?php echo esc_attr($settings['time_format']); ?>"
                                >
                            </div>
                        </div>
                    </div>

                    <?php if (class_exists('UAPM_Updater') && is_callable(array('UAPM_Updater', 'render_diagnostics_section'))) { UAPM_Updater::render_diagnostics_section(); } ?>

                    <?php submit_button(__('Save settings', 'ua-project-manager')); ?>
                </form>

            </div>
            <?php
        }
    }

    UAPM_Settings::init();
}
