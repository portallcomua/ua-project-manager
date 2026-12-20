<?php
if (!defined('ABSPATH')) {
    exit;
}

class UAPM_Mailings {

    public static function init() {

        // Upgrade only this module's progress column on existing installations.
        add_action('admin_menu', array(__CLASS__, 'register_menu'), 60);
        add_action('admin_post_uapm_send_mailing', array(__CLASS__, 'send_mailing'));
        add_action('wp_ajax_uapm_send_mailing_batch', array(__CLASS__, 'ajax_send_mailing_batch'));
        add_action('wp_ajax_uapm_get_mailing_report', array(__CLASS__, 'ajax_get_mailing_report'));
        add_action('wp_ajax_uapm_get_mailings_overview', array(__CLASS__, 'ajax_get_mailings_overview'));
        add_action('wp_ajax_uapm_test_mailing_send', array(__CLASS__, 'ajax_test_mailing_send'));
        add_action('admin_post_uapm_toggle_mailing_pause', array(__CLASS__, 'toggle_mailing_pause'));
        add_action('uapm_process_mailing_recipient', array(__CLASS__, 'process_mailing_recipient'));
        add_action('admin_init', array(__CLASS__, 'maybe_upgrade_schema'), 1);
        add_action('admin_init', array(__CLASS__, 'schedule_queued_mailings'), 40);
        add_action('admin_post_uapm_save_mailing', array(__CLASS__, 'save_mailing'));
    }

    public static function register_menu() {
        add_submenu_page(
            'uapm',
            'Розсилки проєктів',
            'Розсилки проєктів',
            'uapm_manage_projects',
            'uapm-mailings',
            array(__CLASS__, 'render_page')
        );
        add_submenu_page(
            'uapm',
            'Звіти розсилок',
            'Звіти розсилок',
            'uapm_manage_projects',
            'uapm-mailing-reports',
            array(__CLASS__, 'render_reports')
        );
    }

    private static function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'uapm_mailings';
    }

    public static function status_meta($status) {
        $map = array(
            'queued' => array('label' => 'У черзі', 'class' => 'is-queued'),
            'sent' => array('label' => 'Завершено', 'class' => 'is-sent'),
            'paused' => array('label' => 'На паузі', 'class' => 'is-paused'),
            'draft' => array('label' => 'Чернетка', 'class' => 'is-draft'),
            'failed' => array('label' => 'Помилка', 'class' => 'is-failed'),
        );
        $key = sanitize_key((string) $status);
        return $map[$key] ?? array('label' => $key !== '' ? $key : 'Чернетка', 'class' => 'is-draft');
    }

    /** Returns associative map [project_id => status] and active project ID lookup. */
    public static function get_project_statuses() {
        static $cache = null;
        if (is_array($cache)) return $cache;
        $cache = array();
        if (!class_exists('UAPM_Projects')) return $cache;
        $all = UAPM_Projects::get_all(array('limit' => 500, 'orderby' => 'id', 'order' => 'ASC'));
        foreach ((array) $all as $p) {
            if (!is_object($p) || empty($p->id)) continue;
            $cache[(int) $p->id] = sanitize_key((string) ($p->status ?? 'active'));
        }
        return $cache;
    }

    /** Build template -> linked project IDs map across Finder sync map and project meta. */
    public static function get_template_project_links() {
        static $cache = null;
        if (is_array($cache)) return $cache;
        $cmsf_links = array();
        $uapm_links = array();

        $map = get_option('cmsf_project_template_map', array());
        if (is_array($map)) {
            foreach ($map as $key => $tpl_id) {
                $tpl_id = absint($tpl_id);
                if (preg_match('/^project_(\d+)(?:_(?:uk|en))?$/', (string) $key, $m)) {
                    $pid = absint($m[1]);
                    if ($pid && $tpl_id) {
                        $cmsf_links[$tpl_id][$pid] = $pid;
                    }
                    if ($pid) {
                        $uapm_links[(string) $key][$pid] = $pid;
                    }
                }
            }
        }

        if (class_exists('UAPM_Projects')) {
            $statuses = self::get_project_statuses();
            foreach ($statuses as $pid => $st) {
                $meta_tid = absint(UAPM_Projects::get_meta($pid, 'email_template_id', 0));
                if ($meta_tid) {
                    $cmsf_links[$meta_tid][$pid] = $pid;
                }
            }
        }

        $uapm_tpls = class_exists('UAPM_Email_Templates') ? UAPM_Email_Templates::get_all() : get_option('uapm_email_templates', array());
        if (is_array($uapm_tpls)) {
            foreach ($uapm_tpls as $key => $tpl) {
                if (preg_match('/^project_(\d+)(?:_(?:uk|en))?$/', (string) $key, $m)) {
                    $pid = absint($m[1]);
                    if ($pid) {
                        $uapm_links[(string) $key][$pid] = $pid;
                    }
                }
            }
        }

        $cache = array('cmsf' => $cmsf_links, 'uapm' => $uapm_links);
        return $cache;
    }

    /**
     * Evaluate whether a CMSF template should appear in mailing selectors.
     * Standalone templates (not tied to any project) remain selectable.
     * Templates tied to projects are selectable ONLY if at least one linked project is active.
     */
    public static function cmsf_template_active_info($cmsf_id) {
        $cmsf_id = absint($cmsf_id);
        $links = self::get_template_project_links();
        $statuses = self::get_project_statuses();
        $pids = isset($links['cmsf'][$cmsf_id]) ? array_values($links['cmsf'][$cmsf_id]) : array();
        if (!$pids) {
            return array('is_active' => true, 'project_id' => 0, 'project_status' => '');
        }
        $first_pid = (int) $pids[0];
        $first_status = (string) ($statuses[$first_pid] ?? '');
        foreach ($pids as $pid) {
            if (($statuses[(int) $pid] ?? '') === 'active') {
                return array('is_active' => true, 'project_id' => (int) $pid, 'project_status' => 'active');
            }
        }
        return array('is_active' => false, 'project_id' => $first_pid, 'project_status' => $first_status);
    }

    public static function uapm_template_active_info($key) {
        $key = (string) $key;
        $links = self::get_template_project_links();
        $statuses = self::get_project_statuses();
        $pids = isset($links['uapm'][$key]) ? array_values($links['uapm'][$key]) : array();
        if (!$pids && preg_match('/^project_(\d+)(?:_(?:uk|en))?$/', $key, $m)) {
            $pids = array(absint($m[1]));
        }
        if (!$pids) {
            return array('is_active' => true, 'project_id' => 0, 'project_status' => '');
        }
        $first_pid = (int) $pids[0];
        $first_status = (string) ($statuses[$first_pid] ?? '');
        foreach ($pids as $pid) {
            if (($statuses[(int) $pid] ?? '') === 'active') {
                return array('is_active' => true, 'project_id' => (int) $pid, 'project_status' => 'active');
            }
        }
        return array('is_active' => false, 'project_id' => $first_pid, 'project_status' => $first_status);
    }

    public static function filter_cmsf_templates_for_active_projects($rows) {
        $out = array();
        foreach ((array) $rows as $row) {
            $tid = is_array($row) ? absint($row['id'] ?? 0) : absint($row->id ?? 0);
            if ($tid && !self::cmsf_template_active_info($tid)['is_active']) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    public static function format_mailing_stats($mailing) {
        $total = absint($mailing->recipient_count ?? 0);
        $sent = absint($mailing->sent_count ?? 0);
        $failed = absint($mailing->failed_count ?? 0);
        $processed = min($total > 0 ? $total : ($sent + $failed), $sent + $failed);
        $status = (string) ($mailing->status ?? 'draft');
        $queued = $status === 'sent' ? 0 : max(0, $total - $processed);
        $percent = $total > 0 ? (int) min(100, round(($processed / $total) * 100)) : ($status === 'sent' ? 100 : 0);
        $meta = self::status_meta($status);
        return array(
            'id' => absint($mailing->id ?? 0),
            'status' => $status,
            'status_label' => $meta['label'],
            'status_class' => $meta['class'],
            'total' => $total,
            'processed' => $processed,
            'queued' => $queued,
            'sent' => $sent,
            'failed' => $failed,
            'percent' => $percent,
        );
    }

    public static function maybe_upgrade_schema() {
        if (!current_user_can('manage_options')) return;
        if (get_option('uapm_mailings_schema_version') === '2') return;
        self::install_schema();
        update_option('uapm_mailings_schema_version', '2', false);
    }

    public static function install_schema() {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            subject varchar(255) NOT NULL,
            message longtext NOT NULL,
            project_id bigint(20) unsigned NOT NULL DEFAULT 0,
            target_filter varchar(120) NOT NULL DEFAULT 'customers',
            recipients longtext NULL,
            recipient_snapshot longtext NULL,
            recipient_results longtext NULL,
            status varchar(30) NOT NULL DEFAULT 'draft',
            recipient_count int(10) unsigned NOT NULL DEFAULT 0,
            sent_count int(10) unsigned NOT NULL DEFAULT 0,
            failed_count int(10) unsigned NOT NULL DEFAULT 0,
            last_email varchar(255) NOT NULL DEFAULT '',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            sent_at datetime NULL,
            PRIMARY KEY  (id),
            KEY project_id (project_id),
            KEY status (status),
            KEY created_at (created_at)
        ) {$charset};";

        dbDelta($sql);
        $cols = $wpdb->get_col("SHOW COLUMNS FROM {$table}", 0);
        if (is_array($cols) && !in_array('recipient_snapshot', $cols, true)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN recipient_snapshot longtext NULL AFTER recipients");
        }
        if (is_array($cols) && !in_array('recipient_results', $cols, true)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN recipient_results longtext NULL AFTER recipient_snapshot");
        }
        if (is_array($cols) && !in_array('target_filter', $cols, true)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN target_filter varchar(120) NOT NULL DEFAULT 'customers' AFTER project_id");
        }
    }

    public static function create($data) {
        global $wpdb;

        $name = sanitize_text_field($data['name'] ?? '');
        $subject = sanitize_text_field($data['subject'] ?? '');
        $message = wp_kses_post($data['message'] ?? '');

        if (!$name || !$subject || !$message) {
            return new WP_Error('uapm_invalid_mailing', 'Заповніть назву, тему та текст розсилки.');
        }

        $result = $wpdb->insert(self::table_name(), array(
            'name' => $name,
            'subject' => $subject,
            'message' => $message,
            'project_id' => absint($data['project_id'] ?? 0),
            'target_filter' => sanitize_text_field($data['target_filter'] ?? 'customers'),
            'recipients' => wp_json_encode(self::extract_emails($data['recipients'] ?? '')),
            'status' => 'draft',
            'created_by' => get_current_user_id(),
            'created_at' => current_time('mysql'),
        ));

        return $result ? (int) $wpdb->insert_id : new WP_Error('uapm_mailing_error', 'Не вдалося створити розсилку.');
    }

    public static function get($id) {
        global $wpdb;

        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::table_name() . " WHERE id = %d",
            absint($id)
        ));
    }

    public static function get_all($limit = 50) {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::table_name() . " ORDER BY created_at DESC LIMIT %d",
            min(200, max(1, absint($limit)))
        ));
    }

    private static function extract_emails($raw) {
        preg_match_all('/[A-Z0-9._%+\\-]+@[A-Z0-9.\\-]+\\.[A-Z]{2,}/i', (string) $raw, $matches);
        $emails = array_map('strtolower', (array) ($matches[0] ?? array()));
        $emails = array_values(array_unique(array_filter($emails, 'is_email')));
        return $emails;
    }

    private static function get_mailing_recipients($mailing) {
        if (!$mailing) return array();
        if (($mailing->target_filter ?? '') === 'manual') {
            $emails = json_decode((string) ($mailing->recipients ?? '[]'), true);
            $emails = is_array($emails) ? $emails : array();
            $emails = self::extract_emails(implode("\n", $emails));
            sort($emails, SORT_STRING);
            return array_map(static function ($email) {
                return (object) array('email' => $email, 'name' => '', 'domain' => '', 'url' => '', 'site_title' => '');
            }, $emails);
        }
        return self::get_recipients(absint($mailing->project_id), $mailing->target_filter ?? 'customers');
    }

    public static function get_recipients($project_id = 0, $source = 'customers') {
        global $wpdb;
        $project_id = absint($project_id);
        $source = sanitize_text_field((string) $source);
        if ($source === '') $source = 'customers';

        if ($source === 'paybox_pro') {
            $licenses = $wpdb->prefix . 'upb_licenses';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($licenses))) !== $licenses) return array();
            $map = get_option('uapm_paybox_project_map', array());
            $sid = ($project_id && is_array($map) && !empty($map[$project_id])) ? absint($map[$project_id]) : 0;
            if ($project_id && !$sid) return array();
            if ($sid) {
                return $wpdb->get_results($wpdb->prepare(
                    "SELECT DISTINCT email, '' AS name FROM {$licenses} WHERE service_id=%d AND email <> '' AND status='active' ORDER BY email ASC",
                    $sid
                ));
            }
            return $wpdb->get_results("SELECT DISTINCT email, '' AS name FROM {$licenses} WHERE email <> '' AND status='active' ORDER BY email ASC");
        }

        if ($source === 'click_counter') {
            $emails_table = $wpdb->prefix . 'uacc_emails';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($emails_table))) !== $emails_table) return array();
            if ($project_id) {
                return $wpdb->get_results($wpdb->prepare(
                    "SELECT DISTINCT e.email, '' AS name FROM {$emails_table} e INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = e.button_id AND pm.meta_key = '_uacc_project_id' AND pm.meta_value = %s WHERE e.email <> '' ORDER BY e.email ASC",
                    (string) $project_id
                ));
            }
            return $wpdb->get_results("SELECT DISTINCT email, '' AS name FROM {$emails_table} WHERE email <> '' ORDER BY email ASC");
        }

        if (0 === strpos($source, 'cmsf_sites_list:')) {
            $list_id = absint(substr($source, strlen('cmsf_sites_list:')));
            $sites_table = $wpdb->prefix . 'cmsf_sites';
            $blacklist = $wpdb->prefix . 'cmsfc_blacklist';
            if (!$list_id || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($sites_table))) !== $sites_table) return array();

            $has_bl = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($blacklist))) === $blacklist;
            $sites = $wpdb->get_results($wpdb->prepare(
                "SELECT domain, url, title, cms, version, latest, email, emails FROM {$sites_table} WHERE list_id=%d AND (email <> '' OR emails <> '') ORDER BY domain ASC",
                $list_id
            ));

            $recipients = array();
            foreach ((array) $sites as $site) {
                $raw = trim((string) ($site->emails ?? '')) . ',' . trim((string) ($site->email ?? ''));
                foreach (preg_split('/[,;\\s]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) as $part) {
                    $email = strtolower(sanitize_email($part));
                    if (!is_email($email)) continue;
                    if ($has_bl && $wpdb->get_var($wpdb->prepare("SELECT id FROM {$blacklist} WHERE email=%s LIMIT 1", $email))) continue;
                    if (!isset($recipients[$email])) {
                        $recipients[$email] = (object) array(
                            'email' => $email,
                            'name' => sanitize_text_field((string) ($site->title ?? '')),
                            'domain' => sanitize_text_field((string) ($site->domain ?? '')),
                            'url' => esc_url_raw((string) ($site->url ?? '')),
                            'site_title' => sanitize_text_field((string) ($site->title ?? '')),
                            'cms' => sanitize_text_field((string) ($site->cms ?? '')),
                            'version' => sanitize_text_field((string) ($site->version ?? '')),
                            'latest_version' => sanitize_text_field((string) ($site->latest ?? '')),
                        );
                    }
                }
            }
            $recipients = array_values($recipients);
            usort($recipients, static function ($a, $b) {
                return strcmp((string) $a->email, (string) $b->email);
            });
            return $recipients;
        }

        if (0 === strpos($source, 'cmsfc_list:')) {
            $list_id = absint(substr($source, 11));
            $contacts = $wpdb->prefix . 'cmsfc_contacts';
            $blacklist = $wpdb->prefix . 'cmsfc_blacklist';
            if (!$list_id || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($contacts))) !== $contacts) return array();
            $has_bl = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($blacklist))) === $blacklist;
            if ($has_bl) {
                return $wpdb->get_results($wpdb->prepare(
                    "SELECT DISTINCT c.email, '' AS name FROM {$contacts} c LEFT JOIN {$blacklist} b ON b.email = c.email WHERE c.list_id=%d AND c.email <> '' AND b.id IS NULL ORDER BY c.email ASC",
                    $list_id
                ));
            }
            return $wpdb->get_results($wpdb->prepare(
                "SELECT DISTINCT email, '' AS name FROM {$contacts} WHERE list_id=%d AND email <> '' ORDER BY email ASC",
                $list_id
            ));
        }

        $customers = $wpdb->prefix . 'uapm_customers';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($customers))) !== $customers) {
            return array();
        }
        if ($project_id) {
            $payments = $wpdb->prefix . 'uapm_payments';
            return $wpdb->get_results($wpdb->prepare(
                "SELECT DISTINCT c.email, c.name
                 FROM {$customers} c
                 WHERE c.email <> ''
                 AND c.mailing_consent = 1
                 AND EXISTS (
                    SELECT 1 FROM {$payments} p
                    WHERE p.project_id = %d
                    AND p.customer_email = c.email
                 )
                 ORDER BY c.email ASC",
                $project_id
            ));
        }
        return $wpdb->get_results(
            "SELECT DISTINCT email, name
             FROM {$customers}
             WHERE email <> '' AND mailing_consent = 1
             ORDER BY email ASC"
        );
    }

    private static function resolve_saved_template($template_id) {
        global $wpdb;
        if (preg_match('/^cmsf:(\d+)$/', (string) $template_id, $m)) {
            $table = $wpdb->prefix . 'cmsf_templates';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) return false;
            $row = $wpdb->get_row($wpdb->prepare("SELECT subject, body FROM {$table} WHERE id = %d", absint($m[1])), ARRAY_A);
            return is_array($row) ? $row : false;
        }
        if (preg_match('/^repeat:(\d+)$/', (string) $template_id, $m)) {
            $mailing = self::get(absint($m[1]));
            return $mailing ? array('subject' => (string) $mailing->subject, 'body' => (string) $mailing->message) : false;
        }
        if (preg_match('/^uapm:(.+)$/', (string) $template_id, $m)) {
            $templates = class_exists('UAPM_Email_Templates') ? UAPM_Email_Templates::get_all() : get_option('uapm_email_templates', array());
            if (!is_array($templates)) return false;
            $key = $m[1];
            return isset($templates[$key]) && is_array($templates[$key]) ? $templates[$key] : false;
        }
        return false;
    }

    public static function save_mailing() {
        global $wpdb;
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }

        check_admin_referer('uapm_save_mailing');

        $project_id = absint($_POST['project_id'] ?? 0);
        $recipient_source = sanitize_text_field(wp_unslash($_POST['recipient_source'] ?? 'customers'));
        $manual_recipients = isset($_POST['manual_recipients']) ? wp_unslash($_POST['manual_recipients']) : '';
        $template_id = sanitize_text_field(wp_unslash($_POST['template_id'] ?? ''));
        $template = self::resolve_saved_template($template_id);
        $template_message = is_array($template) ? (string) ($template['body'] ?? '') : '';
        $template_subject = is_array($template) ? sanitize_text_field($template['subject'] ?? '') : '';
        if (!$template || trim(wp_strip_all_tags($template_message)) === '' || $template_subject === '') {
            wp_safe_redirect(add_query_arg('uapm_error', rawurlencode('Спочатку виберіть готовий шаблон листа.'), admin_url('admin.php?page=uapm-mailings')));
            exit;
        }
        $id = self::create(array(
            'name' => wp_unslash($_POST['name'] ?? ''),
            'subject' => $template_subject,
            'message' => $template_message,
            'project_id' => $project_id,
            'target_filter' => $recipient_source,
            'recipients' => $recipient_source === 'manual' ? $manual_recipients : '',
        ));

        if (!is_wp_error($id) && $project_id && class_exists('UAPM_Projects')) {
            UAPM_Projects::save_meta($project_id, 'mailing_attached', 1);
            UAPM_Projects::save_meta($project_id, 'mailing_email_attached', 1);
            UAPM_Projects::save_meta($project_id, 'mailing_last_id', absint($id));
        }

        $url = admin_url('admin.php?page=uapm-mailings');

        if (!is_wp_error($id) && !empty($_POST['send_now'])) {
            $mailing = self::get($id);
            $recipients = self::get_mailing_recipients($mailing);
            if (!$recipients) {
                $url = add_query_arg('uapm_empty', '1', $url);
            } else {
                $wpdb->update(self::table_name(), array(
                    'status' => 'queued',
                    'recipient_count' => count($recipients),
                    'recipient_snapshot' => wp_json_encode(array_values(array_unique(array_map(static function($recipient){ return strtolower(sanitize_email((string)($recipient->email ?? ''))); }, $recipients)))),
                    'recipient_results' => wp_json_encode(array()),
                ), array('id' => absint($id)));
                $args = array(absint($id));
                if (!wp_next_scheduled('uapm_process_mailing_recipient', $args)) {
                    wp_schedule_single_event(time() + 5, 'uapm_process_mailing_recipient', $args);
                }
                // The admin page also starts the live AJAX batch worker immediately after redirect.
                $url = add_query_arg(array('uapm_queued' => '1', 'uapm_mailing_id' => absint($id)), $url);
            }
        }

        if (is_wp_error($id)) {
            $url = add_query_arg('uapm_error', rawurlencode($id->get_error_message()), $url);
        } else {
            $url = add_query_arg('uapm_saved', '1', $url);
        }

        wp_safe_redirect($url);
        exit;
    }

    public static function send_mailing() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        check_admin_referer('uapm_send_mailing');
        $id = absint($_POST['mailing_id'] ?? 0);
        $mailing = self::get($id);
        if (!$mailing || $mailing->status === 'sent') {
            wp_die('Розсилку не знайдено або її вже завершено.');
        }
        $recipients = self::get_mailing_recipients($mailing);
        if (!$recipients) {
            wp_safe_redirect(add_query_arg(array('page' => 'uapm-mailings', 'uapm_empty' => '1'), admin_url('admin.php')));
            exit;
        }
        global $wpdb;
        $existing_done = absint($mailing->sent_count ?? 0) + absint($mailing->failed_count ?? 0);
        $is_resume = ($mailing->status === 'paused' && ($existing_done > 0 || trim((string) ($mailing->last_email ?? '')) !== ''));
        if ($is_resume) {
            $wpdb->update(self::table_name(), array(
                'status' => 'queued',
                'recipient_count' => max(absint($mailing->recipient_count ?? 0), count($recipients)),
            ), array('id' => $id));
        } else {
            $wpdb->update(self::table_name(), array(
                'status' => 'queued',
                'recipient_count' => count($recipients),
                'recipient_snapshot' => wp_json_encode(array_values(array_unique(array_map(static function($recipient){ return strtolower(sanitize_email((string)($recipient->email ?? ''))); }, $recipients)))),
                'recipient_results' => wp_json_encode(array()),
                'sent_count' => 0,
                'failed_count' => 0,
                'last_email' => '',
                'sent_at' => null,
            ), array('id' => $id));
        }
        $args = array($id);
        if (!wp_next_scheduled('uapm_process_mailing_recipient', $args)) {
            wp_schedule_single_event(time() + 5, 'uapm_process_mailing_recipient', $args);
        }
        wp_safe_redirect(add_query_arg(array(
            'page' => 'uapm-mailings',
            'uapm_queued' => '1',
            'uapm_mailing_id' => $id,
        ), admin_url('admin.php')));
        exit;
    }

    /** Process a bounded batch through the same recipient pipeline used by the queue. */
    public static function ajax_send_mailing_batch() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        }
        check_ajax_referer('uapm_mailing_batch', 'nonce');
        $id = absint($_POST['mailing_id'] ?? 0);
        $mailing = self::get($id);
        if (!$mailing) wp_send_json_error(array('message' => 'Розсилку не знайдено.'));
        if ($mailing->status === 'sent') {
            $stats = self::format_mailing_stats($mailing);
            wp_send_json_success(array_merge($stats, array('done' => true, 'paused' => false, 'rate_limited' => false, 'message' => 'Розсилку завершено.')));
        }
        if ($mailing->status === 'paused') {
            $stats = self::format_mailing_stats($mailing);
            wp_send_json_success(array_merge($stats, array('done' => false, 'paused' => true, 'rate_limited' => false, 'message' => 'Розсилку поставлено на паузу.')));
        }
        $total = absint($mailing->recipient_count);
        if (!$total) {
            $recipients = self::get_mailing_recipients($mailing);
            $total = count($recipients);
            global $wpdb;
            $wpdb->update(self::table_name(), array('recipient_count' => $total, 'status' => 'queued'), array('id' => $id));
        }
        if (!$total) wp_send_json_error(array('message' => 'У списку немає коректних адрес.'));

        $batch_size = min(25, max(1, absint($_POST['batch_size'] ?? 25)));
        $rate_limited = false;
        $limit_message = '';
        for ($i = 0; $i < $batch_size; $i++) {
            $current = self::get($id);
            if (!$current || in_array($current->status, array('sent', 'paused'), true)) break;
            $done_before = absint($current->sent_count) + absint($current->failed_count);
            self::process_mailing_recipient($id, false, true);
            $after = self::get($id);
            if (!$after) break;
            $done_after = absint($after->sent_count) + absint($after->failed_count);
            if ($after->status === 'sent' || $after->status === 'paused') break;
            if ($done_after <= $done_before) {
                if (class_exists('UAPM_Settings')) {
                    $chk = UAPM_Settings::mail_rate_limit_check();
                    if (is_wp_error($chk)) {
                        $rate_limited = true;
                        $limit_message = $chk->get_error_message();
                    }
                }
                break;
            }
        }
        $mailing = self::get($id);
        $stats = self::format_mailing_stats($mailing);
        wp_send_json_success(array_merge($stats, array(
            'done' => ($mailing->status ?? '') === 'sent' || $stats['queued'] <= 0,
            'paused' => ($mailing->status ?? '') === 'paused',
            'rate_limited' => $rate_limited,
            'message' => $limit_message,
        )));
    }

    public static function ajax_get_mailing_report() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        check_ajax_referer('uapm_mailing_report', 'nonce');
        $mailing = self::get(absint($_POST['mailing_id'] ?? 0));
        if (!$mailing) wp_send_json_error(array('message' => 'Звіт не знайдено.'), 404);
        $recipients = json_decode((string) ($mailing->recipient_snapshot ?? ''), true);
        if (!is_array($recipients) || !$recipients) $recipients = array_map(static function($item){ return strtolower(sanitize_email((string)($item->email ?? ''))); }, self::get_mailing_recipients($mailing));
        $results = json_decode((string) ($mailing->recipient_results ?? '[]'), true);
        wp_send_json_success(array('recipients' => array_values(array_filter($recipients, 'is_email')), 'results' => is_array($results) ? $results : array(), 'status' => (string) $mailing->status));
    }

    public static function toggle_mailing_pause() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        $id = absint($_POST['mailing_id'] ?? 0);
        check_admin_referer('uapm_toggle_mailing_pause_' . $id);
        $mailing = self::get($id);
        if (!$mailing || $mailing->status === 'sent') {
            wp_safe_redirect(admin_url('admin.php?page=uapm-mailings'));
            exit;
        }
        global $wpdb;
        if ($mailing->status === 'queued') {
            $wpdb->update(self::table_name(), array('status' => 'paused'), array('id' => $id));
            wp_clear_scheduled_hook('uapm_process_mailing_recipient', array($id));
        } else {
            $wpdb->update(self::table_name(), array('status' => 'queued'), array('id' => $id));
            if (!wp_next_scheduled('uapm_process_mailing_recipient', array($id))) {
                wp_schedule_single_event(time() + 3, 'uapm_process_mailing_recipient', array($id));
            }
        }
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-mailings'), admin_url('admin.php')));
        exit;
    }

    public static function ajax_get_mailings_overview() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        }
        check_ajax_referer('uapm_mailings_overview', 'nonce');
        $rows = self::get_all(100);
        $items = array();
        $has_queued = false;
        foreach ((array) $rows as $m) {
            $s = self::format_mailing_stats($m);
            if ($s['status'] === 'queued') $has_queued = true;
            $items[] = $s;
        }
        wp_send_json_success(array('items' => $items, 'has_queued' => $has_queued));
    }

    public static function ajax_test_mailing_send() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        }
        check_ajax_referer('uapm_test_mailing_send', 'nonce');
        $to = sanitize_email(wp_unslash($_POST['to'] ?? ''));
        if (!is_email($to)) {
            wp_send_json_error(array('message' => 'Вкажіть коректну email-адресу отримувача.'));
        }
        $smtp = function_exists('UAPM\\WebFinder\\cmsf_smtp_settings') ? \UAPM\WebFinder\cmsf_smtp_settings() : array();
        $transport = (!empty($smtp['enabled']) && !empty($smtp['host']) && !empty($smtp['username']) && !empty($smtp['password']))
            ? 'SMTP (' . sanitize_text_field($smtp['host']) . ':' . absint($smtp['port'] ?? 465) . ')'
            : 'PHP mail() (SMTP-пароль не задано або SMTP вимкнено)';
        $headers = class_exists('UAPM_Settings') && is_callable(array('UAPM_Settings', 'campaign_mail_headers'))
            ? UAPM_Settings::campaign_mail_headers(true)
            : array('Content-Type: text/html; charset=UTF-8');
        $GLOBALS['uapm_test_mailing_error'] = '';
        $cb = function ($wp_error) {
            if (is_wp_error($wp_error)) {
                $GLOBALS['uapm_test_mailing_error'] = $wp_error->get_error_message();
            }
        };
        add_action('wp_mail_failed', $cb);
        try {
            $ok = wp_mail(
                $to,
                'Тест розсилки UA Project Manager — ' . wp_date('Y-m-d H:i'),
                '<p>Це тестовий лист перед запуском email-розсилки.</p><p><strong>Транспорт:</strong> ' . esc_html($transport) . '</p><p><strong>Сайт:</strong> ' . esc_html(home_url('/')) . '</p>',
                $headers
            );
        } finally {
            remove_action('wp_mail_failed', $cb);
        }
        if ($ok) {
            wp_send_json_success(array(
                'message' => 'Тестовий лист прийнято поштовим сервером (' . $transport . '). Перевірте «Вхідні» та «Спам» для ' . $to . '.',
                'transport' => $transport,
            ));
        }
        $err = !empty($GLOBALS['uapm_test_mailing_error'])
            ? (string) $GLOBALS['uapm_test_mailing_error']
            : 'wp_mail() повернув false. Перевірте SMTP-налаштування (хост, порт, пароль скриньки).';
        wp_send_json_error(array('message' => $err, 'transport' => $transport));
    }

    public static function schedule_queued_mailings() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) return;
        global $wpdb;
        $ids = $wpdb->get_col("SELECT id FROM " . self::table_name() . " WHERE status='queued' ORDER BY id ASC LIMIT 20");
        foreach ((array) $ids as $id) {
            $args = array(absint($id));
            if (!get_transient('uapm_mailing_lock_' . absint($id)) && !wp_next_scheduled('uapm_process_mailing_recipient', $args)) {
                wp_schedule_single_event(time() + 5, 'uapm_process_mailing_recipient', $args);
            }
        }
    }

    /**
     * Sends one recipient per scheduled task. This keeps each web request short
     * and applies a configurable delay between messages on shared hosting.
     */
    public static function process_mailing_recipient($mailing_id, $schedule_next = true, $ignore_interval = false) {
        global $wpdb;
        $mailing_id = absint($mailing_id);
        if (!$mailing_id) return;
        $lock = 'uapm_mailing_lock_' . $mailing_id;
        if (get_transient($lock)) { wp_schedule_single_event(time() + 60, 'uapm_process_mailing_recipient', array($mailing_id)); return; }
        set_transient($lock, 1, 55);

        try {
            $mailing = self::get($mailing_id);
            if (!$mailing || in_array($mailing->status, array('sent', 'paused'), true)) return;

            $recipients = self::get_mailing_recipients($mailing);
            // A stable order makes resumption deterministic even when source queries return rows differently.
            usort($recipients, static function ($a, $b) {
                return strcmp(
                    strtolower(sanitize_email((string) ($a->email ?? ''))),
                    strtolower(sanitize_email((string) ($b->email ?? '')))
                );
            });
            $last_email = strtolower(sanitize_email((string) ($mailing->last_email ?? '')));
            $next = null;
            foreach ((array) $recipients as $recipient) {
                $candidate = strtolower(sanitize_email((string) ($recipient->email ?? '')));
                if ($candidate !== '' && ($last_email === '' || strcmp($candidate, $last_email) > 0)) {
                    $next = $recipient;
                    break;
                }
            }

            if (!$next) {
                $wpdb->update(self::table_name(), array(
                    'status' => 'sent',
                    'recipient_count' => count($recipients),
                    'sent_at' => current_time('mysql'),
                ), array('id' => $mailing_id));
                return;
            }

            if (class_exists('UAPM_Settings')) {
                $limit = UAPM_Settings::mail_rate_limit_check();
                if (is_wp_error($limit)) {
                    $code = $limit->get_error_code();
                    // AJAX batches follow the working UA Email Newsletter pattern:
                    // send a small group in one request, but never bypass hourly/daily caps.
                    if (!($ignore_interval && $code === 'uapm_mail_interval')) {
                        if ($schedule_next) {
                            $settings = UAPM_Settings::get_all();
                            $delay = $code === 'uapm_mail_day_limit'
                                ? DAY_IN_SECONDS
                                : ($code === 'uapm_mail_interval'
                                    ? max(10, absint($settings['mail_interval_seconds'] ?? 60))
                                    : HOUR_IN_SECONDS);
                            wp_schedule_single_event(time() + $delay, 'uapm_process_mailing_recipient', array($mailing_id));
                        }
                        return;
                    }
                }
            }

            $email = strtolower(sanitize_email((string) ($next->email ?? '')));
            $sent = absint($mailing->sent_count);
            $failed = absint($mailing->failed_count);
            $is_blocked = function_exists('UAPM\WebFinder\cmsf_contact_is_blocked')
                && UAPM\WebFinder\cmsf_contact_is_blocked($email);

            $result_message = '';
            if (!is_email($email) || $is_blocked) {
                $failed++;
                $result_message = $is_blocked ? 'Адреса у чорному списку' : 'Некоректна email-адреса';
            } else {
                $name = sanitize_text_field($next->name ?? '');
                $site_host = wp_parse_url(home_url('/'), PHP_URL_HOST) ?: '';
                $site_title = sanitize_text_field($next->site_title ?? (get_bloginfo('name') ?: 'UAServer'));
                $subject_replacements = array(
                    '{{name}}' => $name,
                    '{{email}}' => $email,
                    '{email}' => $email,
                    '{domain}' => sanitize_text_field($next->domain ?? $site_host),
                    '{url}' => esc_url_raw($next->url ?? home_url('/')),
                    '{site_title}' => $site_title,
                    '{site}' => $site_title,
                    '{cms}' => sanitize_text_field($next->cms ?? ''),
                    '{version}' => sanitize_text_field($next->version ?? ''),
                    '{latest_version}' => sanitize_text_field($next->latest_version ?? ''),
                );
                $replacements = array(
                    '{{name}}' => esc_html($name),
                    '{{email}}' => esc_html($email),
                    '{email}' => esc_html($email),
                    '{domain}' => esc_html(sanitize_text_field($next->domain ?? $site_host)),
                    '{url}' => esc_url($next->url ?? home_url('/')),
                    '{site_title}' => esc_html($site_title),
                    '{site}' => esc_html($site_title),
                    '{cms}' => esc_html(sanitize_text_field($next->cms ?? '')),
                    '{version}' => esc_html(sanitize_text_field($next->version ?? '')),
                    '{latest_version}' => esc_html(sanitize_text_field($next->latest_version ?? '')),
                );
                $subject = preg_replace('/[\r\n]+/', ' ', strtr((string) $mailing->subject, $subject_replacements));
                $message = strtr((string) $mailing->message, $replacements);
                $body = strpos($message, '<') !== false ? $message : wpautop($message);
                if (function_exists('UAPM\WebFinder\cmsf_mail_body')) {
                    $body = UAPM\WebFinder\cmsf_mail_body($body, true);
                }
                if (function_exists('UAPM\WebFinder\cmsf_contact_unsubscribe_url')) {
                    $unsub_token = sanitize_text_field((string) ($next->token ?? ''));
                    if ($unsub_token === '' && isset($wpdb)) {
                        $cmsfc_tbl = $wpdb->prefix . 'cmsfc_contacts';
                        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($cmsfc_tbl))) === $cmsfc_tbl) {
                            $unsub_token = (string) $wpdb->get_var($wpdb->prepare("SELECT token FROM {$cmsfc_tbl} WHERE LOWER(email) = %s LIMIT 1", $email));
                        }
                    }
                    if ($unsub_token !== '') {
                        $unsub_url = UAPM\WebFinder\cmsf_contact_unsubscribe_url($unsub_token);
                        if ($unsub_url) {
                            $body .= '<p style="font-size:12px;color:#777;margin-top:24px"><a href="' . esc_url($unsub_url) . '">Відписатися від розсилки</a></p>';
                        }
                    }
                }
                // Keep WordPress/SMTP as the default sender. An explicit From is used only after admin opt-in.
                $headers = class_exists('UAPM_Settings') && is_callable(array('UAPM_Settings', 'campaign_mail_headers'))
                    ? UAPM_Settings::campaign_mail_headers(true)
                    : array('Content-Type: text/html; charset=UTF-8');
                $GLOBALS['uapm_mailing_last_error'] = '';
                $mail_error_callback = function ($error) {
                    if (is_wp_error($error)) $GLOBALS['uapm_mailing_last_error'] = $error->get_error_message();
                };
                add_action('wp_mail_failed', $mail_error_callback);
                $ok = wp_mail($email, $subject, $body, $headers);
                remove_action('wp_mail_failed', $mail_error_callback);
                if ($ok) {
                    $result_message = 'Прийнято wp_mail';
                    $sent++;
                    if (function_exists('UAPM\WebFinder\cmsf_rate_limit_record')) {
                        UAPM\WebFinder\cmsf_rate_limit_record(1);
                    } elseif (class_exists('UAPM_Settings')) {
                        UAPM_Settings::mail_rate_limit_record();
                    }
                } else {
                    $result_message = !empty($GLOBALS['uapm_mailing_last_error']) ? (string) $GLOBALS['uapm_mailing_last_error'] : 'wp_mail() повернув false';
                    $failed++;
                }
            }

            $results = json_decode((string) ($mailing->recipient_results ?? '[]'), true);
            $results = is_array($results) ? $results : array();
            $results[] = array('email' => $email, 'ok' => ($result_message === 'Прийнято wp_mail') ? 1 : 0, 'message' => sanitize_text_field($result_message), 'time' => current_time('mysql'));

            $has_more = false;
            foreach ((array) $recipients as $recipient_check) {
                $cand = strtolower(sanitize_email((string) ($recipient_check->email ?? '')));
                if ($cand !== '' && strcmp($cand, $email) > 0) {
                    $has_more = true;
                    break;
                }
            }
            $total_recipients = count($recipients);
            $new_status = $has_more ? 'queued' : 'sent';
            $update_row = array(
                'recipient_results' => wp_json_encode($results),
                'status' => $new_status,
                'last_email' => $email,
                'sent_count' => $sent,
                'failed_count' => $failed,
                'recipient_count' => $total_recipients,
            );
            if (!$has_more) {
                $update_row['sent_at'] = current_time('mysql');
            }
            $wpdb->update(self::table_name(), $update_row, array('id' => $mailing_id));

            if ($schedule_next && $has_more) {
                $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
                $interval = min(3600, max(10, absint($settings['mail_interval_seconds'] ?? 60)));
                wp_schedule_single_event(time() + $interval, 'uapm_process_mailing_recipient', array($mailing_id));
            }
        } finally {
            delete_transient($lock);
        }
    }

    public static function render_page() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }

        if (function_exists('wp_enqueue_media')) {
            wp_enqueue_media();
        }
        if (function_exists('UAPM\\WebFinder\\cmsf_sync_project_templates')) {
            \UAPM\WebFinder\cmsf_sync_project_templates();
        }
        $mailings = self::get_all();
        $repeat_mailing = !empty($_GET['repeat_id']) ? self::get(absint($_GET['repeat_id'])) : null;
        $repeat_emails = array();
        if ($repeat_mailing) {
            $repeat_emails = json_decode((string) ($repeat_mailing->recipient_snapshot ?? ''), true);
            if (!is_array($repeat_emails) || !$repeat_emails) $repeat_emails = array_map(static function($item){ return $item->email ?? ''; }, self::get_mailing_recipients($repeat_mailing));
            $repeat_emails = self::extract_emails(implode("\n", (array) $repeat_emails));
        }
        global $wpdb;
        $saved_templates = array();
        $cmsf_tpl_table = $wpdb->prefix . 'cmsf_templates';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($cmsf_tpl_table))) === $cmsf_tpl_table) {
            $rows = $wpdb->get_results("SELECT id, name, topic, subject, body, is_html FROM {$cmsf_tpl_table} ORDER BY topic ASC, name ASC LIMIT 200", ARRAY_A);
            foreach ((array) $rows as $row) {
                if (!self::cmsf_template_active_info((int) $row['id'])['is_active']) {
                    continue;
                }
                $saved_templates['cmsf:' . (int) $row['id']] = array(
                    'id' => 'cmsf:' . (int) $row['id'],
                    'label' => (string) $row['name'],
                    'name' => (string) $row['name'],
                    'subject' => (string) $row['subject'],
                    'body' => (string) $row['body'],
                );
            }
        }
        // Keep one visible entry for identical templates shared by Finder/Projects and UAPM.
        $template_fingerprints = array();
        $unique_templates = array();
        foreach ($saved_templates as $template_key => $template_item) {
            $fingerprint = md5(trim((string) ($template_item['subject'] ?? '')) . "\n" . trim((string) ($template_item['body'] ?? '')));
            if (isset($template_fingerprints[$fingerprint])) continue;
            $template_fingerprints[$fingerprint] = true;
            $template_item['label'] = preg_replace('/^\\[[^\\]]+\\]\\s*/u', '', (string) ($template_item['name'] ?? ''));
            $unique_templates[$template_key] = $template_item;
        }
        $saved_templates = $unique_templates;

        $uapm_tpls = class_exists('UAPM_Email_Templates') ? UAPM_Email_Templates::get_all() : get_option('uapm_email_templates', array());
        if (is_array($uapm_tpls)) {
            foreach ($uapm_tpls as $tid => $tpl) {
                if (!is_array($tpl) || empty($tpl['name'])) continue;
                if (!self::uapm_template_active_info($tid)['is_active']) continue;
                $fingerprint = md5(trim((string) ($tpl['subject'] ?? '')) . "\n" . trim((string) ($tpl['body'] ?? '')));
                if (isset($template_fingerprints[$fingerprint])) continue;
                $template_fingerprints[$fingerprint] = true;
                $saved_templates['uapm:' . $tid] = array(
                    'id' => 'uapm:' . $tid,
                    'label' => preg_replace('/^\\[[^\\]]+\\]\\s*/u', '', (string) $tpl['name']),
                    'name' => (string) $tpl['name'],
                    'subject' => (string) ($tpl['subject'] ?? ''),
                    'body' => (string) ($tpl['body'] ?? ''),
                );
            }
        }

        if ($repeat_mailing) {
            $saved_templates['repeat:' . absint($repeat_mailing->id)] = array('id' => 'repeat:' . absint($repeat_mailing->id), 'label' => 'Повтор: ' . (string) $repeat_mailing->name, 'name' => (string) $repeat_mailing->name, 'subject' => (string) $repeat_mailing->subject, 'body' => (string) $repeat_mailing->message);
        }
        if ($saved_templates) {
            $ukrainian_alphabet = array_flip(array(
                'а','б','в','г','ґ','д','е','є','ж','з','и','і','ї','й','к','л','м',
                'н','о','п','р','с','т','у','ф','х','ц','ч','ш','щ','ь','ю','я'
            ));
            $sort_key = static function ($value) use ($ukrainian_alphabet) {
                $value = function_exists('mb_strtolower') ? mb_strtolower((string) $value, 'UTF-8') : strtolower((string) $value);
                $value = preg_replace('/^\\[[^\\]]+\\]\\s*/u', '', $value);
                $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
                $key = '';
                foreach ((array) $characters as $character) {
                    if (isset($ukrainian_alphabet[$character])) {
                        $key .= sprintf('%02d', $ukrainian_alphabet[$character]);
                    } elseif (preg_match('/^[a-z]$/', $character)) {
                        $key .= '40' . $character;
                    } elseif (preg_match('/^[0-9]$/', $character)) {
                        $key .= '50' . $character;
                    } else {
                        $key .= '60' . $character;
                    }
                }
                return $key;
            };
            uasort($saved_templates, static function ($a, $b) use ($sort_key) {
                return strcmp($sort_key($a['label'] ?? ''), $sort_key($b['label'] ?? ''));
            });
        }

        echo '<div class="wrap uapm-admin">';
        if (class_exists('UAPM_Admin')) { UAPM_Admin::render_breadcrumb('Збір і розсилка', 'Розсилки проєктів'); }
        echo '<h1>Email розсилки</h1>';

        if (!empty($_GET['uapm_queued'])) {
            echo '<div class="notice notice-info"><p>Розсилку поставлено в чергу. Листи надсилатимуться автоматично з інтервалом, заданим у загальних налаштуваннях. Робота WP-Cron залежить від відвідуваності сайту.</p></div>';
        }
        if (isset($_GET['uapm_sent'])) {
            echo '<div class="notice notice-success"><p>Надіслано всього: ' . absint($_GET['uapm_sent']) . '; помилок: ' . absint($_GET['uapm_failed'] ?? 0) . '.</p></div>';
        }
        if (!empty($_GET['uapm_paused'])) {
            echo '<div class="notice notice-warning"><p>Досягнуто ліміт Finder. Прогрес збережено; натисніть «Продовжити» після поновлення ліміту.</p></div>';
        }
        if (!empty($_GET['uapm_empty'])) {
            echo '<div class="notice notice-error"><p>У вибраному списку не знайдено жодної коректної адреси для розсилки.</p></div>';
        }

        if (isset($_GET['uapm_error'])) {
            echo '<div class="notice notice-error"><p>' . esc_html(wp_unslash($_GET['uapm_error'])) . '</p></div>';
        }

        $smtp_cfg = function_exists('UAPM\\WebFinder\\cmsf_smtp_settings') ? \UAPM\WebFinder\cmsf_smtp_settings() : array();
        $smtp_ready = !empty($smtp_cfg['enabled']) && !empty($smtp_cfg['host']) && !empty($smtp_cfg['username']) && !empty($smtp_cfg['password']);
        $default_test_to = sanitize_email(wp_get_current_user()->user_email ?: get_option('admin_email'));
        $test_nonce = wp_create_nonce('uapm_test_mailing_send');
        echo '<div style="background:#fff;border:1px solid #ccd0d4;border-left:4px solid ' . ($smtp_ready ? '#00a32a' : '#dba617') . ';padding:14px 16px;margin:12px 0 18px;max-width:780px">';
        echo '<h3 style="margin:0 0 6px">Перевірка відправлення пошти перед розсилкою</h3>';
        if ($smtp_ready) {
            echo '<p style="margin:0 0 10px;color:#1d6b2e"><strong>Транспорт:</strong> SMTP активний (' . esc_html($smtp_cfg['host'] . ':' . absint($smtp_cfg['port'] ?? 465)) . ', ' . esc_html($smtp_cfg['username']) . ').</p>';
        } else {
            echo '<p style="margin:0 0 10px;color:#8a5a00"><strong>Транспорт:</strong> SMTP не активовано (не задано пароль або вимкнено) — листи йдуть через стандартний <code>PHP mail()</code>. <a href="' . esc_url(admin_url('admin.php?page=uapm-finder-settings')) . '">Відкрити налаштування SMTP</a></p>';
        }
        echo '<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">';
        echo '<input type="email" id="uapm-test-mail-to" value="' . esc_attr($default_test_to) . '" class="regular-text" placeholder="your@email.com">';
        echo '<button type="button" class="button button-secondary" id="uapm-test-mail-btn">Надіслати тестовий лист</button>';
        echo '<span id="uapm-test-mail-msg" style="font-weight:600"></span>';
        echo '</div></div>';
        echo '<script>(function(){var btn=document.getElementById("uapm-test-mail-btn"),inp=document.getElementById("uapm-test-mail-to"),msg=document.getElementById("uapm-test-mail-msg");if(!btn||!inp||!msg)return;btn.addEventListener("click",function(){var to=(inp.value||"").trim();if(!to){msg.style.color="#b32d2e";msg.textContent="Вкажіть email.";return;}btn.disabled=true;msg.style.color="#50575e";msg.textContent="Надсилаю тест…";var x=new XMLHttpRequest();x.open("POST",' . wp_json_encode(admin_url('admin-ajax.php')) . ');x.setRequestHeader("Content-Type","application/x-www-form-urlencoded;charset=UTF-8");x.onload=function(){btn.disabled=false;try{var r=JSON.parse(x.responseText||"{}");var txt=(r.data&&r.data.message)||"Готово";msg.style.color=r.success?"#00a32a":"#b32d2e";msg.textContent=txt;}catch(e){msg.style.color="#b32d2e";msg.textContent="Помилка відповіді сервера.";}};x.onerror=function(){btn.disabled=false;msg.style.color="#b32d2e";msg.textContent="Мережева помилка.";};x.send("action=uapm_test_mailing_send&nonce="+encodeURIComponent(' . wp_json_encode($test_nonce) . ')+"&to="+encodeURIComponent(to));});})();</script>';

        echo '<h2>Створити розсилку</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_save_mailing">';
        wp_nonce_field('uapm_save_mailing');

        echo '<table class="form-table">';
        echo '<tr><th><label for="uapm-mailing-template">Готовий шаблон листа</label></th><td><select required id="uapm-mailing-template" class="regular-text"><option value="">— Оберіть готовий шаблон —</option>';
        foreach ($saved_templates as $tid => $tpl) {
            echo '<option value="' . esc_attr($tid) . '"' . ($repeat_mailing && $tid === 'repeat:' . absint($repeat_mailing->id) ? ' selected' : '') . '>' . esc_html($tpl['label']) . '</option>';
        }
        echo '</select><p class="description">Показано лише шаблони <strong>активних</strong> проєктів (та загальні шаблони). Неактивні/архівні проєкти автоматично приховані тут, але залишаються доступними для редагування у «Списку шаблонів».</p></td></tr>';
        echo '<input type="hidden" id="uapm-mailing-name" name="name" value="">';
        echo '<tr><th><label for="uapm-mailing-subject">Тема листа</label></th><td><input required readonly class="regular-text" id="uapm-mailing-subject" aria-readonly="true"><input type="hidden" id="uapm-mailing-template-id" name="template_id" value=""></td></tr>';
        $projects = class_exists('UAPM_Projects') ? UAPM_Projects::get_all(array('status' => 'active', 'limit' => 200, 'orderby' => 'name', 'order' => 'ASC')) : array();
        $project_template_ids = array();
        foreach ((array) $projects as $project_item) {
            $project_template_ids[absint($project_item->id)] = absint(UAPM_Projects::get_meta($project_item->id, 'email_template_id', 0));
        }
        global $wpdb;
        $cmsf_site_lists_table = $wpdb->prefix . 'cmsf_lists';
        $cmsf_site_lists = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($cmsf_site_lists_table))) === $cmsf_site_lists_table)
            ? $wpdb->get_results("SELECT id, name FROM {$cmsf_site_lists_table} ORDER BY name ASC, id DESC LIMIT 200")
            : array();
        $cmsfc_lists_table = $wpdb->prefix . 'cmsfc_lists';
        $cmsfc_lists = ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($cmsfc_lists_table))) === $cmsfc_lists_table)
            ? $wpdb->get_results("SELECT id, name FROM {$cmsfc_lists_table} ORDER BY name ASC, id DESC LIMIT 200")
            : array();
        echo '<tr class="uapm-mailing-advanced" style="display:none"><th><label for="uapm-mailing-project">Проєкт</label></th><td><select id="uapm-mailing-project" name="project_id"><option value="0">— Усі проєкти —</option>';
        foreach ((array) $projects as $proj) {
            echo '<option value="' . (int) $proj->id . '">' . esc_html($proj->name) . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr class="uapm-mailing-advanced" style="display:none"><th><label for="uapm-mailing-source">База отримувачів</label></th><td><select id="uapm-mailing-source" name="recipient_source">';
        echo '<option value="manual"' . ($repeat_mailing ? ' selected' : '') . '>Власний список email</option>';
        echo '<option value="customers">Клієнти (з розсилковою згодою)</option>';
        echo '<option value="paybox_pro">Покупці PRO (Pay Box / Freemius)</option>';
        echo '<option value="click_counter">Підписники кнопок завантаження (Click Counter)</option>';
        foreach ((array) $cmsf_site_lists as $lst) {
            echo '<option value="cmsf_sites_list:' . (int) $lst->id . '">Список сайтів Finder: ' . esc_html($lst->name) . '</option>';
        }
        foreach ((array) $cmsfc_lists as $lst) {
            echo '<option value="cmsfc_list:' . (int) $lst->id . '">Список контактів Finder: ' . esc_html($lst->name) . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr class="uapm-manual-recipients"><th><label for="uapm-manual-recipients">Список отримувачів</label></th><td><textarea class="large-text" rows="7" id="uapm-manual-recipients" name="manual_recipients" placeholder="Вставте текст, список email або вміст CSV/TXT">' . esc_textarea(implode("\n", $repeat_emails)) . '</textarea><p><input type="file" id="uapm-mailing-recipient-file" accept=".txt,.csv,.log,.md,.html,.htm,.xml,.json,text/plain,text/csv" multiple> <button type="button" class="button" id="uapm-clean-mailing-recipients">Видалити дублі</button> <span id="uapm-recipient-count">Видалено 0 дублів</span></p><p class="description">З файлу або тексту будуть вилучені унікальні email-адреси. Для власного списку використовується той самий механізм черги та звітів.</p></td></tr>';
        echo '<input type="hidden" id="uapm-mailing-message" name="message" value="">';
        echo '</table>';

        echo '<p class="description">Вміст листа буде взято лише з вибраного готового шаблону.</p>';
        echo '<button type="submit" id="uapm-mailing-send-button" class="button button-primary button-large" name="send_now" value="1">Розіслати</button>';
        echo '<div id="uapm-mailing-live-progress" style="display:none;max-width:680px;margin:14px 0 22px;padding:14px;background:#fff;border:1px solid #c3c4c7;border-radius:8px">';
        echo '<div class="uapm-mail-progress-wrap" style="height:22px"><div id="uapm-mailing-live-bar" class="uapm-mail-progress-bar" style="width:0%;line-height:22px;font-size:12px">0%</div></div>';
        echo '<p id="uapm-mailing-live-text" style="margin:8px 0 0;font-weight:600">Підготовка розсилки…</p>';
        echo '<div class="uapm-mail-stats-grid">';
        echo '<div class="uapm-mail-stat-box"><strong id="uapm-mailing-live-total">0</strong><span>Всього</span></div>';
        echo '<div class="uapm-mail-stat-box"><strong id="uapm-mailing-live-queued" style="color:#135e96">0</strong><span>В черзі</span></div>';
        echo '<div class="uapm-mail-stat-box"><strong id="uapm-mailing-live-sent" style="color:#1d6b2e">0</strong><span>Успішно</span></div>';
        echo '<div class="uapm-mail-stat-box"><strong id="uapm-mailing-live-failed" style="color:#b32d2e">0</strong><span>Помилки</span></div>';
        echo '</div></div>';
        echo '</form>';

        echo '';
        echo '<h2>Звіти розсилок</h2>';
        echo '<table class="widefat striped" id="uapm-mailings-table"><thead><tr><th>Назва</th><th>Тема</th><th>Статус</th><th>Прогрес</th><th>Всього</th><th>В черзі</th><th>Успішно</th><th>Помилки</th><th>Дія</th></tr></thead><tbody>';

        if ($mailings) {
            foreach ($mailings as $mailing) {
                $ms = self::format_mailing_stats($mailing);
                $bar_class = $ms['status'] === 'sent' ? ($ms['failed'] > 0 && $ms['sent'] === 0 ? ' is-error' : ' is-done') : ($ms['status'] === 'paused' ? ' is-paused' : ($ms['status'] === 'failed' ? ' is-error' : ''));
                echo '<tr data-mailing-overview-row="' . $ms['id'] . '" data-status="' . esc_attr($ms['status']) . '">';
                echo '<td><button type="button" class="button-link uapm-mailing-report-toggle" data-mailing-id="' . $ms['id'] . '"><strong>' . esc_html($mailing->name) . '</strong></button></td>';
                echo '<td>' . esc_html($mailing->subject) . '</td>';
                echo '<td data-col="status"><span class="uapm-mail-badge ' . esc_attr($ms['status_class']) . '">' . esc_html($ms['status_label']) . '</span></td>';
                echo '<td data-col="progress"><div class="uapm-mail-progress-wrap"><div class="uapm-mail-progress-bar' . esc_attr($bar_class) . '" style="width:' . $ms['percent'] . '%">' . $ms['percent'] . '%</div></div></td>';
                echo '<td data-col="total"><strong>' . $ms['total'] . '</strong></td>';
                echo '<td data-col="queued" style="color:#135e96;font-weight:600">' . $ms['queued'] . '</td>';
                echo '<td data-col="sent" style="color:#1d6b2e;font-weight:600">' . $ms['sent'] . '</td>';
                echo '<td data-col="failed" style="color:' . ($ms['failed'] > 0 ? '#b32d2e' : '#50575e') . ';font-weight:600">' . $ms['failed'] . '</td>';
                echo '<td style="white-space:nowrap">';

                if ($ms['status'] === 'queued') {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
                    echo '<input type="hidden" name="action" value="uapm_toggle_mailing_pause">';
                    echo '<input type="hidden" name="mailing_id" value="' . $ms['id'] . '">';
                    wp_nonce_field('uapm_toggle_mailing_pause_' . $ms['id']);
                    submit_button('Пауза', 'secondary small', 'submit', false);
                    echo '</form>';
                } elseif ($ms['status'] !== 'sent') {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
                    echo '<input type="hidden" name="action" value="uapm_send_mailing">';
                    echo '<input type="hidden" name="mailing_id" value="' . $ms['id'] . '">';
                    wp_nonce_field('uapm_send_mailing');
                    submit_button($ms['status'] === 'paused' ? 'Продовжити' : 'Розіслати', 'secondary small', 'submit', false);
                    echo '</form>';
                } else {
                    echo '<span style="color:#1d6b2e;font-weight:600">Завершено</span>';
                }

                echo '</td></tr>';
                echo '<tr class="uapm-mailing-report-details" data-report-row="' . $ms['id'] . '" style="display:none"><td colspan="9"><div class="uapm-mailing-report-content">Завантаження…</div><p><a class="button button-secondary" href="' . esc_url(add_query_arg(array('page' => 'uapm-mailings', 'repeat_id' => $ms['id']), admin_url('admin.php'))) . '">Повторити розсилку</a></p></td></tr>';
            }
        } else {
            echo '<tr><td colspan="9">Розсилок поки немає.</td></tr>';
        }

        echo '</tbody></table>';
        echo '<script>(function(){var nonce=' . wp_json_encode(wp_create_nonce('uapm_mailing_report')) . ';document.querySelectorAll(".uapm-mailing-report-toggle").forEach(function(btn){btn.addEventListener("click",function(){var id=btn.getAttribute("data-mailing-id"),row=document.querySelector("[data-report-row=\\\""+id+"\\\"]");if(!row)return;if(row.style.display!=="none"){row.style.display="none";return;}row.style.display="";var box=row.querySelector(".uapm-mailing-report-content");if(box.getAttribute("data-loaded")==="1")return;var x=new XMLHttpRequest();x.open("POST",ajaxurl,true);x.setRequestHeader("Content-Type","application/x-www-form-urlencoded; charset=UTF-8");x.onload=function(){var r;try{r=JSON.parse(x.responseText)}catch(e){box.textContent="Помилка завантаження звіту";return;}if(!r.success){box.textContent=(r.data&&r.data.message)||"Помилка";return;}var d=r.data,results={};(d.results||[]).forEach(function(item){results[String(item.email).toLowerCase()]=item;});var list=document.createElement("ul");(d.recipients||[]).forEach(function(email){var item=results[String(email).toLowerCase()]||{},li=document.createElement("li");li.textContent=email+" — "+(item.ok?"Успішно":(item.email?"Помилка":"Очікує"))+(item.message?" ("+item.message+")":"");list.appendChild(li);});box.innerHTML="";box.appendChild(list);box.setAttribute("data-loaded","1");};x.onerror=function(){box.textContent="Мережева помилка";};x.send("action=uapm_get_mailing_report&nonce="+encodeURIComponent(nonce)+"&mailing_id="+encodeURIComponent(id));});});})();</script>';
        echo '<script>(function(){var id=' . absint($_GET['uapm_mailing_id'] ?? 0) . ';var start=' . (!empty($_GET['uapm_queued']) ? 'true' : 'false') . ';if(!start||!id)return;var nonce=' . wp_json_encode(wp_create_nonce('uapm_mailing_batch')) . ';var btn=document.getElementById("uapm-mailing-send-button"),wrap=document.getElementById("uapm-mailing-live-progress"),bar=document.getElementById("uapm-mailing-live-bar"),label=document.getElementById("uapm-mailing-live-text"),totalEl=document.getElementById("uapm-mailing-live-total"),queuedEl=document.getElementById("uapm-mailing-live-queued"),sentEl=document.getElementById("uapm-mailing-live-sent"),failEl=document.getElementById("uapm-mailing-live-failed");if(!wrap)return;wrap.style.display="block";if(btn)btn.disabled=true;function updateRow(d){var tr=document.querySelector("[data-mailing-overview-row=\""+d.id+"\"]");if(!tr)return;var p=typeof d.percent==="number"?d.percent:(d.total?Math.round(d.processed/d.total*100):0);var barRow=tr.querySelector(".uapm-mail-progress-bar");if(barRow){barRow.style.width=p+"%";barRow.textContent=p+"%";barRow.className="uapm-mail-progress-bar"+(d.status==="sent"?(d.failed>0&&d.sent===0?" is-error":" is-done"):(d.status==="paused"?" is-paused":(d.status==="failed"?" is-error":"")));}var st=tr.querySelector("[data-col=\"status\"] .uapm-mail-badge");if(st&&d.status_label){st.textContent=d.status_label;st.className="uapm-mail-badge "+(d.status_class||"is-draft");}var cT=tr.querySelector("[data-col=\"total\"] strong"),cQ=tr.querySelector("[data-col=\"queued\"]"),cS=tr.querySelector("[data-col=\"sent\"]"),cF=tr.querySelector("[data-col=\"failed\"]");if(cT)cT.textContent=d.total;if(cQ)cQ.textContent=d.queued;if(cS)cS.textContent=d.sent;if(cF){cF.textContent=d.failed;cF.style.color=d.failed>0?"#b32d2e":"#50575e";}tr.setAttribute("data-status",d.status);}function next(){var x=new XMLHttpRequest();x.open("POST",ajaxurl,true);x.setRequestHeader("Content-Type","application/x-www-form-urlencoded; charset=UTF-8");x.onload=function(){var r;try{r=JSON.parse(x.responseText)}catch(e){label.textContent="Помилка відповіді сервера";if(btn)btn.disabled=false;return;}if(!r.success){label.textContent=(r.data&&r.data.message)||"Помилка";bar.className="uapm-mail-progress-bar is-error";if(btn)btn.disabled=false;return;}var d=r.data,p=typeof d.percent==="number"?d.percent:(d.total?Math.round(d.processed/d.total*100):0);var q=typeof d.queued==="number"?d.queued:Math.max(0,d.total-d.processed);bar.style.width=p+"%";bar.textContent=p+"%";totalEl.textContent=d.total;if(queuedEl)queuedEl.textContent=q;sentEl.textContent=d.sent;failEl.textContent=d.failed;updateRow(d);if(d.paused){bar.className="uapm-mail-progress-bar is-paused";label.textContent="Поставлено на паузу. В черзі: "+q+", успішно: "+d.sent+", помилок: "+d.failed;if(btn)btn.disabled=false;return;}if(d.done){bar.className="uapm-mail-progress-bar"+(d.failed>0&&d.sent===0?" is-error":" is-done");label.textContent="Завершено. Успішно: "+d.sent+", помилок: "+d.failed;if(btn)btn.disabled=false;return;}if(d.rate_limited){bar.className="uapm-mail-progress-bar is-paused";label.textContent="Ліміт відправки: "+(d.message||"очікування вікна ліміту")+". В черзі залишилось: "+q+" (продовжиться автоматично через WP-Cron).";if(btn)btn.disabled=false;return;}label.textContent="Надсилання… Оброблено "+d.processed+" із "+d.total+" (в черзі: "+q+")";window.setTimeout(next,250);};x.onerror=function(){label.textContent="Мережева помилка — черга продовжить роботу через WP-Cron.";if(btn)btn.disabled=false;};x.send("action=uapm_send_mailing_batch&nonce="+encodeURIComponent(nonce)+"&mailing_id="+id+"&batch_size=25");}next();})();</script>';echo '<script>(function(){var nonce='.wp_json_encode(wp_create_nonce('uapm_mailings_overview')).';function apply(d){var tr=document.querySelector("[data-mailing-overview-row=\""+d.id+"\"]");if(!tr)return;var bar=tr.querySelector(".uapm-mail-progress-bar");if(bar){bar.style.width=d.percent+"%";bar.textContent=d.percent+"%";bar.className="uapm-mail-progress-bar"+(d.status==="sent"?(d.failed>0&&d.sent===0?" is-error":" is-done"):(d.status==="paused"?" is-paused":(d.status==="failed"?" is-error":"")));}var st=tr.querySelector("[data-col=\"status\"] .uapm-mail-badge");if(st){st.textContent=d.status_label;st.className="uapm-mail-badge "+d.status_class;}var cT=tr.querySelector("[data-col=\"total\"] strong"),cQ=tr.querySelector("[data-col=\"queued\"]"),cS=tr.querySelector("[data-col=\"sent\"]"),cF=tr.querySelector("[data-col=\"failed\"]");if(cT)cT.textContent=d.total;if(cQ)cQ.textContent=d.queued;if(cS)cS.textContent=d.sent;if(cF){cF.textContent=d.failed;cF.style.color=d.failed>0?"#b32d2e":"#50575e";}tr.setAttribute("data-status",d.status);}function poll(){var anyQueued=document.querySelector("[data-mailing-overview-row][data-status=\"queued\"]");if(!anyQueued)return;var x=new XMLHttpRequest();x.open("POST",ajaxurl,true);x.setRequestHeader("Content-Type","application/x-www-form-urlencoded; charset=UTF-8");x.onload=function(){try{var r=JSON.parse(x.responseText||"{}");if(r.success&&r.data&&Array.isArray(r.data.items)){r.data.items.forEach(apply);if(r.data.has_queued)window.setTimeout(poll,5000);}}catch(e){window.setTimeout(poll,8000);}};x.onerror=function(){window.setTimeout(poll,8000);};x.send("action=uapm_get_mailings_overview&nonce="+encodeURIComponent(nonce));}if(document.querySelector("[data-mailing-overview-row][data-status=\"queued\"]"))window.setTimeout(poll,5000);})();</script>';
        echo '<script>(function(){var source=document.getElementById("uapm-mailing-source"),row=document.querySelector(".uapm-manual-recipients"),ta=document.getElementById("uapm-manual-recipients"),file=document.getElementById("uapm-mailing-recipient-file"),clean=document.getElementById("uapm-clean-mailing-recipients"),count=document.getElementById("uapm-recipient-count");function toggle(){if(row)row.style.display=source&&source.value==="manual"?"":"none";}function rawCount(raw){return (String(raw||"").match(/[A-Z0-9._%+\\-]+@[A-Z0-9.\\-]+\\.[A-Z]{2,}/gi)||[]).length;}function extract(raw){var m=String(raw||"").match(/[A-Z0-9._%+\\-]+@[A-Z0-9.\\-]+\\.[A-Z]{2,}/gi)||[];var seen={};return m.map(function(x){return x.toLowerCase();}).filter(function(x){if(seen[x])return false;seen[x]=1;return true;});}if(source){source.addEventListener("change",toggle);toggle();}if(clean&&ta)clean.addEventListener("click",function(){var raw=ta.value,list=extract(raw),removed=Math.max(0,rawCount(raw)-list.length);ta.value=list.join("\\n");if(count)count.textContent="Видалено "+removed+" дублів · Унікальних: "+list.length;});if(file&&ta)file.addEventListener("change",function(){var files=Array.prototype.slice.call(file.files||[]);if(!files.length)return;Promise.all(files.map(function(f){return new Promise(function(resolve,reject){var reader=new FileReader();reader.onload=function(){resolve(String(reader.result||""));};reader.onerror=function(){reject(new Error("Не вдалося прочитати "+f.name));};reader.readAsText(f);});})).then(function(contents){var combined=ta.value+"\\n"+contents.join("\\n"),all=extract(combined),removed=Math.max(0,rawCount(combined)-all.length);ta.value=all.join("\\n");if(count)count.textContent="Видалено "+removed+" дублів · Унікальних: "+all.length+" із "+files.length+" файлів";}).catch(function(error){if(count)count.textContent=error.message;});});})();</script>';
        echo '<script>(function(){var tpls=' . wp_json_encode($saved_templates) . ';var sel=document.getElementById("uapm-mailing-template");function applyTpl(){if(!sel||!sel.value||!tpls[sel.value])return;var t=tpls[sel.value];var n=document.getElementById("uapm-mailing-name");var s=document.getElementById("uapm-mailing-subject");var m=document.getElementById("uapm-mailing-message");if(n)n.value=t.name||"Email розсилка";if(s)s.value=t.subject||"";if(m)m.value=t.body||"";var templateId=document.getElementById("uapm-mailing-template-id");if(templateId)templateId.value=sel.value;}if(sel){sel.addEventListener("change",applyTpl);if(sel.value)applyTpl();}})();</script>';
        echo '<script>(function(){var projectTemplates=' . wp_json_encode($project_template_ids) . ';var projectSelect=document.getElementById("uapm-mailing-project");var templateSelect=document.getElementById("uapm-mailing-template");function applyProjectTemplate(){if(!projectSelect||!templateSelect)return;var id=Number(projectTemplates[projectSelect.value]||0);if(!id)return;var key="cmsf:"+id;var found=Array.prototype.some.call(templateSelect.options,function(option){return option.value===key;});if(found){templateSelect.value=key;templateSelect.dispatchEvent(new Event("change",{bubbles:true}));}}if(projectSelect){projectSelect.addEventListener("change",applyProjectTemplate);applyProjectTemplate();}})();</script>';
        echo '</div>';
    }

    /**
     * Resolve the saved recipient source into a readable list name and audience type.
     */
    private static function describe_recipient_source($source) {
        global $wpdb;
        $source = (string) $source;
        if (strpos($source, 'cmsf_sites_list:') === 0) {
            $id = absint(substr($source, strlen('cmsf_sites_list:')));
            $table = $wpdb->prefix . 'cmsf_lists';
            $name = '';
            if ($id && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
                $name = (string) $wpdb->get_var($wpdb->prepare("SELECT name FROM {$table} WHERE id=%d", $id));
            }
            return array('type' => 'Сайти', 'name' => $name ?: ('Список сайтів #' . $id));
        }
        if (strpos($source, 'cmsfc_list:') === 0) {
            $id = absint(substr($source, strlen('cmsfc_list:')));
            $table = $wpdb->prefix . 'cmsfc_lists';
            $name = '';
            if ($id && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
                $name = (string) $wpdb->get_var($wpdb->prepare("SELECT name FROM {$table} WHERE id=%d", $id));
            }
            return array('type' => 'Email-контакти', 'name' => $name ?: ('Список email #' . $id));
        }
        $labels = array(
            'customers' => array('Клієнти', 'Клієнти з розсилковою згодою'),
            'paybox_pro' => array('Покупці PRO', 'Активні покупці PRO (Pay Box)'),
            'click_counter' => array('Email-підписники', 'Підписники кнопок завантаження'),
            'manual' => array('Власний список', 'Власний список email-адрес'),
        );
        $label = $labels[$source] ?? array('Email-контакти', $source ?: 'Невідоме джерело');
        return array('type' => $label[0], 'name' => $label[1]);
    }

    public static function render_reports() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        $mailings = self::get_all(200);
        echo '<div class="wrap"><h1>Звіти розсилок</h1>';
        echo '<p>Історія кампаній із типом бази, кількістю отримувачів і фактичними результатами відправлення.</p>';
        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=uapm-mailings')) . '">← Повернутися до розсилок</a></p>';
        echo '<div class="uapm-table-wrap"><table class="widefat striped"><thead><tr>';
        echo '<th>Розсилка</th><th>Список / база</th><th>Прогрес</th><th>Всього</th><th>В черзі</th><th>Успішно</th><th>Помилки</th><th>Статус</th><th>Дата відправлення</th>';
        echo '</tr></thead><tbody>';
        if ($mailings) {
            foreach ($mailings as $mailing) {
                $source = self::describe_recipient_source($mailing->target_filter ?? 'customers');
                $date = !empty($mailing->sent_at) ? $mailing->sent_at : '—';
                echo '<tr>';
                echo '<td><button type="button" class="button-link uapm-mailing-report-toggle" data-mailing-id="' . absint($mailing->id) . '"><strong>' . esc_html($mailing->name) . '</strong></button><br><small>' . esc_html($mailing->subject) . '</small></td>';
                $ms = self::format_mailing_stats($mailing);
                $bar_class = $ms['status'] === 'sent' ? ($ms['failed'] > 0 && $ms['sent'] === 0 ? ' is-error' : ' is-done') : ($ms['status'] === 'paused' ? ' is-paused' : ($ms['status'] === 'failed' ? ' is-error' : ''));
                echo '<td>' . esc_html($source['name']) . '<br><small>' . esc_html($source['type']) . '</small></td>';
                echo '<td><div class="uapm-mail-progress-wrap"><div class="uapm-mail-progress-bar' . esc_attr($bar_class) . '" style="width:' . $ms['percent'] . '%">' . $ms['percent'] . '%</div></div></td>';
                echo '<td><strong>' . number_format_i18n($ms['total']) . '</strong></td>';
                echo '<td style="color:#135e96;font-weight:600">' . number_format_i18n($ms['queued']) . '</td>';
                echo '<td style="color:#1d6b2e;font-weight:600">' . number_format_i18n($ms['sent']) . '</td>';
                echo '<td style="color:' . ($ms['failed'] > 0 ? '#b32d2e' : '#50575e') . ';font-weight:600">' . number_format_i18n($ms['failed']) . '</td>';
                echo '<td><span class="uapm-mail-badge ' . esc_attr($ms['status_class']) . '">' . esc_html($ms['status_label']) . '</span></td>';
                echo '<td>' . esc_html($date) . '</td>';
                echo '</tr>';
                echo '<tr class="uapm-mailing-report-details" data-report-row="' . absint($mailing->id) . '" style="display:none"><td colspan="9"><div class="uapm-mailing-report-content">Завантаження…</div><p><a class="button button-secondary" href="' . esc_url(add_query_arg(array('page' => 'uapm-mailings', 'repeat_id' => absint($mailing->id)), admin_url('admin.php'))) . '">Повторити розсилку</a></p></td></tr>';
            }
        } else {
            echo '<tr><td colspan="9">Розсилок поки немає.</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<script>(function(){var nonce=' . wp_json_encode(wp_create_nonce('uapm_mailing_report')) . ';document.querySelectorAll(".uapm-mailing-report-toggle").forEach(function(btn){btn.addEventListener("click",function(){var id=btn.getAttribute("data-mailing-id"),row=document.querySelector("[data-report-row=\\\""+id+"\\\"]");if(!row)return;if(row.style.display!=="none"){row.style.display="none";return;}row.style.display="";var box=row.querySelector(".uapm-mailing-report-content");if(box.getAttribute("data-loaded")==="1")return;var x=new XMLHttpRequest();x.open("POST",ajaxurl,true);x.setRequestHeader("Content-Type","application/x-www-form-urlencoded; charset=UTF-8");x.onload=function(){var r;try{r=JSON.parse(x.responseText)}catch(e){box.textContent="Помилка завантаження звіту";return;}if(!r.success){box.textContent=(r.data&&r.data.message)||"Помилка";return;}var d=r.data,results={};(d.results||[]).forEach(function(item){results[String(item.email).toLowerCase()]=item;});var list=document.createElement("ul");(d.recipients||[]).forEach(function(email){var item=results[String(email).toLowerCase()]||{},li=document.createElement("li");li.textContent=email+" — "+(item.ok?"Успішно":(item.email?"Помилка":"Очікує"))+(item.message?" ("+item.message+")":"");list.appendChild(li);});box.innerHTML="";box.appendChild(list);box.setAttribute("data-loaded","1");};x.onerror=function(){box.textContent="Мережева помилка";};x.send("action=uapm_get_mailing_report&nonce="+encodeURIComponent(nonce)+"&mailing_id="+encodeURIComponent(id));});});})();</script>';
        echo '</div></div>';
    }
}