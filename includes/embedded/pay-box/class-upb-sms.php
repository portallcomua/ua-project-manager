<?php
namespace UAPM\PayBox;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Server-side SMS alerts for newly created payment records.
 * The API token is stored only on WordPress and is never exposed through REST.
 */
class UPB_SMS {

    public static function init() {
        add_action('uapm_payment_request_created', array(__CLASS__, 'on_konvert_payment'), 10, 2);
        add_action('uapm_freemius_payment_received', array(__CLASS__, 'on_freemius_payment'), 10, 8);
        add_action('uapm_cloud_agent_approval_required', array(__CLASS__, 'on_cloud_agent_approval'), 10, 3);
        add_action('admin_post_uapm_test_telegram', array(__CLASS__, 'handle_telegram_test'));
    }

    private static function settings() {
        $settings = get_option('uapm_sms_settings', array());
        return is_array($settings) ? $settings : array();
    }

    public static function render_fields() {
        $settings = wp_parse_args(self::settings(), array(
            'enabled' => 0, 'provider' => 'turbosms', 'senderName' => '',
            'phones' => array(), 'notifyFreemius' => 1, 'notifyKonvert' => 1,
        ));
        $phones = implode("\n", array_map('sanitize_text_field', (array) $settings['phones']));
        $token_saved = defined('UAPM_SMS_API_TOKEN') || (string) get_option('uapm_sms_api_token', '') !== '';
        ?>
        <tr>
            <th scope="row">SMS-сповіщення про оплати</th>
            <td>
                <label><input type="checkbox" name="opt[sms][enabled]" value="1" <?php checked(!empty($settings['enabled'])); ?>> Увімкнути SMS-сповіщення</label>
                <p class="description">Надсилати повідомлення про нові платежі Freemius та заявки Приват Конверт на 1–5 номерів.</p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="upb-sms-provider">SMS-шлюз</label></th>
            <td>
                <select id="upb-sms-provider" name="opt[sms][provider]">
                    <option value="turbosms" <?php selected($settings['provider'], 'turbosms'); ?>>TurboSMS</option>
                    <option value="smsfly" <?php selected($settings['provider'], 'smsfly'); ?>>SMS-Fly</option>
                </select>
                <p class="description">API-токен зберігається тільки на сервері WordPress.</p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="upb-sms-token">API-токен</label></th>
            <td>
                <input id="upb-sms-token" type="password" name="opt[sms_api_token]" class="regular-text code" value="" autocomplete="new-password" placeholder="<?php echo esc_attr($token_saved ? 'Токен збережено — залиште порожнім, щоб не змінювати' : 'Вставте API-токен SMS-шлюзу'); ?>">
                <p class="description"><?php echo $token_saved ? 'Токен уже збережений. Поле приховане.' : 'Введіть токен із кабінету TurboSMS або SMS-Fly.'; ?> Можна також задати константу UAPM_SMS_API_TOKEN у wp-config.php.</p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="upb-sms-sender">Ім’я відправника</label></th>
            <td><input id="upb-sms-sender" type="text" name="opt[sms][senderName]" class="regular-text" value="<?php echo esc_attr($settings['senderName']); ?>" placeholder="InfoMSG"></td>
        </tr>
        <tr>
            <th scope="row"><label for="upb-sms-phones">Номери телефонів (до 5)</label></th>
            <td>
                <textarea id="upb-sms-phones" name="opt[sms][phones]" rows="4" class="regular-text" placeholder="380501234567&#10;380671234567"><?php echo esc_textarea($phones); ?></textarea>
                <p class="description">По одному номеру в рядку. Допускаються +38, пробіли та дефіси.</p>
            </td>
        </tr>
        <tr>
            <th scope="row">Для яких оплат надсилати</th>
            <td>
                <label><input type="checkbox" name="opt[sms][notifyFreemius]" value="1" <?php checked(!empty($settings['notifyFreemius'])); ?>> Freemius — після підтвердженої події оплати</label><br>
                <label><input type="checkbox" name="opt[sms][notifyKonvert]" value="1" <?php checked(!empty($settings['notifyKonvert'])); ?>> Приват Конверт — при створенні заявки на оплату</label>
            </td>
        </tr>
        <tr>
            <th scope="row">Telegram-сповіщення про оплати</th>
            <td>
                <?php if (isset($_GET['uapm_tg_test'])) : $test_status = sanitize_key(wp_unslash($_GET['uapm_tg_test'])); $test_code = isset($_GET['uapm_tg_code']) ? absint($_GET['uapm_tg_code']) : 0; $test_detail = isset($_GET['uapm_tg_detail']) ? sanitize_text_field(wp_unslash($_GET['uapm_tg_detail'])) : ''; ?>
                <div class="notice notice-<?php echo $test_status === 'success' ? 'success' : 'error'; ?> inline"><p><strong><?php echo $test_status === 'success' ? 'Telegram: повідомлення доставлено.' : 'Telegram: не вдалося надіслати тест.'; ?></strong> <?php echo $test_code ? 'HTTP ' . esc_html((string) $test_code) . '. ' : ''; ?><?php echo esc_html($test_detail); ?></p></div>
                <?php endif; ?>
                <label><input type="checkbox" name="opt[tg_enabled]" value="1" <?php checked((bool) get_option('uapm_tg_enabled', 0)); ?>> Увімкнути Telegram</label>
                <p class="description">Безкоштовні push-повідомлення у Telegram навіть коли UA Project Manager закритий. Працює для заявок Privat Konvert, підтверджених Freemius-оплат і запитів UA Cloud Agent, що очікують підтвердження.</p>
                <p><label for="upb-tg-token">Токен Telegram-бота</label><br>
                <input id="upb-tg-token" type="password" name="opt[tg_bot_token]" class="regular-text code" value="" autocomplete="new-password" placeholder="<?php echo esc_attr(self::telegram_token_saved() ? 'Токен збережено — залиште порожнім, щоб не змінювати' : '123456:ABC...'); ?>"></p>
                <p><label for="upb-tg-chats">Chat ID (1–3, кожен з нового рядка або через кому)</label><br>
                <textarea id="upb-tg-chats" name="opt[tg_chat_ids]" rows="3" class="regular-text code" placeholder="123456789&#10;-1001234567890"><?php echo esc_textarea(implode("\\n", self::telegram_chat_ids())); ?></textarea></p>
                <p class="description">Створіть бота через @BotFather, відкрийте його в Telegram і натисніть Start. Для групи додайте бота та вкажіть її числовий Chat ID. Токен зберігається лише на сервері.</p>
                <p><a class="button button-secondary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uapm_test_telegram'), 'uapm_test_telegram')); ?>">Надіслати тест Telegram</a></p>
            </td>
        </tr>
        <?php
    }

    private static function telegram_token_saved() {
        return (string) get_option('uapm_tg_bot_token', '') !== '';
    }

    private static function telegram_chat_ids() {
        $raw = (string) get_option('uapm_tg_chat_ids', '');
        $items = preg_split('/[\r\n,;]+/', $raw);
        $ids = array();
        foreach ((array) $items as $item) {
            $item = trim($item);
            if (preg_match('/^-?[0-9]{1,20}$/', $item)) $ids[] = $item;
        }
        return array_slice(array_values(array_unique($ids)), 0, 3);
    }

    public static function save_from_post($input) {
        $input = is_array($input) ? $input : array();
        $sms = isset($input['sms']) && is_array($input['sms']) ? $input['sms'] : array();
        $provider = sanitize_key($sms['provider'] ?? 'turbosms');
        if (!in_array($provider, array('turbosms', 'smsfly'), true)) $provider = 'turbosms';

        $raw_phones = $sms['phones'] ?? '';
        if (is_string($raw_phones)) {
            $raw_phones = preg_split('/[\r\n,;]+/', $raw_phones);
        }
        $phones = array();
        foreach ((array) $raw_phones as $phone) {
            $phone = preg_replace('/[^0-9]/', '', (string) $phone);
            if (strlen($phone) === 10 && strpos($phone, '0') === 0) $phone = '38' . $phone;
            if (strlen($phone) >= 10 && strlen($phone) <= 15) $phones[] = $phone;
        }
        $phones = array_slice(array_values(array_unique($phones)), 0, 5);

        update_option('uapm_sms_settings', array(
            'enabled' => !empty($sms['enabled']) ? 1 : 0,
            'provider' => $provider,
            'senderName' => sanitize_text_field($sms['senderName'] ?? ''),
            'phones' => $phones,
            'notifyFreemius' => !empty($sms['notifyFreemius']) ? 1 : 0,
            'notifyKonvert' => !empty($sms['notifyKonvert']) ? 1 : 0,
        ), false);

        $token = trim((string) ($input['sms_api_token'] ?? ''));
        if ($token !== '') {
            update_option('uapm_sms_api_token', sanitize_text_field($token), false);
        }

        update_option('uapm_tg_enabled', !empty($input['tg_enabled']) ? 1 : 0, false);

        $tg_token = trim((string) ($input['tg_bot_token'] ?? ''));
        if ($tg_token !== '') {
            update_option('uapm_tg_bot_token', sanitize_text_field($tg_token), false);
        }
        $raw_chats = (string) ($input['tg_chat_ids'] ?? '');
        $chat_ids = preg_split('/[\r\n,;]+/', $raw_chats);
        $valid_chats = array();
        foreach ((array) $chat_ids as $chat_id) {
            $chat_id = trim($chat_id);
            if (preg_match('/^-?[0-9]{1,20}$/', $chat_id)) $valid_chats[] = $chat_id;
        }
        $valid_chats = array_slice(array_values(array_unique($valid_chats)), 0, 3);
        update_option('uapm_tg_chat_ids', implode("\n", $valid_chats), false);
    }

    public static function on_konvert_payment($payment_id, $data = array()) {
        if (!class_exists('\UAPM_Payments')) return;
        $payment = \UAPM_Payments::get(absint($payment_id));
        if (!$payment) return;
        $method = strtolower((string) ($payment->payment_method ?? ''));
        if (strpos($method, 'privat') === false && strpos($method, 'konvert') === false) return;

        $project = class_exists('\UAPM_Projects') ? \UAPM_Projects::get((int) $payment->project_id) : null;
        $project_name = $project ? (string) $project->name : 'UA Project Manager';
        $target = (string) ($payment->activation_target ?? $payment->customer_email ?? '');
        self::send($project_name, (float) ($payment->amount ?? 0), (string) ($payment->currency ?? 'UAH'), 'konvert', $target, 'konvert-payment-' . absint($payment_id));
        self::send_telegram($project_name, (float) ($payment->amount ?? 0), (string) ($payment->currency ?? 'UAH'), 'konvert', $target, 'konvert-payment-' . absint($payment_id));
    }

    public static function on_freemius_payment($service_id, $email, $amount, $currency, $environment, $event, $license_id, $payment_event_id = '') {
        if ($event !== 'payment.created' || $environment === 'sandbox' || (float) $amount <= 0) return;
        $service = UPB_Services::get(absint($service_id));
        $project_name = is_array($service) ? (string) ($service['name'] ?? 'UA Project Manager') : 'UA Project Manager';
        self::send($project_name, (float) $amount, (string) $currency, 'freemius', (string) $email, 'freemius-payment-' . absint($service_id) . '-' . sanitize_key($payment_event_id !== '' ? $payment_event_id : $license_id));
        self::send_telegram($project_name, (float) $amount, (string) $currency, 'freemius', (string) $email, 'freemius-payment-' . absint($service_id) . '-' . sanitize_key($payment_event_id !== '' ? $payment_event_id : $license_id));
    }

    public static function send($project_name, $amount, $currency, $method, $target, $dedupe_key = '') {
        $settings = self::settings();
        $token = defined('UAPM_SMS_API_TOKEN') ? trim((string) UAPM_SMS_API_TOKEN) : trim((string) get_option('uapm_sms_api_token', ''));
        if (empty($settings['enabled']) || $token === '' || empty($settings['phones'])) return;
        if ($method === 'freemius' && empty($settings['notifyFreemius'])) return;
        if ($method === 'konvert' && empty($settings['notifyKonvert'])) return;

        $phones = array();
        foreach ((array) $settings['phones'] as $phone) {
            $phone = preg_replace('/[^0-9]/', '', (string) $phone);
            if (strlen($phone) === 10 && strpos($phone, '0') === 0) $phone = '38' . $phone;
            if ($phone !== '') $phones[] = $phone;
        }
        $phones = array_slice(array_values(array_unique($phones)), 0, 5);
        if (!$phones) return;

        if ($dedupe_key !== '') {
            $transient = 'uapm_sms_' . md5($dedupe_key);
            if (get_transient($transient)) return;
            set_transient($transient, 1, 30 * DAY_IN_SECONDS);
        }

        $text = sprintf('Оплата (%s): %s - %s %s. %s', strtoupper($method), sanitize_text_field($project_name), number_format((float) $amount, 2, '.', ''), sanitize_text_field($currency), sanitize_text_field($target));
        $provider = sanitize_key($settings['provider'] ?? 'turbosms');
        $sender = sanitize_text_field($settings['senderName'] ?? '');

        if ($provider === 'smsfly') {
            foreach ($phones as $phone) {
                wp_remote_post('https://sms-fly.ua/api/v2/api.php', array(
                    'timeout' => 5,
                    'blocking' => false,
                    'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
                    'body' => wp_json_encode(array(
                        'auth' => array('key' => $token),
                        'action' => 'SENDMESSAGE',
                        'data' => array(
                            'recipient' => $phone,
                            'channels' => array('sms'),
                            'sms' => array('source' => $sender !== '' ? $sender : '%', 'text' => $text),
                        ),
                    )),
                ));
            }
            return;
        }

        wp_remote_post('https://api.turbosms.ua/message/send.json', array(
            'timeout' => 5,
            'blocking' => false,
            'headers' => array('Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token),
            'body' => wp_json_encode(array(
                'sender' => $sender !== '' ? $sender : 'InfoMSG',
                'recipients' => $phones,
                'sms' => array('text' => $text),
            )),
        ));
    }

    /** Send a safe diagnostic message using the currently saved Telegram settings. */
    public static function handle_telegram_test() {
        if (!current_user_can('manage_options')) {
            wp_die('Недостатньо прав для цієї дії.', 403);
        }
        check_admin_referer('uapm_test_telegram');

        $status = 'error';
        $code = 0;
        $detail = '';
        $token = trim((string) get_option('uapm_tg_bot_token', ''));
        $chats = self::telegram_chat_ids();

        if (!get_option('uapm_tg_enabled', 0)) {
            $detail = 'Telegram вимкнено в налаштуваннях.';
        } elseif ($token === '') {
            $detail = 'Токен бота не збережений.';
        } elseif (empty($chats)) {
            $detail = 'Не вказано коректний числовий Chat ID.';
        } else {
            $all_sent = true;
            foreach ($chats as $chat_id) {
                $response = wp_remote_post('https://api.telegram.org/bot' . $token . '/sendMessage', array(
                    'timeout' => 15,
                    'blocking' => true,
                    'headers' => array('Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'),
                    'body' => array(
                        'chat_id' => $chat_id,
                        'text' => 'Тест UA Project Manager: Telegram-сповіщення працюють.',
                        'disable_web_page_preview' => 1,
                    ),
                ));

                if (is_wp_error($response)) {
                    $all_sent = false;
                    $detail = $response->get_error_message();
                    continue;
                }

                $code = (int) wp_remote_retrieve_response_code($response);
                $body = json_decode((string) wp_remote_retrieve_body($response), true);
                if ($code < 200 || $code >= 300 || !is_array($body) || empty($body['ok'])) {
                    $all_sent = false;
                    $detail = is_array($body)
                        ? sanitize_text_field($body['description'] ?? 'Telegram API повернув помилку.')
                        : 'Некоректна відповідь Telegram API.';
                }
            }

            if ($all_sent) {
                $status = 'success';
                $detail = 'Telegram API підтвердив доставку для всіх вказаних Chat ID.';
            }
        }

        $redirect = wp_get_referer();
        if (!$redirect) {
            $redirect = admin_url('admin.php?page=uapm-pay-box');
        }
        $redirect = wp_validate_redirect($redirect, admin_url());
        $redirect = add_query_arg(array(
            'uapm_tg_test' => $status,
            'uapm_tg_code' => $code,
            'uapm_tg_detail' => $detail,
        ), $redirect);
        wp_safe_redirect($redirect);
        exit;
    }

    /** Send a Telegram alert when a Cloud Agent task is waiting for administrator approval. */
    public static function on_cloud_agent_approval($task_id, $action, $target = '') {
        if (!get_option('uapm_tg_enabled', 0)) { return; }
        $token = trim((string) get_option('uapm_tg_bot_token', ''));
        $chats = self::telegram_chat_ids();
        $task_id = absint($task_id);
        if ($token === '' || empty($chats) || !$task_id) { return; }

        $dedupe = 'uapm_tg_agent_approval_' . $task_id;
        if (get_transient($dedupe)) { return; }

        $url = admin_url('admin.php?page=uapm-cloud-agent');
        $text = sprintf(
            "⚠️ UA Cloud Agent: потрібне підтвердження\nЗавдання #%d\nДія: %s\nСайт: %s\nВідкрити та підтвердити: %s",
            $task_id,
            sanitize_text_field($action),
            sanitize_text_field($target !== '' ? $target : home_url('/')),
            esc_url_raw($url)
        );

        $all_sent = true;
        foreach ($chats as $chat_id) {
            $response = wp_remote_post('https://api.telegram.org/bot' . $token . '/sendMessage', array(
                'timeout' => 12,
                'blocking' => true,
                'headers' => array('Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'),
                'body' => array('chat_id' => $chat_id, 'text' => $text, 'disable_web_page_preview' => 1),
            ));
            if (is_wp_error($response)) {
                $all_sent = false;
                error_log('UAPM Telegram approval notification failed: ' . $response->get_error_message());
                continue;
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            if ($code < 200 || $code >= 300 || empty($body['ok'])) {
                $all_sent = false;
                $description = is_array($body) ? sanitize_text_field($body['description'] ?? 'Telegram API returned an unsuccessful response.') : 'Invalid Telegram API response.';
                error_log('UAPM Telegram approval notification failed (HTTP ' . $code . '): ' . $description);
            }
        }

        // Deduplicate only after Telegram confirms delivery; failed sends can be retried.
        if ($all_sent) {
            set_transient($dedupe, 1, 30 * DAY_IN_SECONDS);
        }
    }

    /** Send free Telegram push alerts independently from the optional SMS gateway. */
    private static function send_telegram($project_name, $amount, $currency, $method, $target, $dedupe_key = '') {
        if (!get_option('uapm_tg_enabled', 0)) return;
        $token = trim((string) get_option('uapm_tg_bot_token', ''));
        $chats = self::telegram_chat_ids();
        if ($token === '' || empty($chats)) return;

        if ($dedupe_key !== '') {
            $transient = 'uapm_tg_' . md5($dedupe_key);
            if (get_transient($transient)) return;
            set_transient($transient, 1, 30 * DAY_IN_SECONDS);
        }

        $text = sprintf(
            "💳 Нова оплата (%s)\nПроєкт: %s\nСума: %s %s\nАктивація: %s",
            strtoupper(sanitize_key($method)),
            sanitize_text_field($project_name),
            number_format((float) $amount, 2, '.', ''),
            sanitize_text_field($currency),
            sanitize_text_field($target)
        );

        foreach ($chats as $chat_id) {
            wp_remote_post('https://api.telegram.org/bot' . $token . '/sendMessage', array(
                'timeout' => 5,
                'blocking' => false,
                'headers' => array('Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'),
                'body' => array('chat_id' => $chat_id, 'text' => $text),
            ));
        }
    }
}

