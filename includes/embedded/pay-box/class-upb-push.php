<?php
namespace UAPM\\PayBox;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Native Android push notifications via Firebase Cloud Messaging HTTP v1.
 * Device tokens are private and tied to authenticated WordPress administrators.
 */
class UPB_Push {
    const SETTINGS_OPTION = 'uapm_push_settings';
    const DEVICES_OPTION = 'uapm_fcm_devices';

    public static function init() {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action('uapm_payment_request_created', array(__CLASS__, 'on_konvert_payment'), 20, 2);
        add_action('uapm_freemius_payment_received', array(__CLASS__, 'on_freemius_payment'), 20, 8);
        add_action('uapm_push_send_queued', array(__CLASS__, 'send_queued'), 10, 1);
    }

    private static function settings() {
        $value = get_option(self::SETTINGS_OPTION, array());
        return is_array($value) ? $value : array();
    }

    public static function render_fields() {
        $settings = self::settings();
        $enabled = !empty($settings['enabled']);
        $saved = defined('UAPM_FCM_SERVICE_ACCOUNT_JSON') || !empty($settings['service_account_json']);
        $devices = get_option(self::DEVICES_OPTION, array());
        $count = 0;
        foreach ((array) $devices as $user_devices) {
            $count += count((array) $user_devices);
        }
        ?>
        <tr>
            <th scope="row">Push у застосунок UA Project Manager</th>
            <td>
                <label><input type="checkbox" name="opt[uapm_push_enabled]" value="1" <?php checked($enabled); ?>> Увімкнути push-сповіщення</label>
                <p class="description">Надсилання на Android-застосунок, навіть коли він закритий. Події: нова заявка Privat Konvert і підтверджена Freemius-оплата. Зареєстрованих пристроїв: <?php echo (int) $count; ?>.</p>
                <p><label for="uapm-fcm-service-account"><strong>Firebase Service Account JSON</strong></label></p>
                <textarea id="uapm-fcm-service-account" name="opt[uapm_fcm_service_account_json]" rows="5" class="large-text code" autocomplete="off" placeholder="<?php echo esc_attr($saved ? 'Ключ уже збережено на сервері — залиште порожнім, щоб не змінювати.' : 'Вставте вміст service-account.json із Firebase Console.'); ?>"></textarea>
                <p class="description">Ключ зберігається тільки на сервері WordPress і не передається в застосунок. Можна задати його через константу UAPM_FCM_SERVICE_ACCOUNT_JSON у wp-config.php. Для Android APK окремо потрібен google-services.json у налаштуваннях збірки застосунку.</p>
            </td>
        </tr>
        <?php
    }

    public static function save_from_post($input) {
        $input = is_array($input) ? $input : array();
        $old = self::settings();
        $settings = array(
            'enabled' => !empty($input['uapm_push_enabled']) ? 1 : 0,
            'service_account_json' => (string) ($old['service_account_json'] ?? ''),
        );
        $raw = trim((string) ($input['uapm_fcm_service_account_json'] ?? ''));
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && !empty($decoded['project_id']) && !empty($decoded['client_email']) && !empty($decoded['private_key'])) {
                $settings['service_account_json'] = $raw;
                delete_option('uapm_push_config_error');
            } else {
                update_option('uapm_push_config_error', 'Firebase JSON не збережено: перевірте project_id, client_email і private_key.', false);
            }
        }
        update_option(self::SETTINGS_OPTION, $settings, false);
    }

    public static function register_routes() {
        register_rest_route('uapm/v1', '/push/register', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'register_device'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            },
            'args' => array(
                'token' => array('required' => true, 'type' => 'string'),
                'platform' => array('required' => false, 'type' => 'string'),
            ),
        ));
        register_rest_route('uapm/v1', '/push/unregister', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'unregister_device'),
            'permission_callback' => function () {
                return current_user_can('manage_options');
            },
            'args' => array('token' => array('required' => true, 'type' => 'string')),
        ));
    }

    public static function register_device($request) {
        $token = trim((string) $request->get_param('token'));
        if (strlen($token) < 40 || strlen($token) > 4096) {
            return new \\WP_Error('uapm_push_invalid_token', 'Некоректний push-токен.', array('status' => 400));
        }
        $user_id = get_current_user_id();
        if (!$user_id || !user_can($user_id, 'manage_options')) {
            return new \\WP_Error('uapm_push_forbidden', 'Реєстрація доступна лише адміністратору.', array('status' => 403));
        }
        $devices = get_option(self::DEVICES_OPTION, array());
        if (!is_array($devices)) $devices = array();
        if (!isset($devices[$user_id]) || !is_array($devices[$user_id])) $devices[$user_id] = array();
        $devices[$user_id][md5($token)] = array(
            'token' => $token,
            'platform' => sanitize_key((string) $request->get_param('platform') ?: 'android'),
            'updated_at' => time(),
        );
        if (count($devices[$user_id]) > 8) {
            uasort($devices[$user_id], function ($a, $b) {
                return (int) ($b['updated_at'] ?? 0) <=> (int) ($a['updated_at'] ?? 0);
            });
            $devices[$user_id] = array_slice($devices[$user_id], 0, 8, true);
        }
        update_option(self::DEVICES_OPTION, $devices, false);
        return rest_ensure_response(array('success' => true, 'registered' => true));
    }

    public static function unregister_device($request) {
        $token = trim((string) $request->get_param('token'));
        $user_id = get_current_user_id();
        $devices = get_option(self::DEVICES_OPTION, array());
        if (isset($devices[$user_id][md5($token)])) {
            unset($devices[$user_id][md5($token)]);
            update_option(self::DEVICES_OPTION, $devices, false);
        }
        return rest_ensure_response(array('success' => true, 'registered' => false));
    }

    public static function on_konvert_payment($payment_id, $data = array()) {
        if (!class_exists('\\\\UAPM_Payments')) return;
        $payment = \\UAPM_Payments::get(absint($payment_id));
        if (!$payment) return;
        $method = strtolower((string) ($payment->payment_method ?? ''));
        if (strpos($method, 'privat') === false && strpos($method, 'konvert') === false) return;
        $project = class_exists('\\\\UAPM_Projects') ? \\UAPM_Projects::get((int) $payment->project_id) : null;
        $name = $project ? (string) $project->name : 'UA Project Manager';
        $target = (string) ($payment->activation_target ?? $payment->customer_email ?? '');
        self::queue_notification($name, (float) ($payment->amount ?? 0), (string) ($payment->currency ?? 'UAH'), 'Privat Konvert', $target, 'konvert-' . absint($payment_id));
    }

    public static function on_freemius_payment($service_id, $email, $amount, $currency, $environment, $event, $license_id, $payment_event_id = '') {
        if ($event !== 'payment.created' || $environment === 'sandbox' || (float) $amount <= 0) return;
        $service = UPB_Services::get(absint($service_id));
        $name = is_array($service) ? (string) ($service['name'] ?? 'UA Project Manager') : 'UA Project Manager';
        $key = 'freemius-' . absint($service_id) . '-' . sanitize_key($payment_event_id !== '' ? $payment_event_id : $license_id);
        self::queue_notification($name, (float) $amount, (string) $currency, 'Freemius', (string) $email, $key);
    }

    private static function queue_notification($project, $amount, $currency, $method, $target, $key) {
        $settings = self::settings();
        if (empty($settings['enabled'])) return;
        $credentials = self::service_account();
        if (!$credentials) return;
        $transient = 'uapm_push_event_' . md5($key);
        if (get_transient($transient)) return;
        set_transient($transient, 1, 30 * DAY_IN_SECONDS);
        $payload = array(
            'project' => sanitize_text_field($project),
            'amount' => number_format((float) $amount, 2, '.', ''),
            'currency' => sanitize_text_field($currency),
            'method' => sanitize_text_field($method),
            'target' => sanitize_text_field($target),
        );
        wp_schedule_single_event(time() + 5, 'uapm_push_send_queued', array($payload));
    }

    public static function send_queued($payload) {
        $payload = is_array($payload) ? $payload : array();
        $title = 'UA Project Manager — нова оплата';
        $body = sprintf('%s: %s %s · %s', (string) ($payload['project'] ?? 'Проєкт'), (string) ($payload['amount'] ?? '0'), (string) ($payload['currency'] ?? ''), (string) ($payload['method'] ?? ''));
        self::send_fcm($title, $body, $payload);
    }

    private static function service_account() {
        $raw = defined('UAPM_FCM_SERVICE_ACCOUNT_JSON') ? (string) UAPM_FCM_SERVICE_ACCOUNT_JSON : (string) (self::settings()['service_account_json'] ?? '');
        $json = json_decode($raw, true);
        if (!is_array($json) || empty($json['project_id']) || empty($json['client_email']) || empty($json['private_key'])) return array();
        return $json;
    }

    private static function b64url($value) {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function access_token($service) {
        $cached = get_transient('uapm_fcm_oauth_token');
        if (is_array($cached) && !empty($cached['token'])) return $cached['token'];
        if (!function_exists('openssl_sign')) return '';
        $now = time();
        $header = self::b64url(wp_json_encode(array('alg' => 'RS256', 'typ' => 'JWT')));
        $claims = self::b64url(wp_json_encode(array(
            'iss' => $service['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => $service['token_uri'] ?? 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        )));
        $unsigned = $header . '.' . $claims;
        $signature = '';
        $key = openssl_pkey_get_private($service['private_key']);
        if (!$key || !openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) return '';
        $jwt = $unsigned . '.' . self::b64url($signature);
        $response = wp_remote_post($service['token_uri'] ?? 'https://oauth2.googleapis.com/token', array(
            'timeout' => 10,
            'headers' => array('Content-Type' => 'application/x-www-form-urlencoded'),
            'body' => array(
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ),
        ));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return '';
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($data['access_token'])) return '';
        set_transient('uapm_fcm_oauth_token', array('token' => $data['access_token']), 3300);
        return $data['access_token'];
    }

    private static function send_fcm($title, $body, $payload) {
        $service = self::service_account();
        if (!$service) return;
        $access = self::access_token($service);
        if (!$access) return;
        $devices = get_option(self::DEVICES_OPTION, array());
        if (!is_array($devices)) return;
        $endpoint = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($service['project_id']) . '/messages:send';
        foreach ($devices as $user_devices) {
            foreach ((array) $user_devices as $hash => $device) {
                $token = (string) ($device['token'] ?? '');
                if ($token === '') continue;
                $response = wp_remote_post($endpoint, array(
                    'timeout' => 10,
                    'headers' => array(
                        'Authorization' => 'Bearer ' . $access,
                        'Content-Type' => 'application/json; charset=utf-8',
                    ),
                    'body' => wp_json_encode(array(
                        'message' => array(
                            'token' => $token,
                            'notification' => array('title' => $title, 'body' => $body),
                            'data' => array(
                                'project' => (string) ($payload['project'] ?? ''),
                                'method' => (string) ($payload['method'] ?? ''),
                                'target' => (string) ($payload['target'] ?? ''),
                            ),
                            'android' => array('priority' => 'HIGH'),
                        ),
                    )),
                ));
                if (is_wp_error($response)) continue;
                $code = wp_remote_retrieve_response_code($response);
                if ($code === 404 || $code === 410) {
                    foreach ($devices as $uid => $items) {
                        if (isset($devices[$uid][$hash])) unset($devices[$uid][$hash]);
                    }
                }
            }
        }
        update_option(self::DEVICES_OPTION, $devices, false);
    }
}
