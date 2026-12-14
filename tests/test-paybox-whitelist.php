<?php
/**
 * Regression tests for Pay Box whitelist resolution across duplicate service records.
 *
 * Run with: php tests/test-paybox-whitelist.php
 */
namespace {
    define('ABSPATH', __DIR__ . '/');
    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
    function sanitize_email($value) { return filter_var((string) $value, FILTER_SANITIZE_EMAIL); }
}

namespace UAPM\PayBox {
    class UPB_Services {
        public static $items = array();

        public static function get($id) {
            return self::$items[(int) $id] ?? null;
        }

        public static function all() {
            return self::$items;
        }
    }
}

namespace {
    require dirname(__DIR__) . '/includes/embedded/pay-box/class-upb-freemius.php';

    function upb_whitelist_assert($condition, $message) {
        if (!$condition) {
            fwrite(STDERR, "FAIL: " . $message . PHP_EOL);
            exit(1);
        }
    }

    \UAPM\PayBox\UPB_Services::$items = array(
        14 => array(
            'id' => 14,
            'slug' => 'ua-book-encyclopedia',
            'service_type' => 'license',
            'whitelist_emails' => '',
            'whitelist_domains' => '',
        ),
        27 => array(
            'id' => 27,
            'slug' => 'ua-book-encyclopedia',
            'service_type' => 'license',
            'whitelist_emails' => "reader@example.com\n",
            'whitelist_domains' => "https://www.bookmarket.pp.ua/\n",
        ),
        28 => array(
            'id' => 28,
            'slug' => 'ua-book-encyclopedia',
            'service_type' => 'advertising',
            'whitelist_emails' => 'blocked@example.com',
            'whitelist_domains' => 'blocked.example',
        ),
        29 => array(
            'id' => 29,
            'slug' => 'another-plugin',
            'service_type' => 'license',
            'whitelist_emails' => 'other@example.com',
            'whitelist_domains' => 'other.example',
        ),
    );

    upb_whitelist_assert(
        \UAPM\PayBox\UPB_Freemius::is_whitelisted(14, '', 'https://bookmarket.pp.ua/path'),
        'domain whitelist on a duplicate service record grants access to the canonical service'
    );
    upb_whitelist_assert(
        \UAPM\PayBox\UPB_Freemius::is_whitelisted(14, 'reader@example.com', ''),
        'email whitelist on a duplicate service record grants access to the canonical service'
    );
    upb_whitelist_assert(
        !\UAPM\PayBox\UPB_Freemius::is_whitelisted(14, '', 'unlisted.example'),
        'unlisted domains remain blocked'
    );
    upb_whitelist_assert(
        !\UAPM\PayBox\UPB_Freemius::is_whitelisted(14, 'blocked@example.com', ''),
        'advertising records are not treated as license whitelist records'
    );
    upb_whitelist_assert(
        !\UAPM\PayBox\UPB_Freemius::is_whitelisted(14, '', 'other.example'),
        'whitelists from different product slugs do not leak across services'
    );

    echo "UA Pay Box whitelist regression tests passed." . PHP_EOL;
}
