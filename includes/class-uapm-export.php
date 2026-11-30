<?php
if (!defined('ABSPATH')) {
    exit;
}

class UAPM_Export {

    public static function init() {
        add_action('admin_post_uapm_export_projects', array(__CLASS__, 'export_projects'));
        add_action('admin_post_uapm_export_payments', array(__CLASS__, 'export_payments'));
        add_action('admin_post_uapm_export_customers', array(__CLASS__, 'export_customers'));
        add_action('admin_post_uapm_export_installations', array(__CLASS__, 'export_installations'));
        add_action('admin_post_uapm_export_activity', array(__CLASS__, 'export_activity'));
        add_action('admin_post_uapm_save_export_template', array(__CLASS__, 'save_export_template'));
        add_action('admin_post_uapm_export_custom_projects', array(__CLASS__, 'export_custom_projects'));
    }

    private static function authorize($action) {
        if (!current_user_can('uapm_manage_settings')) {
            wp_die('Недостатньо прав для експорту.');
        }
        check_admin_referer($action);
    }

    private static function send_csv($filename, $headers, $rows) {
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($filename) . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        if (!$output) {
            wp_die('Не вдалося створити CSV-файл.');
        }

        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, $headers, ';');

        foreach ($rows as $row) {
            $safe = array();
            foreach ($row as $value) {
                if (is_array($value) || is_object($value)) {
                    $value = wp_json_encode($value, JSON_UNESCAPED_UNICODE);
                }
                $value = (string) $value;
                if (preg_match('/^[\s]*[=+\-@]/u', $value)) {
                    $value = "'" . $value;
                }
                $safe[] = $value;
            }
            fputcsv($output, $safe, ';');
        }

        fclose($output);
        exit;
    }

    public static function export_projects() {
        self::authorize('uapm_export_projects');
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT id,name,slug,description,project_type,status,version,github_repository,created_at,updated_at
             FROM {$wpdb->prefix}uapm_projects ORDER BY id DESC",
            ARRAY_A
        );

        self::send_csv('uapm-projects-' . gmdate('Y-m-d') . '.csv',
            array('ID','Назва','Slug','Опис','Тип','Статус','Версія','GitHub','Створено','Оновлено'),
            $rows ?: array());
    }

    public static function export_payments() {
        self::authorize('uapm_export_payments');
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT id,project_id,customer_email,plan_id,amount,received_amount,currency,payment_status,activation_status,activation_target,activation_type,manager_id,commission_rate,commission_amount,created_at,paid_at
             FROM {$wpdb->prefix}uapm_payments ORDER BY id DESC",
            ARRAY_A
        );

        self::send_csv('uapm-payments-' . gmdate('Y-m-d') . '.csv',
            array('ID','Проєкт','Email','Тариф ID','Сума','Отримано','Валюта','Статус платежу','PRO','Ціль активації','Тип цілі','Менеджер ID','Комісія %','Комісія','Створено','Оплачено'),
            $rows ?: array());
    }

    public static function export_customers() {
        self::authorize('uapm_export_customers');
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT id,name,email,phone,company,country,customer_type,status,mailing_consent,notes,created_at,updated_at
             FROM {$wpdb->prefix}uapm_customers ORDER BY id DESC",
            ARRAY_A
        );

        self::send_csv('uapm-customers-' . gmdate('Y-m-d') . '.csv',
            array('ID','Ім’я','Email','Телефон','Компанія','Країна','Тип','Статус','Згода на розсилку','Примітки','Створено','Оновлено'),
            $rows ?: array());
    }

    public static function export_installations() {
        self::authorize('uapm_export_installations');
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT id,project_id,customer_id,site_url,site_name,plugin_slug,plugin_version,wordpress_version,php_version,platform,status,last_seen,created_at
             FROM {$wpdb->prefix}uapm_installations ORDER BY id DESC",
            ARRAY_A
        );

        self::send_csv('uapm-installations-' . gmdate('Y-m-d') . '.csv',
            array('ID','Проєкт','Клієнт ID','URL сайту','Назва сайту','Slug плагіна','Версія плагіна','WordPress','PHP','Платформа','Статус','Остання активність','Створено'),
            $rows ?: array());
    }

    public static function export_activity() {
        self::authorize('uapm_export_activity');
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT id,event_type,description,user_id,project_id,created_at
             FROM {$wpdb->prefix}uapm_activity_log ORDER BY id DESC LIMIT 10000",
            ARRAY_A
        );

        self::send_csv('uapm-activity-' . gmdate('Y-m-d') . '.csv',
            array('ID','Подія','Опис','Користувач','Проєкт','Дата'),
            $rows ?: array());
    }

    /**
     * Configurable project export fields, including the linked Pay Box service.
     */
    private static function project_export_fields() {
        return array(
            'id' => 'ID',
            'name' => 'Назва',
            'slug' => 'Slug',
            'description' => 'Опис',
            'project_type' => 'Тип проєкту',
            'status' => 'Статус',
            'version' => 'Версія',
            'github_repository' => 'GitHub',
            'website_url' => 'Сторінка на сайті',
            'wordpress_org_url' => 'WordPress.org',
            'freemius_product_id' => 'Freemius Product ID',
            'freemius_plan_id' => 'Freemius Plan ID',
            'privat_konvert_url' => 'Посилання Privat Konvert',
            'privat_konvert_enabled' => 'Privat Konvert увімкнено',
            'privat_konvert_term' => 'Термін Privat Konvert',
            'created_at' => 'Створено',
            'updated_at' => 'Оновлено',
        );
    }

    public static function save_export_template() {
        self::authorize('uapm_save_export_template');
        $name = isset($_POST['template_name']) ? sanitize_text_field(wp_unslash($_POST['template_name'])) : '';
        $selected = isset($_POST['fields']) && is_array($_POST['fields']) ? array_map('sanitize_key', wp_unslash($_POST['fields'])) : array();
        $allowed = array_keys(self::project_export_fields());
        $selected = array_values(array_intersect($allowed, $selected));
        if (!$selected) {
            $selected = array('name');
        }
        $templates = get_option('uapm_project_export_templates', array());
        $templates = is_array($templates) ? $templates : array();
        $key = sanitize_title($name);
        if ($key === '') {
            $key = 'export-' . gmdate('Ymd-His');
            $name = 'Експорт ' . current_time('d.m.Y H:i');
        }
        $templates[$key] = array('name' => $name, 'fields' => $selected);
        update_option('uapm_project_export_templates', $templates, false);
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-export', 'template_saved' => '1'), admin_url('admin.php')));
        exit;
    }

    public static function export_custom_projects() {
        self::authorize('uapm_export_custom_projects');
        $fields = isset($_POST['fields']) && is_array($_POST['fields']) ? array_map('sanitize_key', wp_unslash($_POST['fields'])) : array();
        $allowed = array_keys(self::project_export_fields());
        $fields = array_values(array_intersect($allowed, $fields));
        if (!$fields) {
            wp_die('Оберіть хоча б одне поле для експорту.');
        }
        if (!class_exists('UAPM_Projects')) {
            wp_die('Модуль проєктів недоступний.');
        }
        $projects = UAPM_Projects::get_all(array('limit' => 10000, 'orderby' => 'name', 'order' => 'ASC'));
        $map = get_option('uapm_paybox_project_map', array());
        $rows = array();
        foreach ((array) $projects as $project) {
            $service = array();
            $service_id = isset($map[$project->id]) ? absint($map[$project->id]) : 0;
            if ($service_id && class_exists('UAPM\\PayBox\\UPB_Services')) {
                $service = (array) UAPM\\PayBox\\UPB_Services::get($service_id);
            }
            $values = array(
                'id' => $project->id ?? '',
                'name' => $project->name ?? '',
                'slug' => $project->slug ?? '',
                'description' => $project->description ?? '',
                'project_type' => $project->project_type ?? '',
                'status' => $project->status ?? '',
                'version' => $project->version ?? '',
                'github_repository' => $project->github_repository ?? '',
                'website_url' => $project->website_url ?? '',
                'wordpress_org_url' => $project->wordpress_org_url ?? '',
                'freemius_product_id' => $service['freemius_product_id'] ?? '',
                'freemius_plan_id' => $service['freemius_plan_id'] ?? '',
                'privat_konvert_url' => $service['privat_konvert_url'] ?? '',
                'privat_konvert_enabled' => !empty($service['privat_konvert_enabled']) ? 'Так' : 'Ні',
                'privat_konvert_term' => $service['privat_konvert_term'] ?? '',
                'created_at' => $project->created_at ?? '',
                'updated_at' => $project->updated_at ?? '',
            );
            $row = array();
            foreach ($fields as $field) {
                $row[] = $values[$field] ?? '';
            }
            $rows[] = $row;
        }
        $labels = self::project_export_fields();
        self::send_csv('uapm-projects-custom-' . gmdate('Y-m-d') . '.csv', array_map(function($field) use ($labels) { return $labels[$field]; }, $fields), $rows);
    }

    public static function render_page() {
        if (!current_user_can('uapm_manage_settings')) {
            wp_die('Недостатньо прав.');
        }

        $exports = array(
            array('title' => 'Проєкти', 'description' => 'Експорт списку проєктів.', 'action' => 'uapm_export_projects'),
            array('title' => 'Платежі', 'description' => 'Експорт сум, надходжень і статусів PRO.', 'action' => 'uapm_export_payments'),
            array('title' => 'Клієнти', 'description' => 'Експорт контактів і згод на розсилку.', 'action' => 'uapm_export_customers'),
            array('title' => 'Інсталяції', 'description' => 'Експорт підключених сайтів.', 'action' => 'uapm_export_installations'),
            array('title' => 'Журнал активності', 'description' => 'Експорт останніх 10 000 подій.', 'action' => 'uapm_export_activity'),
        );

        echo '<div class="wrap uapm-wrap"><h1>Експорт даних</h1><p>CSV-файли сумісні з Excel.</p>';
        if (!empty($_GET['template_saved'])) echo '<div class="notice notice-success"><p>Шаблон експорту збережено.</p></div>';
        $field_labels = self::project_export_fields();
        $saved_templates = get_option('uapm_project_export_templates', array());
        $saved_templates = is_array($saved_templates) ? $saved_templates : array();
        echo '<div class="uapm-card"><h2>Шаблон експорту проєктів</h2>';
        echo '<p>Виберіть потрібні поля, зокрема ідентифікатори Freemius та параметри Privat Konvert.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_export_custom_projects">';
        wp_nonce_field('uapm_export_custom_projects');
        echo '<p><label>Збережений шаблон <select id="uapm-export-template"><option value="">Вибрати шаблон…</option>';
        foreach ($saved_templates as $template) echo '<option value="' . esc_attr(implode(',', $template['fields'] ?? array())) . '">' . esc_html($template['name'] ?? 'Шаблон') . '</option>';
        echo '</select></label></p><p><label>Назва нового шаблону <input type="text" name="template_name" id="uapm-export-template-name" placeholder="Наприклад: Проєкти та оплати"></label></p><div class="uapm-export-fields" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px;margin:14px 0">';
        $defaults = array('name','slug','version','freemius_product_id','freemius_plan_id','privat_konvert_url');
        foreach ($field_labels as $field => $label) echo '<label><input type="checkbox" name="fields[]" value="' . esc_attr($field) . '" ' . checked(in_array($field,$defaults,true),true,false) . '> ' . esc_html($label) . '</label>';
        echo '</div><p><button type="submit" class="button button-primary">Завантажити CSV за вибраними полями</button></p></form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_save_export_template">';
        wp_nonce_field('uapm_save_export_template');
        echo '<input type="hidden" name="template_name" id="uapm-export-save-name" value=""><div id="uapm-export-save-fields"></div><button type="submit" class="button">Зберегти поточний вибір як шаблон</button></form>';
        echo '<script>(function(){var s=document.getElementById("uapm-export-template");if(!s)return;s.addEventListener("change",function(){var a=this.value?this.value.split(","):[];document.querySelectorAll(".uapm-export-fields input").forEach(function(c){c.checked=a.indexOf(c.value)!==-1;});});var form=document.getElementById("uapm-export-template-name");document.querySelector(".uapm-export-fields").addEventListener("change",function(){var save=document.getElementById("uapm-export-save-fields");save.innerHTML="";document.querySelectorAll(".uapm-export-fields input:checked").forEach(function(c){var i=document.createElement("input");i.type="hidden";i.name="fields[]";i.value=c.value;save.appendChild(i);});document.getElementById("uapm-export-save-name").value=form.value;});form.addEventListener("input",function(){document.getElementById("uapm-export-save-name").value=this.value;});document.querySelector(".uapm-export-fields").dispatchEvent(new Event("change"));})();</script></div>';

        foreach ($exports as $export) {
            echo '<div class="uapm-card"><h2>' . esc_html($export['title']) . '</h2>';
            echo '<p>' . esc_html($export['description']) . '</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="' . esc_attr($export['action']) . '">';
            wp_nonce_field($export['action']);
            submit_button('Завантажити CSV', 'secondary', 'submit', false);
            echo '</form></div>';
        }

        echo '</div>';
    }
}
