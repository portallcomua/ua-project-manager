<?php
/**
 * UA Project Manager
 * Projects and project plans management.
 *
 * @package UA_Project_Manager
 */

if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_Projects {

    /**
     * Initialize hooks.
     */
    public static function init() {
        add_action('admin_post_uapm_save_project', array(__CLASS__, 'handle_save_project'));
        add_action('wp_ajax_uapm_save_project', array(__CLASS__, 'handle_save_project'));
        add_action('admin_post_uapm_delete_project', array(__CLASS__, 'handle_delete_project'));
        add_action('admin_post_uapm_permanently_delete_project', array(__CLASS__, 'handle_permanently_delete_project'));
        add_action('admin_post_uapm_save_plan', array(__CLASS__, 'handle_save_plan'));
        add_action('admin_post_uapm_delete_plan', array(__CLASS__, 'handle_delete_plan'));
    }

    /**
     * Get projects table name.
     *
     * @return string
     */
    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'uapm_projects';
    }

    /**
     * Get plans table name.
     *
     * @return string
     */
    private static function plans_table() {
        global $wpdb;
        return $wpdb->prefix . 'uapm_project_plans';
    }

    /**
     * Check project management permission.
     *
     * @return bool
     */
    public static function can_manage() {
        return current_user_can('uapm_manage_projects') ||
            current_user_can('manage_options');
    }

    /**
     * Create a project.
     *
     * @param array $data Project data.
     * @return int|WP_Error
     */
    public static function create($data) {
        global $wpdb;

        if (!self::can_manage()) {
            return new WP_Error('uapm_forbidden', __('You are not allowed to create projects.', 'ua-project-manager'));
        }

        $prepared = self::sanitize_project_data($data);

        if (is_wp_error($prepared)) {
            return $prepared;
        }

        $now = current_time('mysql');
        $canonical_slug = self::unique_slug($prepared['slug']);

        $result = $wpdb->insert(
            self::table(),
            array(
                'name' => $prepared['name'],
                'slug' => $canonical_slug,
                'project_key' => $canonical_slug,
                'description' => $prepared['description'],
                'project_type' => $prepared['project_type'],
                'status' => $prepared['status'],
                'version' => $prepared['version'],
                'author' => $prepared['author'],
                'website_url' => $prepared['website_url'],
                'documentation_url' => $prepared['documentation_url'],
                'github_repository' => $prepared['github_repository'],
                'github_branch' => $prepared['github_branch'],
                'logo_url' => $prepared['logo_url'],
                'created_at' => $now,
                'updated_at' => $now,
            ),
            array(
                '%s', '%s', '%s', '%s', '%s', '%s',
                '%s', '%s', '%s', '%s', '%s', '%s',
                '%s', '%s', '%s',
            )
        );

        if (!$result) {
            return new WP_Error('uapm_database_error', __('Could not create the project.', 'ua-project-manager'));
        }

        $project_id = (int) $wpdb->insert_id;

        self::log(
            $project_id,
            'project_created',
            sprintf('Project "%s" created.', $prepared['name'])
        );

        do_action('uapm_project_created', $project_id, $prepared);

        return $project_id;
    }

    /**
     * Update a project.
     *
     * @param int   $project_id Project ID.
     * @param array $data       Project data.
     * @return bool|WP_Error
     */
    public static function update($project_id, $data) {
        global $wpdb;

        if (!self::can_manage()) {
            return new WP_Error('uapm_forbidden', __('You are not allowed to edit projects.', 'ua-project-manager'));
        }

        $project_id = absint($project_id);

        if (!$project_id || !self::get($project_id)) {
            return new WP_Error('uapm_not_found', __('Project not found.', 'ua-project-manager'));
        }

        $existing = self::get($project_id);
        if (!array_key_exists('github_repository', $data)) {
            $data['github_repository'] = (string) $existing->github_repository;
        }
        if (!array_key_exists('github_branch', $data)) {
            $data['github_branch'] = (string) $existing->github_branch !== '' ? (string) $existing->github_branch : 'main';
        }
        $prepared = self::sanitize_project_data($data);

        if (is_wp_error($prepared)) {
            return $prepared;
        }

        $slug = $prepared['slug'];

        if ($slug !== $existing->slug) {
            $slug = self::unique_slug($slug, $project_id);
        }

        $result = $wpdb->update(
            self::table(),
            array(
                'name' => $prepared['name'],
                'slug' => $slug,
                // The system slug is the single canonical identifier across UAPM, product pages and Pay Box.
                'project_key' => self::unique_slug($slug, $project_id),
                'description' => $prepared['description'],
                'project_type' => $prepared['project_type'],
                'status' => $prepared['status'],
                'version' => $prepared['version'],
                'author' => $prepared['author'],
                'website_url' => $prepared['website_url'],
                'documentation_url' => $prepared['documentation_url'],
                'github_repository' => $prepared['github_repository'],
                'github_branch' => $prepared['github_branch'],
                'logo_url' => $prepared['logo_url'],
                'updated_at' => current_time('mysql'),
            ),
            array('id' => $project_id),
            array(
                '%s', '%s', '%s', '%s', '%s', '%s',
                '%s', '%s', '%s', '%s', '%s', '%s',
                '%s', '%s',
            ),
            array('%d')
        );

        if (false === $result) {
            return new WP_Error('uapm_database_error', __('Could not update the project.', 'ua-project-manager'));
        }

        self::log($project_id, 'project_updated', 'Project updated.');

        do_action('uapm_project_updated', $project_id, $prepared);

        return true;
    }

    /**
     * Archive a project instead of physically deleting its records.
     *
     * @param int $project_id Project ID.
     * @return bool|WP_Error
     */
    public static function delete($project_id) {
        global $wpdb;

        if (!self::can_manage()) {
            return new WP_Error('uapm_forbidden', __('You are not allowed to archive projects.', 'ua-project-manager'));
        }

        $project_id = absint($project_id);

        if (!$project_id || !self::get($project_id)) {
            return new WP_Error('uapm_not_found', __('Project not found.', 'ua-project-manager'));
        }

        $result = $wpdb->update(
            self::table(),
            array(
                'status' => 'archived',
                'updated_at' => current_time('mysql'),
            ),
            array('id' => $project_id),
            array('%s', '%s'),
            array('%d')
        );

        if (false === $result) {
            return new WP_Error('uapm_database_error', __('Could not archive the project.', 'ua-project-manager'));
        }

        self::log($project_id, 'project_archived', 'Project archived.');

        do_action('uapm_project_archived', $project_id);

        return true;
    }

    /**
     * Permanently remove an archived project and its project-owned content.
     * Financial, customer, license and installation history is intentionally preserved.
     */
    public static function permanently_delete($project_id) {
        global $wpdb;
        if (!self::can_manage()) {
            return new WP_Error('uapm_forbidden', 'Недостатньо прав для видалення проєкту.');
        }
        $project_id = absint($project_id);
        $project = self::get($project_id);
        if (!$project) return new WP_Error('uapm_not_found', 'Проєкт не знайдено.');
        $linked_posts = get_posts(array(
            'post_type' => array('page', 'post', 'nav_menu_item'),
            'post_status' => array('publish', 'draft', 'pending', 'private', 'trash'),
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_key' => '_uapm_project_id',
            'meta_value' => $project_id,
            'no_found_rows' => true,
        ));
        foreach ((array) $linked_posts as $post_id) {
            $post_id = absint($post_id);
            $menu_items = get_posts(array(
                'post_type' => 'nav_menu_item',
                'post_status' => array('publish', 'draft', 'private', 'trash'),
                'posts_per_page' => -1,
                'fields' => 'ids',
                'meta_key' => '_menu_item_object_id',
                'meta_value' => $post_id,
            ));
            foreach ((array) $menu_items as $menu_item_id) wp_delete_post(absint($menu_item_id), true);
            wp_delete_post($post_id, true);
        }

        $uacc_buttons = get_posts(array(
            'post_type' => 'uacc_button',
            'post_status' => array('publish', 'draft', 'private', 'trash'),
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_key' => '_uacc_project_id',
            'meta_value' => $project_id,
        ));
        $emails_table = $wpdb->prefix . 'uacc_emails';
        $counters_table = $wpdb->prefix . 'uacc_counters';
        foreach ((array) $uacc_buttons as $button_id) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $emails_table)) === $emails_table) {
                $wpdb->delete($emails_table, array('button_id' => absint($button_id)), array('%d'));
            }
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $counters_table)) === $counters_table) {
                $wpdb->delete($counters_table, array('button_id' => absint($button_id)), array('%d'));
            }
            wp_delete_post(absint($button_id), true);
        }

        $prefix = $wpdb->prefix . 'uapm_';
        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));
        $preserve = array('payments', 'customers', 'clients', 'installations', 'licenses', 'license_sites', 'commissions');
        foreach ((array) $tables as $table) {
            if ($table === self::table() || strpos($table, $prefix) !== 0) continue;
            $suffix = substr($table, strlen($prefix));
            $skip = false;
            foreach ($preserve as $word) {
                if (strpos($suffix, $word) !== false) { $skip = true; break; }
            }
            if ($skip) continue;
            $columns = $wpdb->get_col("SHOW COLUMNS FROM `" . esc_sql($table) . "`", 0);
            if (is_array($columns) && in_array('project_id', $columns, true)) {
                $wpdb->delete($table, array('project_id' => $project_id), array('%d'));
            }
        }

        // Remove this project from advertiser campaign associations without deleting
        // the advertiser's paid campaign or its financial history.
        $ad_blocks_table = $wpdb->prefix . 'uapm_ad_blocks';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ad_blocks_table)) === $ad_blocks_table) {
            $ad_blocks = $wpdb->get_results("SELECT id, project_ids FROM `" . esc_sql($ad_blocks_table) . "`");
            foreach ((array) $ad_blocks as $block) {
                $ids = json_decode((string) $block->project_ids, true);
                if (!is_array($ids) || !in_array($project_id, array_map('intval', $ids), true)) continue;
                $ids = array_values(array_filter(array_map('intval', $ids), static function ($id) use ($project_id) {
                    return $id !== $project_id;
                }));
                $wpdb->update($ad_blocks_table, array('project_ids' => wp_json_encode($ids)), array('id' => absint($block->id)), array('%s'), array('%d'));
            }
        }
        $asset_queue = get_option('uapm_project_assets_migration_queue', array());
        if (is_array($asset_queue)) {
            $asset_queue = array_values(array_filter(array_map('absint', $asset_queue), static function ($id) use ($project_id) {
                return $id !== $project_id;
            }));
            update_option('uapm_project_assets_migration_queue', $asset_queue, false);
        }

        $meta_table = $wpdb->prefix . 'uapm_pro_meta';
        $wpdb->delete($meta_table, array('project_id' => $project_id), array('%d'));

        $display = get_option('uapm_project_display_options', array());
        if (is_array($display) && isset($display[$project_id])) {
            unset($display[$project_id]);
            update_option('uapm_project_display_options', $display, false);
        }
        $templates = get_option('uapm_email_templates', array());
        $snapshots = get_option('uapm_project_template_generated_snapshots', array());
        foreach (array('project_' . $project_id, 'project_' . $project_id . '_uk', 'project_' . $project_id . '_en') as $key) {
            unset($templates[$key], $snapshots[$key]);
        }
        update_option('uapm_email_templates', $templates, false);
        update_option('uapm_project_template_generated_snapshots', $snapshots, false);
        $post_snapshots = get_option('uapm_project_post_generated_snapshots', array());
        if (is_array($post_snapshots)) {
            unset($post_snapshots[$project_id]);
            update_option('uapm_project_post_generated_snapshots', $post_snapshots, false);
        }
        $paybox_map = get_option('uapm_paybox_project_map', array());
        if (is_array($paybox_map) && isset($paybox_map[$project_id])) {
            unset($paybox_map[$project_id]);
            update_option('uapm_paybox_project_map', $paybox_map, false);
        }

        $result = $wpdb->delete(self::table(), array('id' => $project_id), array('%d'));
        if (!$result) return new WP_Error('uapm_database_error', 'Не вдалося остаточно видалити проєкт.');
        do_action('uapm_project_permanently_deleted', $project_id, $project);
        return true;
    }

    /**
     * Get a project by ID.
     *
     * @param int $project_id Project ID.
     * @return object|null
     */

    public static function get_meta($project_id, $key, $default = '') {
        global $wpdb;
        $project_id = absint($project_id);
        $key = sanitize_key($key);
        if (!$project_id || !$key) return $default;
        $table = $wpdb->prefix . 'uapm_pro_meta';
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table) return $default;
        $val = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$table} WHERE project_id=%d AND meta_key=%s", $project_id, $key));
        return null === $val ? $default : maybe_unserialize($val);
    }

    public static function save_meta($project_id, $key, $value) {
        global $wpdb;
        $project_id = absint($project_id);
        $key = sanitize_key($key);
        if (!$project_id || !$key) return false;
        $table = $wpdb->prefix . 'uapm_pro_meta';
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table && class_exists('UAPM_PRO_Core')) {
            UAPM_PRO_Core::activate();
        }
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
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
        }
        $saved = false !== $wpdb->replace($table, array(
            'project_id' => $project_id,
            'meta_key'   => $key,
            'meta_value' => maybe_serialize($value),
            'updated_at' => current_time('mysql'),
        ), array('%d', '%s', '%s', '%s'));
        return $saved;
    }

    /**
     * Rename the linked Pay Box service slug while preserving its ID and credentials.
     * Historical payment rows remain linked by project/payment IDs.
     */
    private static function sync_paybox_service_slug($old_slug, $new_slug, $project_name = '') {
        $old_slug = sanitize_title($old_slug);
        $new_slug = sanitize_title($new_slug);
        if (!$new_slug || !class_exists('\\UAPM\\PayBox\\UPB_Services')) return true;
        $services = \UAPM\PayBox\UPB_Services::all();
        $source_id = 0;
        $name_matches = array();
        foreach ($services as $service_id => $service) {
            if (($service['service_type'] ?? 'license') !== 'license') continue;
            $service_slug = sanitize_title((string) ($service['slug'] ?? ''));
            if ($service_slug === $new_slug) return true; // Never overwrite an existing target service.
            if ($old_slug && $service_slug === $old_slug) {
                $source_id = absint($service_id);
                break;
            }
            if ($project_name !== '' && sanitize_title((string) ($service['name'] ?? '')) === sanitize_title($project_name)) {
                $name_matches[] = absint($service_id);
            }
        }
        // If the old slug is already inconsistent, only rename an unambiguous same-name service.
        if (!$source_id && count($name_matches) === 1) $source_id = $name_matches[0];
        if (!$source_id || empty($services[$source_id])) return true;
        $service = $services[$source_id];
        $service['slug'] = $new_slug;
        \UAPM\PayBox\UPB_Services::save($source_id, $service);
        return true;
    }

    public static function get($project_id) {
        global $wpdb;

        $project_id = absint($project_id);

        if (!$project_id) {
            return null;
        }

        return $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . self::table() . ' WHERE id = %d',
                $project_id
            )
        );
    }

    /**
     * Get a project by slug.
     *
     * @param string $slug Project slug.
     * @return object|null
     */
    public static function get_by_slug($slug) {
        global $wpdb;

        $slug = sanitize_title($slug);

        if (!$slug) {
            return null;
        }

        return $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . self::table() . ' WHERE slug = %s',
                $slug
            )
        );
    }

    /**
     * Get projects list.
     *
     * @param array $args Query arguments.
     * @return array
     */
    public static function get_all($args = array()) {
        global $wpdb;

        $defaults = array(
            'status' => '',
            'project_type' => '',
            'search' => '',
            'limit' => 50,
            'offset' => 0,
            'orderby' => 'created_at',
            'order' => 'DESC',
        );

        $args = wp_parse_args($args, $defaults);

        $allowed_orderby = array(
            'id',
            'name',
            'slug',
            'status',
            'project_type',
            'version',
            'created_at',
            'updated_at',
        );

        $orderby = in_array($args['orderby'], $allowed_orderby, true)
            ? $args['orderby']
            : 'created_at';

        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';

        $limit = min(200, max(1, absint($args['limit'])));
        $offset = max(0, absint($args['offset']));

        $where = array('1=1');
        $values = array();

        if ($args['status'] !== '') {
            $where[] = 'status = %s';
            $values[] = sanitize_key($args['status']);
        }

        if ($args['project_type'] !== '') {
            $where[] = 'project_type = %s';
            $values[] = sanitize_key($args['project_type']);
        }

        if ($args['search'] !== '') {
            $search = '%' . $wpdb->esc_like(sanitize_text_field($args['search'])) . '%';

            $where[] = '(name LIKE %s OR slug LIKE %s OR description LIKE %s)';
            $values[] = $search;
            $values[] = $search;
            $values[] = $search;
        }

        $sql = 'SELECT * FROM ' . self::table() .
            ' WHERE ' . implode(' AND ', $where) .
            " ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";

        $values[] = $limit;
        $values[] = $offset;

        return $wpdb->get_results($wpdb->prepare($sql, $values));
    }

    /**
     * Count projects.
     *
     * @param array $args Filters.
     * @return int
     */
    public static function count($args = array()) {
        global $wpdb;

        $where = array('1=1');
        $values = array();

        if (!empty($args['status'])) {
            $where[] = 'status = %s';
            $values[] = sanitize_key($args['status']);
        }

        if (!empty($args['project_type'])) {
            $where[] = 'project_type = %s';
            $values[] = sanitize_key($args['project_type']);
        }

        $sql = 'SELECT COUNT(*) FROM ' . self::table() .
            ' WHERE ' . implode(' AND ', $where);

        if ($values) {
            $sql = $wpdb->prepare($sql, $values);
        }

        return (int) $wpdb->get_var($sql);
    }

    /**
     * Create or update a FREE/PRO plan.
     *
     * @param array $data Plan data.
     * @return int|WP_Error
     */
    public static function save_plan($data) {
        global $wpdb;

        if (!self::can_manage()) {
            return new WP_Error('uapm_forbidden', __('You are not allowed to manage plans.', 'ua-project-manager'));
        }

        $project_id = isset($data['project_id']) ? absint($data['project_id']) : 0;
        $plan_id = isset($data['id']) ? absint($data['id']) : 0;

        if (!$project_id || !self::get($project_id)) {
            return new WP_Error('uapm_invalid_project', __('Select a valid project.', 'ua-project-manager'));
        }

        $name = isset($data['name']) ? sanitize_text_field($data['name']) : '';
        $plan_type = isset($data['plan_type']) ? sanitize_key($data['plan_type']) : 'free';

        if (!$name) {
            return new WP_Error('uapm_invalid_plan', __('Plan name is required.', 'ua-project-manager'));
        }

        if (!in_array($plan_type, array('free', 'pro'), true)) {
            return new WP_Error('uapm_invalid_plan_type', __('Plan type must be FREE or PRO.', 'ua-project-manager'));
        }

        $price = isset($data['price']) ? (float) $data['price'] : 0;

        if ($price < 0) {
            return new WP_Error('uapm_invalid_price', __('Price cannot be negative.', 'ua-project-manager'));
        }

        $features = isset($data['features'])
            ? $data['features']
            : array();

        $limits = isset($data['limits_data'])
            ? $data['limits_data']
            : array();

        $record = array(
            'project_id' => $project_id,
            'plan_type' => $plan_type,
            'name' => $name,
            'price' => number_format($price, 2, '.', ''),
            'currency' => isset($data['currency']) ? strtoupper(sanitize_text_field($data['currency'])) : 'UAH',
            'description' => isset($data['description']) ? sanitize_textarea_field($data['description']) : '',
            'features' => wp_json_encode(self::sanitize_array($features)),
            'limits_data' => wp_json_encode(self::sanitize_array($limits)),
            'is_active' => isset($data['is_active']) ? (int) (bool) $data['is_active'] : 1,
        );

        if ($plan_id) {
            $existing = self::get_plan($plan_id);

            if (!$existing || (int) $existing->project_id !== $project_id) {
                return new WP_Error('uapm_plan_not_found', __('Plan not found.', 'ua-project-manager'));
            }

            $result = $wpdb->update(
                self::plans_table(),
                $record,
                array('id' => $plan_id),
                array('%d', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%d'),
                array('%d')
            );

            if (false === $result) {
                return new WP_Error('uapm_database_error', __('Could not update the plan.', 'ua-project-manager'));
            }

            self::log($project_id, 'plan_updated', 'Plan updated: ' . $name);

            do_action('uapm_plan_updated', $plan_id, $record);

            return $plan_id;
        }

        $record['created_at'] = current_time('mysql');

        $result = $wpdb->insert(
            self::plans_table(),
            $record,
            array('%d', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%d', '%s')
        );

        if (!$result) {
            return new WP_Error('uapm_database_error', __('Could not create the plan.', 'ua-project-manager'));
        }

        $new_id = (int) $wpdb->insert_id;

        self::log($project_id, 'plan_created', 'Plan created: ' . $name);

        do_action('uapm_plan_created', $new_id, $record);

        return $new_id;
    }

    /**
     * Get plan by ID.
     *
     * @param int $plan_id Plan ID.
     * @return object|null
     */
    public static function get_plan($plan_id) {
        global $wpdb;

        $plan_id = absint($plan_id);

        if (!$plan_id) {
            return null;
        }

        return $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . self::plans_table() . ' WHERE id = %d',
                $plan_id
            )
        );
    }

    /**
     * Get plans for a project.
     *
     * @param int  $project_id Project ID.
     * @param bool $active_only Return active plans only.
     * @return array
     */
    public static function get_plans($project_id, $active_only = false) {
        global $wpdb;

        $project_id = absint($project_id);

        if (!$project_id) {
            return array();
        }

        $sql = 'SELECT * FROM ' . self::plans_table() . ' WHERE project_id = %d';

        if ($active_only) {
            $sql .= ' AND is_active = 1';
        }

        $sql .= ' ORDER BY id ASC';

        return $wpdb->get_results(
            $wpdb->prepare($sql, $project_id)
        );
    }

    /**
     * Delete a plan.
     *
     * Plans referenced by payments cannot be deleted.
     *
     * @param int $plan_id Plan ID.
     * @return bool|WP_Error
     */
    public static function delete_plan($plan_id) {
        global $wpdb;

        if (!self::can_manage()) {
            return new WP_Error('uapm_forbidden', __('You are not allowed to delete plans.', 'ua-project-manager'));
        }

        $plan = self::get_plan($plan_id);

        if (!$plan) {
            return new WP_Error('uapm_plan_not_found', __('Plan not found.', 'ua-project-manager'));
        }

        $payments_table = $wpdb->prefix . 'uapm_payments';

        $payment_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$payments_table} WHERE plan_id = %d",
                absint($plan_id)
            )
        );

        if ($payment_count > 0) {
            $result = $wpdb->update(
                self::plans_table(),
                array('is_active' => 0),
                array('id' => absint($plan_id)),
                array('%d'),
                array('%d')
            );

            if (false === $result) {
                return new WP_Error('uapm_database_error', __('Could not deactivate the plan.', 'ua-project-manager'));
            }

            self::log((int) $plan->project_id, 'plan_deactivated', 'Plan deactivated because payment records exist.');

            return true;
        }

        $result = $wpdb->delete(
            self::plans_table(),
            array('id' => absint($plan_id)),
            array('%d')
        );

        if (!$result) {
            return new WP_Error('uapm_database_error', __('Could not delete the plan.', 'ua-project-manager'));
        }

        self::log((int) $plan->project_id, 'plan_deleted', 'Plan deleted.');

        return true;
    }

    /**
     * Sanitize project fields.
     *
     * @param array $data Raw input.
     * @return array|WP_Error
     */
    private static function sanitize_project_data($data) {
        if (!is_array($data)) {
            return new WP_Error('uapm_invalid_data', __('Invalid project data.', 'ua-project-manager'));
        }

        $name = isset($data['name']) ? sanitize_text_field($data['name']) : '';
        $github_repository = isset($data['github_repository']) ? trim(sanitize_text_field($data['github_repository'])) : '';
        if ($github_repository !== '') {
            $github_repository = preg_replace('#^(?:https?://)?github\\.com/#i', '', $github_repository);
            $github_repository = preg_replace('/\\.git$/i', '', $github_repository);
            $github_repository = trim($github_repository, '/');
            if (!preg_match('/^[A-Za-z0-9_.-]+\\/[A-Za-z0-9_.-]+$/', $github_repository)) {
                return new WP_Error('uapm_invalid_github_repository', 'Вкажіть GitHub як повне посилання https://github.com/власник/репозиторій або у форматі власник/репозиторій.');
            }
            $github_repository = 'https://github.com/' . $github_repository;
        }

        if (!$name) {
            return new WP_Error('uapm_missing_name', __('Project name is required.', 'ua-project-manager'));
        }

        $types = class_exists('UAPM_Project_Types')
            ? array_keys(UAPM_Project_Types::get_types())
            : array('wordpress', 'android', 'windows', 'web', 'other');

        $statuses = array(
            'active',
            'development',
            'paused',
            'archived',
        );

        $project_type = isset($data['project_type'])
            ? sanitize_text_field($data['project_type'])
            : 'wordpress';

        $status = isset($data['status'])
            ? sanitize_key($data['status'])
            : 'active';

        if ($project_type === 'custom') {
            $custom_type = isset($data['custom_project_type']) ? sanitize_text_field($data['custom_project_type']) : '';
            if (!$custom_type) {
                return new WP_Error('uapm_missing_custom_type', __('Вкажіть власний тип проєкту.', 'ua-project-manager'));
            }
            $project_type = class_exists('UAPM_Project_Types')
                ? UAPM_Project_Types::register_type($custom_type)
                : sanitize_title($custom_type);
        } elseif (!in_array($project_type, $types, true)) {
            // Existing ad-hoc custom types are migrated into the shared registry.
            $project_type = class_exists('UAPM_Project_Types')
                ? UAPM_Project_Types::register_type($project_type)
                : sanitize_title($project_type);
        }
        if (!$project_type) {
            return new WP_Error('uapm_missing_project_type', __('Виберіть або введіть тип проєкту.', 'ua-project-manager'));
        }

        if (!in_array($status, $statuses, true)) {
            $status = 'active';
        }

        return array(
            'name' => $name,
            'slug' => isset($data['slug']) && $data['slug']
                ? sanitize_title($data['slug'])
                : sanitize_title($name),
            'project_key' => isset($data['project_key']) && $data['project_key']
                ? sanitize_title($data['project_key'])
                : (isset($data['slug']) && $data['slug'] ? sanitize_title($data['slug']) : sanitize_title($name)),
            'description' => isset($data['description'])
                ? sanitize_textarea_field($data['description'])
                : '',
            'project_type' => $project_type,
            'status' => $status,
            'version' => isset($data['version'])
                ? sanitize_text_field($data['version'])
                : '1.0.0',
            'author' => (isset($data['author']) && trim((string) $data['author']) !== '')
                ? sanitize_text_field($data['author'])
                : 'UAServer',
            'website_url' => isset($data['website_url'])
                ? esc_url_raw($data['website_url'])
                : '',
            'documentation_url' => isset($data['documentation_url'])
                ? esc_url_raw($data['documentation_url'])
                : '',
            'github_repository' => $github_repository,
            'github_branch' => isset($data['github_branch'])
                ? sanitize_text_field($data['github_branch'])
                : 'main',
            'logo_url' => isset($data['logo_url'])
                ? esc_url_raw($data['logo_url'])
                : '',
        );
    }

    /**
     * Generate a unique project slug.
     *
     * @param string $slug      Desired slug.
     * @param int    $exclude_id Project ID to exclude.
     * @return string
     */
    private static function unique_slug($slug, $exclude_id = 0) {
        global $wpdb;

        $base = sanitize_title($slug);

        if (!$base) {
            $base = 'project';
        }

        $candidate = $base;
        $counter = 2;

        while (true) {
            $sql = 'SELECT id FROM ' . self::table() . ' WHERE slug = %s';
            $values = array($candidate);

            if ($exclude_id) {
                $sql .= ' AND id != %d';
                $values[] = absint($exclude_id);
            }

            $exists = $wpdb->get_var(
                $wpdb->prepare($sql, $values)
            );

            if (!$exists) {
                return $candidate;
            }

            $candidate = $base . '-' . $counter;
            $counter++;
        }
    }

    /**
     * Sanitize nested plan data.
     *
     * @param mixed $value Input value.
     * @return array
     */
    private static function sanitize_array($value) {
        if (!is_array($value)) {
            return array();
        }

        $clean = array();

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $clean[sanitize_key($key)] = self::sanitize_array($item);
            } elseif (is_scalar($item)) {
                $clean[sanitize_key($key)] = sanitize_text_field((string) $item);
            }
        }

        return $clean;
    }

    /**
     * Write an activity log entry.
     *
     * @param int    $project_id Project ID.
     * @param string $event      Event type.
     * @param string $message    Description.
     */
    private static function log($project_id, $event, $message) {
        global $wpdb;

        $table = $wpdb->prefix . 'uapm_activity_log';

        $wpdb->insert(
            $table,
            array(
                'user_id' => get_current_user_id(),
                'project_id' => absint($project_id),
                'event_type' => sanitize_key($event),
                'description' => sanitize_text_field($message),
                'context' => null,
                'created_at' => current_time('mysql'),
            ),
            array('%d', '%d', '%s', '%s', '%s', '%s')
        );
    }

    /**
     * Verify admin request nonce.
     *
     * @param string $action Nonce action.
     */
    private static function verify_request($action) {
        if (!isset($_REQUEST['_wpnonce'])) {
            wp_die(esc_html__('Security verification failed.', 'ua-project-manager'));
        }

        check_admin_referer($action);
    }

    /**
     * Handle project create/update form.
     */
    public static function handle_save_project() {
        $is_ajax = (function_exists('wp_doing_ajax') && wp_doing_ajax())
            || (!empty($_POST['uapm_ajax']) && sanitize_text_field(wp_unslash($_POST['uapm_ajax'])) === '1')
            || (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])
                && strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_X_REQUESTED_WITH']))) === 'xmlhttprequest');

        if (!self::can_manage()) {
            if ($is_ajax) wp_send_json_error(array('message' => __('Недостатньо прав для збереження проєкту.', 'ua-project-manager')), 403);
            wp_die(esc_html__('Access denied.', 'ua-project-manager'));
        }

        if ($is_ajax) {
            $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
            if (!$nonce || !wp_verify_nonce($nonce, 'uapm_save_project')) {
                wp_send_json_error(array('message' => __('Сесія форми завершилася. Оновіть сторінку та повторіть збереження.', 'ua-project-manager')), 403);
            }
        } else {
            self::verify_request('uapm_save_project');
        }

        $data = isset($_POST['project']) && is_array($_POST['project'])
            ? wp_unslash($_POST['project'])
            : array();
        if (!$data) {
            if ($is_ajax) wp_send_json_error(array('message' => __('Форма не передала дані проєкту. Перезавантажте форму та повторіть спробу.', 'ua-project-manager')), 422);
            self::redirect_with_notice('error', __('Форма не передала дані проєкту.', 'ua-project-manager'));
        }

        // Validate and canonicalize the editable product-page URL before saving any project fields.
        // Accept both the canonical host and its www alias; never silently ignore an invalid URL.
        if (array_key_exists('site_page_url', $data)) {
            $entered_page_url = esc_url_raw(trim((string) $data['site_page_url']));
            if ($entered_page_url !== '') {
                $site_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
                $entered_host = strtolower((string) wp_parse_url($entered_page_url, PHP_URL_HOST));
                $site_host = preg_replace('/^www\\./i', '', $site_host);
                $entered_host = preg_replace('/^www\\./i', '', $entered_host);
                $page_path = trim((string) wp_parse_url($entered_page_url, PHP_URL_PATH), '/');
                $page_segments = $page_path !== '' ? explode('/', $page_path) : array();
                $custom_page_slug = $page_segments ? sanitize_title(end($page_segments)) : '';
                if (!$entered_host || $entered_host !== $site_host || !$custom_page_slug) {
                    $message = __('URL сторінки продукту має вести на цей сайт і містити окремий slug, наприклад https://uaserver.pp.ua/my-product/. Значення не збережено.', 'ua-project-manager');
                    if ($is_ajax) wp_send_json_error(array('message' => $message), 422);
                    self::redirect_with_notice('error', $message);
                    exit;
                }
                $data['site_page_url'] = home_url('/' . $custom_page_slug . '/');
            } else {
                $data['site_page_url'] = '';
            }
        }

        $project_id = isset($_POST['project_id'])
            ? absint($_POST['project_id'])
            : 0;

        $previous_project = $project_id ? self::get($project_id) : null;
        $result = $project_id
            ? self::update($project_id, $data)
            : self::create($data);

        if (is_wp_error($result)) {
            if ($is_ajax) wp_send_json_error(array('message' => $result->get_error_message()), 422);
            self::redirect_with_notice('error', $result->get_error_message());
        }

        $saved_project_id = $project_id ? $project_id : absint($result);
        $sync_warnings = array();
        if ($saved_project_id) {
            $current_project = self::get($saved_project_id);
            if ($current_project) {
                self::sync_paybox_service_slug(
                    $previous_project ? ($previous_project->project_key ?: $previous_project->slug) : '',
                    $current_project->project_key ?: $current_project->slug,
                    (string) $current_project->name
                );
            }
            if (array_key_exists('wporg_url', $data)) {
                self::save_meta($saved_project_id, 'wporg_url', esc_url_raw(trim((string) $data['wporg_url'])));
            }
            // Save the validated product-page URL independently from project and Pay Box slugs.
            if (array_key_exists('site_page_url', $data)) {
                $entered_page_url = (string) $data['site_page_url'];
                if ($entered_page_url !== '') {
                    $custom_page_slug = sanitize_title(basename(untrailingslashit((string) wp_parse_url($entered_page_url, PHP_URL_PATH))));
                    self::save_meta($saved_project_id, 'product_page_slug', $custom_page_slug);
                    self::save_meta($saved_project_id, 'product_page_url', home_url('/' . $custom_page_slug . '/'));
                } else {
                    self::save_meta($saved_project_id, 'product_page_url', '');
                    self::save_meta($saved_project_id, 'product_page_slug', '');
                }
            }
            if (array_key_exists('demo_url', $data)) {
                self::save_meta($saved_project_id, 'demo_url', esc_url_raw(trim((string) $data['demo_url'])));
            }
            if (array_key_exists('email_template_id', $data)) {
                self::save_meta($saved_project_id, 'email_template_id', absint($data['email_template_id']));
            }
            if (array_key_exists('pro_benefits', $data)) {
                self::save_meta($saved_project_id, 'pro_benefits', sanitize_textarea_field($data['pro_benefits']));
            }
            if (array_key_exists('product_description', $data)) {
                self::save_meta($saved_project_id, 'product_description', wp_kses_post($data['product_description']));
            }
            if (array_key_exists('promo_short', $data)) {
                self::save_meta($saved_project_id, 'promo_short', sanitize_textarea_field($data['promo_short']));
            }
            if (array_key_exists('mailing_text', $data)) {
                self::save_meta($saved_project_id, 'mailing_text', sanitize_textarea_field($data['mailing_text']));
            }
            if (array_key_exists('mailing_subject', $data)) {
                self::save_meta($saved_project_id, 'mailing_subject', sanitize_text_field($data['mailing_subject']));
            }
            if (array_key_exists('promo_title', $data)) {
                self::save_meta($saved_project_id, 'promo_title', sanitize_text_field($data['promo_title']));
            }
            // Save both language variants from the project editor; otherwise manual edits
            // to English campaign fields are silently discarded.
            foreach (array('promo_title_en', 'mailing_subject_en') as $text_field) {
                if (array_key_exists($text_field, $data)) {
                    self::save_meta($saved_project_id, $text_field, sanitize_text_field($data[$text_field]));
                }
            }
            foreach (array('mailing_text_en', 'pro_benefits_en') as $area_field) {
                if (array_key_exists($area_field, $data)) {
                    self::save_meta($saved_project_id, $area_field, sanitize_textarea_field($data[$area_field]));
                }
            }
            if (array_key_exists('product_page_slug', $data)) {
                self::save_meta($saved_project_id, 'product_page_slug', sanitize_title($data['product_page_slug']));
            }

            // Generate project-owned UA/EN templates immediately after the local save.
            // Remote GitHub/page work remains queued, but email templates need no network.
            if (class_exists('UAPM_Email_Templates') && is_callable(array('UAPM_Email_Templates', 'save_project_template'))) {
                UAPM_Email_Templates::save_project_template($saved_project_id);
            }
            if (function_exists('UAPM\\WebFinder\\cmsf_sync_project_templates')) {
                \UAPM\WebFinder\cmsf_sync_project_templates();
            }

            // Keep the save request short and reliable. GitHub API calls,
            // page generation, logos, menus and templates run in a background task.
            if (class_exists('UAPM_Advertising')) {
                try {
                    UAPM_Advertising::save_project_extras($saved_project_id, $data);
                } catch (Throwable $error) {
                    $sync_warnings[] = 'Рекламні налаштування: ' . $error->getMessage();
                }
            }
            if (class_exists('UAPM_Project_Automation') && is_callable(array('UAPM_Project_Automation', 'schedule_project_sync'))) {
                UAPM_Project_Automation::schedule_project_sync($saved_project_id, $data);
                self::save_meta($saved_project_id, 'project_sync_status', 'Синхронізацію GitHub, сторінки, меню та шаблонів поставлено в чергу.');
            }
            if ($sync_warnings) self::save_meta($saved_project_id, 'project_sync_warnings', implode("\n", $sync_warnings));
        }

        $redirect_args = array(
            'page' => 'uapm-projects',
            'uapm_notice' => 'success',
            'uapm_message' => rawurlencode(__('Проєкт успішно збережено.', 'ua-project-manager')),
        );
        if ($is_ajax) {
            $project_after_save = self::get($saved_project_id);
            wp_send_json_success(array(
                'message' => __('Проєкт збережено. Автоматичну синхронізацію поставлено в чергу.', 'ua-project-manager'),
                'project_id' => $saved_project_id,
                'product_page_url' => (string) self::get_meta($saved_project_id, 'product_page_url', ''),
                'logo_url' => $project_after_save ? (string) $project_after_save->logo_url : '',
                'github_asset_sync_status' => (string) self::get_meta($saved_project_id, 'github_asset_sync_status', ''),
                'product_page_generation_status' => (string) self::get_meta($saved_project_id, 'product_page_generation_status', ''),
                'project_sync_status' => (string) self::get_meta($saved_project_id, 'project_sync_status', ''),
                'warnings' => $sync_warnings,
            ));
        }
        if ($project_id) {
            $redirect_args['edit_project'] = $saved_project_id;
        }
        wp_safe_redirect(add_query_arg($redirect_args, admin_url('admin.php')));
        exit;
    }

    /**
     * Handle project archive request.
     */
    public static function handle_delete_project() {
        if (!self::can_manage()) {
            wp_die(esc_html__('Access denied.', 'ua-project-manager'));
        }

        self::verify_request('uapm_delete_project');

        $project_id = isset($_GET['project_id'])
            ? absint($_GET['project_id'])
            : 0;

        $result = self::delete($project_id);

        if (is_wp_error($result)) {
            self::redirect_with_notice('error', $result->get_error_message());
        }

        self::redirect_with_notice('success', __('Project archived successfully.', 'ua-project-manager'));
    }

    public static function handle_permanently_delete_project() {
        if (!self::can_manage()) wp_die('Access denied.');
        self::verify_request('uapm_permanently_delete_project');
        $project_id = isset($_GET['project_id']) ? absint($_GET['project_id']) : 0;
        $result = self::permanently_delete($project_id);
        if (is_wp_error($result)) self::redirect_with_notice('error', $result->get_error_message(), 'uapm-projects');
        self::redirect_with_notice('success', 'Проєкт і його пов’язані матеріали остаточно видалено.', 'uapm-projects');
    }

    /**
     * Handle plan create/update form.
     */
    public static function handle_save_plan() {
        if (!self::can_manage()) {
            wp_die(esc_html__('Access denied.', 'ua-project-manager'));
        }

        self::verify_request('uapm_save_plan');

        $data = isset($_POST['plan']) && is_array($_POST['plan'])
            ? wp_unslash($_POST['plan'])
            : array();

        if (isset($_POST['plan_id'])) {
            $data['id'] = absint($_POST['plan_id']);
        }

        $result = self::save_plan($data);

        if (is_wp_error($result)) {
            self::redirect_with_notice('error', $result->get_error_message());
        }

        self::redirect_with_notice('success', __('Plan saved successfully.', 'ua-project-manager'));
    }

    /**
     * Handle plan deletion request.
     */
    public static function handle_delete_plan() {
        if (!self::can_manage()) {
            wp_die(esc_html__('Access denied.', 'ua-project-manager'));
        }

        self::verify_request('uapm_delete_plan');

        $plan_id = isset($_GET['plan_id'])
            ? absint($_GET['plan_id'])
            : 0;

        $result = self::delete_plan($plan_id);

        if (is_wp_error($result)) {
            self::redirect_with_notice('error', $result->get_error_message());
        }

        self::redirect_with_notice('success', __('Plan deleted or deactivated successfully.', 'ua-project-manager'));
    }

    /**
     * Redirect to project admin page with a notice.
     *
     * @param string $type    Notice type.
     * @param string $message Notice message.
     */
    private static function redirect_with_notice($type, $message, $page = 'uapm') {
        $url = add_query_arg(
            array(
                'page' => sanitize_key($page),
                'uapm_notice' => sanitize_key($type),
                'uapm_message' => rawurlencode($message),
            ),
            admin_url('admin.php')
        );

        wp_safe_redirect($url);
        exit;
    }
}
