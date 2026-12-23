<?php
/**
 * One-time bulk migration for permanent GitHub download links and product-page buttons.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_Download_Link_Migration {
    const MIGRATION_KEY = 'uapm_product_pages_standardized_1553';
    const CRON_HOOK = 'uapm_product_pages_standardization_batch_1553';

    public static function init() {
        add_action('admin_init', array(__CLASS__, 'schedule_migration'), 40);
        add_action(self::CRON_HOOK, array(__CLASS__, 'process_batch'));
        add_shortcode('uapm_download_buttons', array(__CLASS__, 'render_download_buttons'));
    }

    public static function schedule_migration() {
        if (!current_user_can('manage_options') || !class_exists('UAPM_Projects')) return;
        if (get_option(self::MIGRATION_KEY . '_status') === 'completed') return;
        if (!is_array(get_option(self::MIGRATION_KEY . '_queue', null))) {
            $ids = array();
            $total = (int) UAPM_Projects::count();
            for ($offset = 0; $offset < $total; $offset += 200) {
                $projects = UAPM_Projects::get_all(array('limit'=>200,'offset'=>$offset,'orderby'=>'id','order'=>'ASC'));
                if (!$projects) break;
                foreach ($projects as $project) $ids[] = absint($project->id);
            }
            update_option(self::MIGRATION_KEY . '_queue', $ids, false);
            update_option(self::MIGRATION_KEY . '_total', count($ids), false);
            update_option(self::MIGRATION_KEY . '_processed', 0, false);
        }
        update_option(self::MIGRATION_KEY . '_status', 'running', false);
        if (!wp_next_scheduled(self::CRON_HOOK)) wp_schedule_single_event(time() + 10, self::CRON_HOOK);
        // Advance one batch during admin requests too; do not rely only on WP-Cron traffic.
        self::process_batch();
    }

    private static function is_latest_release_asset($url) {
        return is_string($url) && strpos($url, 'https://github.com/') === 0 && strpos($url, '/releases/latest/download/') !== false;
    }

    private static function save_missing_link($project_id, $key, $url) {
        if (!self::is_latest_release_asset($url)) return;
        if ((string) UAPM_Projects::get_meta($project_id, $key, '') === '') {
            UAPM_Projects::save_meta($project_id, $key, esc_url_raw($url));
        }
    }

    private static function migrate_project($project_id) {
        $project = UAPM_Projects::get($project_id);
        if (!$project || empty($project->github_repository) || !class_exists('UAPM_Product_Pages')) return;

        $manual_free = (string) UAPM_Projects::get_meta($project_id, 'permanent_download_url', '');
        if ($manual_free === '') $manual_free = (string) UAPM_Projects::get_meta($project_id, 'free_download_url', '');
        $legacy_free = (string) UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        if ($manual_free === '' && $legacy_free !== '' && !self::is_latest_release_asset($legacy_free)) {
            UAPM_Projects::save_meta($project_id, 'product_page_free_download', '');
        }

        $result = UAPM_Product_Pages::generate($project_id);
        if (is_wp_error($result)) {
            UAPM_Projects::save_meta($project_id, 'download_links_sync_status', $result->get_error_message());
            return;
        }

        // Replace legacy/manual shortcode clutter with one canonical layout.
        // Preserve the previous content once as a post-meta backup.
        $post_id = absint($result);
        $post = $post_id ? get_post($post_id) : null;
        if ($post && in_array($post->post_type, array('post','page'), true)) {
            $backup_key = '_uapm_pre_standardization_content_1553';
            if (!metadata_exists('post', $post_id, $backup_key)) {
                update_post_meta($post_id, $backup_key, (string) $post->post_content);
            }
            $canonical = array(
                '[uapm_project_field id="' . absint($project_id) . '" field="hero_image"]',
                '[uapm_project_field id="' . absint($project_id) . '" field="description"]',
                '[uapm_project_screenshots id="' . absint($project_id) . '"]',
                '[uapm_project_field id="' . absint($project_id) . '" field="free_pro"]',
                '[uapm_project_field id="' . absint($project_id) . '" field="price"]',
                '[uapm_download_buttons project_id="' . absint($project_id) . '"]',
                '[uapm_project_field id="' . absint($project_id) . '" field="privat_discount_payment"]',
            );
            $canonical_content = implode("\\n\\n", $canonical);
            wp_update_post(wp_slash(array('ID'=>$post_id,'post_content'=>$canonical_content)));
            update_post_meta($post_id, '_uapm_generated_content_hash', hash('sha256', $canonical_content));
            update_post_meta($post_id, '_uapm_modular_layout_version', '1.5.53');
            update_post_meta($post_id, '_uapm_generated_by', 'ua-project-manager');
        }

        $latest = (string) UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        self::save_missing_link($project_id, 'permanent_download_url', $latest);
        self::save_missing_link($project_id, 'free_download_url', $latest);
        UAPM_Projects::save_meta($project_id, 'download_links_sync_status', 'Посилання та сторінку продукту перевірено: ' . current_time('mysql'));
    }

    public static function process_batch() {
        $lock_key = self::MIGRATION_KEY . '_lock';
        if (get_transient($lock_key)) return;
        set_transient($lock_key, 1, 120);
        $queue = get_option(self::MIGRATION_KEY . '_queue', array());
        if (!is_array($queue) || !$queue) {
            update_option(self::MIGRATION_KEY . '_status', 'completed', false);
            delete_option(self::MIGRATION_KEY . '_queue');
            delete_transient($lock_key);
            return;
        }
        $batch = array_splice($queue, 0, 5);
        foreach ($batch as $project_id) self::migrate_project(absint($project_id));
        update_option(self::MIGRATION_KEY . '_queue', $queue, false);
        $processed = (int) get_option(self::MIGRATION_KEY . '_processed', 0) + count($batch);
        update_option(self::MIGRATION_KEY . '_processed', $processed, false);
        if ($queue) {
            wp_schedule_single_event(time() + 10, self::CRON_HOOK);
        } else {
            update_option(self::MIGRATION_KEY . '_status', 'completed', false);
            delete_option(self::MIGRATION_KEY . '_queue');
        }
        delete_transient($lock_key);
    }

    private static function insert_shortcode_into_product_posts($project_id) {
        $posts = get_posts(array(
            'post_type'=>array('post','page'),
            'post_status'=>array('publish','draft','pending','private'),
            'posts_per_page'=>-1,
            'fields'=>'ids',
            'meta_key'=>'_uapm_project_id',
            'meta_value'=>absint($project_id),
            'no_found_rows'=>true,
        ));
        $required = array(
            '[uapm_project_field id="' . absint($project_id) . '" field="free_pro"]',
            '[uapm_project_field id="' . absint($project_id) . '" field="price"]',
            '[uapm_project_field id="' . absint($project_id) . '" field="buy_button"]',
            '[uapm_download_buttons project_id="' . absint($project_id) . '"]',
            '[uapm_project_field id="' . absint($project_id) . '" field="privat_discount_payment"]',
        );
        foreach ($posts as $post_id) {
            $post = get_post($post_id);
            if (!$post) continue;
            $content = (string) $post->post_content;
            $missing = array();
            foreach ($required as $shortcode) {
                if (strpos($shortcode, 'uapm_download_buttons') !== false) {
                    $present = strpos($content, '[uapm_download_buttons') !== false;
                } else {
                    preg_match('/field="([^"]+)"/', $shortcode, $match);
                    $field = isset($match[1]) ? preg_quote($match[1], '/') : '';
                    $present = $field !== '' && preg_match('/\\[uapm_project_field\\b(?=[^\\]]*\\bfield="' . $field . '")[^\\]]*\\]/i', $content);
                }
                if (!$present) $missing[] = $shortcode;
            }
            if ($missing) {
                wp_update_post(wp_slash(array(
                    'ID'=>$post_id,
                    'post_content'=>rtrim($content) . "\n\n" . implode("\n\n", $missing) . "\n",
                )));
            }
        }
    }

    public static function render_download_buttons($atts = array()) {
        if (!class_exists('UAPM_Projects')) return '';
        $atts = shortcode_atts(array('project_id'=>0), $atts, 'uapm_download_buttons');
        $project_id = absint($atts['project_id']);
        if (!$project_id) $project_id = absint(get_post_meta(get_the_ID(), '_uapm_project_id', true));
        if (!$project_id) return '';
        $project = UAPM_Projects::get($project_id);
        if (!$project || empty($project->github_repository)) return '';

        $url = (string) UAPM_Projects::get_meta($project_id, 'permanent_download_url', '');
        if ($url === '') $url = (string) UAPM_Projects::get_meta($project_id, 'free_download_url', '');
        if ($url === '') $url = (string) UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        if ($url === '') {
            $repository = class_exists('UAPM_GitHub')
                ? UAPM_GitHub::normalize_repository($project->github_repository)
                : trim((string) $project->github_repository, '/');
            if (is_wp_error($repository)) return '';
            $url = 'https://github.com/' . $repository . '/releases/latest';
        }
        return '<div class="uapm-github-download-actions"><a class="button uapm-download-latest" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">Скачати останню версію</a></div>';
    }
}
