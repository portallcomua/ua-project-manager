<?php
/**
 * Project lifecycle automation: marketing templates, draft posts and menu children.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_Project_Automation {
    const MIGRATION_VERSION = '1.0.2';
    const CATEGORY_NAME = 'Проекти';

    public static function init() {
        add_action('transition_post_status', array(__CLASS__, 'handle_product_page_status_change'), 20, 3);
        add_action('admin_init', array(__CLASS__, 'maybe_migrate'), 30);
        add_action('admin_init', array(__CLASS__, 'schedule_assets_migration'), 31);
        add_action('uapm_process_project_assets_queue', array(__CLASS__, 'process_assets_migration'));
        add_action('uapm_project_created', array(__CLASS__, 'schedule_project_sync'), 30, 2);
        add_action('uapm_project_updated', array(__CLASS__, 'sync_project_menu'), 20, 1);
        add_action('uapm_project_updated', array(__CLASS__, 'schedule_project_sync'), 30, 2);
        add_action('uapm_project_archived', array(__CLASS__, 'sync_project_menu'), 30, 1);
        add_action('uapm_sync_single_project', array(__CLASS__, 'process_single_project_sync'), 10, 1);
        add_action('uapm_generate_project_graphics', array(__CLASS__, 'process_project_graphics'), 10, 1);
        add_action('uapm_process_project_menu_migration', array(__CLASS__, 'process_project_menu_migration'));
        add_filter('wp_nav_menu_objects', array(__CLASS__, 'filter_inactive_project_menu_items'), 20, 2);
    }

    /**
     * Keep every project item saved in WordPress menus, but show only active projects publicly.
     */
    public static function filter_inactive_project_menu_items($items, $args = null) {
        if (!is_array($items) || !class_exists('UAPM_Projects')) return $items;
        foreach ($items as $key => $item) {
            $object_id = absint($item->object_id ?? 0);
            if (!$object_id) continue;
            $project_id = absint(get_post_meta($object_id, '_uapm_project_id', true));
            if (!$project_id) continue;
            $project = UAPM_Projects::get($project_id);
            if (!$project || ($project->status ?? '') !== 'active') unset($items[$key]);
        }
        return array_values($items);
    }

    public static function sync_project_menu($project_id) {
        if (!class_exists('UAPM_Projects')) return;
        $project_id = absint($project_id);
        $project = UAPM_Projects::get($project_id);
        if (!$project) return;
        $posts = get_posts(array(
            'post_type' => 'post',
            'post_status' => array('draft', 'pending', 'private', 'publish'),
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_key' => '_uapm_project_id',
            'meta_value' => $project_id,
            'no_found_rows' => true,
        ));
        self::sync_menu_items($project, !empty($posts) ? absint($posts[0]) : 0);
    }

    public static function schedule_project_sync($project_id, $data = array()) {
        $project_id = absint($project_id);
        if (!$project_id) return;
        $args = array($project_id);
        if (!wp_next_scheduled('uapm_sync_single_project', $args)) {
            wp_schedule_single_event(time() + 5, 'uapm_sync_single_project', $args);
        }
    }

    /**
     * Queue branded logo and screenshot generation separately from normal
     * project synchronization so image API latency cannot block page/menu sync.
     */
    public static function schedule_project_graphics($project_id) {
        $project_id = absint($project_id);
        if (!$project_id || !class_exists('UAPM_Projects')) return;

        $generated_at = (string) UAPM_Projects::get_meta($project_id, 'ai_graphics_generated_at', '');
        if ($generated_at !== '') return;

        $attempted_at = (string) UAPM_Projects::get_meta($project_id, 'ai_graphics_attempted_at', '');
        $attempted_timestamp = $attempted_at !== '' ? strtotime($attempted_at) : 0;
        if ($attempted_timestamp && $attempted_timestamp > time() - DAY_IN_SECONDS) return;

        $args = array($project_id);
        if (!wp_next_scheduled('uapm_generate_project_graphics', $args)) {
            wp_schedule_single_event(time() + 15, 'uapm_generate_project_graphics', $args);
        }
    }

    /**
     * Background worker for AI repository graphics. Existing logos and
     * screenshots are preserved by UAPM_AI_Graphics; errors never block sync.
     */
    public static function process_project_graphics($project_id) {
        $project_id = absint($project_id);
        if (!$project_id || !class_exists('UAPM_Projects')) return;

        $lock = 'uapm_project_graphics_lock_' . $project_id;
        if (get_transient($lock)) {
            wp_schedule_single_event(time() + 60, 'uapm_generate_project_graphics', array($project_id));
            return;
        }
        set_transient($lock, 1, 15 * MINUTE_IN_SECONDS);

        try {
            $project = UAPM_Projects::get($project_id);
            if (!$project || ($project->status ?? '') === 'archived') return;

            UAPM_Projects::save_meta($project_id, 'ai_graphics_attempted_at', current_time('mysql'));
            if (!class_exists('UAPM_Code_Inspector') || !is_callable(array('UAPM_Code_Inspector', 'generate_project_graphics'))) {
                UAPM_Projects::save_meta($project_id, 'ai_graphics_status', 'failed');
                UAPM_Projects::save_meta($project_id, 'ai_graphics_error', 'Модуль автоматичної генерації графіки недоступний.');
                return;
            }

            $result = UAPM_Code_Inspector::generate_project_graphics($project_id);
            if (is_wp_error($result)) {
                UAPM_Projects::save_meta($project_id, 'ai_graphics_status', 'failed');
                UAPM_Projects::save_meta($project_id, 'ai_graphics_error', $result->get_error_message());
                return;
            }

            UAPM_Projects::save_meta($project_id, 'ai_graphics_error', '');
            if (!empty($result['assets'])) {
                UAPM_Projects::save_meta($project_id, 'ai_graphics_status', 'generated_review_required');
                UAPM_Projects::save_meta($project_id, 'ai_graphics_files', (array) $result['assets']);
                UAPM_Projects::save_meta($project_id, 'ai_graphics_generated_at', current_time('mysql'));
                if (class_exists('UAPM_Product_Pages') && is_callable(array('UAPM_Product_Pages', 'sync_project_featured_image_for_project'))) {
                    UAPM_Product_Pages::sync_project_featured_image_for_project($project_id);
                }
            } else {
                UAPM_Projects::save_meta($project_id, 'ai_graphics_status', sanitize_text_field($result['status'] ?? 'skipped'));
            }
        } catch (Throwable $error) {
            UAPM_Projects::save_meta($project_id, 'ai_graphics_status', 'failed');
            UAPM_Projects::save_meta($project_id, 'ai_graphics_error', $error->getMessage());
        } finally {
            delete_transient($lock);
        }
    }

    public static function process_single_project_sync($project_id) {
        $project_id = absint($project_id);
        if (!$project_id || !class_exists('UAPM_Projects')) return;
        $lock = 'uapm_project_sync_lock_' . $project_id;
        if (get_transient($lock)) {
            wp_schedule_single_event(time() + 60, 'uapm_sync_single_project', array($project_id));
            return;
        }
        set_transient($lock, 1, 180);
        try {
            $project = UAPM_Projects::get($project_id);
            if (!$project || ($project->status ?? '') === 'archived') return;

            self::prepare_project_assets($project_id);
            self::schedule_project_graphics($project_id);
            if (class_exists('UAPM_Product_Pages')) {
                $page_result = UAPM_Product_Pages::generate($project_id);
                UAPM_Projects::save_meta(
                    $project_id,
                    'product_page_generation_status',
                    is_wp_error($page_result) ? $page_result->get_error_message() : 'Сторінку продукту синхронізовано.'
                );
            }
            self::ensure_project_default_banner($project_id);
            self::on_project_saved($project_id, (array) $project, true);
            self::sync_project_menu($project_id);
            UAPM_Projects::save_meta($project_id, 'project_sync_status', 'Синхронізацію завершено: ' . current_time('mysql'));
        } catch (Throwable $error) {
            UAPM_Projects::save_meta($project_id, 'project_sync_status', 'Помилка синхронізації: ' . $error->getMessage());
            UAPM_Projects::save_meta($project_id, 'project_automation_status', $error->getMessage());
        } finally {
            delete_transient($lock);
        }
    }

    public static function prepare_project_assets($project_id) {
        $project_id = absint($project_id);
        if (!$project_id || !class_exists('UAPM_Projects')) return;
        self::ensure_github_assets($project_id);
    }

    public static function on_project_saved($project_id, $data = array(), $assets_prepared = false) {
        $project_id = absint($project_id);
        if (!$project_id || !class_exists('UAPM_Projects')) {
            return;
        }
        if (!$assets_prepared) self::ensure_github_assets($project_id);
        if (class_exists('UAPM_Email_Templates') && is_callable(array('UAPM_Email_Templates', 'save_project_template'))) {
            UAPM_Email_Templates::save_project_template($project_id);
        }
        self::sync_draft_post($project_id);
    }

    /**
     * Create a branded SVG icon and a screenshots folder guide in the linked
     * repository. Existing assets are never overwritten.
     */
    /**
     * Discover an existing repository logo without creating or modifying assets.
     * Logos and product screenshots are supplied manually by the site owner.
     */
    private static function ensure_github_assets($project_id) {
        if (!class_exists('UAPM_Projects')) return;
        $project = UAPM_Projects::get($project_id);
        if (!$project || empty($project->github_repository)) return;

        $repository = class_exists('UAPM_GitHub')
            ? UAPM_GitHub::normalize_repository($project->github_repository)
            : preg_replace('#^https?://github\\.com/#i', '', trim((string) $project->github_repository));
        $repository = is_wp_error($repository) ? '' : trim(preg_replace('/\\.git$/i', '', (string) $repository), '/');
        if (!preg_match('/^[A-Za-z0-9_.-]+\\/[A-Za-z0-9_.-]+$/', $repository)) {
            UAPM_Projects::save_meta($project_id, 'github_asset_sync_status', 'Некоректне посилання на GitHub.');
            return;
        }

        $github = class_exists('UAPM_GitHub') ? UAPM_GitHub::get_settings() : array();
        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $token = !empty($github['token']) ? trim((string) $github['token']) : trim((string) ($settings['github_token'] ?? ''));
        $branch = !empty($project->github_branch) ? sanitize_text_field($project->github_branch) : 'main';
        $headers = array(
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => 'UA-Project-Manager-Read-Only-Project-Assets',
        );
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . sanitize_text_field($token);
        }

        $base = 'https://api.github.com/repos/' . $repository . '/contents/';
        $candidates = array(
            'marketing-assets/icon.svg',
            'icon.ico',
            'icon.png',
            'logo.png',
            'logo.svg',
            'assets/icon.png',
            'assets/logo.png',
        );

        foreach ($candidates as $candidate_path) {
            $response = wp_remote_get($base . $candidate_path . '?ref=' . rawurlencode($branch), array(
                'timeout' => 10,
                'headers' => $headers,
            ));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
                continue;
            }

            $logo_url = 'https://raw.githubusercontent.com/' . $repository . '/' . rawurlencode($branch) . '/' . $candidate_path;
            if (empty($project->logo_url)) {
                global $wpdb;
                $wpdb->update(
                    $wpdb->prefix . 'uapm_projects',
                    array('logo_url' => esc_url_raw($logo_url)),
                    array('id' => absint($project_id)),
                    array('%s'),
                    array('%d')
                );
            }
            UAPM_Projects::save_meta($project_id, 'github_asset_sync_status', 'Знайдено наявний логотип у GitHub: ' . $candidate_path . '. Нові графічні файли автоматично не створюються.');
            return;
        }

        UAPM_Projects::save_meta(
            $project_id,
            'github_asset_sync_status',
            'Логотип не знайдено. Додайте власний логотип вручну; автоматичне створення логотипів і файлів для скриншотів вимкнено.'
        );
    }

    private static function github_write_token() {
        $github = class_exists('UAPM_GitHub') ? UAPM_GitHub::get_settings() : array();
        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        return !empty($github['token']) ? $github['token'] : ($settings['github_token'] ?? '');
    }

    /**
     * Backfill repository assets for projects that existed before this feature.
     * Runs one project per WP-Cron event to avoid long admin requests.
     */
    public static function schedule_assets_migration() {
        if (!current_user_can('manage_options') || !class_exists('UAPM_Projects')) return;
        $token = self::github_write_token();
        $token_hash = $token ? md5($token) : 'no-token';
        if (get_option('uapm_project_assets_migration') === '1.0.1'
            && get_option('uapm_project_assets_migration_token_hash') === $token_hash) return;
        if (wp_next_scheduled('uapm_process_project_assets_queue')) return;

        $ids = array();
        $total = UAPM_Projects::count();
        for ($offset = 0; $offset < $total; $offset += 200) {
            $projects = UAPM_Projects::get_all(array('limit' => 200, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC'));
            if (!$projects) break;
            foreach ((array) $projects as $project) {
                if (($project->status ?? '') !== 'archived') $ids[] = absint($project->id);
            }
        }
        update_option('uapm_project_assets_migration_token_hash', $token_hash, false);
        update_option('uapm_project_assets_migration_queue', $ids, false);
        if ($ids) {
            wp_schedule_single_event(time() + 5, 'uapm_process_project_assets_queue');
        } else {
            update_option('uapm_project_assets_migration', '1.0.1', false);
            update_option('uapm_project_automation_migration', self::MIGRATION_VERSION, false);
        }
    }

    private static function ensure_project_default_banner($project_id) {
        if (!class_exists('UAPM_Advertising') || !class_exists('UAPM_Projects')) return;
        $extras = UAPM_Advertising::get_project_extras($project_id);
        if (!empty($extras['project_banner_html'])) return;
        $project = UAPM_Projects::get($project_id);
        if (!$project) return;
        UAPM_Advertising::save_project_extras($project_id, array(
            'project_type' => $project->project_type,
            'project_banner_html' => '',
            'project_banner_visible' => 1,
            'all_projects_url' => $extras['all_projects_url'] ?? 'https://uaserver.pp.ua/',
            'all_projects_visible' => !empty($extras['all_projects_visible']),
            'ads_available' => !empty($extras['ads_available']),
            'adsense_enabled' => !empty($extras['adsense_enabled']),
        ));
    }

    public static function process_assets_migration() {
        $queue = get_option('uapm_project_assets_migration_queue', array());
        if (!is_array($queue) || !$queue) {
            update_option('uapm_project_assets_migration', '1.0.1', false);
            update_option('uapm_project_automation_migration', self::MIGRATION_VERSION, false);
            delete_option('uapm_project_assets_migration_queue');
            return;
        }

        $project_id = absint(array_shift($queue));
        if ($project_id) {
            $project = UAPM_Projects::get($project_id);
            if ($project && ($project->status ?? '') !== 'archived') {
                try {
                    self::prepare_project_assets($project_id);
                    if (class_exists('UAPM_Product_Pages')) {
                        $page_result = UAPM_Product_Pages::generate($project_id);
                        UAPM_Projects::save_meta(
                            $project_id,
                            'product_page_generation_status',
                            is_wp_error($page_result) ? $page_result->get_error_message() : 'Сторінку продукту синхронізовано.'
                        );
                    }
                    self::ensure_project_default_banner($project_id);
                    self::on_project_saved($project_id, (array) $project, true);
                    self::sync_project_menu($project_id);
                } catch (Throwable $error) {
                    UAPM_Projects::save_meta($project_id, 'project_automation_status', $error->getMessage());
                }
            }
        }

        update_option('uapm_project_assets_migration_queue', $queue, false);
        if ($queue) {
            wp_schedule_single_event(time() + 10, 'uapm_process_project_assets_queue');
        } else {
            update_option('uapm_project_assets_migration', '1.0.1', false);
            update_option('uapm_project_automation_migration', self::MIGRATION_VERSION, false);
            delete_option('uapm_project_assets_migration_queue');
        }
    }

    public static function maybe_migrate() {
        if (!current_user_can('manage_options')
            || !class_exists('UAPM_Projects')
            || get_option('uapm_project_automation_migration') === self::MIGRATION_VERSION) {
            return;
        }
        // Reuse the throttled one-project-per-cron migration queue. Never run
        // hundreds of GitHub requests and page/template writes in one admin load.
        self::schedule_assets_migration();
        self::schedule_project_menu_migration();
    }

    /** One-time cleanup and alphabetization of existing Projects menu entries. */
    private static function schedule_project_menu_migration() {
        if (get_option('uapm_project_menu_migration') === self::MIGRATION_VERSION
            || wp_next_scheduled('uapm_process_project_menu_migration')) return;
        $ids = array();
        $total = UAPM_Projects::count();
        for ($offset = 0; $offset < $total; $offset += 200) {
            $projects = UAPM_Projects::get_all(array('limit' => 200, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC'));
            if (!$projects) break;
            foreach ((array) $projects as $project) $ids[] = absint($project->id);
        }
        update_option('uapm_project_menu_migration_queue', $ids, false);
        if ($ids) wp_schedule_single_event(time() + 5, 'uapm_process_project_menu_migration');
        else {
            self::sort_all_projects_submenus();
            update_option('uapm_project_menu_migration', self::MIGRATION_VERSION, false);
            update_option('uapm_project_automation_migration', self::MIGRATION_VERSION, false);
        }
    }

    public static function process_project_menu_migration() {
        $queue = get_option('uapm_project_menu_migration_queue', array());
        if (!is_array($queue)) $queue = array();
        $batch = array_splice($queue, 0, 25);
        foreach ($batch as $project_id) self::sync_project_menu(absint($project_id));
        update_option('uapm_project_menu_migration_queue', $queue, false);
        if ($queue) {
            wp_schedule_single_event(time() + 5, 'uapm_process_project_menu_migration');
            return;
        }
        self::sort_all_projects_submenus();
        update_option('uapm_project_menu_migration', self::MIGRATION_VERSION, false);
        update_option('uapm_project_automation_migration', self::MIGRATION_VERSION, false);
        delete_option('uapm_project_menu_migration_queue');
    }

    private static function sort_all_projects_submenus() {
        if (!function_exists('wp_get_nav_menus')) return;
        $category = get_term_by('slug', 'proekty', 'category');
        if (!$category) $category = get_term_by('name', 'Проекти', 'category');
        $category_id = $category ? absint($category->term_id) : 0;
        foreach ((array) wp_get_nav_menus() as $menu) {
            $items = wp_get_nav_menu_items($menu->term_id);
            $parent_id = 0;
            foreach ((array) $items as $item) {
                $is_parent = ($item->type === 'taxonomy' && $item->object === 'category' && $category_id && absint($item->object_id) === $category_id);
                if (in_array(sanitize_title((string) $item->title), array('proekty','proekti','projects'), true)) $is_parent = true;
                if ($is_parent) { $parent_id = absint($item->ID); break; }
            }
            if ($parent_id) self::sort_projects_submenu($menu->term_id, $parent_id);
        }
    }

    private static function category_id() {
        $term = term_exists(self::CATEGORY_NAME, 'category');
        if (!$term) {
            $term = term_exists('Проєкти', 'category');
        }
        if (!$term) {
            $term = wp_insert_term(self::CATEGORY_NAME, 'category', array('slug' => 'proekty'));
        }
        if (is_wp_error($term) || !$term) {
            return 0;
        }
        return (int) (is_array($term) ? $term['term_id'] : $term);
    }

    private static function generated_post_content($project, $category_id) {
        if (class_exists('UAPM_Email_Templates')) {
            $template = UAPM_Email_Templates::get('project_' . absint($project->id) . '_uk');
            if (is_array($template) && !empty($template['body'])) {
                return wp_kses_post($template['body']);
            }
        }
        $content = '';
        if (!empty($project->logo_url)) {
            $content .= '<p><img src="' . esc_url($project->logo_url) . '" alt="' . esc_attr($project->name) . '" style="max-width:180px;height:auto"></p>';
        }
        $description = trim((string) $project->description);
        if ($description !== '') {
            $content .= '<p>' . esc_html($description) . '</p>';
        }
        $short = (string) UAPM_Projects::get_meta($project->id, 'promo_short', '');
        if ($short !== '') {
            $content .= '<p>' . nl2br(esc_html($short)) . '</p>';
        }
        $benefits = (string) UAPM_Projects::get_meta($project->id, 'pro_benefits', '');
        if ($benefits !== '') {
            $content .= '<h2>Переваги PRO</h2><p>' . nl2br(esc_html($benefits)) . '</p>';
        }
        if (!empty($project->website_url)) {
            $content .= '<p><a href="' . esc_url($project->website_url) . '">' . esc_html($project->website_url) . '</a></p>';
        }
        if (!empty($project->github_repository)) {
            $content .= '<p><a href="' . esc_url($project->github_repository) . '">GitHub</a></p>';
        }
        $page_url = (string) UAPM_Projects::get_meta($project->id, 'product_page_url', '');
        if ($page_url !== '') {
            $content .= '<p><a href="' . esc_url($page_url) . '">Сторінка продукту</a></p>';
        }
        return wp_kses_post($content);
    }

    private static function sync_draft_post($project_id) {
        $project_id = absint($project_id);
        if (!$project_id || !class_exists('UAPM_Product_Pages')) return 0;
        $post_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        $post = $post_id ? get_post($post_id) : null;
        if ($post && $post->post_type === 'post') return $post_id;
        $result = UAPM_Product_Pages::generate($project_id);
        return is_wp_error($result) ? 0 : absint($result);
    }

    private static function sync_menu_items($project, $post_id) {
        if (!function_exists('wp_get_nav_menus') || !function_exists('wp_update_nav_menu_item')) return;
        $project_id = absint($project->id);
        $post_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', $post_id));
        $post = $post_id ? get_post($post_id) : null;
        if (!$post || $post->post_type !== 'post') {
            self::remove_project_menu_links($post_id, 0, $project_id);
            return;
        }
        // Only active UAPM projects belong in the Projects navigation menu.
        // Removing the menu item never deletes the project or its product post.
        if (($project->status ?? '') !== 'active') {
            self::remove_project_menu_links($post_id, 0, $project_id);
            return;
        }
        $category = get_term_by('slug', 'proekty', 'category');
        if (!$category) $category = get_term_by('name', 'Проекти', 'category');
        $category_id = $category ? absint($category->term_id) : 0;
        foreach ((array) wp_get_nav_menus() as $menu) {
            $items = wp_get_nav_menu_items($menu->term_id);
            if (!is_array($items)) $items = array();
            $parent_id = 0;
            $existing_item = 0;
            $duplicates = array();
            foreach ($items as $item) {
                $is_projects_parent = ($item->type === 'taxonomy' && $item->object === 'category' && $category_id && absint($item->object_id) === $category_id);
                if (in_array(sanitize_title((string) $item->title), array('proekty','proekti','projects'), true)) $is_projects_parent = true;
                if ($is_projects_parent && !$parent_id) $parent_id = absint($item->ID);
                $object_id = absint($item->object_id);
                $item_project_id = absint(get_post_meta($object_id, '_uapm_project_id', true));
                $same_project = ($item_project_id === $project_id) || ($item->type === 'post_type' && in_array($item->object, array('post','page'), true) && $object_id === $post_id);
                $custom_query = array();
                $custom_query_string = (string) parse_url((string) $item->url, PHP_URL_QUERY);
                if ($custom_query_string !== '') parse_str($custom_query_string, $custom_query);
                $custom_url_id = absint($custom_query['page_id'] ?? $custom_query['p'] ?? 0);
                $same_custom_url = ($item->type === 'custom' && (
                    untrailingslashit((string) $item->url) === untrailingslashit(get_permalink($post_id))
                    || $custom_url_id === $post_id
                    || (function_exists('url_to_postid') && url_to_postid((string) $item->url) === $post_id)
                ));
                if (($same_project && $item->type === 'post_type' && $item->object === 'post') || $same_custom_url) {
                    if (!$existing_item) $existing_item = absint($item->ID);
                    else $duplicates[] = absint($item->ID);
                } elseif ($same_project && $item->type === 'post_type' && $item->object === 'page') {
                    $duplicates[] = absint($item->ID);
                }
            }
            foreach ($duplicates as $duplicate_id) wp_delete_post($duplicate_id, true);
            if (!$parent_id && $category_id) {
                $parent_id = absint(wp_update_nav_menu_item($menu->term_id, 0, array(
                    'menu-item-title' => 'Проекти',
                    'menu-item-object' => 'category',
                    'menu-item-object-id' => $category_id,
                    'menu-item-type' => 'taxonomy',
                    'menu-item-status' => 'publish',
                )));
            }
            if (!$parent_id) continue;
            $was_new_item = !$existing_item;
            $saved_item_id = wp_update_nav_menu_item($menu->term_id, $existing_item, array(
                'menu-item-title' => sanitize_text_field($project->name),
                'menu-item-object' => 'post',
                'menu-item-object-id' => $post_id,
                'menu-item-type' => 'post_type',
                'menu-item-status' => 'publish',
                'menu-item-parent-id' => $parent_id,
            ));
            // New active projects are added without reordering existing items.
            // This preserves any custom order saved in Appearance > Menus.
        }
    }

    private static function sort_projects_submenu($menu_id, $parent_id) {
        $items = wp_get_nav_menu_items(absint($menu_id), array('orderby' => 'menu_order', 'order' => 'ASC'));
        if (!is_array($items)) return;
        $children = array();
        $positions = array();
        foreach ($items as $item) {
            if (absint($item->menu_item_parent) === absint($parent_id)) {
                $children[] = $item;
                $positions[] = absint($item->menu_order);
            }
        }
        if (count($children) < 2) return;
        if (class_exists('Collator')) {
            $collator = new Collator('uk_UA');
            usort($children, static function ($a, $b) use ($collator) {
                return $collator->compare((string) $a->title, (string) $b->title);
            });
        } else {
            usort($children, static function ($a, $b) {
                $left = function_exists('remove_accents') ? remove_accents((string) $a->title) : (string) $a->title;
                $right = function_exists('remove_accents') ? remove_accents((string) $b->title) : (string) $b->title;
                return strnatcasecmp($left, $right);
            });
        }
        // Reuse only the existing child positions. Top-level menu order and other
        // menu groups are therefore not shifted by sorting the Projects submenu.
        sort($positions, SORT_NUMERIC);
        foreach ($children as $index => $child) {
            wp_update_post(array('ID' => absint($child->ID), 'menu_order' => $positions[$index]));
        }
    }

    private static function remove_project_menu_links($product_page_id, $post_id = 0, $project_id = 0) {
        if (!function_exists('wp_get_nav_menus')) return;
        foreach ((array) wp_get_nav_menus() as $menu) {
            $items = wp_get_nav_menu_items($menu->term_id);
            foreach ((array) $items as $item) {
                $item_project_id = absint(get_post_meta((int) $item->object_id, '_uapm_project_id', true));
                $is_product_link = ($product_page_id && $item->type === 'post_type' && in_array($item->object, array('page','post'), true) && (int) $item->object_id === (int) $product_page_id)
                    || ($project_id && $item->type === 'post_type' && in_array($item->object, array('page','post'), true) && $item_project_id === $project_id);
                $is_legacy_draft_link = $item->type === 'post_type' && $item->object === 'post'
                    && (($post_id && (int) $item->object_id === (int) $post_id) || ($project_id && $item_project_id === $project_id));
                if ($is_product_link || $is_legacy_draft_link) wp_delete_post((int) $item->ID, true);
            }
        }
    }

    public static function handle_product_page_status_change($new_status, $old_status, $post) {
        if (!$post || !in_array($post->post_type, array('page','post'), true)) return;
        $project_id = absint(get_post_meta($post->ID, '_uapm_project_id', true));
        if (!$project_id) return;
        self::sync_project_menu($project_id);
    }}
