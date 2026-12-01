<?php
if (!defined('ABSPATH')) {
    exit;
}

class UAPM_Tasks {

    const TABLE = 'uapm_tasks';

    public static function init() {
        if (defined('UAPM_DB_VERSION') && get_option('uapm_modules_schema_ver') !== UAPM_DB_VERSION) {
            self::install_schema();
        }
        add_action('admin_menu', array(__CLASS__, 'register_menu'), 100);
        add_action('admin_post_uapm_save_task', array(__CLASS__, 'handle_save'));
        add_action('admin_post_uapm_update_task', array(__CLASS__, 'handle_update'));
        add_action('admin_post_uapm_delete_task', array(__CLASS__, 'handle_delete'));
    }

    public static function install_schema() {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            project_id bigint(20) unsigned NOT NULL DEFAULT 0,
            title varchar(255) NOT NULL,
            description longtext NULL,
            status varchar(30) NOT NULL DEFAULT 'pending',
            priority varchar(20) NOT NULL DEFAULT 'normal',
            assigned_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            executor varchar(100) NOT NULL DEFAULT '',
            notes longtext NULL,
            task_uuid char(36) NOT NULL DEFAULT '',
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            device_id varchar(64) NOT NULL DEFAULT '',
            due_date datetime NULL,
            completed_at datetime NULL,
            deleted_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY project_id (project_id),
            KEY status (status),
            KEY priority (priority),
            KEY assigned_user_id (assigned_user_id),
            KEY due_date (due_date),
            KEY task_uuid (task_uuid),
            KEY deleted_at (deleted_at)
        ) {$charset};";

        dbDelta($sql);
    }

    public static function create($data) {
        global $wpdb;

        if (!is_array($data)) {
            return new WP_Error('uapm_task_invalid', 'Некоректні дані завдання.');
        }

        $title = isset($data['title'])
            ? sanitize_text_field($data['title'])
            : '';

        if ($title === '') {
            return new WP_Error('uapm_task_title', 'Вкажіть назву завдання.');
        }

        $project_id = isset($data['project_id']) ? absint($data['project_id']) : 0;

        if ($project_id && class_exists('UAPM_Projects') &&
            !UAPM_Projects::get($project_id)) {
            return new WP_Error('uapm_task_project', 'Проєкт не знайдено.');
        }

        $assigned_user_id = isset($data['assigned_user_id'])
            ? absint($data['assigned_user_id'])
            : 0;

        if ($assigned_user_id && !get_userdata($assigned_user_id)) {
            return new WP_Error('uapm_task_user', 'Користувача не знайдено.');
        }

        $due_date = self::sanitize_due_date(
            isset($data['due_date']) ? $data['due_date'] : ''
        );

        if (is_wp_error($due_date)) {
            return $due_date;
        }

        $now = current_time('mysql');

        $result = $wpdb->insert(
            $wpdb->prefix . self::TABLE,
            array(
                'project_id' => $project_id,
                'title' => $title,
                'description' => isset($data['description'])
                    ? wp_kses_post($data['description'])
                    : '',
                'status' => 'pending',
                'priority' => self::sanitize_priority(
                    isset($data['priority']) ? $data['priority'] : 'normal'
                ),
                'assigned_user_id' => $assigned_user_id,
                'created_by' => get_current_user_id(),
                'due_date' => $due_date,
                'completed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ),
            array('%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s')
        );

        if (!$result) {
            return new WP_Error('uapm_task_create', 'Не вдалося створити завдання.');
        }

        $task_id = (int) $wpdb->insert_id;

        // Extended fields are added safely by UAPM_Task_Sync without replacing existing task records.
        $wpdb->update(
            $wpdb->prefix . self::TABLE,
            array(
                'executor' => sanitize_text_field(isset($data['executor']) ? $data['executor'] : ''),
                'notes' => sanitize_textarea_field(isset($data['notes']) ? $data['notes'] : ''),
                'task_uuid' => wp_generate_uuid4(),
                'revision' => 1,
            ),
            array('id' => $task_id),
            array('%s', '%s', '%s', '%d'),
            array('%d')
        );

        do_action('uapm_task_created', $task_id, $data);

        return $task_id;
    }

    public static function get($task_id) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}" . self::TABLE . " WHERE id = %d",
                absint($task_id)
            )
        );
    }

    public static function update_status($task_id, $status) {
        global $wpdb;

        $task = self::get($task_id);

        if (!$task) {
            return new WP_Error('uapm_task_missing', 'Завдання не знайдено.');
        }

        $allowed = array('pending', 'in_progress', 'completed', 'cancelled');

        if (!in_array($status, $allowed, true)) {
            return new WP_Error('uapm_task_status', 'Невідомий статус завдання.');
        }

        $completed_at = $status === 'completed'
            ? current_time('mysql')
            : null;

        $result = $wpdb->update(
            $wpdb->prefix . self::TABLE,
            array(
                'status' => $status,
                'completed_at' => $completed_at,
                'updated_at' => current_time('mysql'),
                'revision' => isset($task->revision) ? ((int) $task->revision + 1) : 1,
            ),
            array('id' => absint($task_id)),
            array('%s', '%s', '%s', '%d'),
            array('%d')
        );

        if ($result === false) {
            return new WP_Error('uapm_task_update', 'Не вдалося оновити завдання.');
        }

        do_action('uapm_task_status_changed', absint($task_id), $status, $task->status);

        return true;
    }

    public static function get_all($args = array()) {
        global $wpdb;

        $defaults = array(
            'project_id' => 0,
            'status' => '',
            'assigned_user_id' => 0,
            'search' => '',
            'limit' => 50,
            'offset' => 0,
        );

        $args = wp_parse_args($args, $defaults);

        $where = array('1=1');
        $params = array();
        $table = $wpdb->prefix . self::TABLE;
        $where[] = 'deleted_at IS NULL';

        if (!current_user_can('uapm_manage_projects')) {
            $where[] = '(created_by = %d OR assigned_user_id = %d)';
            $user_id = get_current_user_id();
            $params[] = $user_id;
            $params[] = $user_id;
        }

        if (!empty($args['project_id'])) {
            $where[] = 'project_id = %d';
            $params[] = absint($args['project_id']);
        }

        if (!empty($args['status'])) {
            $where[] = 'status = %s';
            $params[] = sanitize_key($args['status']);
        }

        if (!empty($args['assigned_user_id'])) {
            $where[] = 'assigned_user_id = %d';
            $params[] = absint($args['assigned_user_id']);
        }

        if (!empty($args['search'])) {
            $where[] = '(title LIKE %s OR description LIKE %s)';
            $like = '%' . $wpdb->esc_like(sanitize_text_field($args['search'])) . '%';
            $params[] = $like;
            $params[] = $like;
        }

        $limit = max(1, min(500, absint($args['limit'])));
        $offset = absint($args['offset']);

        $params[] = $limit;
        $params[] = $offset;

        $sql = "SELECT * FROM {$table}
                WHERE " . implode(' AND ', $where) . "
                ORDER BY
                    FIELD(status, 'pending', 'in_progress', 'cancelled', 'completed'),
                    FIELD(priority, 'urgent', 'high', 'normal', 'low'),
                    due_date ASC,
                    id DESC
                LIMIT %d OFFSET %d";

        return $wpdb->get_results($wpdb->prepare($sql, $params));
    }

    public static function count($status = '') {
        global $wpdb;

        $table = $wpdb->prefix . self::TABLE;
        $where = array('deleted_at IS NULL');
        $params = array();

        if (!current_user_can('uapm_manage_projects')) {
            $user_id = get_current_user_id();
            $where[] = '(created_by = %d OR assigned_user_id = %d)';
            $params[] = $user_id;
            $params[] = $user_id;
        }

        if ($status !== '') {
            $where[] = 'status = %s';
            $params[] = sanitize_key($status);
        }

        $sql = "SELECT COUNT(*) FROM {$table} WHERE " . implode(' AND ', $where);
        return $params
            ? (int) $wpdb->get_var($wpdb->prepare($sql, $params))
            : (int) $wpdb->get_var($sql);
    }

    private static function sanitize_priority($priority) {
        $allowed = array('low', 'normal', 'high', 'urgent');

        return in_array($priority, $allowed, true)
            ? $priority
            : 'normal';
    }

    private static function sanitize_due_date($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        foreach (array('Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d') as $fmt) {
            $date = DateTime::createFromFormat($fmt, $value);
            if ($date && $date->format($fmt) === $value) {
                return $fmt === 'Y-m-d' ? $date->format('Y-m-d 23:59:59') : $date->format('Y-m-d H:i:s');
            }
        }
        return new WP_Error('uapm_task_date', 'Некоректна дата виконання.');
    }

    public static function register_menu() {
        $title = function_exists('uapm_t') ? uapm_t('Завдання', 'Tasks') : 'Завдання';
        add_submenu_page(
            'uapm',
            $title,
            $title,
            'uapm_manage_projects',
            'uapm-tasks',
            array(__CLASS__, 'render_page')
        );
    }

    public static function render_page() {
        if (!current_user_can('uapm_manage_projects')) {
            wp_die('Недостатньо прав.');
        }

        $t = function ($uk, $en) {
            return function_exists('uapm_t') ? uapm_t($uk, $en) : $uk;
        };

        $projects = class_exists('UAPM_Projects') ? (array) UAPM_Projects::get_all(array('limit' => 500, 'orderby' => 'name', 'order' => 'ASC')) : array();
        usort($projects, function ($a, $b) {
            return strcasecmp((string) ($a->name ?? ''), (string) ($b->name ?? ''));
        });

        $project_map = array();
        foreach ($projects as $p) {
            $project_map[(int) $p->id] = $p->name;
        }

        $all_tasks = (array) self::get_all(array('limit' => 500));
        $tasks_by_project = array();
        foreach ($all_tasks as $task) {
            $pid = (int) ($task->project_id ?? 0);
            if (!isset($tasks_by_project[$pid])) {
                $tasks_by_project[$pid] = array();
            }
            $tasks_by_project[$pid][] = $task;
        }

        $active_project_id = isset($_GET['project_id']) ? absint($_GET['project_id']) : 0;
        $filter_project = isset($_GET['filter_project']) ? absint($_GET['filter_project']) : 0;
        $users = get_users(array('fields' => array('ID', 'display_name')));

        echo '<div class="wrap uapm-tasks-wrap">';
        if (class_exists('UAPM_Admin')) {
            UAPM_Admin::render_breadcrumb($t('Задачі', 'Tasks'), $t('Завдання проєктів', 'Project Tasks'));
        }
        echo '<h1>' . esc_html($t('Завдання проєктів', 'Project Tasks')) . '</h1>';

        if (isset($_GET['saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($t('Завдання створено та додано до списку.', 'Task created and added to the list.')) . '</p></div>';
        }
        if (isset($_GET['updated'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($t('Статус завдання оновлено.', 'Task status updated.')) . '</p></div>';
        }
        if (isset($_GET['deleted'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($t('Завдання видалено.', 'Task deleted.')) . '</p></div>';
        }

        echo '<style>
        .uapm-faq-tabs{margin:16px 0 24px;display:flex;flex-direction:column;gap:8px;max-width:1100px}
        .uapm-faq-item{background:#fff;border:1px solid #dcdcde;border-radius:8px;overflow:hidden}
        .uapm-faq-btn{width:100%;display:flex;align-items:center;justify-content:space-between;padding:12px 16px;background:#f8fafc;border:0;cursor:pointer;text-align:left;font-size:14px;font-weight:600;color:#1d2327;transition:background .15s}
        .uapm-faq-btn:hover,.uapm-faq-btn[aria-expanded="true"]{background:#eef6ff;color:#135e96}
        .uapm-faq-meta{display:flex;align-items:center;gap:10px;font-size:12px;font-weight:500;color:#50575e}
        .uapm-faq-panel{display:none;padding:16px 18px;border-top:1px solid #e2e8f0;background:#fff}
        .uapm-faq-panel.is-open{display:block}
        .uapm-task-title-btn{background:none;border:0;padding:0;color:#135e96;font-weight:600;cursor:pointer;text-align:left;font-size:13px;text-decoration:underline}
        .uapm-task-detail{display:none;margin-top:8px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;white-space:normal}
        .uapm-task-detail.is-open{display:block}
        .uapm-badge{display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600}
        .uapm-badge-done{background:#dcfce7;color:#166534}
        .uapm-badge-pending{background:#fef3c7;color:#92400e}
        .uapm-badge-progress{background:#dbeafe;color:#1e40af}
        .uapm-badge-cancelled{background:#f1f5f9;color:#475569}
        </style>';

        echo '<p class="description">' . esc_html($t('Натисніть на потрібний проєкт, щоб розгорнути форму створення завдання. Усі створені та виконані завдання відображаються у списку нижче.', 'Click any project tab to expand its task creation form. All active and completed tasks remain visible in the list below.')) . '</p>';

        echo '<div class="uapm-faq-tabs" id="uapm-project-faq-tabs">';
        foreach ($projects as $project) {
            $pid = (int) $project->id;
            $proj_tasks = $tasks_by_project[$pid] ?? array();
            $done_count = 0;
            foreach ($proj_tasks as $pt) {
                if (($pt->status ?? '') === 'completed') {
                    $done_count++;
                }
            }
            $active_count = count($proj_tasks) - $done_count;
            $is_open = ($active_project_id === $pid);
            echo '<div class="uapm-faq-item">';
            echo '<button type="button" class="uapm-faq-btn" data-target="uapm-faq-panel-' . $pid . '" aria-expanded="' . ($is_open ? 'true' : 'false') . '">';
            echo '<span>📁 ' . esc_html($project->name) . '</span>';
            echo '<span class="uapm-faq-meta">';
            echo '<span>' . esc_html($t('Активних', 'Active')) . ': <strong>' . $active_count . '</strong></span>';
            echo '<span>' . esc_html($t('Виконано', 'Done')) . ': <strong>' . $done_count . '</strong></span>';
            echo '<span>' . ($is_open ? '▲' : '▼') . '</span>';
            echo '</span>';
            echo '</button>';
            echo '<div id="uapm-faq-panel-' . $pid . '" class="uapm-faq-panel' . ($is_open ? ' is-open' : '') . '">';
            self::render_project_task_form($pid, $project->name, $users, $t);
            echo '</div>';
            echo '</div>';
        }
        // Extra tab for unlinked tasks if needed
        echo '<div class="uapm-faq-item">';
        echo '<button type="button" class="uapm-faq-btn" data-target="uapm-faq-panel-0" aria-expanded="false">';
        echo '<span>📝 ' . esc_html($t('Загальні завдання (без прив’язки до проєкту)', 'General Tasks (no project)')) . '</span>';
        echo '<span class="uapm-faq-meta"><span>' . count($tasks_by_project[0] ?? array()) . '</span><span>▼</span></span>';
        echo '</button>';
        echo '<div id="uapm-faq-panel-0" class="uapm-faq-panel">';
        self::render_project_task_form(0, $t('Без прив’язки', 'No project'), $users, $t);
        echo '</div>';
        echo '</div>';
        echo '</div>';

        // List of all tasks below
        $statuses = array(
            'pending'     => $t('Очікує', 'Pending'),
            'in_progress' => $t('У роботі', 'In Progress'),
            'completed'   => $t('Виконано ✓', 'Completed ✓'),
            'cancelled'   => $t('Скасовано', 'Cancelled'),
        );

        $displayed_tasks = $all_tasks;
        if ($filter_project > 0) {
            $displayed_tasks = array_values(array_filter($all_tasks, function ($item) use ($filter_project) {
                return (int) ($item->project_id ?? 0) === $filter_project;
            }));
        }

        echo '<hr>';
        echo '<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin:14px 0;">';
        echo '<h2 style="margin:0;">' . esc_html($t('Список усіх завдань', 'All Tasks')) . ' (' . count($displayed_tasks) . ')</h2>';
        echo '<form method="get" style="display:flex;gap:8px;align-items:center;">';
        echo '<input type="hidden" name="page" value="uapm-tasks">';
        echo '<select name="filter_project" onchange="this.form.submit()">';
        echo '<option value="0">' . esc_html($t('Усі проєкти', 'All projects')) . '</option>';
        foreach ($projects as $p) {
            echo '<option value="' . (int) $p->id . '" ' . selected($filter_project, (int) $p->id, false) . '>' . esc_html($p->name) . '</option>';
        }
        echo '</select>';
        if ($filter_project > 0) {
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=uapm-tasks')) . '">' . esc_html($t('Скинути', 'Reset')) . '</a>';
        }
        echo '</form>';
        echo '</div>';

        echo '<p class="description">' . esc_html($t('Натисніть на назву завдання, щоб переглянути повний опис, нотатки та виконавця. Виконані завдання залишаються видимими в списку.', 'Click any task title to view full description, notes and executor. Completed tasks stay visible in the list.')) . '</p>';

        echo '<table class="widefat striped" style="margin-top:8px">';
        echo '<thead><tr>';
        echo '<th style="width:130px">' . esc_html($t('Дата створення', 'Created')) . '</th>';
        echo '<th>' . esc_html($t('Назва задачі (клік — повний текст)', 'Task Title (click for details)')) . '</th>';
        echo '<th style="width:160px">' . esc_html($t('Проєкт', 'Project')) . '</th>';
        echo '<th style="width:150px">' . esc_html($t('Дата закінчення / Виконання', 'Due / Completed')) . '</th>';
        echo '<th style="width:120px">' . esc_html($t('Статус', 'Status')) . '</th>';
        echo '<th style="width:270px">' . esc_html($t('Дії', 'Actions')) . '</th>';
        echo '</tr></thead><tbody>';

        if ($displayed_tasks) {
            foreach ($displayed_tasks as $task) {
                $user = $task->assigned_user_id ? get_userdata($task->assigned_user_id) : false;
                $exec = !empty($task->executor) ? $task->executor : ($user ? $user->display_name : '—');
                $proj_name = !empty($task->project_id) && isset($project_map[(int) $task->project_id]) ? $project_map[(int) $task->project_id] : '—';
                $created_fmt = !empty($task->created_at) ? mysql2date('d.m.Y H:i', $task->created_at) : '—';
                $end_raw = ($task->status === 'completed' && !empty($task->completed_at)) ? $task->completed_at : $task->due_date;
                $end_fmt = !empty($end_raw) ? mysql2date('d.m.Y H:i', $end_raw) : '—';

                $badge_cls = 'uapm-badge-pending';
                if ($task->status === 'completed') {
                    $badge_cls = 'uapm-badge-done';
                } elseif ($task->status === 'in_progress') {
                    $badge_cls = 'uapm-badge-progress';
                } elseif ($task->status === 'cancelled') {
                    $badge_cls = 'uapm-badge-cancelled';
                }

                echo '<tr' . ($task->status === 'completed' ? ' style="background:#f6fef9;"' : '') . '>';
                echo '<td>' . esc_html($created_fmt) . '</td>';
                echo '<td>';
                echo '<button type="button" class="uapm-task-title-btn" data-detail="uapm-task-detail-' . (int) $task->id . '">' . esc_html($task->title) . '</button>';
                echo '<div id="uapm-task-detail-' . (int) $task->id . '" class="uapm-task-detail">';
                echo '<div><strong>' . esc_html($t('Повний опис', 'Full description')) . ':</strong></div>';
                echo '<div style="margin:6px 0 8px;">' . (!empty($task->description) ? wp_kses_post(wpautop($task->description)) : '<em>' . esc_html($t('Опис відсутній', 'No description')) . '</em>') . '</div>';
                if (!empty($task->notes)) {
                    echo '<div><strong>' . esc_html($t('Нотатки', 'Notes')) . ':</strong> ' . nl2br(esc_html($task->notes)) . '</div>';
                }
                echo '<div style="margin-top:6px;font-size:12px;color:#50575e;">';
                echo esc_html($t('Виконавець', 'Executor')) . ': <strong>' . esc_html($exec) . '</strong> | ';
                echo esc_html($t('Пріоритет', 'Priority')) . ': <strong>' . esc_html($task->priority) . '</strong> | ';
                echo esc_html($t('Створено', 'Created')) . ': ' . esc_html($created_fmt);
                if (!empty($task->completed_at)) {
                    echo ' | ' . esc_html($t('Виконано', 'Completed')) . ': ' . esc_html(mysql2date('d.m.Y H:i', $task->completed_at));
                }
                echo '</div>';
                echo '</div>';
                echo '</td>';
                echo '<td>' . esc_html($proj_name) . '</td>';
                echo '<td>' . esc_html($end_fmt) . '</td>';
                echo '<td><span class="uapm-badge ' . esc_attr($badge_cls) . '">' . esc_html($statuses[$task->status] ?? $task->status) . '</span></td>';
                echo '<td>';

                if ($task->status !== 'completed') {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin-right:4px">';
                    echo '<input type="hidden" name="action" value="uapm_update_task">';
                    echo '<input type="hidden" name="task_id" value="' . esc_attr($task->id) . '">';
                    echo '<input type="hidden" name="status" value="completed">';
                    wp_nonce_field('uapm_update_task_' . $task->id);
                    echo '<button type="submit" class="button button-primary button-small">' . esc_html($t('Виконано ✓', 'Done ✓')) . '</button>';
                    echo '</form>';
                } else {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin-right:4px">';
                    echo '<input type="hidden" name="action" value="uapm_update_task">';
                    echo '<input type="hidden" name="task_id" value="' . esc_attr($task->id) . '">';
                    echo '<input type="hidden" name="status" value="pending">';
                    wp_nonce_field('uapm_update_task_' . $task->id);
                    echo '<button type="submit" class="button button-small">' . esc_html($t('Повернути', 'Reopen')) . '</button>';
                    echo '</form>';
                }

                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin-right:4px">';
                echo '<input type="hidden" name="action" value="uapm_update_task">';
                echo '<input type="hidden" name="task_id" value="' . esc_attr($task->id) . '">';
                wp_nonce_field('uapm_update_task_' . $task->id);
                echo '<select name="status" style="max-width:110px">';
                foreach ($statuses as $key => $label) {
                    echo '<option value="' . esc_attr($key) . '" ' . selected($task->status, $key, false) . '>' . esc_html($label) . '</option>';
                }
                echo '</select> ';
                echo '<button type="submit" class="button button-small">OK</button>';
                echo '</form>';

                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block" onsubmit="return confirm(\'' . esc_js($t('Видалити завдання?', 'Delete task?')) . '\')">';
                echo '<input type="hidden" name="action" value="uapm_delete_task">';
                echo '<input type="hidden" name="task_id" value="' . esc_attr($task->id) . '">';
                wp_nonce_field('uapm_delete_task_' . $task->id);
                echo '<button type="submit" class="button button-link-delete button-small">' . esc_html($t('Видалити', 'Delete')) . '</button>';
                echo '</form>';
                echo '</td></tr>';
            }
        } else {
            echo '<tr><td colspan="6">' . esc_html($t('Завдань поки немає.', 'No tasks yet.')) . '</td></tr>';
        }
        echo '</tbody></table>';

        echo '<script>
        (function(){
            document.querySelectorAll(".uapm-faq-btn").forEach(function(btn){
                btn.addEventListener("click", function(){
                    var id = btn.getAttribute("data-target");
                    var panel = document.getElementById(id);
                    if (!panel) return;
                    var isOpen = panel.classList.contains("is-open");
                    document.querySelectorAll(".uapm-faq-panel").forEach(function(p){ p.classList.remove("is-open"); });
                    document.querySelectorAll(".uapm-faq-btn").forEach(function(b){ b.setAttribute("aria-expanded", "false"); });
                    if (!isOpen) {
                        panel.classList.add("is-open");
                        btn.setAttribute("aria-expanded", "true");
                    }
                });
            });
            document.querySelectorAll(".uapm-task-title-btn").forEach(function(btn){
                btn.addEventListener("click", function(){
                    var d = document.getElementById(btn.getAttribute("data-detail"));
                    if (d) d.classList.toggle("is-open");
                });
            });
            document.querySelectorAll(".uapm-task-exec-select").forEach(function(sel){
                var custom = sel.parentElement ? sel.parentElement.querySelector(".uapm-task-exec-custom") : null;
                function sync(){ if (custom) custom.style.display = sel.value === "custom" ? "inline-block" : "none"; }
                sel.addEventListener("change", sync);
                sync();
            });
        })();
        </script>';
        echo '</div>';
    }

    private static function render_project_task_form($project_id, $project_name, $users, $t) {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_save_task">';
        echo '<input type="hidden" name="project_id" value="' . (int) $project_id . '">';
        wp_nonce_field('uapm_save_task');

        echo '<h3 style="margin-top:0;">+ ' . esc_html($t('Створити завдання для проєкту', 'Create task for project')) . ': ' . esc_html($project_name) . '</h3>';
        echo '<p><input type="text" name="title" class="large-text" placeholder="' . esc_attr($t('Назва завдання', 'Task title')) . '" required></p>';
        echo '<p><textarea name="description" class="large-text" rows="5" placeholder="' . esc_attr($t('Повний опис завдання (багато тексту)...', 'Full task description...')) . '"></textarea></p>';
        echo '<div style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin-bottom:10px;">';
        echo '<div><label>' . esc_html($t('Виконавець', 'Executor')) . '<br><select class="uapm-task-exec-select" name="executor"><option value="">— ' . esc_html($t('Оберіть виконавця', 'Choose executor')) . ' —</option><option>Google AI</option><option>ChatGPT</option><option>AI Studio</option><option>DeepSeek</option><option>GitHub Copilot</option><option value="custom">+ ' . esc_html($t('Додати власного', 'Add custom')) . '</option></select> <input type="text" class="uapm-task-exec-custom" name="executor_custom" placeholder="' . esc_attr($t('Власний виконавець', 'Custom executor')) . '" style="display:none" /></label></div>';
        echo '<div><label>' . esc_html($t('Пріоритет', 'Priority')) . '<br><select name="priority"><option value="low">' . esc_html($t('Низький', 'Low')) . '</option><option value="normal" selected>' . esc_html($t('Звичайний', 'Normal')) . '</option><option value="high">' . esc_html($t('Високий', 'High')) . '</option><option value="urgent">' . esc_html($t('Терміновий', 'Urgent')) . '</option></select></label></div>';
        echo '<div><label>' . esc_html($t('Термін виконання', 'Due date')) . '<br><input type="datetime-local" name="due_date"></label></div>';
        echo '<div><label>' . esc_html($t('Відповідальний', 'Assignee')) . '<br><select name="assigned_user_id"><option value="0">' . esc_html($t('Не призначено', 'Unassigned')) . '</option>';
        foreach ($users as $user) {
            echo '<option value="' . esc_attr($user->ID) . '">' . esc_html($user->display_name) . '</option>';
        }
        echo '</select></label></div>';
        echo '</div>';
        echo '<p><textarea name="notes" class="large-text" rows="2" placeholder="' . esc_attr($t('Власні нотатки до задачі', 'Personal notes')) . '"></textarea></p>';
        submit_button($t('Створити завдання', 'Create Task'), 'primary', 'submit', false);
        echo '</form>';
    }

    public static function handle_save() {
        if (!current_user_can('uapm_manage_projects')) {
            wp_die('Недостатньо прав.', '', array('response' => 403));
        }

        check_admin_referer('uapm_save_task');

        $project_id = isset($_POST['project_id']) ? absint($_POST['project_id']) : 0;
        $data = array(
            'title' => isset($_POST['title'])
                ? sanitize_text_field(wp_unslash($_POST['title']))
                : '',
            'description' => isset($_POST['description'])
                ? wp_kses_post(wp_unslash($_POST['description']))
                : '',
            'executor' => isset($_POST['executor']) && wp_unslash($_POST['executor']) === 'custom' ? sanitize_text_field(wp_unslash($_POST['executor_custom'] ?? '')) : (isset($_POST['executor']) ? sanitize_text_field(wp_unslash($_POST['executor'])) : ''),
            'notes' => isset($_POST['notes']) ? sanitize_textarea_field(wp_unslash($_POST['notes'])) : '',
            'project_id' => $project_id,
            'priority' => isset($_POST['priority'])
                ? sanitize_key(wp_unslash($_POST['priority']))
                : 'normal',
            'assigned_user_id' => isset($_POST['assigned_user_id'])
                ? absint($_POST['assigned_user_id'])
                : 0,
            'due_date' => isset($_POST['due_date'])
                ? sanitize_text_field(wp_unslash($_POST['due_date']))
                : '',
        );

        $result = self::create($data);

        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()));
        }

        wp_safe_redirect(
            add_query_arg(
                array('page' => 'uapm-tasks', 'saved' => 1),
                admin_url('admin.php')
            )
        );

        exit;
    }

    public static function handle_update() {
        $task_id = isset($_POST['task_id']) ? absint($_POST['task_id']) : 0;

        if (!current_user_can('uapm_manage_projects')) {
            wp_die('Недостатньо прав.', '', array('response' => 403));
        }

        check_admin_referer('uapm_update_task_' . $task_id);

        $status = isset($_POST['status'])
            ? sanitize_key(wp_unslash($_POST['status']))
            : '';

        $result = self::update_status($task_id, $status);

        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()));
        }

        wp_safe_redirect(admin_url('admin.php?page=uapm-tasks&updated=1'));
        exit;
    }

    public static function handle_delete() {
        global $wpdb;

        $task_id = isset($_POST['task_id']) ? absint($_POST['task_id']) : 0;

        if (!current_user_can('uapm_manage_projects')) {
            wp_die('Недостатньо прав.', '', array('response' => 403));
        }

        check_admin_referer('uapm_delete_task_' . $task_id);

        $task = self::get($task_id);
        $result = $wpdb->update(
            $wpdb->prefix . self::TABLE,
            array(
                'deleted_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
                'revision' => isset($task->revision) ? ((int) $task->revision + 1) : 1,
            ),
            array('id' => $task_id)
        );

        if ($result === false) {
            wp_die('Не вдалося видалити завдання.');
        }

        do_action('uapm_task_deleted', $task_id);

        wp_safe_redirect(admin_url('admin.php?page=uapm-tasks&deleted=1'));
        exit;
    }
}
