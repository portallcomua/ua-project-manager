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
                'openai_api_key' => '',
                'openai_model' => 'gpt-6.2-astra',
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

            return wp_parse_args($saved, self::defaults());
        }

        public static function get($key, $default = null) {
            $settings = self::get_all();

            if (array_key_exists($key, $settings)) {
                return $settings[$key];
            }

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
            $saved_settings = get_option(self::OPTION_NAME, array());
            $output['openai_api_key'] = !empty($input['openai_api_key']) ? sanitize_text_field($input['openai_api_key']) : (isset($saved_settings['openai_api_key']) ? $saved_settings['openai_api_key'] : '');
            $output['openai_model'] = isset($input['openai_model']) ? sanitize_text_field($input['openai_model']) : $defaults['openai_model'];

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
            $url = add_query_arg(array('page' => 'uapm-settings', 'openai_key_test' => 1), admin_url('admin.php'));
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
                        <span class="uapm-version-tag">Версія <?php echo esc_html(UAPM_VERSION); ?></span>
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

                    <div class="uapm-settings-section">
                        <h2>AI-генерація описів за кодом GitHub</h2>
                        <p class="description">Після натискання кнопки аналізу фрагменти коду з обраного репозиторію передаються до OpenAI API для підготовки опису та рекламних матеріалів. Потрібен окремий OpenAI API key; використання API оплачується за тарифами OpenAI і не входить у підписку ChatGPT. Ключ зберігається в налаштуваннях WordPress.</p>
                        <?php if (is_array($openai_test_result) && !empty($openai_test_result['message'])): ?>
                            <div class="uapm-openai-test-result <?php echo isset($openai_test_result['status']) && $openai_test_result['status'] === 'ok' ? 'is-success' : 'is-error'; ?>" role="status" aria-live="polite">
                                <strong><?php echo isset($openai_test_result['status']) && $openai_test_result['status'] === 'ok' ? '✓ Перевірку пройдено' : '✕ Перевірка не пройдена'; ?></strong>
                                <span><?php echo esc_html($openai_test_result['message']); ?></span>
                                <?php if (!empty($openai_test_result['tested_at'])): ?><small>Перевірено: <?php echo esc_html($openai_test_result['tested_at']); ?></small><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">OpenAI API key</div><div class="uapm-settings-field"><input type="password" autocomplete="new-password" name="<?php echo esc_attr(self::OPTION_NAME); ?>[openai_api_key]" value="" placeholder="<?php echo esc_attr(!empty($settings['openai_api_key']) ? 'Ключ збережено — залиш порожнім, щоб не змінювати' : 'sk-...'); ?>"></div></div>
                        <div class="uapm-settings-row"><div class="uapm-settings-label">Модель</div><div class="uapm-settings-field"><input type="text" name="<?php echo esc_attr(self::OPTION_NAME); ?>[openai_model]" value="<?php echo esc_attr($settings['openai_model']); ?>"></div></div>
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

                    <?php submit_button(__('Save settings', 'ua-project-manager')); ?>
                </form>

            </div>
            <?php
        }
    }

    UAPM_Settings::init();
}
