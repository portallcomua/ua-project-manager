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
    const MIGRATION_VERSION = '1.0.0';
    const CATEGORY_NAME = 'Проекти';

    public static function init() {
        add_action('admin_init', array(__CLASS__, 'maybe_migrate'), 30);
        add_action('uapm_project_created', array(__CLASS__, 'on_project_saved'), 30, 2);
        add_action('uapm_project_updated', array(__CLASS__, 'on_project_saved'), 30, 2);
    }

    public static function on_project_saved($project_id, $data = array()) {
        $project_id = absint($project_id);
        if (!$project_id || !class_exists('UAPM_Projects')) {
            return;
        }
        if (class_exists('UAPM_Email_Templates') && is_callable(array('UAPM_Email_Templates', 'save_project_template'))) {
            UAPM_Email_Templates::save_project_template($project_id);
        }
        self::sync_draft_post($project_id);
    }

    public static function maybe_migrate() {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (get_option('uapm_project_automation_migration') === self::MIGRATION_VERSION) {
            return;
        }
        if (!class_exists('UAPM_Projects')) {
            return;
        }

        $offset = 0;
        do {
            $projects = UAPM_Projects::get_all(array(
                'limit' => 200,
                'offset' => $offset,
                'orderby' => 'id',
                'order' => 'ASC',
            ));
            foreach ((array) $projects as $project) {
                self::on_project_saved((int) $project->id, (array) $project);
            }
            $count = count((array) $projects);
            $offset += 200;
        } while ($count === 200);

        update_option('uapm_project_automation_migration', self::MIGRATION_VERSION, false);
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
        if (!$post_id || !function_exists('wp_get_nav_menus') || !function_exists('wp_update_nav_menu_item')) {
            return;
        }
        $menus = wp_get_nav_menus();
        foreach ((array) $menus as $menu) {
            $items = wp_get_nav_menu_items($menu->term_id);
            if (!is_array($items)) {
                continue;
            }
            $parent_id = 0;
            $existing_item = 0;
            foreach ($items as $item) {
                if ((int) $item->object_id === (int) $post_id && $item->type === 'post_type' && $item->object === 'post') {
                    $existing_item = (int) $item->ID;
                }
                $parent_slug = sanitize_title((string) $item->title);\n                if (in_array($parent_slug, array('proekty', 'proekti', 'projects'), true)) {
                    $parent_id = (int) $item->ID;
                }
            }
            if (!$parent_id) {
                continue;
            }
            $args = array(
                'menu-item-title' => sanitize_text_field($project->name),
                'menu-item-object' => 'post',
                'menu-item-object-id' => (int) $post_id,
                'menu-item-type' => 'post_type',
                'menu-item-status' => 'publish',
                'menu-item-parent-id' => $parent_id,
            );
            wp_update_nav_menu_item($menu->term_id, $existing_item, $args);
        }
    }
}
