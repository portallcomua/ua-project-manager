<?php
/**
 * Pay Box device registration and FREE device-limit enforcement.
 *
 * @package UA_Project_Manager
 */

namespace UAPM\PayBox;

if (!defined('ABSPATH')) {
    exit;
}

final class UPB_Devices {

    const DB_VERSION = '1.1.0';
    const FREE_DEVICE_LIMIT = 2;
    const DEVICE_TTL_DAYS = 30;

    public static function init() {
        self::maybe_install_schema();
        add_action('rest_api_init', array(__CLASS__, 'register_routes'), 25);
    }

    private static function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'upb_devices';
    }

    public static function maybe_install_schema() {
        if (get_option('upb_devices_db_version') === self::DB_VERSION) {
            return;
        }

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            service_id bigint(20) unsigned NOT NULL,
            device_id char(36) NOT NULL,
            group_id char(36) NOT NULL DEFAULT '',
            network_id char(64) NOT NULL DEFAULT '',
            device_name varchar(120) NOT NULL DEFAULT '',
            app_version varchar(32) NOT NULL DEFAULT '',
            slot smallint(5) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'active',
            last_seen datetime NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY service_device (service_id,device_id),
            KEY service_network_status (service_id,network_id,status),
            KEY last_seen (last_seen)
        ) {$charset};";

        dbDelta($sql);
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($exists === $table) {
            update_option('upb_devices_db_version', self::DB_VERSION, false);
        }
    }

    public static function register_routes() {
        register_rest_route('upb/v1', '/device/register', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'register_device'),
            'permission_callback' => '__return_true',
        ));
    }

    private static function is_uuid($value) {
        return is_string($value) && (bool) preg_match(
            '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i',
            $value
        );
    }

    private static function response($allowed, $premium, $count, $network_id, $slot = 0, $message = '') {
        return new \WP_REST_Response(array(
            'success' => true,
            'allowed' => (bool) $allowed,
            'premium' => (bool) $premium,
            'device_count' => (int) $count,
            'device_limit' => self::FREE_DEVICE_LIMIT,
            'network_id' => (string) $network_id,
            'slot' => (int) $slot,
            'message' => (string) $message,
        ), 200);
    }

    public static function register_device(\WP_REST_Request $request) {
        if (!class_exists(__NAMESPACE__ . '\\UPB_Services') || !class_exists(__NAMESPACE__ . '\\UPB_Freemius')) {
            return new \WP_REST_Response(array(
                'success' => false,
                'message' => 'Pay Box license services are unavailable.',
            ), 503);
        }

        $service_slug = sanitize_text_field((string) $request->get_param('service'));
        $service_id = function_exists(__NAMESPACE__ . '\\upb_service_id')
            ? upb_service_id($service_slug)
            : (function_exists('upb_service_id') ? \upb_service_id($service_slug) : 0);
        $service = $service_id ? UPB_Services::get($service_id) : null;
        if (!$service || empty($service['enabled']) || (($service['service_type'] ?? 'license') !== 'license')) {
            return new \WP_REST_Response(array(
                'success' => false,
                'message' => 'Active license service was not found.',
            ), 404);
        }

        $device_id = strtolower(sanitize_text_field((string) $request->get_param('device_id')));
        if (!self::is_uuid($device_id)) {
            return new \WP_REST_Response(array(
                'success' => false,
                'message' => 'A valid device_id UUID value is required.',
            ), 400);
        }

        $group_id = strtolower(sanitize_text_field((string) $request->get_param('group_id')));
        if (!self::is_uuid($group_id)) {
            $group_id = '';
        }

        $remote_ip = '';
        foreach (array('HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP') as $proxy_header) {
            if (!empty($_SERVER[$proxy_header])) {
                $candidate_ip = sanitize_text_field(wp_unslash($_SERVER[$proxy_header]));
                if (filter_var($candidate_ip, FILTER_VALIDATE_IP)) {
                    $remote_ip = $candidate_ip;
                    break;
                }
            }
        }
        if ('' === $remote_ip && isset($_SERVER['REMOTE_ADDR'])) {
            $remote_ip = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
        }
        if (!filter_var($remote_ip, FILTER_VALIDATE_IP)) {
            return new \WP_REST_Response(array(
                'success' => false,
                'message' => 'The server could not identify the network address.',
            ), 503);
        }
        // Store only a salted hash, never the visitor's raw public IP address.
        $network_id = hash_hmac('sha256', $remote_ip, wp_salt('auth'));

        $device_name = sanitize_text_field((string) $request->get_param('device_name'));
        $device_name = function_exists('mb_substr') ? mb_substr($device_name, 0, 120) : substr($device_name, 0, 120);
        $app_version = sanitize_text_field((string) $request->get_param('app_version'));
        $app_version = substr($app_version, 0, 32);
        $email = sanitize_email((string) $request->get_param('email'));
        $domain = UPB_Freemius::normalize_domain((string) $request->get_param('domain'));

        $premium = false;
        if (is_email($email)) {
            $premium = (bool) UPB_Freemius::get_email_license((int) $service_id, $email);
        }
        if (!$premium && '' !== $domain) {
            $premium = (bool) UPB_Freemius::get_domain_license((int) $service_id, $domain);
        }

        global $wpdb;
        $table = self::table_name();
        $now = gmdate('Y-m-d H:i:s');
        $cutoff = gmdate('Y-m-d H:i:s', time() - (self::DEVICE_TTL_DAYS * DAY_IN_SECONDS));
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE service_id = %d AND device_id = %s LIMIT 1",
            (int) $service_id,
            $device_id
        ));

        $other_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE service_id = %d AND network_id = %s AND device_id <> %s
             AND status = 'active' AND last_seen >= %s",
            (int) $service_id,
            $network_id,
            $device_id,
            $cutoff
        ));

        $same_network = $existing && hash_equals((string) $existing->network_id, $network_id);
        $fresh = $existing && (string) $existing->last_seen >= $cutoff;
        $existing_slot = $same_network && $fresh && 'active' === $existing->status
            ? (int) $existing->slot
            : 0;

        if (!$premium && $existing_slot > self::FREE_DEVICE_LIMIT) {
            if ($other_count >= self::FREE_DEVICE_LIMIT) {
                $wpdb->update(
                    $table,
                    array('status' => 'blocked', 'last_seen' => $now),
                    array('id' => (int) $existing->id),
                    array('%s', '%s'),
                    array('%d')
                );
                return self::response(
                    false,
                    false,
                    $other_count,
                    $network_id,
                    $existing_slot,
                    'The FREE plan allows two computers on the same network. Activate PRO to add another device.'
                );
            }
            $existing_slot = $other_count + 1;
        }

        if (!$premium && !$existing_slot && $other_count >= self::FREE_DEVICE_LIMIT) {
            if ($existing) {
                $wpdb->update(
                    $table,
                    array(
                        'network_id' => $network_id,
                        'group_id' => $group_id,
                        'status' => 'blocked',
                        'last_seen' => $now,
                    ),
                    array('id' => (int) $existing->id),
                    array('%s', '%s', '%s', '%s'),
                    array('%d')
                );
            }
            return self::response(
                false,
                false,
                $other_count,
                $network_id,
                0,
                'The FREE plan allows two computers on the same network. Activate PRO to add another device.'
            );
        }

        $slot = $existing_slot ?: ($other_count + 1);
        $record = array(
            'service_id' => (int) $service_id,
            'device_id' => $device_id,
            'group_id' => $group_id,
            'network_id' => $network_id,
            'device_name' => $device_name,
            'app_version' => $app_version,
            'slot' => $slot,
            'status' => 'active',
            'last_seen' => $now,
        );

        if ($existing) {
            $saved = $wpdb->update(
                $table,
                $record,
                array('id' => (int) $existing->id),
                array('%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s'),
                array('%d')
            );
        } else {
            $record['created_at'] = $now;
            $saved = $wpdb->insert(
                $table,
                $record,
                array('%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s')
            );
        }

        if (false === $saved) {
            return new \WP_REST_Response(array(
                'success' => false,
                'message' => 'Could not save the device registration.',
            ), 500);
        }

        return self::response(
            true,
            $premium,
            $other_count + 1,
            $network_id,
            $slot,
            $premium
                ? 'PRO device registered.'
                : 'FREE device registered.'
        );
    }
}

