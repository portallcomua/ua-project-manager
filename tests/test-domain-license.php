<?php
/**
 * Regression tests for UA Admin Menu's one-domain-plus-localhost license policy.
 * Run with: php tests/test-domain-license.php
 */
namespace {
    define('ABSPATH', __DIR__ . '/');

    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
    function sanitize_email($value) { return filter_var((string) $value, FILTER_SANITIZE_EMAIL); }
    function is_email($value) { return (bool) filter_var((string) $value, FILTER_VALIDATE_EMAIL); }
    function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
    function absint($value) { return abs((int) $value); }
    function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\\-]/', '', (string) $value)); }
    function current_time($type, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
}

namespace UAPM\PayBox {
    class UPB_Services {
        public static function get($id) {
            return array('slug' => 'ua-admin-menu', 'whitelist_emails' => '', 'whitelist_domains' => '');
        }

        public static function all() {
            return array();
        }
    }
}

namespace {
    class UAAM_Test_WPDB {
        public $prefix = 'wp_';
        public $rows = array();

        public function prepare($query, ...$args) {
            return array('query' => $query, 'args' => $args);
        }

        public function get_row($prepared) {
            $query = $prepared['query'];
            $args = $prepared['args'];

            if (strpos($query, 'license_id=%s') !== false) {
                list($service_id, $email, $license_id) = $args;
                foreach ($this->rows as $row) {
                    if ((int) $row['service_id'] === (int) $service_id
                        && strtolower($row['email']) === strtolower($email)
                        && $row['license_id'] === $license_id) {
                        return (object) $row;
                    }
                }
                return null;
            }

            if (strpos($query, 'LOWER(domain)=LOWER(%s)') !== false) {
                list($service_id, $now, $domain) = $args;
                foreach ($this->rows as $row) {
                    if ((int) $row['service_id'] === (int) $service_id
                        && strtolower($row['domain']) === strtolower($domain)
                        && $this->is_valid($row, $now)) {
                        return (object) $row;
                    }
                }
                return null;
            }

            if (strpos($query, "domain=''") !== false) {
                list($service_id, $email, $now) = $args;
                foreach ($this->rows as $row) {
                    if ((int) $row['service_id'] === (int) $service_id
                        && strtolower($row['email']) === strtolower($email)
                        && $row['domain'] === ''
                        && $this->is_valid($row, $now)
                        && in_array($row['environment'], array('production', 'live', 'gift', '0', ''), true)) {
                        return (object) $row;
                    }
                }
                return null;
            }

            if (strpos($query, 'LOWER(email)=LOWER(%s)') !== false) {
                list($service_id, $email, $now) = $args;
                foreach ($this->rows as $row) {
                    if ((int) $row['service_id'] === (int) $service_id
                        && strtolower($row['email']) === strtolower($email)
                        && $this->is_valid($row, $now)) {
                        return (object) $row;
                    }
                }
            }
            return null;
        }

        public function insert($table, $record) {
            $record['id'] = count($this->rows) + 1;
            $record['domain'] = $record['domain'] ?? '';
            $this->rows[] = $record;
            return 1;
        }

        public function update($table, $record, $where) {
            foreach ($this->rows as &$row) {
                if ((int) $row['id'] === (int) $where['id']) {
                    $row = array_merge($row, $record);
                    unset($row);
                    return 1;
                }
            }
            unset($row);
            return 0;
        }

        public function get_var($prepared) {
            $query = $prepared['query'];
            $args = $prepared['args'];
            if (strpos($query, "domain<>''") === false) return null;
            list($service_id, $email, $domain, $now) = $args;
            foreach ($this->rows as $row) {
                if ((int) $row['service_id'] === (int) $service_id
                    && strtolower($row['email']) === strtolower($email)
                    && $row['domain'] !== ''
                    && strtolower($row['domain']) !== strtolower($domain)
                    && $this->is_valid($row, $now)) {
                    return $row['id'];
                }
            }
            return null;
        }

        public function query($prepared) {
            $query = $prepared['query'];
            $args = $prepared['args'];
            if (strpos($query, "SET status='revoked'") !== false) {
                list($updated_at, $service_id, $email, $domain, $legacy_email) = $args;
                $updated = 0;
                foreach ($this->rows as &$row) {
                    $same_bound_license = strtolower($row['email']) === strtolower($email)
                        && strtolower($row['domain']) === strtolower($domain);
                    $same_legacy_license = strtolower($row['email']) === strtolower($legacy_email);
                    if ((int) $row['service_id'] === (int) $service_id
                        && ($same_bound_license || $same_legacy_license)
                        && in_array($row['environment'], array('privat_konvert','manual','whitelist','gift'), true)) {
                        $row['status'] = 'revoked';
                        $row['updated_at'] = $updated_at;
                        $updated++;
                    }
                }
                unset($row);
                return $updated;
            }

            list($domain, $updated_at, $id) = $args;
            foreach ($this->rows as &$row) {
                if ((int) $row['id'] === (int) $id && $row['domain'] === '') {
                    $row['domain'] = $domain;
                    $row['updated_at'] = $updated_at;
                    unset($row);
                    return 1;
                }
            }
            unset($row);
            return 0;
        }

        private function is_valid($row, $now) {
            return $row['status'] === 'active'
                && ((int) $row['expires'] === 0 || (int) $row['expires'] > (int) $now)
                && in_array($row['environment'], array('production', 'live', 'privat_konvert', 'manual', 'gift', 'whitelist', '0', ''), true);
        }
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

    $wpdb = new UAAM_Test_WPDB();
    $wpdb->rows[] = array(
        'id' => 11, 'service_id' => 44, 'email' => 'buyer@example.com', 'domain' => '',
        'status' => 'active', 'expires' => 0, 'environment' => 'production', 'updated_at' => ''
    );
    $first = \UAPM\PayBox\UPB_Freemius::get_domain_bound_license(44, 'https://site-a.example', 'buyer@example.com');
    upb_assert($first && $wpdb->rows[0]['domain'] === 'site-a.example', 'first purchaser activation claims the public domain');

    $other_admin = \UAPM\PayBox\UPB_Freemius::get_domain_bound_license(44, 'site-a.example', 'admin@example.com');
    upb_assert((bool) $other_admin, 'other administrators on the claimed domain are authorized');

    $second_domain = \UAPM\PayBox\UPB_Freemius::get_domain_bound_license(44, 'site-b.example', 'buyer@example.com');
    upb_assert(!$second_domain, 'the same purchaser license cannot claim a second production domain');

    $legacy_db = new UAAM_Test_WPDB();
    $legacy_db->rows[] = array(
        'id' => 12, 'service_id' => 44, 'email' => 'domain:legacy.example', 'domain' => '',
        'status' => 'active', 'expires' => 0, 'environment' => 'privat_konvert', 'updated_at' => ''
    );
    $GLOBALS['wpdb'] = $legacy_db;
    $legacy = \UAPM\PayBox\UPB_Freemius::get_domain_bound_license(44, 'legacy.example', '');
    upb_assert((bool) $legacy, 'legacy Privat Konvert domain licenses remain valid');

    // Confirmed Privat Konvert for UA Admin Menu stores the purchaser email
    // on the one-domain license, allowing that same purchaser's localhost copy.
    $manual_db = new UAAM_Test_WPDB();
    $GLOBALS['wpdb'] = $manual_db;
    $activated = \UAPM\PayBox\UPB_Freemius::activate_manual_license(
        44, 'site-c.example', 'domain', 9999, 9.99, 'UAH', 'privat_konvert', 'buyer@example.com'
    );
    upb_assert($activated, 'UA Admin Menu Privat Konvert license activates for a purchaser email and domain');
    upb_assert(count($manual_db->rows) === 1
        && strtolower($manual_db->rows[0]['email']) === 'buyer@example.com'
        && $manual_db->rows[0]['domain'] === 'site-c.example'
        && (int) $manual_db->rows[0]['expires'] === 0,
        'Privat Konvert license is lifetime, email-linked, and bound to one public domain');

    $production_copy = \UAPM\PayBox\UPB_Freemius::get_domain_bound_license(44, 'site-c.example', 'admin@example.com');
    upb_assert((bool) $production_copy, 'all admins on the licensed production domain are authorized');
    $localhost_copy = \UAPM\PayBox\UPB_Freemius::get_email_license(44, 'buyer@example.com');
    upb_assert((bool) $localhost_copy, 'the same purchaser email authorizes the localhost copy');
    $second_manual_domain = \UAPM\PayBox\UPB_Freemius::activate_manual_license(
        44, 'site-d.example', 'domain', 9999, 9.99, 'UAH', 'privat_konvert', 'buyer@example.com'
    );
    upb_assert(!$second_manual_domain, 'the same purchaser cannot activate a second public domain');

    $revoked = \UAPM\PayBox\UPB_Freemius::revoke_manual_license(
        44, 'site-c.example', 'domain', 'buyer@example.com'
    );
    upb_assert($revoked, 'confirmed UA Admin Menu Privat Konvert license can be revoked');
    upb_assert(!\UAPM\PayBox\UPB_Freemius::get_domain_bound_license(44, 'site-c.example', 'admin@example.com')
        && !\UAPM\PayBox\UPB_Freemius::get_email_license(44, 'buyer@example.com'),
        'revocation removes PRO access from both production and localhost copies');

    echo "UA Pay Box domain license tests: OK" . PHP_EOL;
}
