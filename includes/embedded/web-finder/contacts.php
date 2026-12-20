<?php
namespace UAPM\WebFinder;

/**
 * CMS Web Finder — модуль контактів.
 * Версія модуля: 1.1
 * Виконавець: ChatGPT
 * Оновлено: 13.11.2026
 *
 * Функції:
 * - сканування публічних сторінок сайту;
 * - збереження email та URL джерела;
 * - перегляд, пошук, фільтрація та видалення адрес;
 * - CSV-експорт;
 * - глобальний блеклист;
 * - кампанії на основі наявних шаблонів;
 * - публічна відписка за персональним токеном.
 */

if (!defined('ABSPATH')) {
    exit;
}

/* ---------------------------------------------------------
 * 1. Назви таблиць модуля
 * --------------------------------------------------------- */

function cmsfc_table($name) {
    global $wpdb;
    return $wpdb->prefix . 'cmsfc_' . $name;
}

/**
 * Mirror all contacts collected by the crawler into the main site record.
 * This keeps the main list's email column comma-separated and shared across lists.
 */
function cmsfc_sync_site_emails_to_finder($domain, $emails) {
    global $wpdb;
    if (!function_exists(__NAMESPACE__ . '\\cmsf_t')) return false;
    $domain = function_exists(__NAMESPACE__ . '\\cmsf_norm_domain') ? cmsf_norm_domain($domain) : sanitize_text_field($domain);
    if (!$domain || !is_array($emails)) return false;
    $clean = [];
    foreach ($emails as $email) {
        $email = strtolower(sanitize_email(trim((string)$email)));
        if (is_email($email) && !cmsf_contact_is_blocked($email)) $clean[$email] = $email;
    }
    if (!$clean) return 0;
    $value = implode(', ', array_values($clean));
    return $wpdb->update(cmsf_t('sites'), ['email' => $value, 'emails' => $value], ['domain' => $domain]);
}

/* ---------------------------------------------------------
 * 2. Створення таблиць бази даних
 * --------------------------------------------------------- */

function cmsf_contacts_install() {
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $charset = $wpdb->get_charset_collate();

    // Списки сайтів, які скануються.
    dbDelta("CREATE TABLE " . cmsfc_table('lists') . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        name varchar(190) NOT NULL,
        domain varchar(190) NOT NULL,
        status varchar(20) NOT NULL DEFAULT 'queued',
        max_pages int(11) NOT NULL DEFAULT 100,
        max_depth int(11) NOT NULL DEFAULT 3,
        project_ids longtext NULL,
        pages_done int(11) NOT NULL DEFAULT 0,
        emails_found int(11) NOT NULL DEFAULT 0,
        queue longtext NULL,
        visited longtext NULL,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        KEY status (status)
    ) $charset;");

    // Кожна адреса зберігається окремим записом із джерелом.
    dbDelta("CREATE TABLE " . cmsfc_table('contacts') . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        list_id bigint(20) unsigned NOT NULL,
        email varchar(255) NOT NULL,
        source_url varchar(1000) NOT NULL DEFAULT '',
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY list_email (list_id,email(190)),
        KEY list_id (list_id),
        KEY email (email(190))
    ) $charset;");

    // Єдиний глобальний блеклист для всіх списків і кампаній.
    dbDelta("CREATE TABLE " . cmsfc_table('blacklist') . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        email varchar(255) NOT NULL,
        reason varchar(255) NOT NULL DEFAULT '',
        source varchar(30) NOT NULL DEFAULT 'manual',
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY email (email(190))
    ) $charset;");

    // Кампанії розсилки.
    dbDelta("CREATE TABLE " . cmsfc_table('campaigns') . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        list_id bigint(20) unsigned NOT NULL,
        template_id bigint(20) unsigned NOT NULL,
        name varchar(190) NOT NULL,
        status varchar(20) NOT NULL DEFAULT 'queued',
        sent int(11) NOT NULL DEFAULT 0,
        failed int(11) NOT NULL DEFAULT 0,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        KEY list_id (list_id),
        KEY status (status)
    ) $charset;");

    // Одержувачі кампанії та персональні токени відписки.
    dbDelta("CREATE TABLE " . cmsfc_table('recipients') . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        campaign_id bigint(20) unsigned NOT NULL,
        email varchar(255) NOT NULL,
        token varchar(64) NOT NULL,
        source_url varchar(1000) NOT NULL DEFAULT '',
        status varchar(20) NOT NULL DEFAULT 'queued',
        error varchar(255) NOT NULL DEFAULT '',
        created_at datetime NOT NULL,
        sent_at datetime NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY campaign_email (campaign_id,email(190)),
        UNIQUE KEY token (token),
        KEY campaign_status (campaign_id,status)
    ) $charset;");
}

/* ---------------------------------------------------------
 * 3. Допоміжні функції контактів
 * --------------------------------------------------------- */

// Перевіряє, чи є email у глобальному блеклисті.
function cmsf_contact_is_blocked($email) {
    global $wpdb;

    $email = strtolower(sanitize_email($email));

    if (!is_email($email)) {
        return true;
    }

    return (bool)$wpdb->get_var(
        $wpdb->prepare(
            "SELECT id FROM " . cmsfc_table('blacklist') . " WHERE email=%s LIMIT 1",
            $email
        )
    );
}

// Додає адресу до блеклиста. Повторне додавання не створює дублікат.
function cmsf_contact_blacklist_add($email, $reason = '', $source = 'manual') {
    global $wpdb;

    $email = strtolower(sanitize_email($email));

    if (!is_email($email)) {
        return false;
    }

    $source = in_array($source, ['manual', 'unsubscribe'], true)
        ? $source
        : 'manual';

    $wpdb->query(
        $wpdb->prepare(
            "INSERT INTO " . cmsfc_table('blacklist') . "
            (email,reason,source,created_at)
            VALUES (%s,%s,%s,%s)
            ON DUPLICATE KEY UPDATE
            reason=VALUES(reason)",
            $email,
            sanitize_text_field($reason),
            $source,
            current_time('mysql')
        )
    );

    return true;
}

// Створює випадковий токен відписки.
function cmsf_contact_make_token() {
    return bin2hex(random_bytes(24));
}

// Формує публічне посилання відписки.
function cmsf_contact_unsubscribe_url($token) {
    return add_query_arg(
        'cmsfc_unsubscribe',
        rawurlencode($token),
        home_url('/')
    );
}

/* ---------------------------------------------------------
 * 4. Публічна відписка без входу в адмінку
 * --------------------------------------------------------- */

add_action('init', function () {
    if (empty($_GET['cmsfc_unsubscribe'])) {
        return;
    }

    global $wpdb;

    $token = sanitize_text_field(wp_unslash($_GET['cmsfc_unsubscribe']));

    $recipient = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM " . cmsfc_table('recipients') . " WHERE token=%s LIMIT 1",
            $token
        ),
        ARRAY_A
    );

    if (!$recipient) {
        wp_die(
            'Посилання недійсне або вже неактивне.',
            'Відписка',
            ['response' => 404]
        );
    }

    cmsf_contact_blacklist_add(
        $recipient['email'],
        'Користувач натиснув посилання відписки',
        'unsubscribe'
    );

    $wpdb->update(
        cmsfc_table('recipients'),
        ['status' => 'unsubscribed'],
        ['id' => (int)$recipient['id']]
    );

    wp_die(
        '<div style="font-family:Arial;max-width:600px;margin:60px auto;padding:25px;border:1px solid #ddd;border-radius:10px">' .
        '<h2>Відписку підтверджено</h2>' .
        '<p>Цю адресу додано до списку заборони розсилок.</p>' .
        '<p>Дякуємо, що повідомили про своє рішення.</p>' .
        '</div>',
        'Відписка підтверджена',
        ['response' => 200]
    );
});

/* ---------------------------------------------------------
 * 5. Безпечна перевірка URL для сканування
 * --------------------------------------------------------- */

function cmsfc_normalize_host($host) {
    $host = strtolower(trim((string)$host));
    return preg_replace('/^www\./', '', $host);
}

function cmsfc_same_domain($url, $root_domain) {
    $host = wp_parse_url($url, PHP_URL_HOST);

    if (!$host) {
        return false;
    }

    $host = cmsfc_normalize_host($host);
    $root = cmsfc_normalize_host($root_domain);

    return $host === $root || substr($host, -strlen('.' . $root)) === '.' . $root;
}

// Не дозволяємо сканеру звертатися до локальних та приватних IP.
function cmsfc_safe_url($url, $root_domain) {
    $url = esc_url_raw($url);

    if (!$url || !in_array(wp_parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
        return false;
    }

    if (!cmsfc_same_domain($url, $root_domain)) {
        return false;
    }

    $host = wp_parse_url($url, PHP_URL_HOST);

    if (!$host) {
        return false;
    }

    $ip = gethostbyname($host);

    if (filter_var($ip, FILTER_VALIDATE_IP)) {
        if (!filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        )) {
            return false;
        }
    }

    return $url;
}

// Завантажує одну публічну сторінку з обмеженим часом очікування.
function cmsfc_fetch_page($url, $root_domain) {
    $url = cmsfc_safe_url($url, $root_domain);

    if (!$url) {
        return '';
    }

    $response = wp_safe_remote_get($url, [
        'timeout' => 12,
        'redirection' => 3,
        'limit_response_size' => 1500000,
        'headers' => [
            'User-Agent' => 'CMS-Web-Finder/2.3 (+public website contact scanner)'
        ],
    ]);

    if (is_wp_error($response)) {
        return '';
    }

    $code = (int)wp_remote_retrieve_response_code($response);

    if ($code < 200 || $code >= 400) {
        return '';
    }

    $type = strtolower((string)wp_remote_retrieve_header($response, 'content-type'));

    if ($type && strpos($type, 'text/html') === false && strpos($type, 'text/plain') === false) {
        return '';
    }

    return (string)wp_remote_retrieve_body($response);
}

/* ---------------------------------------------------------
 * 6. Витягування email і посилань зі сторінки
 * --------------------------------------------------------- */

function cmsfc_extract_emails($html) {
    $found = [];

    // Декодуємо Cloudflare email-protection (data-cfemail XOR).
    if (preg_match_all('/data-cfemail=["\']([0-9a-f]{4,})["\']|\/cdn-cgi\/l\/email-protection#([0-9a-f]{4,})/i', (string)$html, $cf)) {
        foreach (array_merge($cf[1], $cf[2]) as $hx) {
            $hx = preg_replace('/[^0-9a-f]/i', '', (string)$hx);
            if (strlen($hx) >= 4 && strlen($hx) % 2 === 0) {
                $key = hexdec(substr($hx, 0, 2));
                $dec = '';
                for ($i = 2; $i < strlen($hx); $i += 2) {
                    $dec .= chr(hexdec(substr($hx, $i, 2)) ^ $key);
                }
                $dec = strtolower(trim($dec));
                if (is_email($dec)) $found[$dec] = $dec;
            }
        }
    }

    // Декодуємо HTML-сутності, щоб знайти адреси в тексті та mailto.
    $text = html_entity_decode((string)$html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    // Витягуємо звичайні адреси.
    preg_match_all(
        '/[a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+/',
        $text,
        $matches
    );

    foreach (($matches[0] ?? []) as $email) {
        $email = strtolower(trim($email, " \t\n\r\0\x0B.,;:()[]<>"));

        if (is_email($email)) {
            $found[$email] = $email;
        }
    }

    return array_values($found);
}

function cmsfc_extract_links($html, $page_url, $root_domain) {
    $links = [];

    if (!class_exists('DOMDocument')) {
        return $links;
    }

    libxml_use_internal_errors(true);

    $dom = new \DOMDocument();

    $loaded = @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    if (!$loaded) {
        libxml_clear_errors();
        return $links;
    }

    libxml_clear_errors();

    foreach ($dom->getElementsByTagName('a') as $a) {
        $href = trim($a->getAttribute('href'));

        if ($href === '' || strpos($href, 'mailto:') === 0 || strpos($href, 'tel:') === 0) {
            continue;
        }

        // Перетворюємо відносне посилання на абсолютне.
        if (class_exists('\WP_Http')) {
            $absolute = \WP_Http::make_absolute_url($href, $page_url);
        } else {
            $absolute = preg_match('#^https?://#i', $href) ? $href : rtrim($page_url, '/') . '/' . ltrim($href, '/');
        }

        if (!$absolute || !cmsfc_same_domain($absolute, $root_domain)) {
            continue;
        }

        // Не скануємо файли, зображення та службові адреси.
        $path = strtolower((string)wp_parse_url($absolute, PHP_URL_PATH));

        if (preg_match('/\.(pdf|jpg|jpeg|png|gif|webp|svg|zip|rar|7z|mp4|mp3|css|js|xml)$/i', $path)) {
            continue;
        }

        $absolute = strtok($absolute, '#');

        if ($absolute) {
            $links[$absolute] = $absolute;
        }
    }

    return array_values($links);
}

/* ---------------------------------------------------------
 * 7. Створення списку та початок сканування
 * --------------------------------------------------------- */

function cmsfc_create_list($domain, $name, $max_pages, $max_depth, $project_ids = array()) {
    global $wpdb;

    if (function_exists(__NAMESPACE__ . '\\cmsf_norm_domain')) {
        $domain = cmsf_norm_domain($domain);
    } else {
        $domain = strtolower(trim($domain));
        $domain = preg_replace('#^https?://#i', '', $domain);
        $domain = preg_replace('#/.*$#', '', $domain);
        $domain = cmsfc_normalize_host($domain);
    }

    if (!$domain || strpos($domain, '.') === false || !preg_match('/^[a-z0-9.-]+\.[a-z0-9-]{2,}$/i', $domain)) {
        return new \WP_Error('bad_domain', 'Вкажіть коректний домен.');
    }

    $name = sanitize_text_field($name);

    if ($name === '') {
        $name = $domain . ' — контакти';
    }

    $home = 'https://' . $domain . '/';

    $queue = [[
        'url' => $home,
        'depth' => 0
    ]];

    $now = current_time('mysql');

    $wpdb->insert(
        cmsfc_table('lists'),
        [
            'name' => $name,
            'domain' => $domain,
            'status' => 'queued',
            'max_pages' => max(1, min(5000, (int)$max_pages)),
            'max_depth' => max(0, min(10, (int)$max_depth)),
            'project_ids' => wp_json_encode(array_values(array_filter(array_map('absint', (array)$project_ids)))),
            'pages_done' => 0,
            'emails_found' => 0,
            'queue' => wp_json_encode($queue),
            'visited' => wp_json_encode([]),
            'created_at' => $now,
            'updated_at' => $now,
        ]
    );

    if (!$wpdb->insert_id) {
        $db_err = $wpdb->last_error ? ' (' . $wpdb->last_error . ')' : '';
        return new \WP_Error('db_error', 'Не вдалося створити список.' . $db_err);
    }

    return (int)$wpdb->insert_id;
}

/**
 * Create one mailing list for a batch of websites.
 * The root_domain travels with every queued URL to keep crawling isolated per site.
 */
function cmsfc_create_batch_list($domains, $name, $max_pages, $max_depth, $project_ids = array()) {
    global $wpdb;

    $valid = array();
    $invalid = array();
    foreach ((array)$domains as $raw_domain) {
        $domain = (string)$raw_domain;
        if (function_exists(__NAMESPACE__ . '\\cmsf_norm_domain')) {
            $domain = cmsf_norm_domain($domain);
        } else {
            $domain = strtolower(trim($domain));
            $domain = preg_replace('#^https?://#i', '', $domain);
            $domain = preg_replace('#/.*$#', '', $domain);
            $domain = cmsfc_normalize_host($domain);
        }
        if (!$domain || strpos($domain, '.') === false || !preg_match('/^[a-z0-9.-]+\\.[a-z0-9-]{2,}$/i', $domain)) {
            $invalid[] = sanitize_text_field((string)$raw_domain);
            continue;
        }
        $valid[$domain] = $domain;
    }

    if (!$valid) {
        return new \WP_Error('bad_domains', 'Не знайдено жодного коректного домену.');
    }

    $name = sanitize_text_field($name);
    if ($name === '') {
        $name = 'Збір email — ' . count($valid) . ' сайтів';
    }

    $queue = array();
    foreach ($valid as $domain) {
        $queue[] = array(
            'url' => 'https://' . $domain . '/',
            'depth' => 0,
            'root_domain' => $domain,
        );
    }

    $now = current_time('mysql');
    $per_site_pages = max(1, min(5000, (int)$max_pages));
    $total_pages = min(2147483647, $per_site_pages * count($valid));
    $project_ids = array_values(array_filter(array_map('absint', (array)$project_ids)));

    $wpdb->insert(
        cmsfc_table('lists'),
        array(
            'name' => $name,
            'domain' => 'Пакет: ' . count($valid) . ' сайтів',
            'status' => 'queued',
            'max_pages' => $total_pages,
            'max_depth' => max(0, min(10, (int)$max_depth)),
            'project_ids' => wp_json_encode($project_ids),
            'pages_done' => 0,
            'emails_found' => 0,
            'queue' => wp_json_encode($queue),
            'visited' => wp_json_encode(array()),
            'created_at' => $now,
            'updated_at' => $now,
        )
    );

    if (!$wpdb->insert_id) {
        $db_err = $wpdb->last_error ? ' (' . $wpdb->last_error . ')' : '';
        return new \WP_Error('db_error', 'Не вдалося створити єдиний список контактів.' . $db_err);
    }

    return array(
        'list_id' => (int)$wpdb->insert_id,
        'domains_count' => count($valid),
        'invalid' => $invalid,
    );
}

/* ---------------------------------------------------------
 * 8. Один крок сканування
 * --------------------------------------------------------- */

function cmsfc_scan_step($list_id) {
    global $wpdb;

    $list = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM " . cmsfc_table('lists') . " WHERE id=%d",
            $list_id
        ),
        ARRAY_A
    );

    if (!$list) {
        return new \WP_Error('missing_list', 'Список не знайдено.');
    }

    if (in_array($list['status'], ['paused', 'stopped', 'done'], true)) {
        return [
            'done' => $list['status'] === 'done',
            'status' => $list['status'],
            'pages' => (int)$list['pages_done'],
            'emails' => (int)$list['emails_found'],
            'remaining' => 0,
            'max_pages' => (int)$list['max_pages']
        ];
    }

    $queue = json_decode($list['queue'], true);
    $visited = json_decode($list['visited'], true);

    if (!is_array($queue)) $queue = [];
    if (!is_array($visited)) $visited = [];

    $pages_processed = 0;
    $attempts = 0;
    $t0 = microtime(true);

    // За один AJAX-запит обробляємо максимум 3 сторінки / 3 спроби (до 16 сек), щоб уникати тайм-ауту.
    while ($queue && $pages_processed < 3 && $attempts < 3 && (microtime(true) - $t0) < 16) {
        if ((int)$list['pages_done'] >= (int)$list['max_pages']) {
            $queue = [];
            break;
        }

        $item = array_shift($queue);
        $url = esc_url_raw($item['url'] ?? '');
        $depth = (int)($item['depth'] ?? 0);
        $root_domain = !empty($item['root_domain']) ? cmsfc_normalize_host($item['root_domain']) : $list['domain'];

        if (!$url || isset($visited[$url])) {
            continue;
        }

        $visited[$url] = 1;
        $attempts++;

        $html = cmsfc_fetch_page($url, $root_domain);
        if ($html === '' && $depth === 0 && stripos($url, 'https://') === 0) {
            $http_url = preg_replace('#^https://#i', 'http://', $url);
            $visited[$http_url] = 1;
            $html = cmsfc_fetch_page($http_url, $root_domain);
            if ($html !== '') {
                $url = $http_url;
            }
        }

        if ($html === '') {
            $list['pages_done']++;
            continue;
        }

        // Знаходимо адреси та зберігаємо кожну окремо.
        $emails = cmsfc_extract_emails($html);

        foreach ($emails as $email) {
            if (cmsf_contact_is_blocked($email)) {
                continue;
            }

            $wpdb->query(
                $wpdb->prepare(
                    "INSERT IGNORE INTO " . cmsfc_table('contacts') . "
                    (list_id,email,source_url,created_at)
                    VALUES (%d,%s,%s,%s)",
                    $list_id,
                    $email,
                    $url,
                    current_time('mysql')
                )
            );
        }

        // Додаємо посилання на наступні сторінки; контактні сторінки ставимо в пріоритет черги.
        if ($depth < (int)$list['max_depth']) {
            $priority_q = [];
            $normal_q = [];
            $seen_q = [];
            foreach ($queue as $qi) {
                if (!empty($qi['url'])) $seen_q[$qi['url']] = true;
            }
            foreach (cmsfc_extract_links($html, $url, $root_domain) as $link) {
                if (isset($visited[$link]) || isset($seen_q[$link])) continue;
                $seen_q[$link] = true;
                $item_q = ['url' => $link, 'depth' => $depth + 1, 'root_domain' => $root_domain];
                if (preg_match('/(contact|kontact|kontakt|about|pro-nas|feedback|support|team)/i', $link)) {
                    $priority_q[] = $item_q;
                } else {
                    $normal_q[] = $item_q;
                }
            }
            if ($priority_q) $queue = array_merge($priority_q, $queue);
            if ($normal_q) $queue = array_merge($queue, $normal_q);
        }

        $pages_processed++;
        $list['pages_done']++;
    }

    $emails_count = (int)$wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM " . cmsfc_table('contacts') . " WHERE list_id=%d",
            $list_id
        )
    );

    // Keep the main Finder list in sync with every address collected by the crawler.
    $all_emails = $wpdb->get_col($wpdb->prepare(
        "SELECT email FROM " . cmsfc_table('contacts') . " WHERE list_id=%d ORDER BY email ASC",
        $list_id
    ));
    if (strpos((string)$list['domain'], 'Пакет:') !== 0) {
        cmsfc_sync_site_emails_to_finder($list['domain'], $all_emails);
    }

    $done = empty($queue) || (int)$list['pages_done'] >= (int)$list['max_pages'];

    $wpdb->update(
        cmsfc_table('lists'),
        [
            'queue' => wp_json_encode(array_values($queue)),
            'visited' => wp_json_encode($visited),
            'pages_done' => (int)$list['pages_done'],
            'emails_found' => $emails_count,
            'status' => $done ? 'done' : 'running',
            'updated_at' => current_time('mysql')
        ],
        ['id' => $list_id]
    );

    return [
        'done' => $done,
        'status' => $done ? 'done' : 'running',
        'pages' => (int)$list['pages_done'],
        'emails' => $emails_count,
        'remaining' => count($queue),
        'max_pages' => (int)$list['max_pages']
    ];
}

/* ---------------------------------------------------------
 * 9. AJAX: перевірка прав та nonce
 * --------------------------------------------------------- */

function cmsfc_ajax_guard() {
    check_ajax_referer('uapm_cmsfc', 'nonce');

    if (!cmsf_can_manage()) {
        wp_send_json_error('Недостатньо прав.');
    }

    set_error_handler(function ($severity) {
        if (in_array($severity, [E_NOTICE, E_USER_NOTICE, E_WARNING, E_USER_WARNING, E_DEPRECATED, E_USER_DEPRECATED], true)) {
            return true;
        }
        return false;
    });
    $action = sanitize_key(wp_unslash($_REQUEST['action'] ?? ''));
    $action = preg_replace('/^uapm_/', '', $action);
    if (function_exists(__NAMESPACE__ . '\\cmsf_trial_blocks_action') && cmsf_trial_blocks_action($action)) {
        wp_send_json_error('Пробний період завершився. Активуйте UA Web Finder Pro у розділі «Pro / Активація».');
    }
}

/* ---------------------------------------------------------
 * 10. AJAX: запуск і керування скануванням
 * --------------------------------------------------------- */

add_action('wp_ajax_uapm_cmsfc_start', function () {
    cmsfc_ajax_guard();
    try {
        $id = cmsfc_create_list(
            sanitize_text_field(wp_unslash($_POST['domain'] ?? '')),
            sanitize_text_field(wp_unslash($_POST['name'] ?? '')),
            (int)($_POST['max_pages'] ?? 100),
            (int)($_POST['max_depth'] ?? 3),
            array_map('absint', (array) wp_unslash($_POST['project_ids'] ?? array()))
        );

        if (is_wp_error($id)) {
            wp_send_json_error($id->get_error_message());
        }

        wp_send_json_success(['list_id' => $id]);
    } catch (\Throwable $e) {
        wp_send_json_error('Помилка запуску збору: ' . $e->getMessage());
    }
});

add_action('wp_ajax_uapm_cmsfc_start_batch', function () {
    cmsfc_ajax_guard();
    try {
        $raw = (string) wp_unslash($_POST['domains'] ?? '');
        $parts = preg_split('/[\\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
        $domains = array();
        foreach ((array) $parts as $part) {
            $part = trim((string) $part);
            if ($part !== '') $domains[$part] = $part;
        }
        if (!$domains) wp_send_json_error('Вкажіть хоча б один домен.');
        if (count($domains) > 50) wp_send_json_error('За один запуск можна додати не більше 50 доменів.');
        $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        $max_pages = (int) ($_POST['max_pages'] ?? 100);
        $max_depth = (int) ($_POST['max_depth'] ?? 3);
        $project_ids = array_values(array_filter(array_map('absint', (array) wp_unslash($_POST['project_ids'] ?? array()))));
        $result = cmsfc_create_batch_list(array_values($domains), $name, $max_pages, $max_depth, $project_ids);
        if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
        wp_send_json_success(array(
            'list_id' => $result['list_id'],
            'created' => 1,
            'domains_count' => $result['domains_count'],
            'invalid' => $result['invalid'],
        ));
    } catch (\Throwable $e) {
        wp_send_json_error('Помилка створення списків: ' . $e->getMessage());
    }
});

add_action('wp_ajax_uapm_cmsfc_step', function () {
    cmsfc_ajax_guard();
    try {
        $result = cmsfc_scan_step((int)($_POST['list_id'] ?? 0));

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        }

        wp_send_json_success($result);
    } catch (\Throwable $e) {
        wp_send_json_error('Помилка кроку сканування: ' . $e->getMessage());
    }
});

add_action('wp_ajax_uapm_cmsfc_rescan', function () {
    cmsfc_ajax_guard();
    global $wpdb;
    $id = (int)($_POST['list_id'] ?? 0);
    $extra_pages = max(10, min(5000, (int)($_POST['extra_pages'] ?? 100)));
    $list = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . cmsfc_table('lists') . " WHERE id=%d", $id), ARRAY_A);
    if (!$list) wp_send_json_error('Список контактів не знайдено.');
    $queue = json_decode($list['queue'], true);
    $visited = json_decode($list['visited'], true);
    if (!is_array($queue)) $queue = [];
    if (!is_array($visited)) $visited = [];
    $base = 'https://' . $list['domain'];
    $seed_paths = ['/', '/contacts', '/contact', '/kontakty', '/about', '/pro-nas'];
    foreach ($seed_paths as $sp) {
        $u = $base . $sp;
        if (!isset($visited[$u])) {
            $queue[] = ['url' => $u, 'depth' => 0];
        }
    }
    $new_max = max((int)$list['max_pages'], (int)$list['pages_done'] + $extra_pages);
    $wpdb->update(
        cmsfc_table('lists'),
        [
            'queue' => wp_json_encode(array_values($queue)),
            'max_pages' => $new_max,
            'status' => 'running',
            'updated_at' => current_time('mysql'),
        ],
        ['id' => $id]
    );
    wp_send_json_success(['list_id' => $id, 'max_pages' => $new_max, 'queued' => count($queue)]);
});

add_action('wp_ajax_uapm_cmsfc_control', function () {
    cmsfc_ajax_guard();

    global $wpdb;

    $id = (int)($_POST['list_id'] ?? 0);
    $command = sanitize_key($_POST['command'] ?? '');

    $status = [
        'pause' => 'paused',
        'resume' => 'running',
        'stop' => 'stopped'
    ][$command] ?? '';

    if (!$status) {
        wp_send_json_error('Невідома команда.');
    }

    $wpdb->update(
        cmsfc_table('lists'),
        [
            'status' => $status,
            'updated_at' => current_time('mysql')
        ],
        ['id' => $id]
    );

    wp_send_json_success(['status' => $status]);
});

/* ---------------------------------------------------------
 * 11. AJAX: список списків контактів
 * --------------------------------------------------------- */

add_action('wp_ajax_uapm_cmsfc_set_projects', function () {
    cmsfc_ajax_guard();
    global $wpdb;
    $id = absint($_POST['list_id'] ?? 0);
    $ids = array_values(array_unique(array_filter(array_map('absint', (array)wp_unslash($_POST['project_ids'] ?? array())))));
    $valid = array();
    if (class_exists('UAPM_Projects')) foreach ($ids as $project_id) if (\UAPM_Projects::get($project_id)) $valid[] = $project_id;
    $updated = $wpdb->update(cmsfc_table('lists'), array('project_ids'=>wp_json_encode($valid),'updated_at'=>current_time('mysql')), array('id'=>$id));
    if ($updated === false) wp_send_json_error('Не вдалося зберегти зв’язок із проєктами.');
    wp_send_json_success(array('project_ids'=>$valid));
});

add_action('wp_ajax_uapm_cmsfc_lists', function () {
    cmsfc_ajax_guard();

    global $wpdb;

    $rows = $wpdb->get_results(
        "SELECT * FROM " . cmsfc_table('lists') . " ORDER BY id DESC",
        ARRAY_A
    );

    $out = [];

    foreach ($rows as $row) {
        $out[] = [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'domain' => $row['domain'],
            'status' => $row['status'],
            'pages_done' => (int)$row['pages_done'],
            'emails_found' => (int)$row['emails_found'],
            'contacts_count' => (int)$row['emails_found'],
            'project_ids' => array_map('absint', (array) json_decode($row['project_ids'] ?? '[]', true)),
            'projects' => function_exists(__NAMESPACE__ . '\\cmsf_project_names') ? cmsf_project_names((array)json_decode($row['project_ids'] ?? '[]', true)) : array()
        ];
    }

    wp_send_json_success($out);
});

/* ---------------------------------------------------------
 * 12. AJAX: перегляд і пошук email у вибраному списку
 * --------------------------------------------------------- */

add_action('wp_ajax_uapm_cmsfc_contacts', function () {
    cmsfc_ajax_guard();

    global $wpdb;

    $list_id = (int)($_POST['list_id'] ?? 0);
    $page = max(1, (int)($_POST['page'] ?? 1));
    $search = sanitize_text_field(wp_unslash($_POST['search'] ?? ''));
    $filter = sanitize_key($_POST['filter'] ?? 'all');

    $where = ['c.list_id=%d'];
    $args = [$list_id];

    if ($search !== '') {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $where[] = '(c.email LIKE %s OR c.source_url LIKE %s)';
        $args[] = $like;
        $args[] = $like;
    }

    if ($filter === 'blocked') {
        $where[] = 'b.id IS NOT NULL';
    } elseif ($filter === 'allowed') {
        $where[] = 'b.id IS NULL';
    }

    $where_sql = implode(' AND ', $where);
    $table_contacts = cmsfc_table('contacts');
    $table_blacklist = cmsfc_table('blacklist');

    $total = (int)$wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM $table_contacts c
             LEFT JOIN $table_blacklist b ON b.email=c.email
             WHERE $where_sql",
            $args
        )
    );

    $per_page = 50;
    $offset = ($page - 1) * $per_page;

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT c.id,c.email,c.source_url,c.created_at,
             IF(b.id IS NULL,0,1) AS blocked
             FROM $table_contacts c
             LEFT JOIN $table_blacklist b ON b.email=c.email
             WHERE $where_sql
             ORDER BY c.id DESC
             LIMIT %d OFFSET %d",
            array_merge($args, [$per_page, $offset])
        ),
        ARRAY_A
    );

    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['blocked'] = (int)$row['blocked'];
    }

    wp_send_json_success([
        'rows' => $rows,
        'total' => $total,
        'page' => $page,
        'pages' => max(1, (int)ceil($total / $per_page))
    ]);
});

/* ---------------------------------------------------------
 * 13. AJAX: видалення одного або кількох контактів
 * --------------------------------------------------------- */

add_action('wp_ajax_uapm_cmsfc_contacts_delete', function () {
    cmsfc_ajax_guard();

    global $wpdb;

    $ids = array_values(array_filter(array_map(
        'intval',
        (array)($_POST['ids'] ?? [])
    )));

    if (!$ids) {
        wp_send_json_error('Не вибрано адрес.');
    }

    $wpdb->query(
        "DELETE FROM " . cmsfc_table('contacts') .
        " WHERE id IN (" . implode(',', $ids) . ")"
    );

    wp_send_json_success(['deleted' => count($ids)]);
});

/* ---------------------------------------------------------
 * 14. AJAX: копіювання адрес і CSV-експорт
 * --------------------------------------------------------- */

add_action('wp_ajax_uapm_cmsfc_contacts_copy', function () {
    cmsfc_ajax_guard();

    global $wpdb;

    $list_id = (int)($_POST['list_id'] ?? 0);

    $emails = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT email FROM " . cmsfc_table('contacts') . "
             WHERE list_id=%d ORDER BY email ASC",
            $list_id
        )
    );

    wp_send_json_success([
        'emails' => implode("\n", $emails),
        'count' => count($emails)
    ]);
});

add_action('admin_post_uapm_cmsfc_export', function () {
    if (!cmsf_can_manage()) {
        wp_die('Недостатньо прав.');
    }

    check_admin_referer('uapm_cmsfc_export');

    global $wpdb;

    $list_id = (int)($_GET['list_id'] ?? 0);

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT email,source_url,created_at
             FROM " . cmsfc_table('contacts') . "
             WHERE list_id=%d ORDER BY email ASC",
            $list_id
        ),
        ARRAY_A
    );

    while (ob_get_level()) {
        ob_end_clean();
    }

    nocache_headers();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="cms-web-finder-emails.csv"');

    $out = fopen('php://output', 'w');

    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, ['Email', 'Сторінка-джерело', 'Дата збору'], ';');

    foreach ($rows as $row) {
        fputcsv($out, [
            $row['email'],
            $row['source_url'],
            $row['created_at']
        ], ';');
    }

    fclose($out);
    exit;
});

/* ---------------------------------------------------------
 * 15. AJAX: глобальний блеклист
 * --------------------------------------------------------- */

add_action('wp_ajax_uapm_cmsfc_blacklist_add', function () {
    cmsfc_ajax_guard();

    $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
    $reason = sanitize_text_field(wp_unslash($_POST['reason'] ?? ''));

    if (!is_email($email)) {
        wp_send_json_error('Некоректна email-адреса.');
    }

    cmsf_contact_blacklist_add($email, $reason, 'manual');

    wp_send_json_success('Адресу додано до глобального блеклиста.');
});

add_action('wp_ajax_uapm_cmsfc_blacklist', function () {
    cmsfc_ajax_guard();

    global $wpdb;

    $rows = $wpdb->get_results(
        "SELECT * FROM " . cmsfc_table('blacklist') . " ORDER BY id DESC LIMIT 1000",
        ARRAY_A
    );

    wp_send_json_success($rows);
});

add_action('wp_ajax_uapm_cmsfc_blacklist_remove', function () {
    cmsfc_ajax_guard();

    global $wpdb;

    $wpdb->delete(
        cmsfc_table('blacklist'),
        ['id' => (int)($_POST['id'] ?? 0)]
    );

    wp_send_json_success('Адресу розблоковано.');
});

/* ---------------------------------------------------------
 * 16. Створення кампанії на основі наявного шаблону
 * --------------------------------------------------------- */

add_action('wp_ajax_uapm_cmsfc_campaign_start', function () {
    cmsfc_ajax_guard();

    global $wpdb;

    $list_id = (int)($_POST['list_id'] ?? 0);
    $template_id = (int)($_POST['template_id'] ?? 0);
    $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));

    $list = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM " . cmsfc_table('lists') . " WHERE id=%d",
            $list_id
        ),
        ARRAY_A
    );

    $template = cmsf_template_get($template_id);

    if (!$list || !$template) {
        wp_send_json_error('Список або шаблон не знайдено.');
    }

    if ($name === '') {
        $name = $list['domain'] . ' — ' . $template['name'];
    }

    $wpdb->insert(
        cmsfc_table('campaigns'),
        [
            'list_id' => $list_id,
            'template_id' => $template_id,
            'name' => $name,
            'status' => 'running',
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql')
        ]
    );

    $campaign_id = (int)$wpdb->insert_id;

    if (!$campaign_id) {
        wp_send_json_error('Не вдалося створити кампанію.');
    }

    // Додаємо до черги лише адреси, які не заблоковані.
    $contacts = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT c.email,c.source_url
             FROM " . cmsfc_table('contacts') . " c
             LEFT JOIN " . cmsfc_table('blacklist') . " b ON b.email=c.email
             WHERE c.list_id=%d AND b.id IS NULL
             ORDER BY c.id ASC",
            $list_id
        ),
        ARRAY_A
    );

    foreach ($contacts as $contact) {
        $wpdb->insert(
            cmsfc_table('recipients'),
            [
                'campaign_id' => $campaign_id,
                'email' => $contact['email'],
                'token' => cmsf_contact_make_token(),
                'source_url' => $contact['source_url'],
                'status' => 'queued',
                'created_at' => current_time('mysql')
            ]
        );
    }

    wp_send_json_success(['campaign_id' => $campaign_id]);
});

/* ---------------------------------------------------------
 * 17. AJAX: відправлення наступної порції кампанії
 * --------------------------------------------------------- */

add_action('wp_ajax_uapm_cmsfc_campaign_step', function () {
    cmsfc_ajax_guard();

    global $wpdb;

    @set_time_limit(60);

    $campaign_id = (int)($_POST['campaign_id'] ?? 0);

    $campaign = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM " . cmsfc_table('campaigns') . " WHERE id=%d",
            $campaign_id
        ),
        ARRAY_A
    );

    if (!$campaign) {
        wp_send_json_error('Кампанію не знайдено.');
    }

    $template = cmsf_template_get((int)$campaign['template_id']);

    if (!$template) {
        wp_send_json_error('Шаблон не знайдено.');
    }

    $recipients = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM " . cmsfc_table('recipients') . "
             WHERE campaign_id=%d AND status='queued'
             ORDER BY id ASC LIMIT 3",
            $campaign_id
        ),
        ARRAY_A
    );

    foreach ($recipients as $recipient) {
        $email = sanitize_email($recipient['email']);

        // Перевірка блеклиста безпосередньо перед кожною відправкою.
        if (!is_email($email) || cmsf_contact_is_blocked($email)) {
            $wpdb->update(
                cmsfc_table('recipients'),
                [
                    'status' => 'blocked',
                    'error' => 'Адреса заблокована або некоректна'
                ],
                ['id' => (int)$recipient['id']]
            );

            $campaign['failed']++;
            continue;
        }

        $site = [
            'url' => $recipient['source_url'],
            'domain' => wp_parse_url($recipient['source_url'], PHP_URL_HOST),
            'title' => '',
            'cms' => '',
            'version' => '',
            'latest' => '',
            'email' => $email
        ];

        $subject = preg_replace(
            '/[\r\n]+/',
            ' ',
            cmsf_render($template['subject'], $site)
        );

        $body = cmsf_render(
            $template['body'],
            $site,
            !empty($template['is_html'])
        );

        $unsubscribe = cmsf_contact_unsubscribe_url($recipient['token']);

        // Додаємо посилання відписки до кожного листа.
        if (!empty($template['is_html'])) {
            $body .= '<p style="font-size:12px;color:#777;margin-top:25px">' .
                '<a href="' . esc_url($unsubscribe) . '">Відписатися від розсилки</a>' .
                '</p>';
        } else {
            $body .= "\n\nВідписатися від розсилки:\n" . $unsubscribe;
        }

        if (function_exists(__NAMESPACE__ . '\\cmsf_rate_limit_check')) {
            $limit_check = cmsf_rate_limit_check();
            if (is_wp_error($limit_check)) {
                $code = $limit_check->get_error_code();
                $settings = class_exists('\\UAPM_Settings') ? \UAPM_Settings::get_all() : [];
                $usage = get_option('uapm_mail_rate_usage', []);
                if (!is_array($usage)) $usage = [];
                $delay = 60;
                if ($code === 'uapm_mail_day_limit' || $code === 'rate_limit_day') {
                    $delay = max(60, strtotime('tomorrow', current_time('timestamp')) - current_time('timestamp'));
                } elseif ($code === 'uapm_mail_hour_limit' || $code === 'rate_limit_hour') {
                    $delay = max(60, 3600 - ((int) wp_date('i') * 60 + (int) wp_date('s')));
                } elseif ($code === 'uapm_mail_interval') {
                    $interval = min(3600, max(10, absint($settings['mail_interval_seconds'] ?? 60)));
                    $last_sent = absint($usage['last_sent'] ?? 0);
                    $delay = max(10, $interval - max(0, time() - $last_sent));
                }

                $pending = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM " . cmsfc_table('recipients') . " WHERE campaign_id=%d AND status='queued'",
                    $campaign_id
                ));
                $wpdb->update(
                    cmsfc_table('campaigns'),
                    [
                        'sent' => (int) $campaign['sent'],
                        'failed' => (int) $campaign['failed'],
                        'status' => 'paused',
                        'updated_at' => current_time('mysql')
                    ],
                    ['id' => $campaign_id]
                );
                wp_send_json_success([
                    'sent' => (int) $campaign['sent'],
                    'failed' => (int) $campaign['failed'],
                    'pending' => $pending,
                    'done' => false,
                    'paused' => true,
                    'retry_after' => min(86400, max(10, $delay)),
                    'message' => $limit_check->get_error_message()
                ]);
            }
        }
        $headers = cmsf_mail_headers(!empty($template['is_html']));
        $GLOBALS['cmsfc_last_mail_error'] = '';
        $err_cb = function ($wp_error) {
            if (is_wp_error($wp_error)) {
                $GLOBALS['cmsfc_last_mail_error'] = $wp_error->get_error_message();
            }
        };
        add_action('wp_mail_failed', $err_cb);
        $ok = (bool)wp_mail($email, $subject, $body, $headers);
        remove_action('wp_mail_failed', $err_cb);
        if ($ok && function_exists(__NAMESPACE__ . '\\cmsf_rate_limit_record')) {
            cmsf_rate_limit_record(1);
        }

        $wpdb->update(
            cmsfc_table('recipients'),
            [
                'status' => $ok ? 'sent' : 'failed',
                'error' => $ok ? '' : mb_substr($GLOBALS['cmsfc_last_mail_error'] ?: 'Помилка wp_mail', 0, 250),
                'sent_at' => current_time('mysql')
            ],
            ['id' => (int)$recipient['id']]
        );

        if ($ok) {
            $campaign['sent']++;
        } else {
            $campaign['failed']++;
        }
    }

    $pending = (int)$wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM " . cmsfc_table('recipients') . "
             WHERE campaign_id=%d AND status='queued'",
            $campaign_id
        )
    );

    $done = $pending === 0;

    $wpdb->update(
        cmsfc_table('campaigns'),
        [
            'sent' => (int)$campaign['sent'],
            'failed' => (int)$campaign['failed'],
            'status' => $done ? 'done' : 'running',
            'updated_at' => current_time('mysql')
        ],
        ['id' => $campaign_id]
    );

    wp_send_json_success([
        'sent' => (int)$campaign['sent'],
        'failed' => (int)$campaign['failed'],
        'pending' => $pending,
        'done' => $done
    ]);
});

/* ---------------------------------------------------------
 * 18. Реєстрація меню
 *
 * Усі сторінки Web Finder реєструються централізовано
 * в admin.php, щоб не створювати дублікати підменю.
 * --------------------------------------------------------- */

/* ---------------------------------------------------------
 * 19. Підключення окремих JS та CSS модуля
 * --------------------------------------------------------- */

add_action('admin_enqueue_scripts', function ($hook) {
    if (($_GET['page'] ?? '') !== 'uapm-finder-contacts') {
        return;
    }

    wp_enqueue_style(
        'cmsfc-contacts',
        CMSF_URL . 'assets/contacts.css',
        [],
        CMSF_VERSION
    );

    wp_enqueue_script(
        'cmsfc-contacts',
        CMSF_URL . 'assets/contacts.js',
        [],
        CMSF_VERSION,
        true
    );

    wp_localize_script('cmsfc-contacts', 'CMSFC', [
        'ajax' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('uapm_cmsfc'),
        'exportUrl' => admin_url('admin-post.php'),
        'exportNonce' => wp_create_nonce('uapm_cmsfc_export'),
        'projects' => class_exists('UAPM_Projects') ? array_map(function($p){ return array('id'=>(int)$p->id,'name'=>$p->name); }, \UAPM_Projects::get_all(array('status'=>'active','limit'=>200,'orderby'=>'name','order'=>'ASC'))) : array(),
        'locale' => cmsf_is_english_locale() ? 'en' : 'uk',
        'mailInterval' => class_exists('\\UAPM_Settings') ? max(10, absint(\UAPM_Settings::get('mail_interval_seconds', 60))) : 60,
        'translations' => cmsf_is_english_locale() ? cmsf_i18n_dictionary() : []
    ]);
});

/* ---------------------------------------------------------
 * 20. HTML сторінки: сканування, email, кампанії, блеклист
 * --------------------------------------------------------- */

function cmsfc_admin_page() {
    if (!cmsf_can_manage()) {
        return;
    }

    $templates = class_exists('UAPM_Mailings') ? \UAPM_Mailings::filter_cmsf_templates_for_active_projects(cmsf_templates_all()) : cmsf_templates_all();
    ?>

    <div class="wrap cmsfc" id="cmsfc-app">
        <?php if (class_exists('\\UAPM_Admin')) { \UAPM_Admin::render_breadcrumb('Збір і розсилка', 'Збір email та контакти'); } ?>
        <h1>Збір email та контакти</h1>

        <div class="cmsfc-card">
            <h2>1. Зібрати email із сайту</h2>

            <div class="cmsfc-grid">

                <label>
                    Домени сайтів (по одному в рядок, через кому або крапку з комою)
                    <textarea id="cmsfc-domain" rows="6" placeholder="example.com.ua&#10;https://site2.com&#10;site3.ua"></textarea>
                    <small>До 50 доменів за один запуск. Для кожного сайту буде створено окремий список; сканування виконується послідовно.</small>
                </label>

                <label>
                    Назва списку
                    <input type="text" id="cmsfc-name" placeholder="Автоматично: домен — контакти">
                </label>
                <label>
                    Пов’язаний проєкт (можна декілька)
                    <select id="cmsfc-projects" multiple size="4" style="min-width:240px">
                    <?php if (class_exists('UAPM_Projects')) : foreach (\UAPM_Projects::get_all(array('status'=>'active','limit'=>200,'orderby'=>'name','order'=>'ASC')) as $project) : ?>
                        <option value="<?php echo (int)$project->id; ?>"><?php echo esc_html($project->name); ?></option>
                    <?php endforeach; endif; ?>
                    </select>
                </label>

                <label>
                    Максимальна кількість сторінок
                    <input type="number" id="cmsfc-max-pages" min="1" max="5000" value="<?php echo (int)(cmsf_settings()['crawl_max_pages_limit'] ?? 100); ?>">
                </label>

                <label>
                    Глибина переходів
                    <input type="number" id="cmsfc-max-depth" min="0" max="10" value="3">
                </label>

            </div>

            <div class="cmsfc-actions">
                <button type="button" class="button button-primary" id="cmsfc-start">Почати збір</button>
                <button type="button" class="button" id="cmsfc-pause">Пауза</button>
                <button type="button" class="button" id="cmsfc-resume">Продовжити</button>
                <button type="button" class="button" id="cmsfc-stop">Зупинити</button>
            </div>

            <div class="cmsfc-progress">
                <span id="cmsfc-progress-fill"></span>
            </div>

            <div id="cmsfc-status">Очікування запуску.</div>
            <div id="cmsfc-counters"></div>
        </div>

        <div class="cmsfc-card">
            <h2>2. Збережені списки контактів</h2>

            <div class="cmsfc-table-wrap">
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>Назва списку</th>
                            <th>Домен</th>
                            <th>Пов’язані проєкти</th>
                            <th>Сторінок</th>
                            <th>Email</th>
                            <th>Статус</th>
                            <th>Дії</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>

        <div class="cmsfc-card">
            <h2>3. Перегляд знайдених email</h2>

            <div class="cmsfc-grid">
                <label>
                    Виберіть список
                    <select id="cmsfc-view-list">
                        <option value="">— Спочатку виберіть список —</option>
                    </select>
                </label>

                <label>
                    Пошук email або сторінки
                    <input type="search" id="cmsfc-email-search" placeholder="Введіть адресу або частину URL">
                </label>

                <label>
                    Фільтр
                    <select id="cmsfc-email-filter">
                        <option value="all">Усі адреси</option>
                        <option value="allowed">Не в блеклисті</option>
                        <option value="blocked">У блеклисті</option>
                    </select>
                </label>
            </div>

            <div class="cmsfc-actions">
                <button type="button" class="button" id="cmsfc-email-refresh">Показати список</button>
                <button type="button" class="button" id="cmsfc-email-copy">Копіювати всі email</button>
                <button type="button" class="button" id="cmsfc-email-export">Експорт CSV</button>
                <button type="button" class="button button-link-delete" id="cmsfc-email-delete">Видалити вибрані</button>
            </div>

            <p id="cmsfc-email-info">Виберіть список, щоб переглянути його адреси.</p>

            <details class="cmsfc-email-details">
                <summary>Розгорнути список email</summary>
                <div class="cmsfc-table-wrap">
                <table class="widefat striped" id="cmsfc-email-table">
                    <thead>
                        <tr>
                            <th><input type="checkbox" id="cmsfc-select-all"></th>
                            <th>Email</th>
                            <th>Сторінка, де знайдено</th>
                            <th>Дата</th>
                            <th>Блеклист</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr><td colspan="5">Адреси ще не завантажені.</td></tr>
                    </tbody>
                </table>
                </div>
            </details>

            <div class="cmsfc-actions">
                <button type="button" class="button" id="cmsfc-email-prev">← Назад</button>
                <span id="cmsfc-email-pages">Сторінка 1</span>
                <button type="button" class="button" id="cmsfc-email-next">Далі →</button>
            </div>
        </div>

        <div class="cmsfc-card">
            <h2>4. Створити кампанію</h2>

            <div class="cmsfc-grid">

                <label>
                    Список адрес
                    <select id="cmsfc-campaign-list">
                        <option value="">— Оберіть список —</option>
                    </select>
                </label>

                <label>
                    Шаблон листа
                    <select id="cmsfc-template">
                        <option value="">— Оберіть шаблон —</option>
                        <?php foreach ($templates as $template): ?>
                            <option value="<?php echo (int)$template['id']; ?>">
                                <?php echo esc_html($template['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="cmsfc-wide">
                    Назва кампанії
                    <input type="text" id="cmsfc-campaign-name" placeholder="Автоматична назва за доменом і шаблоном">
                </label>

            </div>

            <p class="description">
                Перед кожним листом адреса повторно перевіряється за глобальним блеклистом.
                У кожному листі є персональне посилання для відписки.
            </p>

            <div class="cmsfc-actions">
                <button type="button" class="button button-primary" id="cmsfc-campaign-start">Створити та запустити кампанію</button>
            </div>

            <div class="cmsfc-progress">
                <span id="cmsfc-campaign-fill"></span>
            </div>

            <div id="cmsfc-campaign-status"></div>
        </div>

        <div class="cmsfc-card">
            <h2>5. Глобальний блеклист</h2>

            <div class="cmsfc-grid">
                <label>
                    Email
                    <input type="email" id="cmsfc-blacklist-email" placeholder="person@example.com">
                </label>

                <label>
                    Причина блокування
                    <input type="text" id="cmsfc-blacklist-reason" placeholder="Попросили не надсилати листи">
                </label>
            </div>

            <div class="cmsfc-actions">
                <button type="button" class="button button-primary" id="cmsfc-blacklist-add">Додати до блеклиста</button>
            </div>

            <div id="cmsfc-blacklist-result"></div>
        </div>

    </div>

    <?php
}


/**
 * Render project-managed links and advertising at the bottom of Web Finder admin pages.
 */
add_action('admin_footer', function () {
    $page = sanitize_key(wp_unslash($_GET['page'] ?? ''));
    if (!in_array($page, array(
        'uapm-finder-search',
        'uapm-finder-import',
        'uapm-finder-lists',
        'uapm-finder-contacts',
        'uapm-finder-templates',
        'uapm-finder-settings'
    ), true)) {
        return;
    }
    if (!class_exists('\\UAPM_Projects') || !class_exists('\\UAPM_Advertising')) {
        return;
    }

    $projects = \UAPM_Projects::get_all(array('search' => 'Web Finder', 'limit' => 20, 'orderby' => 'name', 'order' => 'ASC'));
    $project = null;
    foreach ((array) $projects as $candidate) {
        if (!empty($candidate->slug) && (stripos((string)($candidate->name ?? ''), 'Web Finder') !== false || stripos((string)$candidate->slug, 'web-finder') !== false)) {
            $project = $candidate;
            break;
        }
    }
    if (!$project) return;

    $slug = sanitize_title($project->slug);
    $display = do_shortcode('[uapm_project_display project="' . esc_attr($slug) . '"]');
    $ad = do_shortcode('[uapm_ad project="' . esc_attr($slug) . '"]');
    $html = trim($display . $ad);
    if ($html === '') return;

    echo '<div class="wrap" style="margin:18px 20px 24px 0;padding:14px 18px;background:#fff;border:1px solid #dcdcde;border-radius:6px">';
    echo wp_kses_post($html);
    echo '</div>';
}, 99);
