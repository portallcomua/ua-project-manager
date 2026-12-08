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
    const MIGRATION_VERSION = '1.0.1';
    const CATEGORY_NAME = 'Проекти';

    public static function init() {
        add_action('transition_post_status', array(__CLASS__, 'handle_product_page_status_change'), 20, 3);
        add_action('admin_init', array(__CLASS__, 'maybe_migrate'), 30);
        add_action('admin_init', array(__CLASS__, 'schedule_assets_migration'), 31);
        add_action('uapm_process_project_assets_queue', array(__CLASS__, 'process_assets_migration'));
        add_action('uapm_project_created', array(__CLASS__, 'schedule_project_sync'), 30, 2);
        add_action('uapm_project_updated', array(__CLASS__, 'schedule_project_sync'), 30, 2);
        add_action('uapm_sync_single_project', array(__CLASS__, 'process_single_project_sync'), 10, 1);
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
        $token = !empty($github['token']) ? $github['token'] : ($settings['github_token'] ?? '');
        if (!$token) {
            UAPM_Projects::save_meta($project_id, 'github_asset_sync_status', 'Для створення файлів у GitHub потрібен токен із правом Contents: Read and write.');
            return;
        }
        $branch = !empty($project->github_branch) ? sanitize_text_field($project->github_branch) : 'main';
        $headers = array(
            'Authorization' => 'Bearer ' . sanitize_text_field($token),
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => 'UA-Project-Manager-Project-Assets',
            'Content-Type' => 'application/json',
        );
        $base = 'https://api.github.com/repos/' . $repository . '/contents/';
        $icon_path = 'marketing-assets/icon.svg';
        $icon_url = 'https://raw.githubusercontent.com/' . $repository . '/' . rawurlencode($branch) . '/' . $icon_path;
        $check = wp_remote_get($base . $icon_path . '?ref=' . rawurlencode($branch), array('timeout' => 12, 'headers' => $headers));
        if (!is_wp_error($check) && (int) wp_remote_retrieve_response_code($check) === 200) {
            if (empty($project->logo_url)) {
                global $wpdb;
                $wpdb->update($wpdb->prefix . 'uapm_projects', array('logo_url' => esc_url_raw($icon_url)), array('id' => absint($project_id)), array('%s'), array('%d'));
            }
            UAPM_Projects::save_meta($project_id, 'github_asset_sync_status', 'Логотип знайдено в GitHub.');
        } elseif (!is_wp_error($check) && (int) wp_remote_retrieve_response_code($check) === 404) {
            $existing_logo_path = '';
            foreach (array('icon.ico', 'icon.png', 'logo.png', 'logo.svg', 'assets/icon.png', 'assets/logo.png') as $candidate_path) {
                $candidate_url = $base . $candidate_path . '?ref=' . rawurlencode($branch);
                $candidate_check = wp_remote_get($candidate_url, array('timeout' => 8, 'headers' => $headers));
                if (!is_wp_error($candidate_check) && (int) wp_remote_retrieve_response_code($candidate_check) === 200) {
                    $existing_logo_path = $candidate_path;
                    break;
                }
            }
            if ($existing_logo_path !== '') {
                $existing_logo_url = 'https://raw.githubusercontent.com/' . $repository . '/' . rawurlencode($branch) . '/' . $existing_logo_path;
                if (empty($project->logo_url)) {
                    global $wpdb;
                    $wpdb->update($wpdb->prefix . 'uapm_projects', array('logo_url' => esc_url_raw($existing_logo_url)), array('id' => absint($project_id)), array('%s'), array('%d'));
                }
                UAPM_Projects::save_meta($project_id, 'github_asset_sync_status', 'Використовується наявний логотип із GitHub: ' . $existing_logo_path);
            } else {
            $name = trim((string) $project->name);
            $words = preg_split('/\\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
            $initials = '';
            foreach (array_slice((array) $words, 0, 2) as $word) {
                $initials .= function_exists('mb_substr') ? mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8') : strtoupper(substr($word, 0, 1));
            }
            if ($initials === '') $initials = 'UA';
            $initials = htmlspecialchars($initials, ENT_QUOTES, 'UTF-8');
            $color = '#' . substr(md5($repository), 0, 6);
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop stop-color="' . $color . '"/><stop offset="1" stop-color="#172554"/></linearGradient></defs><rect width="512" height="512" rx="112" fill="url(#g)"/><circle cx="256" cy="256" r="178" fill="none" stroke="#fff" stroke-opacity=".22" stroke-width="8"/><text x="256" y="292" text-anchor="middle" font-family="Arial,sans-serif" font-size="176" font-weight="700" fill="#fff">' . $initials . '</text></svg>';
            $payload = array('message' => 'Add generated UAServer project icon', 'content' => base64_encode($svg), 'branch' => $branch);
            $write = wp_remote_request($base . $icon_path, array('method' => 'PUT', 'timeout' => 20, 'headers' => $headers, 'body' => wp_json_encode($payload)));
            if (!is_wp_error($write) && in_array((int) wp_remote_retrieve_response_code($write), array(200, 201), true)) {
                global $wpdb;
                $wpdb->update($wpdb->prefix . 'uapm_projects', array('logo_url' => esc_url_raw($icon_url)), array('id' => absint($project_id)), array('%s'), array('%d'));
                UAPM_Projects::save_meta($project_id, 'github_asset_sync_status', 'Створено SVG-логотип у GitHub.');
                delete_transient('uapm_project_logo_' . md5(strtolower($repository . ':' . $branch)));
            } else {
                UAPM_Projects::save_meta($project_id, 'github_asset_sync_status', 'Не вдалося створити логотип у GitHub. Перевірте права токена Contents: Read and write.');
            }
            }
        } else {
            UAPM_Projects::save_meta($project_id, 'github_asset_sync_status', 'Не вдалося перевірити GitHub-репозиторій.');
        }

        $guide_path = 'marketing-assets/screenshots/README.md';
        $guide_check = wp_remote_get($base . $guide_path . '?ref=' . rawurlencode($branch), array('timeout' => 12, 'headers' => $headers));
        if (!is_wp_error($guide_check) && (int) wp_remote_retrieve_response_code($guide_check) === 404) {
            $guide = "Додайте сюди реальні скриншоти продукту у форматах PNG, JPG або WebP.\n\nUA Project Manager автоматично підтягує зображення з цієї папки на сторінку продукту та показує галерею з переглядом у великому розмірі. Не додавайте макети, які не відповідають реальному інтерфейсу продукту.\n";
            $payload = array('message' => 'Add product screenshots folder guide', 'content' => base64_encode($guide), 'branch' => $branch);
            wp_remote_request($base . $guide_path, array('method' => 'PUT', 'timeout' => 20, 'headers' => $headers, 'body' => wp_json_encode($payload)));
        }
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
        $project = UAPM_Projects::get($project_id);
        if (!$project) {
            return 0;
        }
        $category_id = self::category_id();
        if (!$category_id) {
            return 0;
        }

        $existing = get_posts(array(
            'post_type' => 'post',
            'post_status' => array('draft', 'pending', 'private', 'publish'),
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_key' => '_uapm_project_id',
            'meta_value' => $project_id,
            'no_found_rows' => true,
        ));
        $post_id = !empty($existing) ? (int) $existing[0] : 0;
        $content = self::generated_post_content($project, $category_id);
        $snapshot = get_option('uapm_project_post_generated_snapshots', array());
        $current = $post_id ? get_post($post_id) : null;

        $data = array(
            'post_type' => 'post',
            'post_status' => 'draft',
            'post_title' => sanitize_text_field($project->name),
            'post_content' => $content,
            'post_category' => array($category_id),
        );

        if ($current) {
            $last_generated = isset($snapshot[$project_id]) ? (string) $snapshot[$project_id] : '';
            if ($last_generated !== '' && (string) $current->post_content !== $last_generated) {
                // A human edited this draft: keep their text intact.
                self::sync_menu_items($project, $post_id);
                return $post_id;
            }
            $data['ID'] = $post_id;
            $saved_id = wp_update_post(wp_slash($data), true);
        } else {
            $saved_id = wp_insert_post(wp_slash($data), true);
            if (!is_wp_error($saved_id) && $saved_id) {
                update_post_meta($saved_id, '_uapm_project_id', $project_id);
            }
        }

        if (is_wp_error($saved_id) || !$saved_id) {
            return 0;
        }
        $snapshot[$project_id] = $content;
        update_option('uapm_project_post_generated_snapshots', $snapshot, false);
        self::sync_menu_items($project, (int) $saved_id);
        return (int) $saved_id;
    }

    private static function sync_menu_items($project, $post_id) {
        if (!function_exists('wp_get_nav_menus') || !function_exists('wp_update_nav_menu_item')) return;
        $project_id = absint($project->id);
        $product_page_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        if (!$product_page_id || get_post_type($product_page_id) !== 'page' || get_post_status($product_page_id) !== 'publish') {
            // Only published product pages may appear in public navigation.
            self::remove_project_menu_links($product_page_id, $post_id, $project_id);
            return;
        }
        $menus = wp_get_nav_menus();
        foreach ((array) $menus as $menu) {
            $items = wp_get_nav_menu_items($menu->term_id);
            if (!is_array($items)) continue;
            $parent_id = 0;
            $existing_item = 0;
            $duplicate_items = array();
            foreach ($items as $item) {
                $parent_slug = sanitize_title((string) $item->title);
                if (in_array($parent_slug, array('proekty', 'proekti', 'projects'), true)) $parent_id = (int) $item->ID;
                $item_project_id = absint(get_post_meta((int) $item->object_id, '_uapm_project_id', true));
                if ($item->type === 'post_type' && $item->object === 'post' && $item_project_id === $project_id) {
                    // Legacy generated project posts are drafts and must never appear in public menus.
                    wp_delete_post((int) $item->ID, true);
                    continue;
                }
                if ($item->type === 'post_type' && $item->object === 'page' && $item_project_id === $project_id
                    && get_post_status((int) $item->object_id) !== 'publish') {
                    wp_delete_post((int) $item->ID, true);
                    continue;
                }
                if ($product_page_id && $item->type === 'post_type' && $item->object === 'page' && (int) $item->object_id === $product_page_id) {
                    if (!$existing_item) $existing_item = (int) $item->ID;
                    else $duplicate_items[] = (int) $item->ID;
                }
            }
            foreach ($duplicate_items as $duplicate_id) wp_delete_post($duplicate_id, true);
            if (!$parent_id) continue;
            $args = array(
                'menu-item-title' => sanitize_text_field($project->name),
                'menu-item-object' => 'page',
                'menu-item-object-id' => $product_page_id,
                'menu-item-type' => 'post_type',
                'menu-item-status' => 'publish',
                'menu-item-parent-id' => $parent_id,
            );
            wp_update_nav_menu_item($menu->term_id, $existing_item, $args);
        }
    }

    private static function remove_project_menu_links($product_page_id, $post_id = 0, $project_id = 0) {
        if (!function_exists('wp_get_nav_menus')) return;
        foreach ((array) wp_get_nav_menus() as $menu) {
            $items = wp_get_nav_menu_items($menu->term_id);
            foreach ((array) $items as $item) {
                $item_project_id = absint(get_post_meta((int) $item->object_id, '_uapm_project_id', true));
                $is_product_link = ($product_page_id && $item->type === 'post_type' && $item->object === 'page' && (int) $item->object_id === (int) $product_page_id)
                    || ($project_id && $item->type === 'post_type' && $item->object === 'page' && $item_project_id === $project_id);
                $is_legacy_draft_link = $item->type === 'post_type' && $item->object === 'post'
                    && (($post_id && (int) $item->object_id === (int) $post_id) || ($project_id && $item_project_id === $project_id));
                if ($is_product_link || $is_legacy_draft_link) wp_delete_post((int) $item->ID, true);
            }
        }
    }

    public static function handle_product_page_status_change($new_status, $old_status, $post) {
        if (!$post || $post->post_type !== 'page') return;
        $project_id = absint(get_post_meta($post->ID, '_uapm_project_id', true));
        if (!$project_id) return;
        if ($new_status !== 'publish') {
            self::remove_project_menu_links((int) $post->ID, 0, $project_id);
            return;
        }
        self::sync_project_menu($project_id);
    }}
