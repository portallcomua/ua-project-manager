<?php
if (!defined('ABSPATH')) { exit; }

final class UAPM_PRO_Core {
    const META_TABLE = 'uapm_pro_meta';
    const OPTION = 'uapp_settings';

    public static function init() {
        if (!self::table_exists(self::META_TABLE)) {
            self::activate();
        }
        // All project tools are rendered inside the existing UA Project Manager screens; no PRO menu is registered.
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('admin_post_uapp_save_project', array(__CLASS__, 'save_project'));
        add_action('admin_post_uapp_save_task', array(__CLASS__, 'save_task'));
        add_action('admin_post_uapp_save_settings', array(__CLASS__, 'save_settings'));
        add_action('admin_post_uapp_save_material', array(__CLASS__, 'save_material'));
        add_action('admin_post_uapp_save_service_payment', array(__CLASS__, 'save_service_payment'));
        add_action('admin_post_uapp_generate_material', array(__CLASS__, 'generate_material'));
        add_action('admin_post_uapp_create_seo_post', array(__CLASS__, 'create_seo_post'));
        add_shortcode('ua_project_pro_buy', array(__CLASS__, 'buy_shortcode'));
        add_action('rest_api_init', array(__CLASS__, 'register_domain_route'));
        add_filter('upb_user_is_premium', array(__CLASS__, 'domain_premium_check'), 10, 3);
        // No separate PRO admin notice or navigation is shown.
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . self::META_TABLE;
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            project_id bigint(20) unsigned NOT NULL,
            meta_key varchar(100) NOT NULL,
            meta_value longtext NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY project_meta (project_id,meta_key),
            KEY project_id (project_id)
        ) {$charset};");
        if (!get_option(self::OPTION)) {
            add_option(self::OPTION, array(
                'language' => 'uk',
                'openai_api_key' => '',
                'konvert_enabled' => 0,
                'konvert_payee' => '',
                'konvert_details' => '',
                'konvert_comment' => 'email',
                'konvert_term' => 9999,
                'konvert_identity' => 'email',
                'konvert_block_russian' => 1,
            ), '', false);
        }
    }

    public static function assets($hook = '') { if (strpos((string) $hook, 'uapm') !== false) { wp_enqueue_style('uapp-admin', UAPM_URL . 'assets/css/pro-admin.css', array(), UAPM_VERSION); } }

    public static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=uapm-pro')) . '">Керування PRO</a>');
        return $links;
    }

    public static function dependency_notice() {
        if (!current_user_can('manage_options')) { return; }
        if (class_exists('UAPP_Core')) {
            echo '<div class="notice notice-warning"><p><strong>UA Project Manager:</strong> виявлено старий окремий плагін UA Project Manager PRO. Після перевірки об’єднаної версії деактивуйте старий плагін <code>ua-project-pro</code>; його таблиця та матеріали не видаляються.</p></div>';
        }
        if (!class_exists('UAPM_Projects')) {
            echo '<div class="notice notice-warning"><p><strong>UA Project Manager PRO:</strong> базовий модуль проєктів не завантажений. Спільні проєкти та Pay Box недоступні.</p></div>';
        }
    }

    public static function menu() {
        // PRO is a section of the original manager, not a second top-level plugin.
        $capability = current_user_can('uapm_manage_projects') ? 'uapm_manage_projects' : 'manage_options';
        add_submenu_page(
            'uapm',
            'UA Project Manager — PRO',
            'Розширені можливості PRO',
            $capability,
            'uapm-pro',
            array(__CLASS__, 'page')
        );
    }

    private static function guard() {
        if (!current_user_can('manage_options') && !current_user_can('uapm_manage_projects')) { wp_die('Недостатньо прав доступу.'); }
    }

    private static function table($name) {
        global $wpdb;
        return $wpdb->prefix . $name;
    }

    private static function table_exists($name) {
        global $wpdb;
        $table = self::table($name);
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    private static function projects() {
        global $wpdb;
        if (!self::table_exists('uapm_projects')) { return array(); }
        return $wpdb->get_results('SELECT * FROM ' . self::table('uapm_projects') . " ORDER BY name ASC, id ASC");
    }

    private static function project($id) {
        global $wpdb;
        if (!self::table_exists('uapm_projects')) { return null; }
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('uapm_projects') . ' WHERE id=%d', absint($id)));
    }

    private static function meta($project_id, $key, $default = '') {
        global $wpdb;
        if (!self::table_exists(self::META_TABLE)) { return $default; }
        $value = $wpdb->get_var($wpdb->prepare('SELECT meta_value FROM ' . self::table(self::META_TABLE) . ' WHERE project_id=%d AND meta_key=%s', absint($project_id), $key));
        return null === $value ? $default : maybe_unserialize($value);
    }

    private static function save_meta($project_id, $key, $value) {
        global $wpdb;
        $table = self::table(self::META_TABLE);
        $wpdb->replace($table, array(
            'project_id' => absint($project_id),
            'meta_key' => sanitize_key($key),
            'meta_value' => maybe_serialize($value),
            'updated_at' => current_time('mysql'),
        ), array('%d','%s','%s','%s'));
    }

    private static function settings() {
        return wp_parse_args(get_option(self::OPTION, array()), array(
            'language'=>'uk','openai_api_key'=>'','konvert_enabled'=>0,'konvert_payee'=>'',
            'konvert_details'=>'','konvert_comment'=>'email','konvert_term'=>9999,
            'konvert_identity'=>'email','konvert_block_russian'=>1,
        ));
    }

    public static function page() {
        self::guard();
        ob_start();
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'projects';
        $project_id = isset($_GET['project']) ? absint($_GET['project']) : 0;
        echo '<div class="wrap"><h1>UA Project Manager PRO <small>v' . esc_html(UAPM_VERSION) . '</small></h1>';
        echo '<nav class="nav-tab-wrapper">';
        $tabs = array('projects'=>'Проєкти','tasks'=>'Задачі','reports'=>'Звіти','materials'=>'Матеріали та SEO','payments'=>'Оплати','settings'=>'Налаштування');
        foreach ($tabs as $key=>$label) {
            echo '<a class="nav-tab ' . ($tab===$key?'nav-tab-active':'') . '" href="' . esc_url(admin_url('admin.php?page=uapm-pro&tab='.$key)) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        if ($tab === 'projects') { self::page_projects($project_id); }
        elseif ($tab === 'tasks') { self::page_tasks(); }
        elseif ($tab === 'reports') { self::page_reports(); }
        elseif ($tab === 'materials') { self::page_materials($project_id); }
        elseif ($tab === 'payments') { self::page_payments(); }
        else { self::page_settings(); }
        echo '</div>';
        $html = ob_get_clean();
        if (strpos(determine_locale(), 'uk') !== 0) {
            $map = array(
                'Проєкти'=>'Projects','Задачі'=>'Tasks','Звіти'=>'Reports','Матеріали та SEO'=>'Materials & SEO','Оплати'=>'Payments','Налаштування'=>'Settings',
                'Усі проєкти'=>'All projects','Створити проєкт'=>'Create project','Новий проєкт'=>'New project','Редагувати проєкт'=>'Edit project',
                'Назва проєкту'=>'Project name','Опис'=>'Description','GitHub репозиторій (owner/repo)'=>'GitHub repository (owner/repo)',
                'Посилання на сторінку на сайті'=>'Website page URL','Документація'=>'Documentation','URL логотипа'=>'Logo URL',
                'Зберегти зміни'=>'Save changes','Створити задачу'=>'Create task','Задачі за проєктами'=>'Tasks by project',
                'Розгорніть проєкт, щоб переглянути задачі або створити нову.'=>'Expand a project to view tasks or create one.',
                'Версія GitHub'=>'GitHub version','Freemius'=>'Freemius','Privat Konvert'=>'Privat Konvert',
                'Сторінка сайта'=>'Website page','WordPress.org'=>'WordPress.org','Email шаблон'=>'Email template',
                'Розсилка сайтів'=>'Website mailing','Email-розсилка'=>'Email mailing',
                'Створити опис плагіна'=>'Generate plugin description','Створити опис для сайта'=>'Generate website description',
                'Створити опис для Facebook'=>'Generate Facebook post','Створити логотип'=>'Generate logo',
                'Створити рекламні зображення'=>'Generate promotional images','Створити емейл розсилку'=>'Generate email campaign',
                'Створити чернетку Запису з SEO-полями'=>'Create SEO-ready post draft','Завантажити весь набір ZIP'=>'Download complete ZIP pack',
                'Керування PRO'=>'PRO dashboard','Створити опис плагіна'=>'Generate plugin description','Матеріали та SEO'=>'Materials & SEO',
                'Дії проєкту'=>'Project actions','Тип'=>'Type','Статус'=>'Status','Активний'=>'Active','Розробка'=>'In development','Архів'=>'Archived',
                'Створити проєкт'=>'Create project','Завершити до'=>'Due date','Створено'=>'Created','Email або домен'=>'Email or domain',
                'Чий Крим?'=>'Which Crimea?','Український'=>'Ukrainian','Російський'=>'Russian','Кримський'=>'Crimean',
                'Перейти до оплати'=>'Continue to payment','Отримувач'=>'Payee','Реквізити / інструкція'=>'Payment details / instructions',
                'Увімкнути Privat Konvert'=>'Enable Privat Konvert','Налаштувати Privat Konvert для цієї послуги'=>'Configure Privat Konvert for this service',
                'Безстроково'=>'Lifetime','1 місяць'=>'1 month','1 рік'=>'1 year','Налаштувати в Pay Box'=>'Configure in Pay Box'
            );
            $html = strtr($html, $map);
        }
        echo $html;
    }

    private static function page_projects($project_id) {
        global $wpdb;
        if ($project_id) {
            $p = self::project($project_id);
            if (!$p) { echo '<p>Проєкт не знайдено.</p>'; return; }
            echo '<p><a href="' . esc_url(admin_url('admin.php?page=uapm-projects')) . '">← Усі проєкти</a></p>';
            echo '<h2>' . esc_html($p->name) . ' <small>' . esc_html(self::github_version($p->github_repository)) . '</small></h2>';
            echo '<p>' . esc_html($p->description) . '</p>';
            echo '<p><strong>GitHub:</strong> ' . ( $p->github_repository ? '<a target="_blank" rel="noopener" href="' . esc_url('https://github.com/' . $p->github_repository) . '">' . esc_html($p->github_repository) . '</a>' : 'Не вказано') . '</p>';
            echo '<p><strong>Сторінка на сайті:</strong> ' . ( $p->website_url ? '<a target="_blank" rel="noopener" href="' . esc_url($p->website_url) . '">' . esc_html($p->website_url) . '</a>' : 'Не вказано') . '</p>';
            echo '<h3>Дії проєкту</h3><div style="display:flex;gap:8px;flex-wrap:wrap">';
            foreach (array('description'=>'Створити опис плагіна','site'=>'Створити опис для сайта','facebook'=>'Створити опис для Facebook','logo'=>'Створити логотип','screenshots'=>'Створити рекламні зображення','email'=>'Створити емейл розсилку') as $type=>$label) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('uapp_generate_' . $project_id);
                echo '<input type="hidden" name="action" value="uapp_generate_material"><input type="hidden" name="project_id" value="' . esc_attr($project_id) . '"><input type="hidden" name="type" value="' . esc_attr($type) . '"><button class="button">' . esc_html($label) . '</button></form>';
            }
            echo '</div>';
            echo '<p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=uapm-projects&edit_project='.$project_id)) . '">Матеріали та SEO цього проєкту</a></p>';
            self::project_form($p);
            return;
        }
        echo '<p>Спільний список проєктів базового UA Project Manager. Нові записи зберігаються в загальній таблиці, PRO-дані — окремо.</p>';
        echo '<p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=uapm-pro&tab=projects&new=1')) . '">Створити проєкт</a></p>';
        if (isset($_GET['new'])) { self::project_form(null); }
        $projects = self::projects();
        if (!$projects) { echo '<p>Проєктів не знайдено. Переконайтеся, що базовий UA Project Manager встановлений і активний.</p>'; return; }
        echo '<table class="widefat striped"><thead><tr><th>Проєкт</th><th>Версія GitHub</th><th>Сайт</th><th>Статус</th></tr></thead><tbody>';
        foreach ($projects as $p) {
            echo '<tr><td><a href="' . esc_url(admin_url('admin.php?page=uapm-projects&edit_project='.$p->id)) . '"><strong>' . esc_html($p->name) . '</strong></a></td><td>' . esc_html(self::github_version($p->github_repository)) . '</td><td>' . ($p->website_url ? '<a href="' . esc_url($p->website_url) . '" target="_blank" rel="noopener">Відкрити</a>' : '—') . '</td><td>' . esc_html($p->status) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function project_form($p) {
        $new = !$p;
        echo '<h3>' . ($new?'Новий проєкт':'Редагувати проєкт') . '</h3><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('uapp_save_project');
        echo '<input type="hidden" name="action" value="uapp_save_project"><input type="hidden" name="project_id" value="' . esc_attr($p?$p->id:0) . '">';
        $fields = array(
            'name'=>'Назва проєкту','slug'=>'Slug','description'=>'Опис','github_repository'=>'GitHub репозиторій (owner/repo)',
            'website_url'=>'Посилання на сторінку на сайті','documentation_url'=>'Документація','logo_url'=>'URL логотипа'
        );
        foreach ($fields as $key=>$label) {
            $value = $p && isset($p->$key) ? $p->$key : '';
            echo '<p><label><strong>' . esc_html($label) . '</strong><br>';
            if ($key==='description') { echo '<textarea class="large-text" rows="4" name="' . esc_attr($key) . '">' . esc_textarea($value) . '</textarea>'; }
            else { echo '<input class="regular-text" type="text" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">'; }
            echo '</label></p>';
        }
        echo '<h4>Додаткові поля звіту PRO</h4>';
        foreach (array('wporg_url'=>'Посилання WordPress.org','email_template_id'=>'ID шаблону email','mailing_attached'=>'Шаблон розсилки підключено','mailing_email_attached'=>'Email-розсилка підключена') as $mk=>$ml) { $mv=$p?self::meta($p->id,$mk,''):''; echo '<p><label>' . esc_html($ml) . ' <input class="regular-text" name="pro_meta['.esc_attr($mk).']" value="'.esc_attr($mv).'"'.(strpos($mk,'attached')!==false?' placeholder="1 або порожньо"':'').'></label></p>'; }
        $project_type = $p->project_type ?? 'wordpress';
        $project_status = $p->status ?? 'active';
        echo '<p><label>Тип <select name="project_type"><option value="wordpress" ' . selected($project_type,'wordpress',false) . '>WordPress</option><option value="app" ' . selected($project_type,'app',false) . '>Додаток</option><option value="other" ' . selected($project_type,'other',false) . '>Інше</option></select></label> ';
        echo '<label>Статус <select name="status"><option value="active" ' . selected($project_status,'active',false) . '>Активний</option><option value="development" ' . selected($project_status,'development',false) . '>Розробка</option><option value="archived" ' . selected($project_status,'archived',false) . '>Архів</option></select></label></p>';
        submit_button($new?'Створити проєкт':'Зберегти зміни');
        echo '</form>';
    }

    public static function save_project() {
        self::guard(); check_admin_referer('uapp_save_project');
        if (!class_exists('UAPM_Projects')) { wp_die('Для спільного керування проєктами активуйте UA Project Manager.'); }
        $id = absint($_POST['project_id'] ?? 0);
        $data = array();
        foreach (array('name','slug','description','github_repository','website_url','documentation_url','logo_url','project_type','status') as $key) {
            $data[$key] = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
        }
        $data['author'] = 'UAServer';
        $data['version'] = $id && self::project($id) ? self::project($id)->version : '1.0.0';
        $data['github_branch'] = 'main';
        $data['project_key'] = sanitize_title($data['slug'] ? $data['slug'] : $data['name']);
        $result = $id ? UAPM_Projects::update($id, $data) : UAPM_Projects::create($data);
        if (is_wp_error($result)) { wp_die(esc_html($result->get_error_message())); }
        $project_id = $id ? $id : absint($result);
        $extra = isset($_POST['pro_meta']) && is_array($_POST['pro_meta']) ? wp_unslash($_POST['pro_meta']) : array();
        foreach (array('wporg_url','email_template_id','mailing_attached','mailing_email_attached') as $mk) { if (isset($extra[$mk])) { $mv = $mk==='wporg_url' ? esc_url_raw($extra[$mk]) : sanitize_text_field($extra[$mk]); self::save_meta($project_id,$mk,$mv); } }
        if (!empty($data['github_repository'])) {
            $version = self::github_version($data['github_repository'], true);
            if ($version) {
                global $wpdb;
                $wpdb->update(self::table('uapm_projects'), array('version'=>$version), array('id'=>$project_id), array('%s'), array('%d'));
            }
        }
        wp_safe_redirect(admin_url('admin.php?page=uapm-pro&tab=projects&project='.$project_id.'&saved=1')); exit;
    }

    private static function page_tasks() {
        global $wpdb;
        if (!self::table_exists('uapm_tasks')) {
            echo '<p>Таблиця задач ще не створена. Активуйте базовий UA Project Manager, щоб використовувати спільні задачі.</p>'; return;
        }
        $projects = self::projects();
        $task_id = absint($_GET['task'] ?? 0);
        if ($task_id) {
            $task = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('uapm_tasks') . ' WHERE id=%d', $task_id));
            if ($task) { echo '<p><a href="' . esc_url(admin_url('admin.php?page=uapm-pro&tab=tasks')) . '">← До списку задач</a></p><h2>' . esc_html($task->title) . '</h2><p><strong>Створено:</strong> ' . esc_html(mysql2date('d.m.Y H:i', $task->created_at)) . '</p><p><strong>Завершити до:</strong> ' . esc_html($task->due_date ? mysql2date('d.m.Y', $task->due_date) : '—') . '</p><p><strong>Статус:</strong> ' . esc_html($task->status) . '</p><div class="postbox"><div class="inside">' . wp_kses_post(wpautop($task->description)) . '</div></div>'; } else { echo '<p>Задачу не знайдено.</p>'; } return;
        }
        echo '<h2>Задачі за проєктами</h2><p>Розгорніть проєкт, щоб переглянути задачі або створити нову.</p>';
        foreach ($projects as $p) {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table('uapm_tasks') . ' WHERE project_id=%d ORDER BY created_at DESC,id DESC', $p->id));
            echo '<details style="background:#fff;border:1px solid #ccd0d4;padding:12px;margin:10px 0"><summary><strong>' . esc_html($p->name) . '</strong> (' . count($rows) . ')</summary>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0">';
            wp_nonce_field('uapp_save_task');
            echo '<input type="hidden" name="action" value="uapp_save_task"><input type="hidden" name="project_id" value="' . esc_attr($p->id) . '">';
            echo '<input required name="title" placeholder="Назва задачі" class="regular-text"> <input type="date" name="due_date"> <textarea name="description" rows="2" placeholder="Опис задачі (необов’язково)" class="large-text"></textarea> <button class="button button-primary">Створити задачу</button></form>';
            if (!$rows) { echo '<p>Задач поки немає.</p>'; }
            else {
                echo '<table class="widefat striped"><thead><tr><th>Створено</th><th>Задача</th><th>Завершити до</th><th>Статус</th></tr></thead><tbody>';
                foreach ($rows as $task) {
                    echo '<tr><td>' . esc_html(mysql2date('d.m.Y', $task->created_at)) . '</td><td><a href="' . esc_url(admin_url('admin.php?page=uapm-pro&tab=tasks&task='.$task->id)) . '"><strong>' . esc_html($task->title) . '</strong></a></td><td>' . esc_html($task->due_date ? mysql2date('d.m.Y', $task->due_date) : '—') . '</td><td>' . esc_html($task->status) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
            echo '</details>';
        }
    }

    public static function save_task() {
        self::guard();
        check_admin_referer('uapp_save_task');
        if (!class_exists('UAPM_Tasks')) {
            wp_die('Модуль задач недоступний.');
        }
        $project_id = absint($_POST['project_id'] ?? 0);
        $result = UAPM_Tasks::create(array(
            'project_id' => $project_id,
            'title' => sanitize_text_field(wp_unslash($_POST['title'] ?? '')),
            'description' => wp_kses_post(wp_unslash($_POST['description'] ?? '')),
            'due_date' => sanitize_text_field(wp_unslash($_POST['due_date'] ?? '')),
            'priority' => 'normal',
            'executor' => '',
            'notes' => '',
        ));
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()));
        }
        wp_safe_redirect(admin_url('admin.php?page=uapm-pro&tab=tasks&created=1'));
        exit;
    }

    private static function page_reports() {
        $projects = self::projects();
        echo '<h2>Звіти по проєктах</h2><table class="widefat striped"><thead><tr><th>Проєкт</th><th>Версія GitHub</th><th>Freemius</th><th>Privat Konvert</th><th>Сторінка сайта</th><th>WordPress.org</th><th>Email шаблон</th><th>Розсилка сайтів</th><th>Email-розсилка</th></tr></thead><tbody>';
        foreach ($projects as $p) {
            $service = self::paybox_service_for_project($p);
            $fs = $service && !empty($service['freemius_product_id']) && !empty($service['freemius_plan_id']) && !empty($service['freemius_secret_key']) ? 'ТАК' : 'Налаштувати';
            $konvert = $service && !empty($service['privat_konvert_enabled']) && !empty($service['privat_konvert_url']) && !empty($service['privat_konvert_payee']) && !empty($service['privat_konvert_details']) ? 'ТАК' : 'НІ';
            echo '<tr><td>' . esc_html($p->name) . '</td><td>' . esc_html(self::github_version($p->github_repository)) . '</td><td>' . ($fs==='ТАК'?'ТАК':'<a href="'.esc_url(admin_url('admin.php?page=uapm-payments')).'">Налаштувати в Pay Box</a>') . '</td><td>' . esc_html($konvert) . '</td><td>' . ($p->website_url?'ТАК':'НІ') . '</td><td>' . (self::meta($p->id,'wporg_url')?'<a href="'.esc_url(self::meta($p->id,'wporg_url')).'" target="_blank" rel="noopener">ТАК</a>':'НІ') . '</td><td>' . (self::meta($p->id,'email_template_id')?'ТАК':'НІ') . '</td><td>' . (self::meta($p->id,'mailing_attached')?'ТАК':'НІ') . '</td><td>' . (self::meta($p->id,'mailing_email_attached')?'ТАК':'НІ') . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    public static function render_project_panel($project) {
        if (!is_object($project) || empty($project->id)) {
            return;
        }
        $project_id = absint($project->id);
        echo '<div class="uapm-card" style="margin-top:20px">';
        echo '<h2>Матеріали та просування проєкту</h2>';
        echo '<p>Тексти, рекламні матеріали, шаблон листа та SEO зберігаються в картці цього проєкту.</p>';
        echo '<div style="display:flex;gap:8px;flex-wrap:wrap">';
        foreach (array('description'=>'Опис продукту','site'=>'Опис для сайта','facebook'=>'Публікація для Facebook','logo'=>'Логотип','screenshots'=>'Рекламні зображення','email'=>'Email-кампанія') as $type=>$label) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('uapp_generate_' . $project_id);
            echo '<input type="hidden" name="action" value="uapp_generate_material"><input type="hidden" name="project_id" value="' . esc_attr($project_id) . '"><input type="hidden" name="type" value="' . esc_attr($type) . '"><button class="button">' . esc_html($label) . '</button></form>';
        }
        echo '</div>';
        self::page_materials($project_id);
        echo '</div>';
    }

    private static function page_materials($project_id) {
        $projects = self::projects();
        echo '<h3>Матеріали, просування та SEO цього проєкту</h3><form method="get"><input type="hidden" name="page" value="uapm-projects"><select name="edit_project">';
        foreach ($projects as $p) { echo '<option value="' . esc_attr($p->id) . '" ' . selected($project_id,$p->id,false) . '>' . esc_html($p->name) . '</option>'; }
        echo '</select> <button class="button">Відкрити</button></form>';
        if (!$project_id || !self::project($project_id)) { return; }
        $materials = self::meta($project_id,'materials',array());
        if (!is_array($materials)) { $materials=array(); }
        foreach ($materials as $key=>$item) {
            echo '<h3>' . esc_html($item['title'] ?? $key) . '</h3>';
            if (!empty($item['url']) && is_array($item['url'])) { foreach ($item['url'] as $n=>$asset_url) { $label = (strpos($asset_url,'.zip')!==false) ? 'Завантажити весь набір ZIP' : 'Зображення ' . ($n+1) . ' — відкрити'; echo '<p><a class="button" href="' . esc_url($asset_url) . '" target="_blank" rel="noopener">' . esc_html($label) . '</a></p>'; } } elseif (!empty($item['url'])) { echo '<p><a class="button" href="' . esc_url($item['url']) . '" target="_blank" rel="noopener">Завантажити / відкрити</a></p>'; }
            elseif (!empty($item['content'])) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('uapp_save_material_' . $project_id);
                echo '<input type="hidden" name="action" value="uapp_save_material"><input type="hidden" name="project_id" value="' . esc_attr($project_id) . '"><input type="hidden" name="material_key" value="' . esc_attr($key) . '">';
                echo '<textarea class="large-text" rows="8" name="content">' . esc_textarea($item['content']) . '</textarea>';
                echo '<p><button class="button button-primary">Зберегти матеріал</button> <button type="button" class="button" onclick="navigator.clipboard.writeText(this.form.querySelector(\'textarea\').value)">Копіювати</button></p></form>';
            }
        }
        $seo = self::meta($project_id,'seo',array());
        if ($seo) {
            echo '<h3>SEO-поля</h3><p><strong>SEO title:</strong> ' . esc_html($seo['title'] ?? '') . '</p><p><strong>Meta description:</strong> ' . esc_html($seo['description'] ?? '') . '</p><p><strong>Ключові фрази:</strong> ' . esc_html($seo['keywords'] ?? '') . '</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('uapp_create_seo_post_' . $project_id);
            echo '<input type="hidden" name="action" value="uapp_create_seo_post"><input type="hidden" name="project_id" value="' . esc_attr($project_id) . '"><button class="button button-primary">Створити чернетку Запису з SEO-полями</button></form>';
        }
        echo '<p>Безкоштовний генератор формує матеріали за даними проєкту та README репозиторію. Платний AI API не потрібен. Реальні скриншоти інтерфейсу автоматично не підміняються рекламними макетами.</p>';
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=googlesitekit')) . '">Відкрити Site Kit by Google</a> — налаштування аналітики та Search Console.</p>';
    }

    private static function page_payments() {
        if (!class_exists('UAPM\\PayBox\\UPB_Services')) {
            echo '<p>Вбудований Pay Box базового менеджера не активний. Активуйте UA Project Manager для спільних послуг і Freemius.</p>'; return;
        }
        $services = \UAPM\PayBox\UPB_Services::all();
        echo '<h2>Спільні послуги Pay Box</h2><p>Ці записи є спільними з базовим UA Project Manager. PRO не створює окрему копію послуг.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Послуга</th><th>Freemius Product</th><th>Plan / ціна</th><th>Privat Konvert</th><th>Стан</th></tr></thead><tbody>';
        foreach ($services as $id=>$s) {
            $ready = !empty($s['privat_konvert_enabled']) && !empty($s['privat_konvert_details']);
            $pricing = '';
            if (class_exists('UAPM\\PayBox\\UPB_Freemius')) {
                $price = \UAPM\PayBox\UPB_Freemius::service_pricing($s);
                if (!empty($price['usd_price'])) { $pricing = number_format_i18n((float)$price['usd_price'], 2) . ' USD / ' . number_format_i18n((float)$price['uah_price'], 2) . ' UAH'; }
            }
            echo '<tr><td>' . esc_html($s['name'] ?? ('#'.$id)) . '</td><td>' . esc_html($s['freemius_product_id'] ?? '') . '</td><td>' . esc_html(($s['freemius_plan_id'] ?? '') . ($pricing ? ' · '.$pricing : '')) . '</td><td>' . ($ready?'Налаштований':'Не налаштований') . '</td><td>' . (!empty($s['enabled'])?'Активна':'Вимкнена') . '</td></tr>';
            echo '<tr><td colspan="5"><details><summary>Налаштувати Privat Konvert для цієї послуги</summary><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('uapp_service_payment_'.$id);
            echo '<input type="hidden" name="action" value="uapp_save_service_payment"><input type="hidden" name="service_id" value="'.esc_attr($id).'">';
            echo '<p><label><input type="checkbox" name="privat_konvert_enabled" value="1" '.checked(!empty($s['privat_konvert_enabled']),true,false).'> Увімкнути Privat Konvert</label></p>';
            echo '<p><label>Сторінка оплати / URL переказу <input class="large-text" type="url" name="privat_konvert_url" value="'.esc_attr($s['privat_konvert_url']??'').'"></label></p>';
            echo '<p><label>Отримувач <input class="regular-text" name="privat_konvert_payee" value="'.esc_attr($s['privat_konvert_payee']??'').'"></label></p>';
            echo '<p><label>Реквізити / інструкція <textarea class="large-text" rows="2" name="privat_konvert_details">'.esc_textarea($s['privat_konvert_details']??'').'</textarea></label></p>';
            if (($s['slug'] ?? '') === 'ua-admin-menu') {
                echo '<p><strong>Ліцензія прив’язується до домену — один сайт + localhost.</strong><input type="hidden" name="privat_konvert_identity" value="domain"></p>';
            } else {
                echo '<p><label>До чого прив’язати ліцензію <select name="privat_konvert_identity"><option value="domain" '.selected(($s['privat_konvert_identity']??'domain'),'domain',false).'>Домен сайту</option><option value="email" '.selected(($s['privat_konvert_identity']??'domain'),'email',false).'>Email покупця</option></select></label></p>';
            }
            echo '<p><label>Що покупець має вказати в коментарі <select name="privat_konvert_comment"><option value="email" '.selected(($s['privat_konvert_comment']??'email'),'email',false).'>Email</option><option value="domain" '.selected(($s['privat_konvert_comment']??'email'),'domain',false).'>Домен сайту</option></select></label></p>';
            echo '<p class="description">До email або домену автоматично додається назва плагіна/послуги. Покупець копіює весь текст однією кнопкою. Для ліцензії на один сайт вибирайте прив’язку до домену.</p>';
            echo '<p><label>Термін <select name="privat_konvert_term"><option value="9999" '.selected((int)($s['privat_konvert_term']??9999),9999,false).'>Безстроково</option><option value="30" '.selected((int)($s['privat_konvert_term']??9999),30,false).'>1 місяць</option><option value="365" '.selected((int)($s['privat_konvert_term']??9999),365,false).'>1 рік</option></select></label> ';
            echo '<label><input type="checkbox" name="privat_konvert_block_russian" value="1" '.checked(!empty($s['privat_konvert_block_russian']),true,false).'> Блокувати російський / кримський вибір</label></p>';
            submit_button('Зберегти параметри послуги','secondary');
            echo '</form></details></td></tr>';
        }
        echo '</tbody></table><p><strong>Увага:</strong> налаштування Privat Konvert зберігаються у спільній послузі Pay Box. Автоматична активація ліцензії до підтвердження оплати вимкнена; для продажу використовуйте підтверджений Freemius webhook.</p>';
    }

    private static function page_settings() {
        echo '<h2>Налаштування PRO</h2>';
        echo '<p>Матеріали автоматично створюються українською мовою. Для тестового етапу не потрібен платний AI API або API-ключ.</p>';
        echo '<p>Інтерфейс адмінки використовує українську для української локалі WordPress та англійські підписи для інших локалей.</p>';
        echo '<p>Налаштування Privat Konvert зберігаються для сумісності, але автоматична видача ліцензії до підтвердження платежу вимкнена. Для автоматичної видачі доступу використовуйте Freemius та перевірені webhook-події.</p>';
        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=uapm-pro&tab=payments')) . '">Перейти до налаштувань оплат</a></p>';
        echo '<h3>Інтеграції SEO</h3>';
        echo '<p>Rank Math SEO: PRO заповнює SEO title, description та focus keyword у створюваній чернетці, якщо Rank Math встановлено.</p>';
        echo '<p>Site Kit by Google: <a href="' . esc_url(admin_url('admin.php?page=googlesitekit')) . '">відкрити Site Kit</a> для підключення Analytics і Search Console.</p>';
    }

    public static function save_material() {
        self::guard();
        $project_id = absint($_POST['project_id'] ?? 0);
        check_admin_referer('uapp_save_material_' . $project_id);
        $key = sanitize_key(wp_unslash($_POST['material_key'] ?? ''));
        $project = self::project($project_id);
        if (!$project || !$key) {
            wp_die('Проєкт або матеріал не знайдено.');
        }
        $materials = self::meta($project_id, 'materials', array());
        if (!is_array($materials) || empty($materials[$key]) || !is_array($materials[$key])) {
            wp_die('Матеріал не знайдено.');
        }
        $materials[$key]['content'] = sanitize_textarea_field(wp_unslash($_POST['content'] ?? ''));
        self::save_meta($project_id, 'materials', $materials);
        wp_safe_redirect(admin_url('admin.php?page=uapm-pro&tab=materials&project=' . $project_id . '&saved=1'));
        exit;
    }

    public static function save_settings() {
        self::guard();
        check_admin_referer('uapp_save_settings');
        // Preserve every existing PRO setting; never replace the option with defaults.
        $settings = self::settings();
        if (isset($_POST['language'])) {
            $settings['language'] = sanitize_key(wp_unslash($_POST['language']));
        }
        update_option(self::OPTION, $settings, false);
        wp_safe_redirect(admin_url('admin.php?page=uapm-settings&saved=1'));
        exit;
    }

    public static function generate_material() {
        self::guard();
        $id=absint($_POST['project_id'] ?? 0); check_admin_referer('uapp_generate_'.$id);
        $p=self::project($id); if(!$p){wp_die('Проєкт не знайдено.');}
        $type=sanitize_key($_POST['type'] ?? 'description');
        $repo=trim((string)$p->github_repository);
        $readme='';
        if (preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~',$repo)) {
            $repo_response = wp_remote_get('https://api.github.com/repos/'.$repo,array('timeout'=>10,'headers'=>array('Accept'=>'application/vnd.github+json','User-Agent'=>'UA-Project-Manager-PRO')));
            $repo_data = (!is_wp_error($repo_response) && wp_remote_retrieve_response_code($repo_response)===200) ? json_decode(wp_remote_retrieve_body($repo_response),true) : array();
            $default_branch = sanitize_text_field($repo_data['default_branch'] ?? 'main');
            $response=wp_remote_get('https://raw.githubusercontent.com/'.$repo.'/'.rawurlencode($default_branch).'/README.md',array('timeout'=>12,'redirection'=>3));
            if(!is_wp_error($response)&&wp_remote_retrieve_response_code($response)===200){$readme=wp_strip_all_tags(wp_remote_retrieve_body($response));}
        }
        $repo_description = sanitize_text_field($repo_data['description'] ?? '');
        $base = trim(wp_strip_all_tags(implode("\n\n", array_filter(array($repo_description, $p->description, $readme)))));
        $base = preg_replace('/\\s+/u', ' ', $base);
        if (strlen($base) > 5000) { $base = substr($base, 0, 5000); }
        $name = $p->name;
        $materials = self::meta($id, 'materials', array());
        if (!is_array($materials)) { $materials = array(); }
        $documented = array();
        foreach (preg_split('/\\r\\n|\\r|\\n/', $readme) as $line) {
            if (preg_match('/^\\s*[-*]\\s+(.+)/u', $line, $match)) {
                $point = trim(wp_strip_all_tags($match[1]));
                if ($point !== '' && !in_array($point, $documented, true)) { $documented[] = $point; }
                if (count($documented) >= 8) { break; }
            }
        }
        $site = $name . "\n\n";
        if ($repo_description !== '') { $site .= $repo_description . "\n\n"; }
        $site .= $base !== '' ? $base : 'Опис цього проєкту ще не заповнений у картці або README репозиторію.';
        if (!empty($documented)) {
            $site .= "\n\nПункти, зазначені в README репозиторію:\n• " . implode("\n• ", $documented);
        }
        if($type==='description'||$type==='site'){
            $materials[$type]=array('title'=>$type==='site'?'Повний опис для сайта':'Опис плагіна','content'=>$site);
        } elseif($type==='facebook') {
            $materials[$type]=array('title'=>'Публікація для Facebook','content'=>"🚀 {$name}\n\n".substr($site,0,650)."\n\nДізнайтеся більше: ".($p->website_url?:'посилання на сторінку продукту'));
        } elseif($type==='email') {
            $subject = 'Ознайомтеся з ' . $name;
            $body = "Вітаємо!\n\nПредставляємо {$name}.\n\n{$site}\n\nДетальніше: " . ($p->website_url ?: 'перейдіть на сторінку проєкту') . "\n\nЗ повагою, команда UAServer";
            $materials[$type]=array('title'=>'Email-розсилка','content'=>"Тема: {$subject}\n\n{$body}");
            // Use the canonical project-ID template format shared by UAPM and Finder.
            if (class_exists('UAPM_Email_Templates')) {
                UAPM_Email_Templates::save_project_template($id);
            }
            if (function_exists('UAPM\\WebFinder\\cmsf_sync_project_templates')) {
                \\UAPM\\WebFinder\\cmsf_sync_project_templates();
            }
            $template_map = get_option('cmsf_project_template_map', array());
            $template_id = is_array($template_map) && isset($template_map['project_' . absint($id) . '_uk'])
                ? absint($template_map['project_' . absint($id) . '_uk'])
                : 0;
            if ($template_id) {
                self::save_meta($id, 'email_template_id', $template_id);
                self::save_meta($id, 'mailing_email_attached', 1);
            }
        } elseif($type==='logo'||$type==='screenshots') {
            $files=self::create_svg_assets($id,$name,$type);
            $materials[$type]=array('title'=>$type==='logo'?'Логотип':'Рекламні макети (не скриншоти реального інтерфейсу)','url'=>$files);
        } else { $materials[$type]=array('title'=>$name,'content'=>$site); }
        self::save_meta($id,'materials',$materials);
        $seo=array(
            'title'=>sanitize_text_field($name.' — можливості та переваги | UAServer'),
            'description'=>sanitize_text_field(substr($name.'. '.wp_strip_all_tags($base?:'Інструмент для WordPress від UAServer.'),0,155)),
            'keywords'=>sanitize_text_field($name.', WordPress, плагін, UAServer')
        );
        self::save_meta($id,'seo',$seo);
        wp_safe_redirect(admin_url('admin.php?page=uapm-projects&edit_project='.$id.'&generated=1')); exit;
    }

    private static function create_svg_assets($project_id,$name,$type) {
        $upload=wp_upload_dir(); $dir=trailingslashit($upload['basedir']).'ua-project-pro/'.$project_id;
        if(!wp_mkdir_p($dir)){return '';}
        $safe=sanitize_file_name($name);
        if($type==='logo'){
            $svg='<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024" viewBox="0 0 1024 1024"><rect x="80" y="80" width="864" height="864" rx="190" fill="#155eef"/><path d="M280 700V324h100l264 244V324h100v376H644L380 456v244z" fill="#fff"/><text x="512" y="860" font-family="Arial" font-size="42" text-anchor="middle" fill="#fff">'.esc_html(substr($name,0,22)).'</text></svg>';
            $path=$dir.'/'.$safe.'-logo.svg'; file_put_contents($path,$svg); return trailingslashit($upload['baseurl']).'ua-project-pro/'.$project_id.'/'.rawurlencode(basename($path));
        }
        $urls=array();
        for($i=1;$i<=6;$i++){
            $svg='<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900" viewBox="0 0 1600 900"><defs><linearGradient id="g" x1="0" x2="1"><stop stop-color="#102a56"/><stop offset="1" stop-color="#2878df"/></linearGradient></defs><rect width="1600" height="900" fill="url(#g)"/><circle cx="1320" cy="170" r="250" fill="#fff" opacity=".08"/><rect x="130" y="130" width="1340" height="640" rx="30" fill="#fff" opacity=".97"/><rect x="130" y="130" width="1340" height="90" rx="30" fill="#eaf0f8"/><circle cx="180" cy="175" r="12" fill="#e66"/><circle cx="220" cy="175" r="12" fill="#eb5"/><circle cx="260" cy="175" r="12" fill="#5b8"/><text x="210" y="330" font-family="Arial" font-size="64" font-weight="bold" fill="#102a56">'.esc_html($name).'</text><text x="210" y="420" font-family="Arial" font-size="34" fill="#35445d">Рекламний макет '.$i.' · демонстраційна композиція</text><rect x="210" y="500" width="500" height="110" rx="18" fill="#155eef"/><text x="460" y="570" font-family="Arial" font-size="38" text-anchor="middle" fill="#fff">Дізнатися більше</text><text x="210" y="700" font-family="Arial" font-size="24" fill="#6a7890">UA Project Manager PRO · рекламне зображення, не знімок реального інтерфейсу</text></svg>';
            $path=$dir.'/'.$safe.'-promo-'.$i.'.svg'; file_put_contents($path,$svg); $urls[]=trailingslashit($upload['baseurl']).'ua-project-pro/'.$project_id.'/'.rawurlencode(basename($path));
        }
        $zip_path=$dir.'/'.$safe.'-promo-pack.zip';
        if (class_exists('ZipArchive')) { $zip=new ZipArchive(); if($zip->open($zip_path,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true){ foreach(glob($dir.'/'.$safe.'-promo-*.svg') as $file){$zip->addFile($file,basename($file));} $zip->close(); $urls[] = trailingslashit($upload['baseurl']).'ua-project-pro/'.$project_id.'/'.rawurlencode(basename($zip_path)); } }
        return $urls;
    }

    public static function create_seo_post() {
        self::guard(); $id=absint($_POST['project_id'] ?? 0); check_admin_referer('uapp_create_seo_post_'.$id);
        $p=self::project($id); if(!$p){wp_die('Проєкт не знайдено.');}
        $seo=self::meta($id,'seo',array()); $materials=self::meta($id,'materials',array());
        $body=$materials['site']['content'] ?? ($p->description?:$p->name);
        $category = term_exists('Плагіни та інструменти','category');
        if (!$category) { $category = wp_insert_term('Плагіни та інструменти','category'); }
        $category_id = is_array($category) ? absint($category['term_id']) : (is_numeric($category) ? absint($category) : 0);
        $post_args = array('post_type'=>'post','post_status'=>'draft','post_title'=>$p->name,'post_content'=>wpautop(esc_html($body)),'tags_input'=>array('WordPress','плагіни','UAServer'));
        if ($category_id) { $post_args['post_category'] = array($category_id); }
        $post_id=wp_insert_post($post_args,true);
        if(is_wp_error($post_id)){wp_die(esc_html($post_id->get_error_message()));}
        if(function_exists('update_post_meta')){
            update_post_meta($post_id,'rank_math_title',$seo['title'] ?? $p->name);
            update_post_meta($post_id,'rank_math_description',$seo['description'] ?? '');
            update_post_meta($post_id,'rank_math_focus_keyword',$seo['keywords'] ?? '');
        }
        self::save_meta($id,'seo_post_id',$post_id);
        wp_safe_redirect(admin_url('post.php?post='.$post_id.'&action=edit')); exit;
    }

    private static function paybox_service_for_project($p) {
        if(!class_exists('UAPM\\PayBox\\UPB_Services')){return null;}
        $services=\UAPM\PayBox\UPB_Services::all();
        $slug=sanitize_title($p->project_key?:$p->slug);
        foreach($services as $s){if(($s['service_type']??'license')==='license'&&($s['slug']??'')===$slug){return $s;}}
        foreach($services as $s){if(($s['service_type']??'license')==='license'&&($s['name']??'')===$p->name){return $s;}}
        return null;
    }

    public static function save_service_payment() {
        self::guard(); $id=absint($_POST['service_id']??0); check_admin_referer('uapp_service_payment_'.$id);
        if(!class_exists('UAPM\\PayBox\\UPB_Services')){wp_die('Pay Box не активний.');}
        $service=\UAPM\PayBox\UPB_Services::get($id); if(!$service){wp_die('Послугу не знайдено.');}
        $service['privat_konvert_enabled']=empty($_POST['privat_konvert_enabled'])?0:1;
        $service['privat_konvert_url']=esc_url_raw(wp_unslash($_POST['privat_konvert_url']??''),array('http','https'));
        $service['privat_konvert_payee']=sanitize_text_field(wp_unslash($_POST['privat_konvert_payee']??''));
        $service['privat_konvert_details']=sanitize_textarea_field(wp_unslash($_POST['privat_konvert_details']??''));
        $service['privat_konvert_comment']=($_POST['privat_konvert_comment']??'email')==='domain'?'domain':'email';
        $service['privat_konvert_identity']=(($service['slug']??'')==='ua-admin-menu')?'domain':(($_POST['privat_konvert_identity']??'email')==='domain'?'domain':'email');
        $term=(int)($_POST['privat_konvert_term']??9999); $service['privat_konvert_term']=in_array($term,array(30,365,9999),true)?$term:9999;
        $service['privat_konvert_block_russian']=empty($_POST['privat_konvert_block_russian'])?0:1;
        \UAPM\PayBox\UPB_Services::save($id,$service);
        wp_safe_redirect(admin_url('admin.php?page=uapm-pro&tab=payments&saved=1')); exit;
    }

    private static function github_version($repository,$refresh=false) {
        $repository=trim((string)$repository);
        if(!preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~',$repository)){return '—';}
        $key='uapp_gh_'.md5($repository);
        if(!$refresh){$cached=get_transient($key);if($cached){return $cached;}}
        $r=wp_remote_get('https://api.github.com/repos/'.$repository.'/releases/latest',array('timeout'=>10,'headers'=>array('Accept'=>'application/vnd.github+json','User-Agent'=>'UA-Project-Manager-PRO')));
        if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200){return 'Не вдалося перевірити';}
        $data=json_decode(wp_remote_retrieve_body($r),true);
        $version=sanitize_text_field($data['tag_name']??'');
        if(!$version){return 'Релізів немає';}
        set_transient($key,$version,30*MINUTE_IN_SECONDS);
        return $version;
    }

    public static function register_domain_route() {
        register_rest_route('uapp/v1', '/license/domain-status', array(
            'methods' => array('GET','POST'),
            'permission_callback' => '__return_true',
            'callback' => array(__CLASS__, 'domain_license_status')
        ));
    }

    public static function domain_license_status($request) {
        global $wpdb;
        $service_id = absint($request->get_param('service'));
        $domain = strtolower(preg_replace('/^www\\./i','',sanitize_text_field((string)$request->get_param('domain'))));
        if (!$service_id || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,}$/i',$domain)) {
            return new WP_REST_Response(array('valid'=>false,'message'=>'Service and valid domain are required.'),400);
        }
        $table = $wpdb->prefix . 'upb_licenses';
        $row = $wpdb->get_row($wpdb->prepare("SELECT status,expires FROM {$table} WHERE service_id=%d AND email=%s AND status='active' AND (expires=0 OR expires>%d) ORDER BY updated_at DESC,id DESC LIMIT 1",$service_id,'domain:'.$domain,time()));
        return new WP_REST_Response(array('valid'=>(bool)$row,'status'=>$row?$row->status:'not_found','expires'=>$row?(int)$row->expires:0,'method'=>'domain'),200);
    }

    public static function domain_premium_check($active,$user_id,$service_id) {
        if ($active) { return $active; }
        global $wpdb;
        $domain = strtolower(preg_replace('/^www\\./i','',(string)parse_url(home_url('/'),PHP_URL_HOST)));
        if (!$domain || !self::table_exists('upb_licenses')) { return $active; }
        $table = self::table('upb_licenses');
        return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE service_id=%d AND email=%s AND status='active' AND (expires=0 OR expires>%d) LIMIT 1",absint($service_id),'domain:'.$domain,time()));
    }

    public static function buy_shortcode($atts) {
        $atts = shortcode_atts(array('id' => 0), $atts, 'ua_project_pro_buy');
        $service_id = absint($atts['id']);
        if (!class_exists('UAPM\\PayBox\\UPB_Services')) { return ''; }
        $service = \UAPM\PayBox\UPB_Services::get($service_id);
        if (!$service || empty($service['enabled']) || empty($service['privat_konvert_enabled']) ||
            empty($service['privat_konvert_url']) || empty($service['privat_konvert_payee']) ||
            empty($service['privat_konvert_details'])) { return ''; }
        $url = esc_url($service['privat_konvert_url']);
        if (!$url) { return ''; }
        $is_en = strpos(determine_locale(), 'uk') !== 0;
        $label = $is_en ? 'Continue to payment' : 'Перейти до оплати';
        $notice = $is_en
            ? 'Access is not activated automatically. Payment must be verified first.'
            : 'Доступ не активується автоматично. Спочатку потрібно підтвердити оплату.';
        return '<div class="uapp-konvert-form"><p><strong>' . esc_html($service['privat_konvert_payee']) . '</strong></p><p>' .
            nl2br(esc_html($service['privat_konvert_details'])) . '</p><a class="button" href="' . $url .
            '" target="_blank" rel="noopener noreferrer">' . esc_html($label) . '</a><p class="description">' .
            esc_html($notice) . '</p></div>';
    }
}
