<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Public helper for other UA Project Manager modules to send payment SMS alerts.
 * The API token remains server-side inside UPB_SMS.
 */
if (!function_exists('uapm_send_payment_sms_alert')) {
    function uapm_send_payment_sms_alert($project_name, $amount, $currency, $method, $target) {
        if (class_exists('\\UAPM\\PayBox\\UPB_SMS')) {
            \\UAPM\\PayBox\\UPB_SMS::send($project_name, $amount, $currency, $method, $target);
        }
    }
}
