<?php
/**
 * Regression tests for UA Admin Menu's one-domain-plus-localhost license policy.
 * Run with: php tests/test-domain-license.php
 */
define('ABSPATH', __DIR__ . '/');

function wp_parse_url($url, $component = -1) {
    return parse_url($url, $component);
}

require dirname(__DIR__) . '/includes/embedded/pay-box/class-upb-freemius.php';
require dirname(__DIR__) . '/includes/embedded/pay-box/class-upb-premium.php';

function upb_assert($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: " . $message . PHP_EOL);
        exit(1);
    }
}

$cases = array(
    'https://example.com/' => 'example.com',
    'https://www.example.com/path' => 'example.com',
    'http://localhost:8080/' => 'localhost',
    'http://127.0.0.1:8080/' => '127.0.0.1',
    'http://dev-site.local/' => 'dev-site.local',
    'http://test-site.test/' => 'test-site.test',
);
foreach ($cases as $url => $expected) {
    upb_assert(\UAPM\PayBox\UPB_Freemius::normalize_domain($url) === $expected, 'normalize domain: ' . $url);
}

upb_assert(\UAPM\PayBox\UPB_Premium::is_local_domain('localhost'), 'localhost is local');
upb_assert(\UAPM\PayBox\UPB_Premium::is_local_domain('127.0.0.1'), 'loopback IPv4 is local');
upb_assert(\UAPM\PayBox\UPB_Premium::is_local_domain('dev-site.local'), '.local is local');
upb_assert(\UAPM\PayBox\UPB_Premium::is_local_domain('test-site.test'), '.test is local');
upb_assert(!\UAPM\PayBox\UPB_Premium::is_local_domain('example.com'), 'public domains are not local');

echo "UA Pay Box domain license tests: OK" . PHP_EOL;
