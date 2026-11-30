<?php
if (!defined('ABSPATH')) { exit; }

final class UAPP_Core {
    const META_TABLE = 'uapm_pro_meta';
    const OPTION = 'uapp_settings';

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'menu'), 99);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('admin_post_uapp_save_project', array(__CLASS__, 'save_project'));
        add_action('admin_post_uapp_save_task', array(__CLASS__, 'save_task'));
        add_action('admin_post_uapp_save_settings', array(__CLASS__, 'save_settings'));
        add_action('admin_post_uapp_save_service_payment', array(__CLASS__, 'save_service_payment'));
        add_action('admin_post_uapp_generate_material', array(__CLASS__, 'generate_material'));
        add_action('admin_post_uapp_create_seo_post', array(__CLASS__, 'create_seo_post'));
        add_action('admin_post_uapp_konvert_activate', array(__CLASS__, 'konvert_activate'));
        add_action('admin_post_nopriv_uapp_konvert_activate', array(__CLASS__, 'konvert_activate'));
        add_shortcode('ua_project_pro_buy', array(__CLASS__, 'buy_shortcode'));
        add_action('rest_api_init', array(__CLASS__, 'register_domain_route'));
        add_filter('update_plugins_uaserver.pp.ua', array(__CLASS__, 'update_check'), 10, 4);
        add_filter('plugins_api', array(__CLASS__, 'plugin_info'), 20, 3);
        add_filter('plugin_action_links_' . UAPP_BASENAME, array(__CLASS__, 'action_links'));
        add_filter('upb_user_is_premium', array(__CLASS__, 'domain_premium_check'), 10, 3);
        add_action('admin_notices', array(__CLASS__, 'dependency_notice'));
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

    public static function assets() { wp_enqueue_style('uapp-admin', UAPP_URL . 'assets/css/admin.css', array(), UAPPRO_VERSION); }

    public static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=ua-project-manager-pro')) . '">Керування PRO</a>');
        return $links;
    }

    public static function dependency_notice() {
        if (!current_user_can('manage_options') || class_exists('UAPM_Projects')) { return; }
        echo '<div class="notice notice-warning"><p><strong>UA Project Manager PRO:</strong> базовий UA Project Manager не активний. PRO може зчитувати наявні таблиці, але створення/синхронізація проєктів і Pay Box потребують базового плагіна.</p></div>';
    }

    public static function menu() {
        // A separate top-level menu avoids the base manager's accordion/reordering
        // logic hiding the PRO entry inside a collapsed submenu group.
        $capability = current_user_can('uapm_manage_projects') ? 'uapm_manage_projects' : 'manage_options';
        add_menu_page(
            'UA Project Manager PRO',
            'UA Project Manager PRO',
            $capability,
            'ua-project-manager-pro',
            array(__CLASS__, 'page'),
            'dashicons-portfolio',
            4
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
        echo '<div class="wrap"><h1>UA Project Manager PRO <small>v' . esc_html(UAPPRO_VERSION) . '</small></h1>';
        echo '<nav class="nav-tab-wrapper">';
        $tabs = array('projects'=>'Проєкти','tasks'=>'Задачі','reports'=>'Звіти','materials'=>'Матеріали та SEO','payments'=>'Оплати','settings'=>'Налаштування');
        foreach ($tabs as $key=>$label) {
            echo '<a class="nav-tab ' . ($tab===$key?'nav-tab-active':'') . '" href="' . esc_url(admin_url('admin.php?page=ua-project-manager-pro&tab='.$key)) . '">' . esc_html($label) . '</a>';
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
            echo '<p><a href="' . esc_url(admin_url('admin.php?page=ua-project-manager-pro&tab=projects')) . '">← Усі проєкти</a></p>';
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
            echo '<p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=ua-project-manager-pro&tab=materials&project='.$project_id)) . '">Матеріали та SEO цього проєкту</a></p>';
            self::project_form($p);
            return;
        }
        echo '<p>Спільний список проєктів базового UA Project Manager. Нові записи зберігаються в загальній таблиці, PRO-дані — окремо.</p>';
        echo '<p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=ua-project-manager-pro&tab=projects&new=1')) . '">Створити проєкт</a></p>';
        if (isset($_GET['new'])) { self::project_form(null); }
        $projects = self::projects();
        if (!$projects) { echo '<p>Проєктів не знайдено. Переконайтеся, що базовий UA Project Manager встановлений і активний.</p>'; return; }
        echo '<table class="widefat striped"><thead><tr><th>Проєкт</th><th>Версія GitHub</th><th>Сайт</th><th>Статус</th></tr></thead><tbody>';
        foreach ($projects as $p) {
            echo '<tr><td><a href="' . esc_url(admin_url('admin.php?page=ua-project-manager-pro&tab=projects&project='.$p->id)) . '"><strong>' . esc_html($p->name) . '</strong></a></td><td>' . esc_html(self::github_version($p->github_repository)) . '</td><td>' . ($p->website_url ? '<a href="' . esc_url($p->website_url) . '" target="_blank" rel="noopener">Відкрити</a>' : '—') . '</td><td>' . esc_html($p->status) . '</td></tr>';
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
        wp_safe_redirect(admin_url('admin.php?page=ua-project-manager-pro&tab=projects&project='.$project_id.'&saved=1')); exit;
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
            if ($task) { echo '<p><a href="' . esc_url(admin_url('admin.php?page=ua-project-manager-pro&tab=tasks')) . '">← До списку задач</a></p><h2>' . esc_html($task->title) . '</h2><p><strong>Створено:</strong> ' . esc_html(mysql2date('d.m.Y H:i', $task->created_at)) . '</p><p><strong>Завершити до:</strong> ' . esc_html($task->due_date ? mysql2date('d.m.Y', $task->due_date) : '—') . '</p><p><strong>Статус:</strong> ' . esc_html($task->status) . '</p><div class="postbox"><div class="inside">' . wp_kses_post(wpautop($task->description)) . '</div></div>'; } else { echo '<p>Задачу не знайдено.</p>'; } return;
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
                    echo '<tr><td>' . esc_html(mysql2date('d.m.Y', $task->created_at)) . '</td><td><a href="' . esc_url(admin_url('admin.php?page=ua-project-manager-pro&tab=tasks&task='.$task->id)) . '"><strong>' . esc_html($task->title) . '</strong></a></td><td>' . esc_html($task->due_date ? mysql2date('d.m.Y', $task->due_date) : '—') . '</td><td>' . esc_html($task->status) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
            echo '</details>';
        }
    }

    public static function save_task() {
        self::guard(); check_admin_referer('uapp_save_task');
        global $wpdb;
        if (!self::table_exists('uapm_tasks')) { wp_die('Таблиця задач недоступна.'); }
        $project_id = absint($_POST['project_id'] ?? 0);
        $title = sanitize_text_field(wp_unslash($_POST['title'] ?? ''));
        if (!$title || !self::project($project_id)) { wp_die('Вкажіть назву задачі та коректний проєкт.'); }
        $due = sanitize_text_field(wp_unslash($_POST['due_date'] ?? ''));
        $due = $due ? $due . ' 23:59:59' : null;
        $ok = $wpdb->insert(self::table('uapm_tasks'), array(
            'project_id'=>$project_id,'title'=>$title,'description'=>wp_kses_post(wp_unslash($_POST['description']??'')),'status'=>'pending','priority'=>'normal',
            'assigned_user_id'=>0,'created_by'=>get_current_user_id(),'due_date'=>$due,
            'created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')
        ), array('%d','%s','%s','%s','%s','%d','%d','%s','%s','%s'));
        if (!$ok) { wp_die('Не вдалося створити задачу: ' . esc_html($wpdb->last_error)); }
        wp_safe_redirect(admin_url('admin.php?page=ua-project-manager-pro&tab=tasks&created=1')); exit;
    }

    private static function page_reports() {
        $projects = self::projects();
        echo '<h2>Звіти по проєктах</h2><table class="widefat striped"><thead><tr><th>Проєкт</th><th>Версія GitHub</th><th>Freemius</th><th>Privat Konvert</th><th>Сторінка сайта</th><th>WordPress.org</th><th>Email шаблон</th><th>Розсилка сайтів</th><th>Email-розсилка</th></tr></thead><tbody>';
        foreach ($projects as $p) {
            $service = self::paybox_service_for_project($p);
            $fs = $service && !empty($service['freemius_product_id']) && !empty($service['freemius_plan_id']) && !empty($service['freemius_secret_key']) ? 'ТАК' : 'Налаштувати';
            $konvert = $service && !empty($service['privat_konvert_enabled']) && !empty($service['privat_konvert_url']) && !empty($service['privat_konvert_payee']) && !empty($service['privat_konvert_details']) ? 'ТАК' : 'НІ';
            echo '<tr><td>' . esc_html($p->name) . '</td><td>' . esc_html(self::github_version($p->github_repository)) . '</td><td>' . ($fs==='ТАК'?'ТАК':'<a href="'.esc_url(admin_url('admin.php?page=ua-project-manager-pro&tab=payments')).'">Налаштувати в Pay Box</a>') . '</td><td>' . esc_html($konvert) . '</td><td>' . ($p->website_url?'ТАК':'НІ') . '</td><td>' . (self::meta($p->id,'wporg_url')?'<a href="'.esc_url(self::meta($p->id,'wporg_url')).'" target="_blank" rel="noopener">ТАК</a>':'НІ') . '</td><td>' . (self::meta($p->id,'email_template_id')?'ТАК':'НІ') . '</td><td>' . (self::meta($p->id,'mailing_attached')?'ТАК':'НІ') . '</td><td>' . (self::meta($p->id,'mailing_email_attached')?'ТАК':'НІ') . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function page_materials($project_id) {
        $projects = self::projects();
        echo '<h2>Матеріали та SEO</h2><form method="get"><input type="hidden" name="page" value="ua-project-manager-pro"><input type="hidden" name="tab" value="materials"><select name="project">';
        foreach ($projects as $p) { echo '<option value="' . esc_attr($p->id) . '" ' . selected($project_id,$p->id,false) . '>' . esc_html($p->name) . '</option>'; }
        echo '</select> <button class="button">Відкрити</button></form>';
        if (!$project_id || !self::project($project_id)) { return; }
        $materials = self::meta($project_id,'materials',array());
        if (!is_array($materials)) { $materials=array(); }
        foreach ($materials as $key=>$item) {
            echo '<h3>' . esc_html($item['title'] ?? $key) . '</h3>';
            if (!empty($item['url']) && is_array($item['url'])) { foreach ($item['url'] as $n=>$asset_url) { $label = (strpos($asset_url,'.zip')!==false) ? 'Завантажити весь набір ZIP' : 'Зображення ' . ($n+1) . ' — відкрити'; echo '<p><a class="button" href="' . esc_url($asset_url) . '" target="_blank" rel="noopener">' . esc_html($label) . '</a></p>'; } } elseif (!empty($item['url'])) { echo '<p><a class="button" href="' . esc_url($item['url']) . '" target="_blank" rel="noopener">Завантажити / відкрити</a></p>'; }
            elseif (!empty($item['content'])) { echo '<textarea class="large-text" rows="8" readonly>' . esc_textarea($item['content']) . '</textarea><button class="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)">Копіювати</button>'; }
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
            echo '<p><label>Коментар до платежу <select name="privat_konvert_comment"><option value="email" '.selected(($s['privat_konvert_comment']??'email'),'email',false).'>Email</option><option value="domain" '.selected(($s['privat_konvert_comment']??'email'),'domain',false).'>Домен</option></select></label> ';
            echo '<label>Ідентифікація <select name="privat_konvert_identity"><option value="email" '.selected(($s['privat_konvert_identity']??'email'),'email',false).'>Email</option><option value="domain" '.selected(($s['privat_konvert_identity']??'email'),'domain',false).'>Домен</option></select></label></p>';
            echo '<p><label>Термін <select name="privat_konvert_term"><option value="9999" '.selected((int)($s['privat_konvert_term']??9999),9999,false).'>Безстроково</option><option value="30" '.selected((int)($s['privat_konvert_term']??9999),30,false).'>1 місяць</option><option value="365" '.selected((int)($s['privat_konvert_term']??9999),365,false).'>1 рік</option></select></label> ';
            echo '<label><input type="checkbox" name="privat_konvert_block_russian" value="1" '.checked(!empty($s['privat_konvert_block_russian']),true,false).'> Блокувати російський / кримський вибір</label></p>';
            submit_button('Зберегти параметри послуги','secondary');
            echo '</form></details></td></tr>';
        }
        echo '</tbody></table><p>Налаштування Privat Konvert зберігаються в додаткових полях тієї самої послуги; якщо реквізити не заповнені, цей спосіб оплати не показується.</p>';
    }

    private static function page_settings() {
        echo '<h2>Налаштування PRO</h2>';
        echo '<p>Матеріали автоматично створюються українською мовою. Для тестового етапу не потрібен платний AI API або API-ключ.</p>';
        echo '<p>Інтерфейс адмінки використовує українську для української локалі WordPress та англійські підписи для інших локалей.</p>';
        echo '<p>Privat Konvert налаштовується окремо для кожної послуги: відкрийте вкладку «Оплати» та заповніть URL, отримувача й реквізити. Порожні поля вимикають цей метод.</p>';
        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=ua-project-manager-pro&tab=payments')) . '">Перейти до налаштувань оплат</a></p>';
        echo '<h3>Інтеграції SEO</h3>';
        echo '<p>Rank Math SEO: PRO заповнює SEO title, description та focus keyword у створюваній чернетці, якщо Rank Math встановлено.</p>';
        echo '<p>Site Kit by Google: <a href="' . esc_url(admin_url('admin.php?page=googlesitekit')) . '">відкрити Site Kit</a> для підключення Analytics і Search Console.</p>';
    }

    public static function save_settings() {
        self::guard(); check_admin_referer('uapp_save_settings');
        update_option(self::OPTION,array('language'=>'uk'),false);
        wp_safe_redirect(admin_url('admin.php?page=ua-project-manager-pro&tab=settings&saved=1')); exit;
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
        $base=trim(wp_strip_all_tags($p->description.' '.$readme));
        $base=preg_replace('/\\s+/u',' ',$base);
        if(strlen($base)>5000){$base=substr($base,0,5000);}
        $name=$p->name;
        $materials=self::meta($id,'materials',array()); if(!is_array($materials)){$materials=array();}
        $site="{$name} — інструмент для ефективної роботи у WordPress. ".($base?:'Рішення для автоматизації робочих процесів, спрощення керування та підвищення продуктивності.')."\n\nОсновні можливості та переваги:\n• Зрозумілий робочий процес і централізоване керування.\n• Економія часу на повторюваних операціях.\n• Гнучке налаштування під потреби сайту.\n• Інтеграція в екосистему WordPress.";
        if($type==='description'||$type==='site'){
            $materials[$type]=array('title'=>$type==='site'?'Повний опис для сайта':'Опис плагіна','content'=>$site);
        } elseif($type==='facebook') {
            $materials[$type]=array('title'=>'Публікація для Facebook','content'=>"🚀 {$name}\n\n".substr($site,0,650)."\n\nДізнайтеся більше: ".($p->website_url?:'посилання на сторінку продукту'));
        } elseif($type==='email') {
            $subject = 'Ознайомтеся з ' . $name;
            $body = "Вітаємо!\n\nПредставляємо {$name}.\n\n{$site}\n\nДетальніше: " . ($p->website_url ?: 'перейдіть на сторінку проєкту') . "\n\nЗ повагою, команда UAServer";
            $materials[$type]=array('title'=>'Email-розсилка','content'=>"Тема: {$subject}\n\n{$body}");
            $templates = get_option('uapm_email_templates', array());
            if (!is_array($templates)) { $templates=array(); }
            $template_key = 'project_' . sanitize_key($p->slug);
            $templates[$template_key] = array('subject'=>$subject,'body'=>$body);
            update_option('uapm_email_templates',$templates,false);
            self::save_meta($id,'email_template_id',$template_key);
            self::save_meta($id,'mailing_email_attached',1);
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
        wp_safe_redirect(admin_url('admin.php?page=ua-project-manager-pro&tab=materials&project='.$id.'&generated=1')); exit;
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
        $service['privat_konvert_identity']=($_POST['privat_konvert_identity']??'email')==='domain'?'domain':'email';
        $service['privat_konvert_comment']=$service['privat_konvert_identity'];
        $term=(int)($_POST['privat_konvert_term']??9999); $service['privat_konvert_term']=in_array($term,array(30,365,9999),true)?$term:9999;
        $service['privat_konvert_block_russian']=empty($_POST['privat_konvert_block_russian'])?0:1;
        \UAPM\PayBox\UPB_Services::save($id,$service);
        wp_safe_redirect(admin_url('admin.php?page=ua-project-manager-pro&tab=payments&saved=1')); exit;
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
        $atts=shortcode_atts(array('id'=>0),$atts,'ua_project_pro_buy');
        $service_id=absint($atts['id']); $s=self::settings();
        wp_enqueue_style('uapp-konvert', UAPP_URL . 'assets/css/admin.css', array(), UAPPRO_VERSION);
        $is_en = strpos(determine_locale(), 'uk') !== 0;
        $service = class_exists('UAPM\\PayBox\\UPB_Services') ? \UAPM\PayBox\UPB_Services::get($service_id) : null;
        if(!$service || empty($service['enabled']) || empty($service['privat_konvert_enabled']) || empty($service['privat_konvert_url']) || empty($service['privat_konvert_payee']) || empty($service['privat_konvert_details'])){return '';}
        $s = array('konvert_payee'=>$service['privat_konvert_payee'],'konvert_details'=>$service['privat_konvert_details'],'konvert_comment'=>$service['privat_konvert_comment']??'email','konvert_identity'=>$service['privat_konvert_identity']??'email','konvert_term'=>(int)($service['privat_konvert_term']??9999),'konvert_block_russian'=>!empty($service['privat_konvert_block_russian']));
        ob_start(); ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="uapp-konvert-form">
            <?php wp_nonce_field('uapp_konvert_'.$service_id); ?>
            <input type="hidden" name="action" value="uapp_konvert_activate"><input type="hidden" name="service_id" value="<?php echo esc_attr($service_id); ?>">
            <h3><?php echo $is_en ? 'Privat Konvert payment' : 'Оплата Privat Konvert'; ?></h3><p><?php echo $is_en ? 'Payee:' : 'Отримувач:'; ?> <strong><?php echo esc_html($s['konvert_payee']); ?></strong></p><p><?php echo nl2br(esc_html($s['konvert_details'])); ?></p>
            <p><?php echo $is_en ? 'When paying, include your ' : 'Під час оплати вкажіть у коментарі до переказу ваш '; ?><?php echo esc_html($s['konvert_comment']); ?><?php echo $is_en ? ' in the payment comment.' : ' у коментарі до платежу.'; ?></p>
            <label><?php echo $is_en ? 'Email or domain' : 'Email або домен'; ?> <input required name="identity" type="text"></label>
            <label><?php echo $is_en ? 'Whose Crimea?' : 'Чий Крим?'; ?> <select required name="position"><option value="ukrainian"><?php echo $is_en ? 'Ukrainian' : 'Український'; ?></option><option value="russian"><?php echo $is_en ? 'Russian' : 'Російський'; ?></option><option value="crimean"><?php echo $is_en ? 'Crimean' : 'Кримський'; ?></option></select></label>
            <button type="submit"><?php echo $is_en ? 'Continue to payment' : 'Перейти до оплати'; ?></button>
        </form>
        <?php return ob_get_clean();
    }

    public static function konvert_activate() {
        $service_id=absint($_POST['service_id']??0); check_admin_referer('uapp_konvert_'.$service_id);
        $s=self::settings();
        $service = class_exists('UAPM\\PayBox\\UPB_Services') ? \UAPM\PayBox\UPB_Services::get($service_id) : null;
        if(!$service || empty($service['enabled']) || empty($service['privat_konvert_enabled']) || empty($service['privat_konvert_url']) || empty($service['privat_konvert_payee']) || empty($service['privat_konvert_details'])){wp_die('Privat Konvert не налаштований для цієї послуги.');}
        $s = array('konvert_comment'=>$service['privat_konvert_comment']??'email','konvert_identity'=>$service['privat_konvert_identity']??'email','konvert_term'=>(int)($service['privat_konvert_term']??9999),'konvert_block_russian'=>!empty($service['privat_konvert_block_russian']));
        $position=sanitize_key($_POST['position']??'');
        if($s['konvert_block_russian']&&in_array($position,array('russian','crimean'),true)){wp_die('<h1 style="color:#b00">...за русскім кораблем!</h1><p>Оплата недоступна.</p>');}
        $identity=sanitize_text_field(wp_unslash($_POST['identity']??''));
        if($s['konvert_identity']==='email'&&!is_email($identity)){wp_die('Вкажіть коректний email.');}
        if($s['konvert_identity']==='domain'&&!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,}$/i',$identity)){wp_die('Вкажіть коректний домен.');}
        if(!class_exists('UAPM\\PayBox\\UPB_Services')){wp_die('Pay Box не активний.');}
        $services=\UAPM\PayBox\UPB_Services::all(); $service=\UAPM\PayBox\UPB_Services::get($service_id);
        if(!$service||empty($service['enabled'])){wp_die('Послугу Pay Box не знайдено або вимкнено.');}
        global $wpdb; $table=$wpdb->prefix.'upb_licenses';
        $found=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)));
        if($found!==$table){wp_die('Таблиця ліцензій Pay Box відсутня.');}
        $term=(int)$s['konvert_term']; $expires=$term===9999?0:time()+$term*DAY_IN_SECONDS;
        $email=is_email($identity)?sanitize_email($identity):'domain:'.strtolower($identity);
        $license_id='PK-'.strtoupper(wp_generate_password(18,false,false));
        $insert=$wpdb->insert($table,array('service_id'=>$service_id,'license_id'=>$license_id,'license_hash'=>'','email'=>$email,'status'=>'active','expires'=>$expires,'environment'=>'production','payment_amount'=>0,'payment_currency'=>'UAH','created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')));
        if(!$insert){wp_die('Не вдалося створити запис активації.');}
        $redirect=add_query_arg(array('uapp_konvert'=>'ready','license'=>rawurlencode($license_id)),home_url('/'));
        wp_safe_redirect($redirect); exit;
    }

    public static function update_check($update,$plugin_data,$plugin_file,$locales) {
        if($plugin_file !== UAPP_BASENAME){return $update;}
        $release=self::latest_pro_release(); if(!$release){return $update;}
        $version=ltrim($release['tag_name'],'vV');
        $version=preg_replace('/^pro-/','',$version);
        if(!version_compare($version,$plugin_data['Version']??'0','>')){return $update;}
        $package='';
        foreach((array)($release['assets']??array()) as $asset){if(($asset['name']??'')==='ua-project-pro.zip'){$package=$asset['browser_download_url'];break;}}
        if(!$package){return $update;}
        return (object)array('id'=>'https://github.com/'.UAPP_REPOSITORY,'slug'=>'ua-project-pro','plugin'=>$plugin_file,'new_version'=>$version,'url'=>$release['html_url'],'package'=>$package,'tested'=>'','requires'=>'6.0','requires_php'=>'7.4');
    }

    public static function plugin_info($result,$action,$args) {
        if($action!=='plugin_information'||empty($args->slug)||$args->slug!=='ua-project-pro'){return $result;}
        $r=self::latest_pro_release(); if(!$r){return $result;}
        $v=preg_replace('/^pro-/','',ltrim($r['tag_name'],'vV'));
        $url=''; foreach((array)($r['assets']??array()) as $a){if(($a['name']??'')==='ua-project-pro.zip'){$url=$a['browser_download_url'];}}
        if(!$url){return $result;}
        return (object)array('name'=>'UA Project Manager PRO','slug'=>'ua-project-pro','version'=>$v,'author'=>'UAServer','homepage'=>'https://github.com/'.UAPP_REPOSITORY,'download_link'=>$url,'requires'=>'6.0','requires_php'=>'7.4','sections'=>array('description'=>'Розширений менеджер проєктів UAServer.','changelog'=>wp_kses_post($r['body']??'')));
    }

    private static function latest_pro_release() {
        $cached = get_transient('uapp_latest_pro_release');
        if ($cached !== false) {
            return $cached;
        }

        // Prefer GitHub API; fall back to the public Atom feed on shared-hosting API rate limits.
        $api = wp_remote_get(
            'https://api.github.com/repos/' . UAPP_REPOSITORY . '/releases',
            array('timeout' => 12, 'headers' => array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'UA-Project-Manager-PRO'))
        );

        if (!is_wp_error($api) && wp_remote_retrieve_response_code($api) === 200) {
            $list = json_decode(wp_remote_retrieve_body($api), true);
            if (is_array($list)) {
                foreach ($list as $release) {
                    $tag = isset($release['tag_name']) ? $release['tag_name'] : '';
                    if (strpos($tag, 'pro-v') === 0 && !empty($release['assets'])) {
                        set_transient('uapp_latest_pro_release', $release, 5 * MINUTE_IN_SECONDS);
                        return $release;
                    }
                }
            }
        }

        $feed = wp_remote_get(
            'https://github.com/' . UAPP_REPOSITORY . '/releases.atom',
            array('timeout' => 12, 'headers' => array('User-Agent' => 'UA-Project-Manager-PRO'))
        );
        if (is_wp_error($feed) || wp_remote_retrieve_response_code($feed) !== 200) {
            return false;
        }

        $xml = @simplexml_load_string(wp_remote_retrieve_body($feed));
        if (!$xml || empty($xml->entry)) {
            return false;
        }

        foreach ($xml->entry as $entry) {
            $title = (string) $entry->title;
            if (!preg_match('/(pro-v[0-9]+(?:\.[0-9]+){1,3})/i', $title, $matches)) {
                continue;
            }
            $tag = $matches[1];
            $release = array(
                'tag_name' => $tag,
                'html_url' => 'https://github.com/' . UAPP_REPOSITORY . '/releases/tag/' . rawurlencode($tag),
                'body' => 'UA Project Manager PRO ' . preg_replace('/^pro-v/i', '', $tag),
                'assets' => array(array(
                    'name' => 'ua-project-pro.zip',
                    'browser_download_url' => 'https://github.com/' . UAPP_REPOSITORY . '/releases/download/' . rawurlencode($tag) . '/ua-project-pro.zip',
                )),
            );
            set_transient('uapp_latest_pro_release', $release, 5 * MINUTE_IN_SECONDS);
            return $release;
        }
        return false;
    }
}
