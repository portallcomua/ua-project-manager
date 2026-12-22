<?php
/**
 * One-time bulk migration for permanent GitHub download links.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_Download_Link_Migration {
    const MIGRATION_KEY = 'uapm_download_links_migration_1546';
    const CRON_HOOK = 'uapm_download_links_migration_batch';

    public static function init() {
        add_action('admin_init', array(__CLASS__, 'schedule_migration'), 40);
        add_action(self::CRON_HOOK, array(__CLASS__, 'process_batch'));
        add_shortcode('uapm_download_buttons', array(__CLASS__, 'render_download_buttons'));
    }

    public static function schedule_migration() {
        if (!current_user_can('manage_options') || !class_exists('UAPM_Projects')) {
            return;
        }
        if (get_option(self::MIGRATION_KEY . '_status') === 'completed') {
            return;
        }
        if (!is_array(get_option(self::MIGRATION_KEY . '_queue', null))) {
            $ids = array();
            $total = (int) UAPM_Projects::count();
            for ($offset = 0; $offset < $total; $offset += 200) {
                $projects = UAPM_Projects::get_all(array(
                    'limit' => 200,
                    'offset' => $offset,
                    'orderby' => 'id',
                    'order' => 'ASC',
                ));
                if (!$projects) {
                    break;
                }
                foreach ($projects as $project) {
                    $ids[] = absint($project->id);
                }
            }
            update_option(self::MIGRATION_KEY . '_queue', $ids, false);
            update_option(self::MIGRATION_KEY . '_total', count($ids), false);
            update_option(self::MIGRATION_KEY . '_processed', 0, false);
        }
        update_option(self::MIGRATION_KEY . '_status', 'running', false);
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time() + 10, self::CRON_HOOK);
        }
    }

    private static function is_latest_release_asset($url) {
        return is_string($url)
            && strpos($url, 'https://github.com/') === 0
            && strpos($url, '/releases/latest/download/') !== false;
    }

    private static function save_missing_link($project_id, $key, $url) {
        if (!self::is_latest_release_asset($url)) {
            return;
        }
        $current = (string) UAPM_Projects::get_meta($project_id, $key, '');
        if ($current === '') {
            UAPM_Projects::save_meta($project_id, $key, esc_url_raw($url));
        }
    }

    private static function migrate_project($project_id) {
        $project = UAPM_Projects::get($project_id);
        if (!$project || empty($project->github_repository) || !class_exists('UAPM_Product_Pages')) {
            return;
        }

        // Clear only legacy generated fallback URLs so the generator can resolve the real latest-release assets.
        // Explicit values in the dedicated permanent/free/PRO fields are always preserved.
        $manual_free = (string) UAPM_Projects::get_meta($project_id, 'permanent_download_url', '');
        if ($manual_free === '') $manual_free = (string) UAPM_Projects::get_meta($project_id, 'free_download_url', '');
        $legacy_free = (string) UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        if ($manual_free === '' && $legacy_free !== '' && !self::is_latest_release_asset($legacy_free)) {
            UAPM_Projects::save_meta($project_id, 'product_page_free_download', '');
        }
        $manual_pro = (string) UAPM_Projects::get_meta($project_id, 'pro_download_url', '');
        $legacy_pro = (string) UAPM_Projects::get_meta($project_id, 'product_page_pro_download', '');
        if ($manual_pro === '' && $legacy_pro !== '' && !self::is_latest_release_asset($legacy_pro)) {
            UAPM_Projects::save_meta($project_id, 'product_page_pro_download', '');
        }

        $result = UAPM_Product_Pages::generate($project_id);
        if (is_wp_error($result)) {
            UAPM_Projects::save_meta($project_id, 'download_links_sync_status', $result->get_error_message());
            return;
        }

        $free = (string) UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        $pro = (string) UAPM_Projects::get_meta($project_id, 'product_page_pro_download', '');

        self::save_missing_link($project_id, 'permanent_download_url', $free);
        self::save_missing_link($project_id, 'free_download_url', $free);
        self::save_missing_link($project_id, 'pro_download_url', $pro);

        // Keep the product-page fields aligned with a manually configured permanent URL.
        $permanent = (string) UAPM_Projects::get_meta($project_id, 'permanent_download_url', '');
        if ($permanent !== '' && self::is_latest_release_asset($permanent)) {
            UAPM_Projects::save_meta($project_id, 'product_page_free_download', $permanent);
        }
        self::insert_shortcode_into_product_posts($project_id);\n        UAPM_Projects::save_meta($project_id, 'download_links_sync_status', 'Посилання GitHub перевірено: ' . current_time('mysql'));
    }

    public static function process_batch() {
        $queue = get_option(self::MIGRATION_KEY . '_queue', array());
        if (!is_array($queue) || !$queue) {
            update_option(self::MIGRATION_KEY . '_status', 'completed', false);
            delete_option(self::MIGRATION_KEY . '_queue');
            return;
        }

        $batch = array_splice($queue, 0, 5);
        foreach ($batch as $project_id) {
            self::migrate_project(absint($project_id));
        }

        update_option(self::MIGRATION_KEY . '_queue', $queue, false);
        $processed = (int) get_option(self::MIGRATION_KEY . '_processed', 0) + count($batch);
        update_option(self::MIGRATION_KEY . '_processed', $processed, false);

        if ($queue) {
            wp_schedule_single_event(time() + 10, self::CRON_HOOK);
        } else {
            update_option(self::MIGRATION_KEY . '_status', 'completed', false);
            delete_option(self::MIGRATION_KEY . '_queue');
        }
    }

    private static function insert_shortcode_into_product_posts($project_id) {
        $posts = get_posts(array(
            'post_type' => 'any',
            'post_status' => array('publish', 'draft', 'pending', 'private'),
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_key' => '_uapm_project_id',
            'meta_value' => absint($project_id),
            'no_found_rows' => true,
        ));
        foreach ($posts as $post_id) {
            $post = get_post($post_id);
            if (!$post || strpos($post->post_content, '[uapm_download_buttons') !== false) {
                continue;
            }
            wp_update_post(wp_slash(array(
                'ID' => $post_id,
                'post_content' => rtrim($post->post_content) . "\n\n[uapm_download_buttons]\n",
            )));
        }
    }

    public static function render_download_buttons($atts = array()) {
        if (!class_exists('UAPM_Projects')) return '';
        $atts = shortcode_atts(array('project_id' => 0), $atts, 'uapm_download_buttons');
        $project_id = absint($atts['project_id']);
        if (!$project_id) $project_id = absint(get_post_meta(get_the_ID(), '_uapm_project_id', true));
        if (!$project_id) return '';

        $project = UAPM_Projects::get($project_id);
        if (!$project || empty($project->github_repository)) return '';

        $free = (string) UAPM_Projects::get_meta($project_id, 'permanent_download_url', '');
        if ($free === '') $free = (string) UAPM_Projects::get_meta($project_id, 'free_download_url', '');
        if ($free === '') $free = (string) UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        $pro = (string) UAPM_Projects::get_meta($project_id, 'pro_download_url', '');
        if ($pro === '') $pro = (string) UAPM_Projects::get_meta($project_id, 'product_page_pro_download', '');

        if ($free === '' && class_exists('UAPM_GitHub')) {
            $repo = UAPM_GitHub::normalize_repository($project->github_repository);
            if (!is_wp_error($repo)) $free = 'https://github.com/' . $repo . '/releases/latest';
        }
        if ($free === '') $free = 'https://github.com/' . trim($project->github_repository, '/') . '/releases/latest';

        $html = '<div class="uapm-github-download-actions">';
        $label = strpos($free, '/releases/latest/download/') !== false ? 'Скачати FREE з GitHub' : 'Переглянути останній реліз';
        $html .= '<a class="button uapm-download-free" href="' . esc_url($free) . '" target="_blank" rel="noopener noreferrer">' . esc_html($label) . '</a>';
        if ($pro !== '') $html .= ' <a class="button uapm-download-pro" href="' . esc_url($pro) . '" target="_blank" rel="noopener noreferrer">Скачати PRO</a>';
        return $html . '</div>';
    }
}\n