<?php
namespace UAPM\WebFinder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Формує змінні, які можна використовувати в шаблонах листів.
 */
function cmsf_template_vars($site) {
    $latest = $site['latest'] ?? '';

    if ($latest === '' && !empty($site['cms'])) {
        $latest = cmsf_latest($site['cms']);
    }

    return [
        '{url}'            => (string)($site['url'] ?? ''),
        '{domain}'         => (string)($site['domain'] ?? ''),
        '{site}'           => (string)($site['title'] ?? $site['domain'] ?? ''),
        '{site_title}'     => (string)($site['title'] ?? ''),
        '{cms}'            => (string)($site['cms'] ?? ''),
        '{version}'        => !empty($site['version']) ? $site['version'] : 'невизначена',
        '{latest_version}' => $latest !== '' ? $latest : 'остання стабільна',
        '{email}'          => (string)($site['email'] ?? ''),
    ];
}

/**
 * Підставляє значення сайту замість змінних у шаблоні.
 */
function cmsf_render($str, $site, $html = false) {
    $vars = cmsf_template_vars($site);

    if ($html) {
        $vars = array_map('esc_html', $vars);
    }

    return strtr((string)$str, $vars);
}

/**
 * Формує заголовки листа з налаштувань CMS Web Finder.
 * SMTP-передавання залишається на чинному механізмі PHPMailer.
 */
function cmsf_mail_headers($is_html) {
    if (class_exists('UAPM_Settings') && is_callable(array('UAPM_Settings', 'mail_headers'))) {
        return UAPM_Settings::mail_headers($is_html);
    }

    $settings = cmsf_settings();
    $headers = array(
        'Content-Type: ' . ($is_html ? 'text/html' : 'text/plain') . '; charset=UTF-8'
    );
    $from = sanitize_email($settings['from_email'] ?? '');
    if (!is_email($from)) $from = 'support@uaserver.pp.ua';
    $from_name = trim(str_replace(array('<', '>', "\r", "\n"), '', (string) ($settings['from_name'] ?? (get_bloginfo('name') ?: 'UA Server'))));
    $reply_to = sanitize_email($settings['reply_to'] ?? $from);
    if (!is_email($reply_to)) $reply_to = $from;
    $headers[] = 'From: ' . $from_name . ' <' . $from . '>';
    $headers[] = 'Reply-To: ' . $reply_to;
    return $headers;
}

/**
 * Додає стандартний підпис із налаштувань до тіла листа.
 */
function cmsf_mail_body($body, $is_html) {
    $settings = cmsf_settings();
    $footer = trim((string)$settings['footer']);

    if ($footer === '') {
        return $body;
    }

    if ($is_html) {
        return $body . '<p>' . nl2br(esc_html($footer)) . '</p>';
    }

    return $body . "\n\n" . $footer;
}

/**
 * Надсилає лист одному сайту зі старого списку.
 *
 * Перед відправленням перевіряє:
 * - чи існує сайт;
 * - чи існує шаблон;
 * - чи є коректний email;
 * - чи не перебуває email у глобальному блеклисті.
 *
 * Результат записується до старої історії розсилок.
 */
function cmsf_rate_limit_stats() {
    $s = cmsf_settings();
    $hour_key = wp_date('Y-m-d-H');
    $day_key = wp_date('Y-m-d');
    $usage = class_exists('UAPM_Settings')
        ? get_option('uapm_mail_rate_usage', [])
        : get_option('cmsf_mail_rate_usage', []);
    if (!is_array($usage)) $usage = [];
    $hour_count = ($usage['hour_key'] ?? '') === $hour_key ? (int)($usage['hour_count'] ?? 0) : 0;
    $day_count = ($usage['day_key'] ?? '') === $day_key ? (int)($usage['day_count'] ?? 0) : 0;
    return [
        'hour_key' => $hour_key,
        'hour_count' => $hour_count,
        'hour_limit' => max(0, (int)($s['hourly_email_limit'] ?? 30)),
        'day_key' => $day_key,
        'day_count' => $day_count,
        'day_limit' => max(0, (int)($s['daily_email_limit'] ?? 200)),
    ];
}

function cmsf_rate_limit_check() {
    if (class_exists('UAPM_Settings') && is_callable(array('UAPM_Settings', 'mail_rate_limit_check'))) {
        $global_limit = UAPM_Settings::mail_rate_limit_check();
        if (is_wp_error($global_limit)) return $global_limit;
    }
    $st = cmsf_rate_limit_stats();
    if ($st['hour_limit'] > 0 && $st['hour_count'] >= $st['hour_limit']) {
        return new \WP_Error('rate_limit_hour', sprintf('Досягнуто погодинний ліміт відправки (%d/%d). Спробуйте пізніше або змініть ліміт у Налаштуваннях Finder.', $st['hour_count'], $st['hour_limit']));
    }
    if ($st['day_limit'] > 0 && $st['day_count'] >= $st['day_limit']) {
        return new \WP_Error('rate_limit_day', sprintf('Досягнуто денний ліміт відправки (%d/%d). Спробуйте завтра або змініть ліміт у Налаштуваннях Finder.', $st['day_count'], $st['day_limit']));
    }
    return true;
}

function cmsf_rate_limit_record($count = 1) {
    $st = cmsf_rate_limit_stats();
    update_option('cmsf_mail_rate_usage', [
        'hour_key' => $st['hour_key'],
        'hour_count' => $st['hour_count'] + max(1, (int)$count),
        'day_key' => $st['day_key'],
        'day_count' => $st['day_count'] + max(1, (int)$count),
    ], false);
    if (class_exists('UAPM_Settings') && is_callable(array('UAPM_Settings', 'mail_rate_limit_record'))) {
        UAPM_Settings::mail_rate_limit_record($count);
    }
}

function cmsf_rate_limit_reset() {
    delete_option('cmsf_mail_rate_usage');
    delete_option('uapm_mail_rate_usage');
}

function cmsf_send_site($site_id, $template_id) {
    global $wpdb, $cmsf_mail_error;

    $sites_table = cmsf_t('sites');

    // Завантажуємо сайт зі списку.
    $site = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT * FROM $sites_table WHERE id = %d",
            $site_id
        ),
        ARRAY_A
    );

    if (!$site) {
        return [
            'ok'      => false,
            'skipped' => true,
            'error'   => 'Сайт не знайдено'
        ];
    }

    // Завантажуємо шаблон листа.
    $template = cmsf_template_get($template_id);

    if (!$template) {
        return [
            'ok'      => false,
            'skipped' => true,
            'error'   => 'Шаблон не знайдено'
        ];
    }

    // Підтримуємо одну або кілька адрес через кому/крапку з комою.
    $raw = trim((string)($site['email'] ?? ''));
    if ($raw === '') $raw = trim((string)($site['emails'] ?? ''));
    $parts = preg_split('/[,;\\s]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
    $recipients = [];
    foreach ($parts as $part) {
        $email = strtolower(sanitize_email($part));
        if (!is_email($email)) continue;
        if (function_exists(__NAMESPACE__ . '\\cmsf_contact_is_blocked') && cmsf_contact_is_blocked($email)) continue;
        $recipients[$email] = $email;
    }
    $recipients = array_values($recipients);
    if (!$recipients) {
        return ['ok' => false, 'skipped' => true, 'error' => 'Немає коректних email поза блеклистом'];
    }

    // Підготовлюємо тему та текст листа.
    $is_html = !empty($template['is_html']);

    $subject = preg_replace(
        '/[\r\n]+/',
        ' ',
        cmsf_render($template['subject'], $site)
    );

    $body = cmsf_mail_body(
        cmsf_render($template['body'], $site, $is_html),
        $is_html
    );

    // Фіксуємо помилку PHPMailer, якщо WordPress повідомить про неї.
    $cmsf_mail_error = '';

    $mail_error_callback = function ($error) {
        global $cmsf_mail_error;

        if (is_wp_error($error)) {
            $cmsf_mail_error = $error->get_error_message();
        }
    };

    add_action('wp_mail_failed', $mail_error_callback);

    $limit_check = cmsf_rate_limit_check();
    if (is_wp_error($limit_check)) {
        return [
            'ok'      => false,
            'skipped' => true,
            'error'   => $limit_check->get_error_message(),
        ];
    }

    // Відправляємо лист через стандартний механізм WordPress і чинний SMTP.
    $ok = (bool)wp_mail(
        $recipients,
        $subject,
        $body,
        cmsf_mail_headers($is_html)
    );

    remove_action('wp_mail_failed', $mail_error_callback);

    if ($ok) {
        cmsf_rate_limit_record(1);
    }

    // Формуємо результат відправлення.
    $error = $ok
        ? ''
        : mb_substr(
            $cmsf_mail_error ?: 'wp_mail повернув false. Перевірте SMTP.',
            0,
            250
        );

    $now = cmsf_now();

    // Оновлюємо статус сайту.
    $wpdb->update(
        $sites_table,
        [
            'sent_at'      => $now,
            'send_ok'      => $ok ? 1 : 0,
            'send_error'   => $error,
            'send_count'   => (int)$site['send_count'] + 1,
            'last_template'=> $template_id,
        ],
        ['id' => $site_id]
    );

    // Зберігаємо результат у журналі.
    $wpdb->insert(
        cmsf_t('log'),
        [
            'site_id'     => $site_id,
            'list_id'     => (int)$site['list_id'],
            'template_id' => $template_id,
            'email'       => implode(', ', $recipients),
            'sent_at'     => $now,
            'ok'          => $ok ? 1 : 0,
            'error'       => $error,
        ]
    );

    return [
        'ok'      => $ok,
        'error'   => $error,
        'sent_at' => $now
    ];
}
