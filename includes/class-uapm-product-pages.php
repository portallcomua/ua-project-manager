<?php
/**
 * Automatically creates a draft product page from a WordPress project's GitHub repository.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_Product_Pages {

    private static $defer_product_rewrite_flush = false;

    public static function init() {
        add_action('init', array(__CLASS__, 'register_project_post_rewrite_rules'), 20);
        add_filter('post_link', array(__CLASS__, 'filter_project_post_permalink'), 10, 2);
        add_filter('post_type_link', array(__CLASS__, 'filter_project_post_permalink'), 10, 2);
        add_action('transition_post_status', array(__CLASS__, 'handle_product_post_status_change'), 10, 3);
        add_action('template_redirect', array(__CLASS__, 'redirect_legacy_product_page_url'), 1);
        add_action('admin_post_uapm_generate_product_page', array(__CLASS__, 'handle_generate'));
        add_action('admin_post_uapm_save_project_download_urls', array(__CLASS__, 'handle_save_download_urls'));
        add_action('admin_post_uapm_upload_project_screenshots', array(__CLASS__, 'handle_upload_project_screenshots'));
        add_action('admin_init', array(__CLASS__, 'schedule_missing_pages_migration'), 30);
        add_action('uapm_generate_missing_product_pages', array(__CLASS__, 'process_missing_pages_migration'));
        add_action('admin_init', array(__CLASS__, 'schedule_project_posts_migration'), 32);
        add_action('uapm_sync_project_posts_v1530', array(__CLASS__, 'process_project_posts_migration'));
        add_shortcode('uapm_project_description', array(__CLASS__, 'render_description_shortcode'));
        add_shortcode('uapm_project_screenshots', array(__CLASS__, 'render_screenshots_shortcode'));
        add_shortcode('uapm_project_field', array(__CLASS__, 'render_project_field_shortcode'));
        add_action('wp_ajax_uapm_preview_product_description', array(__CLASS__, 'preview_description'));
        add_action('wp_ajax_uapm_save_product_description', array(__CLASS__, 'save_description'));
    }


    /**
     * Give each published UAPM product post a root-level /slug/ route,
     * independently of the site's global permalink structure.
     */
    public static function register_project_post_rewrite_rules() {
        $ids = get_posts(array(
            'post_type' => 'post',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_key' => '_uapm_project_id',
            'no_found_rows' => true,
        ));
        $reserved = array('wp-admin','wp-json','feed','comments','category','tag','author','page','search','embed','trackback');
        foreach ((array) $ids as $id) {
            $slug = sanitize_title((string) get_post_field('post_name', $id));
            if ($slug === '' || in_array($slug, $reserved, true)) continue;
            $pattern = '^' . preg_quote($slug, '/') . '/?$';
            $query = 'index.php?p=' . absint($id);
            add_rewrite_rule($pattern, $query, 'top');
        }
    }

    public static function filter_project_post_permalink($permalink, $post) {
        if ($post instanceof WP_Post && $post->post_type === 'post' && get_post_meta($post->ID, '_uapm_project_id', true)) {
            $slug = sanitize_title((string) $post->post_name);
            if ($slug !== '') return user_trailingslashit(home_url('/' . $slug), 'single');
        }
        return $permalink;
    }

    private static function flush_product_post_rewrite_rules_if_changed() {
        if (self::$defer_product_rewrite_flush) return;
        $ids = get_posts(array(
            'post_type' => 'post',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_key' => '_uapm_project_id',
            'no_found_rows' => true,
        ));
        $signature_parts = array();
        foreach ((array) $ids as $id) $signature_parts[] = absint($id) . ':' . (string) get_post_field('post_name', $id);
        sort($signature_parts);
        $signature = md5(implode('|', $signature_parts));
        if (get_option('uapm_project_post_rewrite_signature') === $signature) return;
        self::register_project_post_rewrite_rules();
        flush_rewrite_rules(false);
        update_option('uapm_project_post_rewrite_signature', $signature, false);
    }

    public static function handle_product_post_status_change($new_status, $old_status, $post) {
        if (!$post || $post->post_type !== 'post' || !get_post_meta($post->ID, '_uapm_project_id', true)) return;
        self::flush_product_post_rewrite_rules_if_changed();
    }

    public static function redirect_legacy_product_page_url() {
        if (!isset($_GET['page_id'])) return;
        $post_id = absint(wp_unslash($_GET['page_id']));
        $post = $post_id ? get_post($post_id) : null;
        if (!$post || $post->post_type !== 'post' || $post->post_status !== 'publish' || !get_post_meta($post_id, '_uapm_project_id', true)) return;
        $target = get_permalink($post_id);
        if ($target && !is_wp_error($target)) {
            wp_safe_redirect($target, 301);
            exit;
        }
    }

    public static function on_project_saved($project_id, $data = array()) {
        $project = UAPM_Projects::get($project_id);
        if (!$project) return;
        self::generate($project_id);
    }

    private static function repository($url) {
        if (class_exists('UAPM_GitHub')) {
            return UAPM_GitHub::normalize_repository($url);
        }
        $url = preg_replace('#^https?://github\.com/#i', '', trim((string) $url));
        $url = trim(preg_replace('/\.git$/i', '', $url), '/');
        return preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $url) ? $url : new WP_Error('uapm_product_repo', 'Некоректне посилання на GitHub.');
    }

    private static function github_api_token() {
        $github = class_exists('UAPM_GitHub') ? UAPM_GitHub::get_settings() : array();
        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        return !empty($github['token']) ? $github['token'] : ($settings['github_token'] ?? '');
    }

    private static function release_data($repository) {
        $cache_key = 'uapm_product_release_' . md5(strtolower($repository));
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }
        $github_token = self::github_api_token();
        $release_headers = array(
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'UA-Project-Manager-Product-Pages',
            'X-GitHub-Api-Version' => '2022-11-28',
        );
        if ($github_token) $release_headers['Authorization'] = 'Bearer ' . sanitize_text_field($github_token);
        $response = wp_remote_get('https://api.github.com/repos/' . $repository . '/releases/latest', array(
            'timeout' => 15,
            'redirection' => 2,
            'headers' => $release_headers,
        ));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return array();
        }
        $release = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($release) || empty($release['tag_name'])) {
            return array();
        }
        $assets = array();
        foreach ((array) ($release['assets'] ?? array()) as $asset) {
            if (!empty($asset['name'])) {
                $assets[strtolower(sanitize_file_name($asset['name']))] = sanitize_file_name($asset['name']);
            }
        }
        $data = array(
            'version' => sanitize_text_field($release['tag_name']),
            'assets' => $assets,
            'release_url' => !empty($release['html_url']) ? esc_url_raw($release['html_url']) : 'https://github.com/' . $repository . '/releases',
        );
        set_transient($cache_key, $data, 15 * MINUTE_IN_SECONDS);
        return $data;
    }

    private static function asset_url($repository, $assets, $names) {
        foreach ($names as $name) {
            $key = strtolower($name);
            if (isset($assets[$key])) {
                return 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($assets[$key]);
            }
        }
        return '';
    }

    private static function fetch_template($repository, $branch, $project_type = 'wordpress') {
        $branch = $branch ? sanitize_text_field($branch) : 'main';
        $type = sanitize_key($project_type);
        $paths = array(
            'marketing-assets/product-page-' . $type . '.html',
            'product-page-' . $type . '.html',
            'marketing-assets/product-page.html',
            'product-page.html',
        );
        if ($type === 'wordpress') {
            array_unshift($paths, 'marketing-assets/product-page-wp.html', 'product-page-wp.html');
        }
        foreach ($paths as $path) {
            $url = 'https://raw.githubusercontent.com/' . $repository . '/' . rawurlencode($branch) . '/' . $path;
            $response = wp_remote_get($url, array('timeout' => 12, 'redirection' => 2, 'headers' => array('User-Agent' => 'UA-Project-Manager')));
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) continue;
            $body = wp_remote_retrieve_body($response);
            if (is_string($body) && strlen($body) <= 120000 && trim($body) !== '') return $body;
        }
        return '';
    }

    private static function download_urls($repository, $repo_slug, $assets) {
        $free_url = self::asset_url($repository, $assets, array($repo_slug . '.zip', $repo_slug . '-free.zip'));
        $pro_url = self::asset_url($repository, $assets, array($repo_slug . '-pro.zip', $repo_slug . '-premium.zip'));
        if ($repo_slug === 'ua-backup') {
            $free_url = $free_url ?: 'https://github.com/portallcomua/ua-backup/releases/latest/download/ua-backup-free.zip';
            $pro_url = $pro_url ?: 'https://github.com/portallcomua/ua-backup-pro/releases/latest/download/ua-backup-pro.zip';
        } elseif ($repo_slug === 'ua-backup-pro') {
            $free_url = '';
            $pro_url = $pro_url ?: self::asset_url($repository, $assets, array('ua-backup-pro.zip', 'ua-backup-pro-pro.zip'));
            $pro_url = $pro_url ?: 'https://github.com/portallcomua/ua-backup-pro/releases/latest/download/ua-backup-pro.zip';
        } elseif ($repo_slug === 'ai-mass-article-creator') {
            // The repository's release workflow publishes this exact case-sensitive ZIP name.
            $free_url = $free_url ?: self::asset_url($repository, $assets, array('Ai-mass-article-creator.zip'));
            $free_url = $free_url ?: 'https://github.com/portallcomua/Ai-mass-article-creator/releases/latest/download/Ai-mass-article-creator.zip';
            // Only expose a PRO archive when the release actually contains one.
            $pro_url = self::asset_url($repository, $assets, array('Ai-mass-article-creator-pro.zip', 'ai-mass-article-creator-pro.zip'));
        } elseif (in_array($repo_slug, array('ua-forms', 'ua-admin-menu'), true)) {
            $free_url = $free_url ?: 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($repo_slug . '.zip');
            $pro_url = $pro_url ?: 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($repo_slug . '-pro.zip');
        } else {
            $free_url = $free_url ?: 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($repo_slug . '.zip');
        }
        return array($free_url, $pro_url);
    }

    private static function first_release_asset_url($repository, $assets, $extensions, $prefer_terms = array(), $require_preferred_match = false) {
        $fallback = '';
        foreach ((array) $assets as $filename) {
            $filename = sanitize_file_name($filename);
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (!in_array($extension, $extensions, true)) continue;
            $url = 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($filename);
            $lower = strtolower($filename);
            foreach ($prefer_terms as $term) {
                if (strpos($lower, $term) !== false) return $url;
            }
            if ($fallback === '') $fallback = $url;
        }
        return $require_preferred_match ? '' : $fallback;
    }

    private static function project_download_urls($project, $repository, $repo_slug, $assets) {
        if (($project->project_type ?? 'wordpress') === 'wordpress') {
            list($auto_free, $auto_pro) = self::download_urls($repository, $repo_slug, $assets);
            $manual_free = (string) UAPM_Projects::get_meta($project->id, 'free_download_url', UAPM_Projects::get_meta($project->id, 'permanent_download_url', ''));
            $manual_pro = (string) UAPM_Projects::get_meta($project->id, 'pro_download_url', '');
            return array($manual_free ?: $auto_free, $manual_pro ?: $auto_pro);
        }
        $free = (string) UAPM_Projects::get_meta($project->id, 'free_download_url', UAPM_Projects::get_meta($project->id, 'permanent_download_url', ''));
        $pro = (string) UAPM_Projects::get_meta($project->id, 'pro_download_url', '');
        $type = sanitize_key($project->project_type ?? 'other');
        if ($type === 'android') {
            $free = $free ?: self::first_release_asset_url($repository, $assets, array('apk'), array('free', 'universal'));
            $pro = $pro ?: self::first_release_asset_url($repository, $assets, array('apk', 'aab'), array('pro', 'premium'), true);
        } elseif ($type === 'windows') {
            $free = $free ?: self::first_release_asset_url($repository, $assets, array('exe', 'msi', 'zip'), array('portable', 'free', 'setup', 'installer'));
            $pro = $pro ?: self::first_release_asset_url($repository, $assets, array('exe', 'msi', 'zip'), array('pro', 'premium'), true);
        } elseif ($type === 'web') {
            $free = $free ?: self::first_release_asset_url($repository, $assets, array('zip', 'tar', 'gz'), array('web', 'pwa', 'release'));
            $pro = $pro ?: self::first_release_asset_url($repository, $assets, array('zip', 'tar', 'gz'), array('pro', 'premium'), true);
        } else {
            $free = $free ?: self::first_release_asset_url($repository, $assets, array('zip', 'exe', 'msi', 'apk'), array('free'));
            $pro = $pro ?: self::first_release_asset_url($repository, $assets, array('zip', 'exe', 'msi', 'apk'), array('pro', 'premium'), true);
        }
        return array($free, $pro);
    }

    private static function project_logo_url($project) {
        $fallback = !empty($project->logo_url) ? esc_url_raw($project->logo_url) : '';
        if (empty($project->github_repository)) return $fallback;
        $repository = self::repository($project->github_repository);
        if (is_wp_error($repository)) return $fallback;
        $branch = !empty($project->github_branch) ? sanitize_text_field($project->github_branch) : 'main';
        $cache_key = 'uapm_project_logo_' . md5(strtolower($repository . ':' . $branch));
        $cached = get_transient($cache_key);
        if (is_string($cached) && $cached !== '') return $cached;
        $github_token = self::github_api_token();
        $headers = array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'UA-Project-Manager-Logo');
        if ($github_token) $headers['Authorization'] = 'Bearer ' . sanitize_text_field($github_token);
        $logo = '';
        foreach (array('icon.ico', 'icon.png', 'logo.png', 'logo.svg', 'assets/icon.png', 'assets/logo.png', 'marketing-assets/icon.svg', 'marketing-assets/icon.png', 'marketing-assets/logo.svg') as $file) {
            $url = 'https://api.github.com/repos/' . $repository . '/contents/' . $file . '?ref=' . rawurlencode($branch);
            $response = wp_remote_get($url, array('timeout' => 5, 'redirection' => 1, 'headers' => $headers));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) continue;
            $item = json_decode(wp_remote_retrieve_body($response), true);
            if (!empty($item['download_url'])) { $logo = esc_url_raw($item['download_url']); break; }
        }
        set_transient($cache_key, $logo, 30 * MINUTE_IN_SECONDS);
        return $logo ?: $fallback;
    }

    private static function build_content($project, $repository, $release, $tracked_button_ids = array()) {
        $repo_parts = explode('/', $repository);
        $repo_slug = sanitize_title(end($repo_parts));
        list($free_url, $pro_url) = self::project_download_urls($project, $repository, $repo_slug, $release['assets'] ?? array());
        $release_url = !empty($release['release_url']) ? $release['release_url'] : 'https://github.com/' . $repository . '/releases';
        $wporg_url = ($project->project_type ?? 'wordpress') === 'wordpress' ? UAPM_Projects::get_meta($project->id, 'wporg_url', '') : '';
        $price = '';
        $service = null;
        if (class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            $service_slug = $repo_slug === 'ua-backup-pro' ? 'ua-backup' : $project->slug;
            $service = \UAPM\PayBox\UPB_Services::by_slug($service_slug);
            if ($service && class_exists('\\UAPM\\PayBox\\UPB_Freemius')) {
                $pricing = \UAPM\PayBox\UPB_Freemius::service_pricing($service);
                if (!empty($pricing['usd_price'])) {
                    $price = '$' . number_format_i18n((float) $pricing['usd_price'], 2);
                    if (!empty($pricing['uah_price'])) $price .= ' (≈ ' . number_format_i18n((float) $pricing['uah_price'], 0) . ' грн)';
                }
            }
            if (!$price && $service && !empty($service['price'])) $price = sanitize_text_field($service['price']);
        }
        $buy_button = '[upb_pay id="' . sanitize_title($project->slug) . '" button="Придбати PRO"]';
        if (!function_exists('\\UAPM\\PayBox\\upb_service_id')) {
            $buy_button = '';
        }
        $template = self::fetch_template($repository, $project->github_branch ?? 'main', $project->project_type ?? 'wordpress');
        $logo_url = self::project_logo_url($project);
        $has_logo_placeholder = (strpos($template, '{{LOGO_URL}}') !== false || strpos($template, 'uapm-project-logo') !== false);
        $saved_description = (string) UAPM_Projects::get_meta($project->id, 'product_description', '');
        if (trim($saved_description) !== '') {
            $template = '[uapm_project_description id="' . absint($project->id) . '"]';
            $has_logo_placeholder = false;
        }
        if ($template === '') {
            $description = trim((string) $project->description);
            $template = '<h1>{{PLUGIN_NAME}}</h1><p>{{DESCRIPTION}}</p>{{FREE_DOWNLOAD_BUTTON}}{{PRO_DOWNLOAD_BUTTON}}{{PRICE_LINE}}<p>Версія: {{VERSION}}</p><p><a href="{{REPOSITORY_URL}}">GitHub</a></p>{{WPORG_BUTTON}}';
        }
        $wporg_button = $wporg_url ? '<p><a href="' . esc_url($wporg_url) . '">Переглянути у WordPress.org</a></p>' : '';
        $replacements = array(
            '{{LOGO_URL}}' => esc_url($logo_url),
            '{{SCREENSHOT_GALLERY}}' => '[uapm_project_screenshots id="' . absint($project->id) . '"]',
            '{{PLUGIN_NAME}}' => esc_html($project->name),
            '{{DESCRIPTION}}' => esc_html((string) $project->description),
            '{{VERSION}}' => esc_html((string) ($release['version'] ?? $project->version)),
            '{{FREE_DOWNLOAD_URL}}' => esc_url($free_url),
            '{{PRO_DOWNLOAD_URL}}' => esc_url($pro_url),
            '{{REPOSITORY_URL}}' => esc_url('https://github.com/' . $repository),
            '{{RELEASES_URL}}' => esc_url($release_url),
            '{{PRICE}}' => esc_html($price),
            '{{PRICE_LINE}}' => $price ? '<p><strong>' . esc_html(self::label('Ціна:', 'Price:')) . '</strong> ' . esc_html($price) . '</p>' : '',
            '{{FREE_DOWNLOAD_BUTTON}}' => $free_url ? '<p><a class="button uapm-download-free" href="' . esc_url($free_url) . '">' . esc_html(self::label('Скачати FREE', 'Download FREE')) . '</a></p>' : '',
            '{{PRO_DOWNLOAD_BUTTON}}' => $pro_url ? '<p><a class="button uapm-download-pro" href="' . esc_url($pro_url) . '">' . esc_html(self::label('Скачати PRO', 'Download PRO')) . '</a></p>' : '',
            '{{BUY_BUTTON}}' => $buy_button,
            '{{WPORG_BUTTON}}' => $wporg_button,
        );
        $template = str_replace(array_keys($replacements), array_values($replacements), $template);
        if (!$has_logo_placeholder && $logo_url) {
            $logo_markup = '<p class="uapm-project-logo-wrap"><img class="uapm-project-logo" src="' . esc_url($logo_url) . '" alt="' . esc_attr($project->name) . '" style="max-width:180px;max-height:120px;width:auto;height:auto;object-fit:contain"></p>';
            $template = $logo_markup . "\n" . $template;
        }
        if ($tracked_button_ids) {
            $tracked_ids = implode(',', array_map('absint', $tracked_button_ids));
            $tracked_shortcode = '[ua_click_counter id="' . esc_attr($tracked_ids) . '"]';
            if (strpos($template, '[ua_click_counter') !== false) {
                $template = preg_replace('/\\[ua_click_counter[^\\]]*\\]/', $tracked_shortcode, $template, 1);
            } else {
                $template .= "\n" . $tracked_shortcode;
            }
        } else {
            if (strpos($template, 'uapm-download-free') === false) {
                $free_button_url = $free_url ?: $release_url;
                $free_button_label = $free_url
                    ? self::label('Завантажити FREE', 'Download FREE')
                    : self::label('Усі завантаження та версії', 'All downloads and releases');
                $template .= '<p class="uapm-download-actions"><a class="button uapm-download-free" href="' . esc_url($free_button_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($free_button_label) . '</a></p>';
            }
            if (strpos($template, 'uapm-download-pro') === false && $pro_url) {
                $template .= '<p class="uapm-download-actions"><a class="button uapm-download-pro" href="' . esc_url($pro_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Завантажити PRO', 'Download PRO')) . '</a></p>';
            }
        }
        if (strpos($template, '[upb_pay') === false && $buy_button !== '') {
            $template .= '<p class="uapm-buy-actions">' . $buy_button . '</p>';
        }
        $privat_url = $service && !empty($service['privat_konvert_url'])
            ? $service['privat_konvert_url']
            : (class_exists('\\UAPM\\PayBox\\UPB_Settings') ? \UAPM\PayBox\UPB_Settings::get('privat_default_url') : '');
        if ($service && !empty($service['enabled']) && !empty($service['privat_konvert_enabled']) && $privat_url && strpos($template, 'uapm-privat-discount-note') === false) {
            $template .= '<p class="uapm-privat-discount-note"><strong>Знижка 20%</strong> при оплаті через Приват Конверт — кнопка покупки відкриває обидва способи оплати.</p>';
        }
        if (strpos($template, '[uapm_project_screenshots') === false) {
            $template .= "\n[uapm_project_screenshots id=\"" . absint($project->id) . "\"]";
        }
        return wp_kses_post($template);
    }

    private static function cleanup_duplicate_generated_pages($project_id, $keep_page_id) {
        $records = get_posts(array(
            'post_type' => array('page','post'),
            'post_status' => array('publish','draft','pending','private','trash'),
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_key' => '_uapm_project_id',
            'meta_value' => absint($project_id),
            'no_found_rows' => true,
        ));
        $snapshots = get_option('uapm_project_post_generated_snapshots', array());
        $legacy_snapshot = isset($snapshots[$project_id]) ? (string) $snapshots[$project_id] : '';
        foreach ((array) $records as $duplicate_id) {
            $duplicate_id = absint($duplicate_id);
            if (!$duplicate_id || $duplicate_id === absint($keep_page_id)) continue;
            $content = (string) get_post_field('post_content', $duplicate_id);
            $stored_hash = (string) get_post_meta($duplicate_id, '_uapm_generated_content_hash', true);
            $current_hash = hash('sha256', $content);
            $uapm_generated = get_post_meta($duplicate_id, '_uapm_generated_by', true) === 'ua-project-manager'
                && $stored_hash !== '' && hash_equals($stored_hash, $current_hash);
            $legacy_generated = get_post_type($duplicate_id) === 'post'
                && $legacy_snapshot !== '' && hash_equals($legacy_snapshot, $content);
            if ($uapm_generated || $legacy_generated) wp_delete_post($duplicate_id, true);
        }
    }

    private static function sync_project_promo_banner($project_id) {
        if (!class_exists('UAPM_Advertising') || !class_exists('UAPM_Projects')) return;
        $project = UAPM_Projects::get($project_id);
        if (!$project) return;
        $extras = UAPM_Advertising::get_project_extras($project_id);
        $banner_html = (string) ($extras['project_banner_html'] ?? '');
        if ($banner_html !== '' && empty($extras['project_banner_auto'])) return;
        UAPM_Advertising::save_project_extras($project_id, array(
            'project_type' => $project->project_type,
            'project_banner_html' => $banner_html,
            'project_banner_visible' => ($banner_html === '' || !empty($extras['project_banner_visible'])) ? 1 : 0,
            'all_projects_url' => $extras['all_projects_url'] ?? 'https://uaserver.pp.ua/',
            'all_projects_visible' => !empty($extras['all_projects_visible']),
            'ads_available' => !empty($extras['ads_available']),
            'adsense_enabled' => !empty($extras['adsense_enabled']),
        ));
    }

    /**
     * Append only missing UAPM/Pay Box shortcodes from the generated project template.
     * Existing page copy and layout are preserved.
     */
    private static function append_missing_project_shortcodes($post_id, $generated_content) {
        $post = get_post(absint($post_id));
        if (!$post || !in_array($post->post_type, array('page','post'), true)) return;
        $required = array();
        if (preg_match_all('/\[(?:uapm_project_description|uapm_project_screenshots|uapm_project_field|upb_pay)\b[^\]]*\]/', (string) $generated_content, $matches)) {
            $required = array_values(array_unique($matches[0]));
        }
        if (!$required) return;
        $content = (string) $post->post_content;
        $missing = array();
        foreach ($required as $shortcode) {
            $already_present = false;
            if (preg_match('/^\[uapm_project_field\b/i', $shortcode) && preg_match('/\bfield=["\']([^"\']+)["\']/i', $shortcode, $field_match)) {
                $field = preg_quote($field_match[1], '/');
                $already_present = (bool) preg_match('/\[uapm_project_field\b[^\]]*\bfield=["\']' . $field . '["\'][^\]]*\]/i', $content);
            } else {
                $tag = preg_quote(strtok(substr($shortcode, 1), " \t]"), '/');
                $already_present = (bool) preg_match('/\[' . $tag . '\b[^\]]*\]/i', $content);
            }
            if (!$already_present) $missing[] = $shortcode;
        }
        if (!$missing) return;
        $updated = rtrim($content) . "\n\n" . implode("\n\n", $missing);
        wp_update_post(wp_slash(array('ID'=>absint($post_id),'post_content'=>$updated)));
    }

    private static function project_category_id() {
        $term = get_term_by('slug', 'proekty', 'category');
        if (!$term) $term = get_term_by('name', 'Проекти', 'category');
        if (!$term) $term = get_term_by('name', 'Проєкти', 'category');
        if (!$term) {
            $created = wp_insert_term('Проекти', 'category', array('slug' => 'proekty'));
            if (is_wp_error($created)) return 0;
            return absint($created['term_id']);
        }
        return absint($term->term_id);
    }

    private static function build_modular_content($project) {
        $id = absint($project->id);
        $fields = array('logo','title','description','free_pro','price','free_download','freemius_button','privat_discount_cta','privat_discount_payment','pro_download');
        $content = array();
        foreach ($fields as $field) $content[] = '[uapm_project_field id="' . $id . '" field="' . $field . '"]';
        $content[] = '[uapm_project_screenshots id="' . $id . '"]';
        return implode("\n\n", $content);
    }

    private static function project_service($project) {
        if (!class_exists('\\UAPM\\PayBox\\UPB_Services')) return null;
        $service = \UAPM\PayBox\UPB_Services::by_slug($project->slug);
        if (!$service && !empty($project->project_key)) $service = \UAPM\PayBox\UPB_Services::by_slug($project->project_key);
        if (!$service) {
            $map = get_option('uapm_paybox_project_map', array());
            $service_id = is_array($map) && isset($map[(int) $project->id]) ? absint($map[(int) $project->id]) : 0;
            if ($service_id) $service = \UAPM\PayBox\UPB_Services::get($service_id);
        }
        return $service;
    }

    private static function project_price_data($project) {
        $result = array('service'=>null,'pricing'=>array(),'original'=>0,'discounted'=>0,'currency'=>'UAH','original_label'=>'','discounted_label'=>'');
        $service = self::project_service($project);
        if (!$service || !class_exists('\\UAPM\\PayBox\\UPB_Freemius')) return $result;
        $pricing = \UAPM\PayBox\UPB_Freemius::service_pricing($service);
        $amount = !empty($pricing['uah_price']) ? (float) $pricing['uah_price'] : (float) ($pricing['usd_price'] ?? 0);
        $currency = !empty($pricing['uah_price']) ? 'UAH' : (!empty($pricing['usd_price']) ? 'USD' : 'UAH');
        if ($amount <= 0) {
            $raw = (string) ($service['price'] ?? '');
            $amount = (float) preg_replace('/[^0-9.]/', '', $raw);
            if (preg_match('/(?:\$|USD)/i', $raw)) {
                $currency = 'USD';
                $rate = \UAPM\PayBox\UPB_Freemius::nbu_usd_rate();
                if ($rate > 0) { $amount = ceil(($amount * $rate) / 10) * 10; $currency = 'UAH'; }
            }
        }
        if ($amount > 0) {
            $discounted = round($amount * 0.8, 'USD' === $currency ? 2 : 0);
            $result['original'] = $amount;
            $result['discounted'] = $discounted;
            $result['currency'] = $currency;
            $result['original_label'] = ('USD' === $currency ? '$' . number_format_i18n($amount, 2) : number_format_i18n($amount, 0) . ' грн');
            $result['discounted_label'] = ('USD' === $currency ? '$' . number_format_i18n($discounted, 2) : number_format_i18n($discounted, 0) . ' грн');
        }
        $result['service'] = $service;
        $result['pricing'] = $pricing;
        return $result;
    }

    public static function generate($project_id) {
        $project_id = absint($project_id);
        $project = UAPM_Projects::get($project_id);
        if (!$project) return new WP_Error('uapm_product_project', 'Проєкт не знайдено.');
        $canonical_slug = sanitize_title((string) ($project->slug ?: $project->project_key));
        if ($canonical_slug === '') return new WP_Error('uapm_product_slug', 'У проєкту відсутній канонічний slug.');

        $repository = '';
        $release = array();
        $repo_slug = $canonical_slug;
        if (!empty($project->github_repository)) {
            $normalized_repository = self::repository($project->github_repository);
            if (!is_wp_error($normalized_repository)) {
                $repository = $normalized_repository;
                $parts = explode('/', $repository);
                $repo_slug = sanitize_title(end($parts));
                $release = self::release_data($repository);
            }
        }
        $free_download = (string) UAPM_Projects::get_meta($project_id, 'free_download_url', UAPM_Projects::get_meta($project_id, 'product_page_free_download', ''));
        $pro_download = (string) UAPM_Projects::get_meta($project_id, 'pro_download_url', UAPM_Projects::get_meta($project_id, 'product_page_pro_download', ''));
        $release_download_url = !empty($release['release_url']) ? $release['release_url'] : ($repository ? 'https://github.com/' . $repository . '/releases' : '');
        if ($repository) {
            list($auto_free, $auto_pro) = self::project_download_urls($project, $repository, $repo_slug, $release['assets'] ?? array());
            $free_download = $free_download ?: $auto_free;
            $pro_download = $pro_download ?: $auto_pro;
        }
        if ($repository && class_exists('\\UAPM\\ClickCounter\\UACC_Embedded')) {
            \UAPM\ClickCounter\UACC_Embedded::sync_project_download_buttons($project_id, $project->name, $free_download ?: $release_download_url, $pro_download);
        }

        $category_id = self::project_category_id();
        if (!$category_id) return new WP_Error('uapm_project_category', 'Не вдалося знайти або створити категорію «Проекти».');
        $content = self::build_modular_content($project);
        $post_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        $existing = $post_id ? get_post($post_id) : null;
        if (!$existing || !in_array($existing->post_type, array('post','page'), true)) { $existing = null; $post_id = 0; }

        if (!$existing) {
            $found = get_posts(array(
                'post_type' => array('post','page'),
                'post_status' => array('draft','pending','private','publish'),
                'posts_per_page' => 1,
                'fields' => 'all',
                'meta_key' => '_uapm_project_id',
                'meta_value' => $project_id,
                'no_found_rows' => true,
            ));
            if ($found) { $existing = $found[0]; $post_id = absint($existing->ID); }
        }
        if (!$existing) {
            $matches = get_posts(array(
                'post_type' => array('post','page'),
                'post_status' => array('draft','pending','private','publish'),
                'name' => $canonical_slug,
                'posts_per_page' => 1,
                'no_found_rows' => true,
            ));
            if ($matches) {
                $owner = absint(get_post_meta($matches[0]->ID, '_uapm_project_id', true));
                if ($owner && $owner !== $project_id) return new WP_Error('uapm_product_alias_in_use', 'Канонічний slug уже належить іншому проєкту: ' . $canonical_slug);
                $existing = $matches[0];
                $post_id = absint($existing->ID);
            }
        }
        if ($existing) {
            $owner = absint(get_post_meta($post_id, '_uapm_project_id', true));
            if ($owner && $owner !== $project_id) return new WP_Error('uapm_product_post_owned', 'Запис уже пов’язаний з іншим проєктом; автоматичне об’єднання зупинено.');
            if ($existing->post_type === 'page') {
                $converted = wp_update_post(wp_slash(array('ID'=>$post_id,'post_type'=>'post','post_name'=>$canonical_slug,'post_category'=>array($category_id))), true);
                if (is_wp_error($converted) || !$converted) return is_wp_error($converted) ? $converted : new WP_Error('uapm_convert_post', 'Не вдалося перетворити стару сторінку на запис.');
                $existing = get_post($post_id);
            }
        }

        $is_manual = false;
        if ($existing) {
            $stored_hash = (string) get_post_meta($post_id, '_uapm_generated_content_hash', true);
            $current_hash = hash('sha256', (string) $existing->post_content);
            $is_manual = (trim((string) $existing->post_content) !== '') && ($stored_hash === '' || !hash_equals($stored_hash, $current_hash));
            if ($is_manual && $stored_hash === '') {
                $snapshots = get_option('uapm_project_post_generated_snapshots', array());
                if (isset($snapshots[$project_id]) && (string) $snapshots[$project_id] === (string) $existing->post_content) $is_manual = false;
            }
        }

        $post_data = array('post_type'=>'post','post_title'=>sanitize_text_field($project->name),'post_name'=>$canonical_slug,'post_excerpt'=>sanitize_textarea_field($project->description),'post_category'=>array($category_id));
        if ($existing) {
            $categories = wp_get_post_categories($post_id);
            if (!is_wp_error($categories)) $post_data['post_category'] = array_values(array_unique(array_merge(array_map('absint',(array)$categories),array($category_id))));
            $post_data['ID'] = $post_id;
            if (!$is_manual) $post_data['post_content'] = $content;
            else {
                $post_data['post_title'] = $existing->post_title ?: sanitize_text_field($project->name);
                $post_data['post_excerpt'] = $existing->post_excerpt;
            }
            $saved_id = wp_update_post(wp_slash($post_data), true);
        } else {
            $post_data['post_status'] = 'draft';
            $post_data['post_content'] = $content;
            $saved_id = wp_insert_post(wp_slash($post_data), true);
        }
        if (is_wp_error($saved_id) || !$saved_id) return is_wp_error($saved_id) ? $saved_id : new WP_Error('uapm_product_post_failed', 'Не вдалося створити запис продукту.');
        $saved_slug = (string) get_post_field('post_name', $saved_id);
        if ($saved_slug !== $canonical_slug) {
            return new WP_Error('uapm_product_slug_conflict', 'WordPress не зміг встановити канонічний slug "' . $canonical_slug . '". Поточний slug: "' . $saved_slug . '". Перевірте конфлікт записів або сторінок.');
        }

        update_post_meta($saved_id, '_uapm_project_id', $project_id);
        update_post_meta($saved_id, '_uapm_generated_by', 'ua-project-manager');
        if (!$is_manual || !$existing) update_post_meta($saved_id, '_uapm_generated_content_hash', hash('sha256', (string) get_post_field('post_content', $saved_id)));
        if ($is_manual && get_post_meta($saved_id, '_uapm_modular_layout_version', true) !== '1.5.30') {
            self::append_missing_project_shortcodes($saved_id, $content);
            update_post_meta($saved_id, '_uapm_modular_layout_version', '1.5.30');
        } elseif (!$is_manual || !$existing) {
            update_post_meta($saved_id, '_uapm_modular_layout_version', '1.5.30');
        }

        UAPM_Projects::save_meta($project_id, 'product_page_slug', $canonical_slug);
        UAPM_Projects::save_meta($project_id, 'product_page_id', absint($saved_id));
        UAPM_Projects::save_meta($project_id, 'product_page_url', get_permalink($saved_id));
        UAPM_Projects::save_meta($project_id, 'product_page_version', sanitize_text_field($release['version'] ?? $project->version));
        UAPM_Projects::save_meta($project_id, 'product_page_free_download', $free_download ?: $release_download_url);
        UAPM_Projects::save_meta($project_id, 'product_page_pro_download', $pro_download);
        UAPM_Projects::save_meta($project_id, 'product_page_logo_url', self::project_logo_url($project));
        UAPM_Projects::save_meta($project_id, 'product_page_generated_at', current_time('mysql'));
        self::cleanup_duplicate_generated_pages($project_id, absint($saved_id));
        self::sync_project_promo_banner($project_id);
        self::publish_generated_page($project_id);
        self::flush_product_post_rewrite_rules_if_changed();
        if (class_exists('UAPM_Project_Automation')) UAPM_Project_Automation::sync_project_menu($project_id);
        if (class_exists('UAPM_Email_Templates') && is_callable(array('UAPM_Email_Templates','save_project_template'))) UAPM_Email_Templates::save_project_template($project_id);
        return absint($saved_id);
    }

    /**
     * Publish an untouched generated product post; preserve the status of human-edited drafts.
     */
    public static function publish_generated_page($project_id) {
        $project_id = absint($project_id);
        $page_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        if (!$project_id || !$page_id) {
            return 0;
        }
        $page = get_post($page_id);
        if (!$page || $page->post_type !== 'post') return 0;
        if ($page->post_status === 'publish') return $page_id;
        if (!in_array($page->post_status, array('draft', 'pending'), true)) return 0;
        if (get_post_meta($page_id, '_uapm_generated_by', true) !== 'ua-project-manager') return 0;
        $stored_hash = (string) get_post_meta($page_id, '_uapm_generated_content_hash', true);
        $current_hash = hash('sha256', (string) $page->post_content);
        if ($stored_hash === '' || !hash_equals($stored_hash, $current_hash)) return 0;
        $published = wp_update_post(array('ID' => $page_id, 'post_status' => 'publish'), true);
        return is_wp_error($published) ? $published : absint($published);
    }

    /**
     * Read real product screenshots committed to the linked repository.
     * Supported locations: marketing-assets/screenshots/ and screenshots/.
     */
    private static function repository_screenshots($project) {
        if (empty($project->github_repository)) return array();
        $repository = self::repository($project->github_repository);
        if (is_wp_error($repository)) return array();
        $branch = !empty($project->github_branch) ? sanitize_text_field($project->github_branch) : 'main';
        $cache_key = 'uapm_project_shots_' . md5(strtolower($repository . ':' . $branch));
        $cached = get_transient($cache_key);
        if (is_array($cached)) return $cached;

        $github_token = self::github_api_token();
        $headers = array(
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'UA-Project-Manager-Screenshots',
            'X-GitHub-Api-Version' => '2022-11-28',
        );
        if ($github_token) $headers['Authorization'] = 'Bearer ' . sanitize_text_field($github_token);

        $images = array();
        foreach (array('marketing-assets/screenshots', 'screenshots') as $directory) {
            $url = 'https://api.github.com/repos/' . $repository . '/contents/' . $directory . '?ref=' . rawurlencode($branch);
            $response = wp_remote_get($url, array('timeout' => 5, 'redirection' => 1, 'headers' => $headers));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) continue;
            $items = json_decode(wp_remote_retrieve_body($response), true);
            if (!is_array($items)) continue;
            foreach ($items as $item) {
                if (($item['type'] ?? '') !== 'file' || empty($item['download_url']) || empty($item['name'])) continue;
                $extension = strtolower(pathinfo($item['name'], PATHINFO_EXTENSION));
                if (!in_array($extension, array('png', 'jpg', 'jpeg', 'webp', 'gif'), true)) continue;
                $images[] = array(
                    'name' => sanitize_text_field(pathinfo($item['name'], PATHINFO_FILENAME)),
                    'url' => esc_url_raw($item['download_url']),
                );
            }
            if ($images) break;
        }
        usort($images, static function ($a, $b) {
            return strnatcasecmp($a['name'], $b['name']);
        });
        set_transient($cache_key, $images, 30 * MINUTE_IN_SECONDS);
        return $images;
    }

    private static function render_screenshot_gallery($project) {
        $images = self::repository_screenshots($project);
        if (!$images) return '';
        $id = function_exists('wp_unique_id') ? wp_unique_id('uapm-gallery-') : 'uapm-gallery-' . absint($project->id);
        ob_start();
        ?>
        <section class="uapm-screenshot-gallery" id="<?php echo esc_attr($id); ?>" aria-label="<?php echo esc_attr(self::label('Скріншоти продукту', 'Product screenshots')); ?>">
            <h2><?php echo esc_html(self::label('Скріншоти', 'Screenshots')); ?></h2>
            <div class="uapm-gallery-grid">
                <?php foreach ($images as $index => $image): ?>
                    <button type="button" class="uapm-gallery-thumb" data-index="<?php echo (int) $index; ?>" aria-label="<?php echo esc_attr(self::label('Відкрити скріншот', 'Open screenshot') . ': ' . $image['name']); ?>">
                        <img src="<?php echo esc_url($image['url']); ?>" alt="<?php echo esc_attr($image['name']); ?>" loading="lazy">
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="uapm-gallery-lightbox" hidden role="dialog" aria-modal="true" aria-label="<?php echo esc_attr(self::label('Перегляд скріншотів', 'Screenshot viewer')); ?>">
                <button type="button" class="uapm-gallery-close" aria-label="<?php echo esc_attr(self::label('Закрити', 'Close')); ?>">&times;</button>
                <button type="button" class="uapm-gallery-prev" aria-label="<?php echo esc_attr(self::label('Попереднє фото', 'Previous image')); ?>">&#10094;</button>
                <img class="uapm-gallery-full" src="" alt="">
                <button type="button" class="uapm-gallery-next" aria-label="<?php echo esc_attr(self::label('Наступне фото', 'Next image')); ?>">&#10095;</button>
                <div class="uapm-gallery-count"></div>
            </div>
        </section>
        <style>
        #<?php echo esc_attr($id); ?>{clear:both;margin:36px 0 12px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-thumb{display:block;padding:0;border:1px solid #ddd;border-radius:12px;overflow:hidden;background:#f5f5f5;cursor:zoom-in;aspect-ratio:16/10}
        #<?php echo esc_attr($id); ?> .uapm-gallery-thumb img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .2s}
        #<?php echo esc_attr($id); ?> .uapm-gallery-thumb:hover img{transform:scale(1.04)}
        #<?php echo esc_attr($id); ?> .uapm-gallery-lightbox{position:fixed;inset:0;z-index:999999;background:rgba(0,0,0,.92);display:flex;align-items:center;justify-content:center;padding:56px 64px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-lightbox[hidden]{display:none}
        #<?php echo esc_attr($id); ?> .uapm-gallery-full{max-width:calc(100vw - 150px);max-height:calc(100vh - 120px);width:auto;height:auto;object-fit:contain;border-radius:8px;box-shadow:0 10px 50px rgba(0,0,0,.45)}
        #<?php echo esc_attr($id); ?> .uapm-gallery-close,#<?php echo esc_attr($id); ?> .uapm-gallery-prev,#<?php echo esc_attr($id); ?> .uapm-gallery-next{position:absolute;border:0;background:rgba(255,255,255,.16);color:#fff;border-radius:50%;width:44px;height:44px;font-size:28px;cursor:pointer}
        #<?php echo esc_attr($id); ?> .uapm-gallery-close{top:18px;right:20px;font-size:32px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-prev{left:16px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-next{right:16px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-count{position:absolute;bottom:18px;left:0;right:0;text-align:center;color:#fff;font:14px Arial,sans-serif}
        @media(max-width:600px){#<?php echo esc_attr($id); ?> .uapm-gallery-lightbox{padding:48px 12px}#<?php echo esc_attr($id); ?> .uapm-gallery-full{max-width:calc(100vw - 76px);max-height:calc(100vh - 110px)}#<?php echo esc_attr($id); ?> .uapm-gallery-prev{left:4px}#<?php echo esc_attr($id); ?> .uapm-gallery-next{right:4px}}
        </style>
        <script>
        (function(){var root=document.getElementById(<?php echo wp_json_encode($id); ?>);if(!root||root.dataset.ready)return;root.dataset.ready='1';
        var thumbs=Array.prototype.slice.call(root.querySelectorAll('.uapm-gallery-thumb')),box=root.querySelector('.uapm-gallery-lightbox'),full=root.querySelector('.uapm-gallery-full'),count=root.querySelector('.uapm-gallery-count'),index=0;
        function show(n){index=(n+thumbs.length)%thumbs.length;var im=thumbs[index].querySelector('img');full.src=im.src;full.alt=im.alt;count.textContent=(index+1)+' / '+thumbs.length;}
        function open(n){show(n);box.hidden=false;document.body.style.overflow='hidden';root.querySelector('.uapm-gallery-close').focus();}
        function close(){box.hidden=true;document.body.style.overflow='';thumbs[index].focus();}
        thumbs.forEach(function(b){b.addEventListener('click',function(){open(Number(b.dataset.index)||0);});});
        root.querySelector('.uapm-gallery-close').addEventListener('click',close);
        root.querySelector('.uapm-gallery-prev').addEventListener('click',function(){show(index-1);});
        root.querySelector('.uapm-gallery-next').addEventListener('click',function(){show(index+1);});
        box.addEventListener('click',function(e){if(e.target===box)close();});
        document.addEventListener('keydown',function(e){if(box.hidden)return;if(e.key==='Escape')close();if(e.key==='ArrowLeft')show(index-1);if(e.key==='ArrowRight')show(index+1);});
        })();
        </script>
        <?php
        return ob_get_clean();
    }

    public static function render_screenshots_shortcode($atts) {
        $atts = shortcode_atts(array('id' => 0), $atts, 'uapm_project_screenshots');
        $project = class_exists('UAPM_Projects') ? UAPM_Projects::get(absint($atts['id'])) : null;
        return $project ? self::render_screenshot_gallery($project) : '';
    }

    public static function render_description_shortcode($atts) {
        $atts = shortcode_atts(array('id' => 0), $atts, 'uapm_project_description');
        $project_id = absint($atts['id']);
        $project = class_exists('UAPM_Projects') ? UAPM_Projects::get($project_id) : null;
        if (!$project) return '';
        $logo = self::project_logo_url($project);
        $short = (string) UAPM_Projects::get_meta($project_id, 'promo_short', $project->description);
        $description = (string) UAPM_Projects::get_meta($project_id, 'product_description', '');
        $custom_layout = strpos($description, '[uapm_project_field') !== false;
        if ($custom_layout) {
            ob_start();
            echo '<article class="uapm-product-description" style="max-width:100%;line-height:1.65">' . do_shortcode(wp_kses_post($description)) . '</article>';
            echo self::render_screenshot_gallery($project);
            return ob_get_clean();
        }
        $benefits = preg_split('/\r\n|\r|\n/', (string) UAPM_Projects::get_meta($project_id, 'pro_benefits', ''), -1, PREG_SPLIT_NO_EMPTY);
        $free_url = (string) UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        $pro_url = (string) UAPM_Projects::get_meta($project_id, 'product_page_pro_download', '');
        $price = '';
        if (class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            $service = \UAPM\PayBox\UPB_Services::by_slug($project->slug);
            if ($service && class_exists('\\UAPM\\PayBox\\UPB_Freemius')) {
                $pricing = \UAPM\PayBox\UPB_Freemius::service_pricing($service);
                if (!empty($pricing['usd_price'])) {
                    $price = '$' . number_format_i18n((float) $pricing['usd_price'], 2);
                    if (!empty($pricing['uah_price'])) $price .= ' (≈ ' . number_format_i18n((float) $pricing['uah_price'], 0) . ' грн)';
                }
            }
        }
        $contacts = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $buy = function_exists('\\UAPM\\PayBox\\upb_service_id') ? do_shortcode('[upb_pay id="' . esc_attr($project->slug) . '" button="Придбати PRO"]') : '';
        ob_start();
        echo '<article class="uapm-product-description" style="max-width:100%;line-height:1.65">';
        if ($logo) echo '<div style="float:left;margin:0 18px 12px 0;max-width:120px"><img src="' . $logo . '" alt="' . esc_attr($project->name) . '" style="display:block;max-width:120px;height:auto"></div>';
        echo '<h1>' . esc_html($project->name) . '</h1>';
        if ($short) echo '<p>' . esc_html($short) . '</p>';
        echo '<div style="clear:both"></div>';
        if ($description) echo '<div class="uapm-product-long-description">' . wp_kses_post($description) . '</div>';
        if ($benefits) {
            echo '<h2>' . esc_html(self::label('Переваги PRO', 'PRO benefits')) . '</h2><ul>';
            foreach ($benefits as $benefit) echo '<li>' . esc_html(trim($benefit)) . '</li>';
            echo '</ul>';
        }
        if ($price) echo '<p><strong>' . esc_html(self::label('Ціна PRO:', 'PRO price:')) . '</strong> ' . esc_html($price) . '</p>';
        if ($buy) echo '<div class="uapm-product-buy">' . $buy . '</div>';
        if ($free_url || $pro_url) {
            echo '<p>';
            if ($free_url) echo '<a class="button uapm-download-free" href="' . esc_url($free_url) . '">' . esc_html(self::label('Скачати FREE', 'Download FREE')) . '</a>';
            if ($pro_url) echo ($free_url ? ' ' : '') . '<a class="button uapm-download-pro" href="' . esc_url($pro_url) . '">' . esc_html(self::label('Скачати PRO', 'Download PRO')) . '</a>';
            echo '</p>';
        }
        echo '<p><strong>' . esc_html(self::label('Версія:', 'Version:')) . '</strong> ' . esc_html($project->version) . '</p>';
        if (!empty($contacts['public_contact_name']) || !empty($contacts['public_contact_email']) || !empty($contacts['public_contact_phone'])) {
            echo '<div class="uapm-product-contacts"><h3>' . esc_html(self::label('Контакти', 'Contact')) . '</h3>';
            if (!empty($contacts['public_contact_name'])) echo '<p>' . esc_html($contacts['public_contact_name']) . '</p>';
            if (!empty($contacts['public_contact_email'])) echo '<p><a href="mailto:' . esc_attr($contacts['public_contact_email']) . '">' . esc_html($contacts['public_contact_email']) . '</a></p>';
            if (!empty($contacts['public_contact_phone'])) echo '<p>' . esc_html($contacts['public_contact_phone']) . '</p>';
            if (!empty($contacts['public_contact_url'])) echo '<p><a href="' . esc_url($contacts['public_contact_url']) . '">' . esc_html($contacts['public_contact_url']) . '</a></p>';
            echo '</div>';
        }
        echo '</article>';
        echo self::render_screenshot_gallery($project);
        return ob_get_clean();
    }

    private static function render_plan_data_items($data) {
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            if (is_array($decoded)) $data = $decoded;
            else return $data !== '' ? '<li>' . esc_html($data) . '</li>' : '';
        }
        if (!is_array($data) || !$data) return '';
        $html = '';
        foreach ($data as $key => $value) {
            $label = is_string($key) && !is_numeric($key) ? sanitize_text_field($key) : '';
            if (is_array($value)) {
                $nested = self::render_plan_data_items($value);
                if ($nested !== '') $html .= '<li>' . ($label !== '' ? '<strong>' . esc_html($label) . '</strong>' : '') . '<ul>' . $nested . '</ul></li>';
            } elseif (is_bool($value)) {
                if ($value) $html .= '<li>' . esc_html($label !== '' ? $label : 'Так') . '</li>';
            } elseif ($value !== null && (string) $value !== '') {
                $html .= '<li>' . ($label !== '' ? '<strong>' . esc_html($label) . ':</strong> ' : '') . esc_html((string) $value) . '</li>';
            }
        }
        return $html;
    }

    public static function render_project_field_shortcode($atts) {
        $atts = shortcode_atts(array('id'=>0,'field'=>''), $atts, 'uapm_project_field');
        $project_id = absint($atts['id']);
        $field = sanitize_key($atts['field']);
        $project = class_exists('UAPM_Projects') ? UAPM_Projects::get($project_id) : null;
        if (!$project) return '';
        $logo = self::project_logo_url($project);
        $contacts = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        switch ($field) {
            case 'title':
                return '<h1>' . esc_html($project->name) . '</h1>';
            case 'logo':
                return $logo ? '<p class="uapm-project-logo-wrap"><img src="' . esc_url($logo) . '" alt="' . esc_attr($project->name) . '" style="display:block;max-width:150px;height:auto"></p>' : '';
            case 'short':
                $value = (string) UAPM_Projects::get_meta($project_id, 'promo_short', $project->description);
                return $value ? '<p>' . esc_html($value) . '</p>' : '';
            case 'description':
                $description = (string) UAPM_Projects::get_meta($project_id, 'product_description', '');
                if ($description !== '') return '<div class="uapm-product-long-description">' . do_shortcode(wp_kses_post($description)) . '</div>';
                $description = (string) $project->description;
                return $description !== '' ? '<div class="uapm-product-long-description">' . wpautop(esc_html($description)) . '</div>' : '';
            case 'free_pro':
                $plans = class_exists('UAPM_Projects') ? UAPM_Projects::get_plans($project_id, true) : array();
                $html = '<section class="uapm-free-pro-conditions">';
                $rendered = false;
                foreach ((array) $plans as $plan) {
                    $type = sanitize_key((string) ($plan->plan_type ?? ''));
                    if (!in_array($type, array('free','pro'), true)) continue;
                    $rendered = true;
                    $html .= '<div class="uapm-product-plan uapm-product-plan--' . esc_attr($type) . '"><h2>' . esc_html(strtoupper($type)) . '</h2>';
                    if (!empty($plan->name)) $html .= '<h3>' . esc_html($plan->name) . '</h3>';
                    if (!empty($plan->description)) $html .= wpautop(esc_html($plan->description));
                    $features = self::render_plan_data_items(json_decode((string) ($plan->features ?? ''), true));
                    $limits = self::render_plan_data_items(json_decode((string) ($plan->limits_data ?? ''), true));
                    if ($features !== '') $html .= '<h4>Можливості</h4><ul>' . $features . '</ul>';
                    if ($limits !== '') $html .= '<h4>Умови та обмеження</h4><ul>' . $limits . '</ul>';
                    $html .= '</div>';
                }
                if (!$rendered) {
                    $free = (string) UAPM_Projects::get_meta($project_id, 'free_benefits', UAPM_Projects::get_meta($project_id, 'free_description', ''));
                    $pro = (string) UAPM_Projects::get_meta($project_id, 'pro_benefits', '');
                    if ($free !== '') $html .= '<div class="uapm-product-plan uapm-product-plan--free"><h2>FREE</h2>' . wpautop(esc_html($free)) . '</div>';
                    if ($pro !== '') $html .= '<div class="uapm-product-plan uapm-product-plan--pro"><h2>PRO</h2>' . wpautop(esc_html($pro)) . '</div>';
                    $rendered = ($free !== '' || $pro !== '');
                }
                return $rendered ? $html . '</section>' : '';
            case 'pro_benefits':
                $items = preg_split('/\r\n|\r|\n/', (string) UAPM_Projects::get_meta($project_id, 'pro_benefits', ''), -1, PREG_SPLIT_NO_EMPTY);
                if (!$items) return '';
                $html = '<ul>';
                foreach ($items as $item) $html .= '<li>' . esc_html(trim($item)) . '</li>';
                return $html . '</ul>';
            case 'price':
                $price_data = self::project_price_data($project);
                return !empty($price_data['original_label']) ? '<p class="uapm-project-price"><strong>' . esc_html(self::label('Ціна PRO:', 'PRO price:')) . '</strong> ' . esc_html($price_data['original_label']) . '</p>' : '';
            case 'buy_button':
                return do_shortcode('[upb_pay id="' . esc_attr($project->slug) . '" button="Придбати PRO"]');
            case 'freemius_button':
                $service = self::project_service($project);
                if (!$service || !class_exists('\\UAPM\\PayBox\\UPB_Freemius')) return '';
                $url = \UAPM\PayBox\UPB_Freemius::checkout_url($service);
                if (!$url) return '';
                $user = wp_get_current_user();
                if ($user && is_email($user->user_email)) $url = add_query_arg(array('user_email'=>$user->user_email,'readonly_user'=>'true'), $url);
                return '<p class="uapm-freemius-actions"><a class="button uapm-pay-freemius" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">Сплатити ПРО</a></p>';
            case 'privat_discount_cta':
                $price_data = self::project_price_data($project);
                $service = $price_data['service'];
                $privat_url = $service && !empty($service['privat_konvert_url']) ? $service['privat_konvert_url'] : (class_exists('\\UAPM\\PayBox\\UPB_Settings') ? \UAPM\PayBox\UPB_Settings::get('privat_default_url') : '');
                if (!$service || empty($service['enabled']) || empty($service['privat_konvert_enabled']) || !$privat_url || empty($price_data['original_label'])) return '';
                return '<p class="uapm-privat-cta"><a class="button" href="#uapm-privat-payment-' . $project_id . '">Отримати ПРО зі знижкою 20%</a></p>';
            case 'privat_discount_payment':
                $price_data = self::project_price_data($project);
                $service = $price_data['service'];
                $privat_url = $service && !empty($service['privat_konvert_url']) ? $service['privat_konvert_url'] : (class_exists('\\UAPM\\PayBox\\UPB_Settings') ? \UAPM\PayBox\UPB_Settings::get('privat_default_url') : '');
                if (!$service || empty($service['enabled']) || empty($service['privat_konvert_enabled']) || !$privat_url || empty($price_data['original_label'])) return '';
                $slug = sanitize_title($service['slug'] ?? $project->slug);
                $payment = do_shortcode('[upb_pay id="' . esc_attr($slug) . '" button="Оплатити через Приват Конверт зі знижкою 20%" privat_only="1"]');
                if (!$payment) return '';
                return '<section class="uapm-privat-payment" id="uapm-privat-payment-' . $project_id . '"><h2>Оплата ПРО через Приват Конверт</h2><p>Стандартна ціна: <del>' . esc_html($price_data['original_label']) . '</del></p><p><strong>До сплати зі знижкою 20%: ' . esc_html($price_data['discounted_label']) . '</strong></p>' . $payment . '</section>';
            case 'free_download':
            case 'pro_download':
                $meta = 'free_download' === $field ? 'product_page_free_download' : 'product_page_pro_download';
                $url = (string) UAPM_Projects::get_meta($project_id, $meta, '');
                if (!$url) return '';
                $label = 'free_download' === $field ? 'Скачати' : 'Скачати PRO';
                $class = 'free_download' === $field ? 'uapm-download-free' : 'uapm-download-pro';
                return '<p class="uapm-download-actions"><a class="button ' . esc_attr($class) . '" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($label) . '</a></p>';
            case 'contacts':
                $html = '<div class="uapm-product-contacts"><h3>' . esc_html(self::label('Контакти', 'Contact')) . '</h3>';
                if (!empty($contacts['public_contact_name'])) $html .= '<p>' . esc_html($contacts['public_contact_name']) . '</p>';
                if (!empty($contacts['public_contact_email'])) $html .= '<p><a href="mailto:' . esc_attr($contacts['public_contact_email']) . '">' . esc_html($contacts['public_contact_email']) . '</a></p>';
                if (!empty($contacts['public_contact_phone'])) $html .= '<p>' . esc_html($contacts['public_contact_phone']) . '</p>';
                if (!empty($contacts['public_contact_url'])) $html .= '<p><a href="' . esc_url($contacts['public_contact_url']) . '">' . esc_html($contacts['public_contact_url']) . '</a></p>';
                return $html . '</div>';
            case 'version':
                return '<p><strong>' . esc_html(self::label('Версія:', 'Version:')) . '</strong> ' . esc_html((string) UAPM_Projects::get_meta($project_id, 'product_page_version', $project->version)) . '</p>';
        }
        return '';
    }

    public static function save_description() {
        check_ajax_referer('uapm_save_product_description', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        $project_id = isset($_POST['project_id']) ? absint($_POST['project_id']) : 0;
        $project = UAPM_Projects::get($project_id);
        if (!$project) wp_send_json_error(array('message' => 'Проєкт не знайдено.'), 404);
        $content = isset($_POST['content']) ? wp_kses_post(wp_unslash($_POST['content'])) : '';
        UAPM_Projects::save_meta($project_id, 'product_description', $content);
        if (class_exists('UAPM_Product_Pages') && is_callable(array('UAPM_Product_Pages', 'generate'))) UAPM_Product_Pages::generate($project_id);
        if (class_exists('UAPM_Email_Templates') && is_callable(array('UAPM_Email_Templates', 'save_project_template'))) UAPM_Email_Templates::save_project_template($project_id);
        wp_send_json_success(array('message' => 'Опис продукту збережено.'));
    }

    public static function preview_description() {
        check_ajax_referer('uapm_preview_product_description', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        $project_id = isset($_POST['project_id']) ? absint($_POST['project_id']) : 0;
        $project = UAPM_Projects::get($project_id);
        if (!$project) wp_send_json_error(array('message' => 'Проєкт не знайдено.'), 404);
        $content = isset($_POST['content']) ? wp_kses_post(wp_unslash($_POST['content'])) : '';
        $custom_layout = strpos($content, '[uapm_project_field') !== false;
        if ($custom_layout) {
            $html = do_shortcode($content);
        } else {
            $html  = self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'logo'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'title'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'short'));
            $html .= '<div>' . do_shortcode($content) . '</div>';
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'pro_benefits'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'price'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'buy_button'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'free_download'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'pro_download'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'contacts'));
        }
        wp_send_json_success(array('html' => wp_kses_post($html)));
    }

    public static function handle_generate() {
        if (!current_user_can('manage_options') && !current_user_can('uapm_manage_projects')) {
            wp_die(esc_html__('Access denied.', 'ua-project-manager'));
        }
        $project_id = isset($_POST['project_id']) ? absint($_POST['project_id']) : 0;
        check_admin_referer('uapm_generate_product_page_' . $project_id);
        $result = self::generate($project_id);
        $url = admin_url('admin.php?page=uapm-projects&edit_project=' . $project_id);
        $url = add_query_arg(is_wp_error($result) ? 'product_page_error' : 'product_page_updated', is_wp_error($result) ? rawurlencode($result->get_error_message()) : '1', $url);
        wp_safe_redirect($url);
        exit;
    }

    public static function handle_save_download_urls() {
        if (!current_user_can('manage_options') && !current_user_can('uapm_manage_projects')) wp_die('Недостатньо прав.');
        $project_id = absint($_POST['project_id'] ?? 0);
        check_admin_referer('uapm_save_project_download_urls_' . $project_id);
        $project = UAPM_Projects::get($project_id);
        if (!$project) wp_die('Проєкт не знайдено.');
        UAPM_Projects::save_meta($project_id, 'permanent_download_url', esc_url_raw(wp_unslash($_POST['permanent_download_url'] ?? '')));
        UAPM_Projects::save_meta($project_id, 'free_download_url', esc_url_raw(wp_unslash($_POST['free_download_url'] ?? '')));
        UAPM_Projects::save_meta($project_id, 'pro_download_url', esc_url_raw(wp_unslash($_POST['pro_download_url'] ?? '')));
        self::generate($project_id);
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-projects', 'edit_project' => $project_id, 'download_urls_saved' => 1), admin_url('admin.php')));
        exit;
    }

    public static function schedule_project_posts_migration() {
        if (!current_user_can('manage_options') || !class_exists('UAPM_Projects')) return;
        if (get_option('uapm_project_posts_sync_1530') === 'completed') return;
        if (!is_array(get_option('uapm_project_posts_migration_queue_1530', null))) {
            $ids = array();
            $total = UAPM_Projects::count();
            for ($offset = 0; $offset < $total; $offset += 200) {
                $projects = UAPM_Projects::get_all(array('limit'=>200,'offset'=>$offset,'orderby'=>'id','order'=>'ASC'));
                if (!$projects) break;
                foreach ($projects as $project) if (($project->status ?? 'active') !== 'archived') $ids[] = absint($project->id);
            }
            update_option('uapm_project_posts_migration_queue_1530', $ids, false);
        }
        if (!wp_next_scheduled('uapm_sync_project_posts_v1530')) {
            update_option('uapm_project_posts_sync_1530', 'running', false);
            wp_schedule_single_event(time() + 8, 'uapm_sync_project_posts_v1530');
        }
    }

    public static function process_project_posts_migration() {
        $queue = get_option('uapm_project_posts_migration_queue_1530', array());
        if (!is_array($queue) || !$queue) {
            update_option('uapm_project_posts_sync_1530', 'completed', false);
            delete_option('uapm_project_posts_migration_queue_1530');
            return;
        }
        $project_id = absint(array_shift($queue));
        $project = UAPM_Projects::get($project_id);
        if ($project && ($project->status ?? 'active') !== 'archived') {
            global $wpdb;
            $canonical_slug = sanitize_title((string) ($project->slug ?: $project->project_key));
            if ($canonical_slug !== '' && (string) $project->project_key !== $canonical_slug) {
                $wpdb->update($wpdb->prefix . 'uapm_projects', array('project_key'=>$canonical_slug,'updated_at'=>current_time('mysql')), array('id'=>$project_id), array('%s','%s'), array('%d'));
            }
            $paybox_service_id = 0;
            if (function_exists('UAPM\\PayBox\\sync_project_to_paybox')) $paybox_service_id = \UAPM\PayBox\sync_project_to_paybox($project_id);
            $paybox_warning = (string) get_option('uapm_paybox_project_sync_warning_' . $project_id, '');
            self::$defer_product_rewrite_flush = true;
            $result = self::generate($project_id);
            self::$defer_product_rewrite_flush = false;
            if (is_wp_error($result)) UAPM_Projects::save_meta($project_id, 'product_page_generation_status', $result->get_error_message());
            else {
                self::publish_generated_page($project_id);
                if (class_exists('UAPM_Project_Automation')) UAPM_Project_Automation::sync_project_menu($project_id);
                $sync_status = 'Запис продукту синхронізовано: ' . current_time('mysql');
                if ($paybox_warning !== '') $sync_status .= ' | Pay Box: ' . $paybox_warning;
                elseif (!$paybox_service_id) $sync_status .= ' | Увага: сервіс Pay Box не синхронізовано.';
                UAPM_Projects::save_meta($project_id, 'product_page_generation_status', $sync_status);
            }
        }
        update_option('uapm_project_posts_migration_queue_1530', $queue, false);
        if ($queue) wp_schedule_single_event(time() + 8, 'uapm_sync_project_posts_v1530');
        else {
            self::register_project_post_rewrite_rules();
            flush_rewrite_rules(false);
            $published_ids = get_posts(array('post_type'=>'post','post_status'=>'publish','posts_per_page'=>-1,'fields'=>'ids','meta_key'=>'_uapm_project_id','no_found_rows'=>true));
            $signature_parts = array();
            foreach ((array) $published_ids as $published_id) $signature_parts[] = absint($published_id) . ':' . (string) get_post_field('post_name', $published_id);
            sort($signature_parts);
            update_option('uapm_project_post_rewrite_signature', md5(implode('|', $signature_parts)), false);
            update_option('uapm_project_posts_sync_1530', 'completed', false);
            delete_option('uapm_project_posts_migration_queue_1530');
        }
    }

    public static function schedule_missing_pages_migration() {
        if ((!current_user_can('manage_options') && !current_user_can('uapm_manage_projects')) || get_option('uapm_product_pages_sync_1529') === 'completed') return;
        if (!wp_next_scheduled('uapm_generate_missing_product_pages')) {
            update_option('uapm_product_pages_sync_1529', 'running', false);
            wp_schedule_single_event(time() + 10, 'uapm_generate_missing_product_pages');
        }
    }

    public static function process_missing_pages_migration() {
        $queue = get_option('uapm_product_pages_migration_queue', null);
        if (!is_array($queue)) {
            $queue = array();
            if (class_exists('UAPM_Projects')) {
                $total_projects = UAPM_Projects::count();
                for ($offset = 0; $offset < $total_projects; $offset += 200) {
                    $projects = UAPM_Projects::get_all(array('limit' => 200, 'offset' => $offset, 'orderby' => 'name', 'order' => 'ASC'));
                    if (!$projects) break;
                    foreach ($projects as $project) {
                        if (!empty($project->github_repository) && ($project->status ?? 'active') !== 'archived') {
                            $queue[] = absint($project->id);
                        }
                    }
                }
            }
            update_option('uapm_product_pages_migration_queue', $queue, false);
        }
        if (!$queue) {
            update_option('uapm_product_pages_sync_1529', 'completed', false);
            delete_option('uapm_product_pages_migration_queue');
            return;
        }
        $project_id = absint(array_shift($queue));
        self::generate($project_id);
        update_option('uapm_product_pages_migration_queue', $queue, false);
        if ($queue) {
            wp_schedule_single_event(time() + 15, 'uapm_generate_missing_product_pages');
        } else {
            update_option('uapm_product_pages_sync_1529', 'completed', false);
            delete_option('uapm_product_pages_migration_queue');
        }
    }

    public static function handle_upload_project_screenshots() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) wp_die('Недостатньо прав.');
        $project_id = absint($_POST['project_id'] ?? 0);
        $screenshot_nonce = sanitize_text_field(wp_unslash($_POST['uapm_screenshot_nonce'] ?? ''));
        if (!$project_id || !$screenshot_nonce || !wp_verify_nonce($screenshot_nonce, 'uapm_upload_project_screenshots_' . $project_id)) {
            wp_die('Перевірка безпеки не пройдена. Оновіть сторінку та повторіть завантаження.');
        }
        $project = UAPM_Projects::get($project_id);
        if (!$project || empty($project->github_repository)) wp_die('Проєкт або GitHub-репозиторій не знайдено.');
        $repository = self::repository($project->github_repository);
        if (is_wp_error($repository)) wp_die(esc_html($repository->get_error_message()));
        $github = class_exists('UAPM_GitHub') ? UAPM_GitHub::get_settings() : array();
        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $token = !empty($github['token']) ? $github['token'] : ($settings['github_token'] ?? '');
        if (!$token) {
            UAPM_Projects::save_meta($project_id, 'github_screenshots_sync_status', 'Для завантаження скриншотів потрібен GitHub token із правами Contents: Read and write.');
            wp_safe_redirect(add_query_arg(array('page'=>'uapm-projects','edit_project'=>$project_id,'uapm_notice'=>'error','uapm_message'=>rawurlencode('Потрібен GitHub token із правами Contents: Read and write.')), admin_url('admin.php')));
            exit;
        }
        $branch = !empty($project->github_branch) ? sanitize_text_field($project->github_branch) : 'main';
        $headers = array(
            'Authorization' => 'Bearer ' . sanitize_text_field($token),
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => 'UA-Project-Manager-Screenshot-Uploader',
            'Content-Type' => 'application/json',
        );
        $ids = isset($_POST['attachment_ids']) ? array_values(array_unique(array_filter(array_map('absint', (array) wp_unslash($_POST['attachment_ids']))))) : array();
        if (!$ids) {
            wp_safe_redirect(add_query_arg(array('page'=>'uapm-projects','edit_project'=>$project_id,'uapm_notice'=>'error','uapm_message'=>rawurlencode('Спочатку виберіть зображення у медіатеці.')), admin_url('admin.php')));
            exit;
        }
        $base = 'https://api.github.com/repos/' . $repository . '/contents/marketing-assets/screenshots/';
        $uploaded = 0;
        $failed = array();
        foreach ($ids as $attachment_id) {
            $file = get_attached_file($attachment_id);
            if (!$file || !is_file($file)) { $failed[] = $attachment_id . ': файл не знайдено'; continue; }
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (!in_array($extension, array('png','jpg','jpeg','webp','gif'), true)) { $failed[] = $attachment_id . ': непідтримуваний формат'; continue; }
            $size = filesize($file);
            if (!$size || $size > 15 * MB_IN_BYTES) { $failed[] = $attachment_id . ': файл більший за 15 МБ або порожній'; continue; }
            $filename = sanitize_file_name(pathinfo($file, PATHINFO_FILENAME) . '-' . $attachment_id . '.' . $extension);
            $path = 'marketing-assets/screenshots/' . $filename;
            $url = 'https://api.github.com/repos/' . $repository . '/contents/' . $path . '?ref=' . rawurlencode($branch);
            $check = wp_remote_get($url, array('timeout'=>15,'headers'=>$headers));
            if (!is_wp_error($check) && (int) wp_remote_retrieve_response_code($check) === 200) { $uploaded++; continue; }
            if (is_wp_error($check) || (int) wp_remote_retrieve_response_code($check) !== 404) { $failed[] = $filename . ': не вдалося перевірити GitHub'; continue; }
            $binary = file_get_contents($file);
            if (!is_string($binary)) { $failed[] = $filename . ': не вдалося прочитати файл'; continue; }
            $payload = array(
                'message' => 'Add product screenshot: ' . $filename,
                'content' => base64_encode($binary),
                'branch' => $branch,
            );
            $write = wp_remote_request('https://api.github.com/repos/' . $repository . '/contents/' . $path, array(
                'method' => 'PUT',
                'timeout' => 30,
                'headers' => $headers,
                'body' => wp_json_encode($payload),
            ));
            if (!is_wp_error($write) && in_array((int) wp_remote_retrieve_response_code($write), array(200,201), true)) $uploaded++;
            else $failed[] = $filename . ': GitHub не прийняв файл';
        }
        $status = 'Скриншотів у GitHub: ' . $uploaded . '.';
        if ($failed) $status .= ' Помилки: ' . implode('; ', array_slice($failed, 0, 5));
        UAPM_Projects::save_meta($project_id, 'github_screenshots_sync_status', $status);
        delete_transient('uapm_project_shots_' . md5(strtolower($repository . ':' . $branch)));
        $type = $failed ? 'warning' : 'success';
        wp_safe_redirect(add_query_arg(array('page'=>'uapm-projects','edit_project'=>$project_id,'uapm_notice'=>$type,'uapm_message'=>rawurlencode($status)), admin_url('admin.php')));
        exit;
    }

    public static function render_project_panel($project) {
        if (!is_object($project) || empty($project->github_repository)) {
            return;
        }
        $project_id = absint($project->id);
        $page_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        $page_url = $page_id ? (get_post_status($page_id) === 'publish' ? get_permalink($page_id) : get_preview_post_link($page_id)) : '';
        $edit_url = $page_id ? get_edit_post_link($page_id, 'raw') : '';
        $version = UAPM_Projects::get_meta($project_id, 'product_page_version', '');
        $free_download = UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        $pro_download = UAPM_Projects::get_meta($project_id, 'product_page_pro_download', '');
        $screenshots = self::repository_screenshots($project);
        $screenshot_count = count($screenshots);
        $logo_url = self::project_logo_url($project);
        $asset_status = (string) UAPM_Projects::get_meta($project_id, 'github_asset_sync_status', '');
        $screenshot_status = (string) UAPM_Projects::get_meta($project_id, 'github_screenshots_sync_status', '');
        $page_status = (string) UAPM_Projects::get_meta($project_id, 'product_page_generation_status', '');
        $tracked_buttons = class_exists('\\UAPM\\ClickCounter\\UACC_Embedded') ? \UAPM\ClickCounter\UACC_Embedded::get_project_buttons($project_id) : array();
        wp_enqueue_media();
        echo '<div class="uapm-form" style="margin-top:16px">';
        echo '<h2>🌐 ' . esc_html(self::label('Автоматична сторінка продукту', 'Automatic product page')) . '</h2>';
        if ($logo_url) echo '<p><img src="' . esc_url($logo_url) . '" alt="' . esc_attr($project->name) . '" style="width:96px;height:96px;object-fit:contain;border:1px solid #dcdcde;border-radius:12px;padding:6px;background:#fff"> <a href="' . esc_url($logo_url) . '" target="_blank" rel="noopener noreferrer">Логотип у GitHub</a></p>';
        if ($asset_status) echo '<p class="description">' . esc_html($asset_status) . '</p>';
        if ($page_status) echo '<p class="description">' . esc_html($page_status) . '</p>';
        echo '<p>' . esc_html(self::label('Після збереження GitHub-посилання менеджер створює чернетку сторінки продукту з описом, логотипом, скриншотами та відповідними посиланнями на завантаження.', 'Saving the GitHub URL creates a draft product page with platform-specific download links and the latest release details.')) . '</p>';
        echo '<p>' . esc_html(self::label('Кнопок завантаження Click Counter створено: ', 'Tracked download buttons created: ')) . count($tracked_buttons) . '</p>';
        echo '<p>' . esc_html(self::label('Скріншотів у GitHub: ', 'GitHub screenshots: ')) . absint($screenshot_count) . '</p>';
        if ($screenshot_status) echo '<p class="description">' . esc_html($screenshot_status) . '</p>';
        if ($screenshots) {
            echo '<div style="display:flex;flex-wrap:wrap;gap:8px;margin:10px 0">';
            foreach (array_slice($screenshots, 0, 8) as $shot) echo '<a href="' . esc_url($shot['url']) . '" target="_blank" rel="noopener noreferrer"><img src="' . esc_url($shot['url']) . '" alt="' . esc_attr($shot['name']) . '" style="width:112px;height:76px;object-fit:cover;border:1px solid #dcdcde;border-radius:6px"></a>';
            echo '</div>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0;padding:12px;background:#f8fafc;border:1px solid #dcdcde;border-radius:8px">';
        echo '<input type="hidden" name="action" value="uapm_upload_project_screenshots"><input type="hidden" name="project_id" value="' . $project_id . '">';
        wp_nonce_field('uapm_upload_project_screenshots_' . $project_id);
        echo '<div class="uapm-screenshot-ids"></div><button type="button" class="button uapm-select-project-screenshots">Вибрати скриншоти з медіатеки</button> <span class="uapm-selected-screenshot-count">Зображення не вибрано</span> ';
        echo '<button type="submit" class="button button-primary">Завантажити в GitHub</button>';
        echo '<p class="description">Вибирай реальні скриншоти інтерфейсу продукту. Вони будуть збережені в marketing-assets/screenshots/ у цьому репозиторії.</p>';
        echo '</form>';
        if ($page_id && $page_url) {
            echo '<p><strong>' . esc_html(self::label('Сторінку створено', 'Page created')) . '</strong>';
            if ($version) echo ' · ' . esc_html($version);
            echo ' · <a href="' . esc_url($edit_url) . '">' . esc_html(self::label('Редагувати чернетку', 'Edit draft')) . '</a>';
            echo ' · <a href="' . esc_url($page_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Переглянути', 'Preview')) . '</a></p>';
            if ($free_download) echo '<p><a href="' . esc_url($free_download) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Постійне посилання Free ZIP', 'Permanent Free ZIP link')) . '</a>';
            if ($pro_download) echo ' <a class="button" href="' . esc_url($pro_download) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Скачати PRO', 'Download PRO')) . '</a>';
            if ($free_download || $pro_download) echo '</p>';
        } else {
            echo '<p><span class="uapm-status uapm-status-pending">' . esc_html(self::label('Ще не створено', 'Not created yet')) . '</span></p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:14px">';
        echo '<input type="hidden" name="action" value="uapm_save_project_download_urls"><input type="hidden" name="project_id" value="' . $project_id . '">';
        wp_nonce_field('uapm_save_project_download_urls_' . $project_id);
        echo '<h3>Постійні посилання на завантаження</h3>';
        echo '<p><label>Загальне / постійне посилання<br><input type="url" class="large-text" name="permanent_download_url" value="' . esc_attr(UAPM_Projects::get_meta($project_id, 'permanent_download_url', '')) . '" placeholder="https://..."></label></p>';
        echo '<p><label>FREE завантаження<br><input type="url" class="large-text" name="free_download_url" value="' . esc_attr(UAPM_Projects::get_meta($project_id, 'free_download_url', '')) . '" placeholder="https://..."></label></p>';
        echo '<p><label>PRO завантаження<br><input type="url" class="large-text" name="pro_download_url" value="' . esc_attr(UAPM_Projects::get_meta($project_id, 'pro_download_url', '')) . '" placeholder="https://..."></label></p>';
        submit_button('Зберегти посилання', 'secondary', 'submit', false);
        echo '</form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_generate_product_page"><input type="hidden" name="project_id" value="' . $project_id . '">';
        wp_nonce_field('uapm_generate_product_page_' . $project_id);
        echo '<button type="submit" class="button button-secondary">' . esc_html(self::label('Створити / оновити чернетку зі свіжих даних GitHub', 'Create / refresh product page from GitHub')) . '</button>';
        echo '</form></div>';
    }

    private static function label($uk, $en) {
        return (function_exists('get_user_locale') ? strpos(get_user_locale(), 'uk') === 0 : strpos(get_locale(), 'uk') === 0) ? $uk : $en;
    }
}

, 'index.php?p=' . absint($id), 'top');
        }
    }

    public static function filter_project_post_permalink($permalink, $post) {
        if ($post instanceof WP_Post && $post->post_type === 'post' && get_post_meta($post->ID, '_uapm_project_id', true)) {
            $slug = sanitize_title((string) $post->post_name);
            if ($slug !== '') return home_url('/' . $slug . '/');
        }
        return $permalink;
    }

    private static function flush_product_post_rewrite_rules_if_changed() {
        if (self::$defer_product_rewrite_flush) return;
        $ids = get_posts(array(
            'post_type' => 'post',
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_key' => '_uapm_project_id',
            'no_found_rows' => true,
        ));
        $signature_parts = array();
        foreach ((array) $ids as $id) $signature_parts[] = absint($id) . ':' . (string) get_post_field('post_name', $id);
        sort($signature_parts);
        $signature = md5(implode('|', $signature_parts));
        if (get_option('uapm_project_post_rewrite_signature') === $signature) return;
        self::register_project_post_rewrite_rules();
        flush_rewrite_rules(false);
        update_option('uapm_project_post_rewrite_signature', $signature, false);
    }

    public static function handle_product_post_status_change($new_status, $old_status, $post) {
        if (!$post || $post->post_type !== 'post' || !get_post_meta($post->ID, '_uapm_project_id', true)) return;
        self::flush_product_post_rewrite_rules_if_changed();
    }

    public static function redirect_legacy_product_page_url() {
        if (!isset($_GET['page_id'])) return;
        $post_id = absint(wp_unslash($_GET['page_id']));
        $post = $post_id ? get_post($post_id) : null;
        if (!$post || $post->post_type !== 'post' || $post->post_status !== 'publish' || !get_post_meta($post_id, '_uapm_project_id', true)) return;
        $target = get_permalink($post_id);
        if ($target && !is_wp_error($target)) {
            wp_safe_redirect($target, 301);
            exit;
        }
    }

    public static function on_project_saved($project_id, $data = array()) {
        $project = UAPM_Projects::get($project_id);
        if (!$project) return;
        self::generate($project_id);
    }

    private static function repository($url) {
        if (class_exists('UAPM_GitHub')) {
            return UAPM_GitHub::normalize_repository($url);
        }
        $url = preg_replace('#^https?://github\.com/#i', '', trim((string) $url));
        $url = trim(preg_replace('/\.git$/i', '', $url), '/');
        return preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $url) ? $url : new WP_Error('uapm_product_repo', 'Некоректне посилання на GitHub.');
    }

    private static function github_api_token() {
        $github = class_exists('UAPM_GitHub') ? UAPM_GitHub::get_settings() : array();
        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        return !empty($github['token']) ? $github['token'] : ($settings['github_token'] ?? '');
    }

    private static function release_data($repository) {
        $cache_key = 'uapm_product_release_' . md5(strtolower($repository));
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }
        $github_token = self::github_api_token();
        $release_headers = array(
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'UA-Project-Manager-Product-Pages',
            'X-GitHub-Api-Version' => '2022-11-28',
        );
        if ($github_token) $release_headers['Authorization'] = 'Bearer ' . sanitize_text_field($github_token);
        $response = wp_remote_get('https://api.github.com/repos/' . $repository . '/releases/latest', array(
            'timeout' => 15,
            'redirection' => 2,
            'headers' => $release_headers,
        ));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return array();
        }
        $release = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($release) || empty($release['tag_name'])) {
            return array();
        }
        $assets = array();
        foreach ((array) ($release['assets'] ?? array()) as $asset) {
            if (!empty($asset['name'])) {
                $assets[strtolower(sanitize_file_name($asset['name']))] = sanitize_file_name($asset['name']);
            }
        }
        $data = array(
            'version' => sanitize_text_field($release['tag_name']),
            'assets' => $assets,
            'release_url' => !empty($release['html_url']) ? esc_url_raw($release['html_url']) : 'https://github.com/' . $repository . '/releases',
        );
        set_transient($cache_key, $data, 15 * MINUTE_IN_SECONDS);
        return $data;
    }

    private static function asset_url($repository, $assets, $names) {
        foreach ($names as $name) {
            $key = strtolower($name);
            if (isset($assets[$key])) {
                return 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($assets[$key]);
            }
        }
        return '';
    }

    private static function fetch_template($repository, $branch, $project_type = 'wordpress') {
        $branch = $branch ? sanitize_text_field($branch) : 'main';
        $type = sanitize_key($project_type);
        $paths = array(
            'marketing-assets/product-page-' . $type . '.html',
            'product-page-' . $type . '.html',
            'marketing-assets/product-page.html',
            'product-page.html',
        );
        if ($type === 'wordpress') {
            array_unshift($paths, 'marketing-assets/product-page-wp.html', 'product-page-wp.html');
        }
        foreach ($paths as $path) {
            $url = 'https://raw.githubusercontent.com/' . $repository . '/' . rawurlencode($branch) . '/' . $path;
            $response = wp_remote_get($url, array('timeout' => 12, 'redirection' => 2, 'headers' => array('User-Agent' => 'UA-Project-Manager')));
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) continue;
            $body = wp_remote_retrieve_body($response);
            if (is_string($body) && strlen($body) <= 120000 && trim($body) !== '') return $body;
        }
        return '';
    }

    private static function download_urls($repository, $repo_slug, $assets) {
        $free_url = self::asset_url($repository, $assets, array($repo_slug . '.zip', $repo_slug . '-free.zip'));
        $pro_url = self::asset_url($repository, $assets, array($repo_slug . '-pro.zip', $repo_slug . '-premium.zip'));
        if ($repo_slug === 'ua-backup') {
            $free_url = $free_url ?: 'https://github.com/portallcomua/ua-backup/releases/latest/download/ua-backup-free.zip';
            $pro_url = $pro_url ?: 'https://github.com/portallcomua/ua-backup-pro/releases/latest/download/ua-backup-pro.zip';
        } elseif ($repo_slug === 'ua-backup-pro') {
            $free_url = '';
            $pro_url = $pro_url ?: self::asset_url($repository, $assets, array('ua-backup-pro.zip', 'ua-backup-pro-pro.zip'));
            $pro_url = $pro_url ?: 'https://github.com/portallcomua/ua-backup-pro/releases/latest/download/ua-backup-pro.zip';
        } elseif ($repo_slug === 'ai-mass-article-creator') {
            // The repository's release workflow publishes this exact case-sensitive ZIP name.
            $free_url = $free_url ?: self::asset_url($repository, $assets, array('Ai-mass-article-creator.zip'));
            $free_url = $free_url ?: 'https://github.com/portallcomua/Ai-mass-article-creator/releases/latest/download/Ai-mass-article-creator.zip';
            // Only expose a PRO archive when the release actually contains one.
            $pro_url = self::asset_url($repository, $assets, array('Ai-mass-article-creator-pro.zip', 'ai-mass-article-creator-pro.zip'));
        } elseif (in_array($repo_slug, array('ua-forms', 'ua-admin-menu'), true)) {
            $free_url = $free_url ?: 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($repo_slug . '.zip');
            $pro_url = $pro_url ?: 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($repo_slug . '-pro.zip');
        } else {
            $free_url = $free_url ?: 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($repo_slug . '.zip');
        }
        return array($free_url, $pro_url);
    }

    private static function first_release_asset_url($repository, $assets, $extensions, $prefer_terms = array(), $require_preferred_match = false) {
        $fallback = '';
        foreach ((array) $assets as $filename) {
            $filename = sanitize_file_name($filename);
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (!in_array($extension, $extensions, true)) continue;
            $url = 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($filename);
            $lower = strtolower($filename);
            foreach ($prefer_terms as $term) {
                if (strpos($lower, $term) !== false) return $url;
            }
            if ($fallback === '') $fallback = $url;
        }
        return $require_preferred_match ? '' : $fallback;
    }

    private static function project_download_urls($project, $repository, $repo_slug, $assets) {
        if (($project->project_type ?? 'wordpress') === 'wordpress') {
            list($auto_free, $auto_pro) = self::download_urls($repository, $repo_slug, $assets);
            $manual_free = (string) UAPM_Projects::get_meta($project->id, 'free_download_url', UAPM_Projects::get_meta($project->id, 'permanent_download_url', ''));
            $manual_pro = (string) UAPM_Projects::get_meta($project->id, 'pro_download_url', '');
            return array($manual_free ?: $auto_free, $manual_pro ?: $auto_pro);
        }
        $free = (string) UAPM_Projects::get_meta($project->id, 'free_download_url', UAPM_Projects::get_meta($project->id, 'permanent_download_url', ''));
        $pro = (string) UAPM_Projects::get_meta($project->id, 'pro_download_url', '');
        $type = sanitize_key($project->project_type ?? 'other');
        if ($type === 'android') {
            $free = $free ?: self::first_release_asset_url($repository, $assets, array('apk'), array('free', 'universal'));
            $pro = $pro ?: self::first_release_asset_url($repository, $assets, array('apk', 'aab'), array('pro', 'premium'), true);
        } elseif ($type === 'windows') {
            $free = $free ?: self::first_release_asset_url($repository, $assets, array('exe', 'msi', 'zip'), array('portable', 'free', 'setup', 'installer'));
            $pro = $pro ?: self::first_release_asset_url($repository, $assets, array('exe', 'msi', 'zip'), array('pro', 'premium'), true);
        } elseif ($type === 'web') {
            $free = $free ?: self::first_release_asset_url($repository, $assets, array('zip', 'tar', 'gz'), array('web', 'pwa', 'release'));
            $pro = $pro ?: self::first_release_asset_url($repository, $assets, array('zip', 'tar', 'gz'), array('pro', 'premium'), true);
        } else {
            $free = $free ?: self::first_release_asset_url($repository, $assets, array('zip', 'exe', 'msi', 'apk'), array('free'));
            $pro = $pro ?: self::first_release_asset_url($repository, $assets, array('zip', 'exe', 'msi', 'apk'), array('pro', 'premium'), true);
        }
        return array($free, $pro);
    }

    private static function project_logo_url($project) {
        $fallback = !empty($project->logo_url) ? esc_url_raw($project->logo_url) : '';
        if (empty($project->github_repository)) return $fallback;
        $repository = self::repository($project->github_repository);
        if (is_wp_error($repository)) return $fallback;
        $branch = !empty($project->github_branch) ? sanitize_text_field($project->github_branch) : 'main';
        $cache_key = 'uapm_project_logo_' . md5(strtolower($repository . ':' . $branch));
        $cached = get_transient($cache_key);
        if (is_string($cached) && $cached !== '') return $cached;
        $github_token = self::github_api_token();
        $headers = array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'UA-Project-Manager-Logo');
        if ($github_token) $headers['Authorization'] = 'Bearer ' . sanitize_text_field($github_token);
        $logo = '';
        foreach (array('icon.ico', 'icon.png', 'logo.png', 'logo.svg', 'assets/icon.png', 'assets/logo.png', 'marketing-assets/icon.svg', 'marketing-assets/icon.png', 'marketing-assets/logo.svg') as $file) {
            $url = 'https://api.github.com/repos/' . $repository . '/contents/' . $file . '?ref=' . rawurlencode($branch);
            $response = wp_remote_get($url, array('timeout' => 5, 'redirection' => 1, 'headers' => $headers));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) continue;
            $item = json_decode(wp_remote_retrieve_body($response), true);
            if (!empty($item['download_url'])) { $logo = esc_url_raw($item['download_url']); break; }
        }
        set_transient($cache_key, $logo, 30 * MINUTE_IN_SECONDS);
        return $logo ?: $fallback;
    }

    private static function build_content($project, $repository, $release, $tracked_button_ids = array()) {
        $repo_parts = explode('/', $repository);
        $repo_slug = sanitize_title(end($repo_parts));
        list($free_url, $pro_url) = self::project_download_urls($project, $repository, $repo_slug, $release['assets'] ?? array());
        $release_url = !empty($release['release_url']) ? $release['release_url'] : 'https://github.com/' . $repository . '/releases';
        $wporg_url = ($project->project_type ?? 'wordpress') === 'wordpress' ? UAPM_Projects::get_meta($project->id, 'wporg_url', '') : '';
        $price = '';
        $service = null;
        if (class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            $service_slug = $repo_slug === 'ua-backup-pro' ? 'ua-backup' : $project->slug;
            $service = \UAPM\PayBox\UPB_Services::by_slug($service_slug);
            if ($service && class_exists('\\UAPM\\PayBox\\UPB_Freemius')) {
                $pricing = \UAPM\PayBox\UPB_Freemius::service_pricing($service);
                if (!empty($pricing['usd_price'])) {
                    $price = '$' . number_format_i18n((float) $pricing['usd_price'], 2);
                    if (!empty($pricing['uah_price'])) $price .= ' (≈ ' . number_format_i18n((float) $pricing['uah_price'], 0) . ' грн)';
                }
            }
            if (!$price && $service && !empty($service['price'])) $price = sanitize_text_field($service['price']);
        }
        $buy_button = '[upb_pay id="' . sanitize_title($project->slug) . '" button="Придбати PRO"]';
        if (!function_exists('\\UAPM\\PayBox\\upb_service_id')) {
            $buy_button = '';
        }
        $template = self::fetch_template($repository, $project->github_branch ?? 'main', $project->project_type ?? 'wordpress');
        $logo_url = self::project_logo_url($project);
        $has_logo_placeholder = (strpos($template, '{{LOGO_URL}}') !== false || strpos($template, 'uapm-project-logo') !== false);
        $saved_description = (string) UAPM_Projects::get_meta($project->id, 'product_description', '');
        if (trim($saved_description) !== '') {
            $template = '[uapm_project_description id="' . absint($project->id) . '"]';
            $has_logo_placeholder = false;
        }
        if ($template === '') {
            $description = trim((string) $project->description);
            $template = '<h1>{{PLUGIN_NAME}}</h1><p>{{DESCRIPTION}}</p>{{FREE_DOWNLOAD_BUTTON}}{{PRO_DOWNLOAD_BUTTON}}{{PRICE_LINE}}<p>Версія: {{VERSION}}</p><p><a href="{{REPOSITORY_URL}}">GitHub</a></p>{{WPORG_BUTTON}}';
        }
        $wporg_button = $wporg_url ? '<p><a href="' . esc_url($wporg_url) . '">Переглянути у WordPress.org</a></p>' : '';
        $replacements = array(
            '{{LOGO_URL}}' => esc_url($logo_url),
            '{{SCREENSHOT_GALLERY}}' => '[uapm_project_screenshots id="' . absint($project->id) . '"]',
            '{{PLUGIN_NAME}}' => esc_html($project->name),
            '{{DESCRIPTION}}' => esc_html((string) $project->description),
            '{{VERSION}}' => esc_html((string) ($release['version'] ?? $project->version)),
            '{{FREE_DOWNLOAD_URL}}' => esc_url($free_url),
            '{{PRO_DOWNLOAD_URL}}' => esc_url($pro_url),
            '{{REPOSITORY_URL}}' => esc_url('https://github.com/' . $repository),
            '{{RELEASES_URL}}' => esc_url($release_url),
            '{{PRICE}}' => esc_html($price),
            '{{PRICE_LINE}}' => $price ? '<p><strong>' . esc_html(self::label('Ціна:', 'Price:')) . '</strong> ' . esc_html($price) . '</p>' : '',
            '{{FREE_DOWNLOAD_BUTTON}}' => $free_url ? '<p><a class="button uapm-download-free" href="' . esc_url($free_url) . '">' . esc_html(self::label('Скачати FREE', 'Download FREE')) . '</a></p>' : '',
            '{{PRO_DOWNLOAD_BUTTON}}' => $pro_url ? '<p><a class="button uapm-download-pro" href="' . esc_url($pro_url) . '">' . esc_html(self::label('Скачати PRO', 'Download PRO')) . '</a></p>' : '',
            '{{BUY_BUTTON}}' => $buy_button,
            '{{WPORG_BUTTON}}' => $wporg_button,
        );
        $template = str_replace(array_keys($replacements), array_values($replacements), $template);
        if (!$has_logo_placeholder && $logo_url) {
            $logo_markup = '<p class="uapm-project-logo-wrap"><img class="uapm-project-logo" src="' . esc_url($logo_url) . '" alt="' . esc_attr($project->name) . '" style="max-width:180px;max-height:120px;width:auto;height:auto;object-fit:contain"></p>';
            $template = $logo_markup . "\n" . $template;
        }
        if ($tracked_button_ids) {
            $tracked_ids = implode(',', array_map('absint', $tracked_button_ids));
            $tracked_shortcode = '[ua_click_counter id="' . esc_attr($tracked_ids) . '"]';
            if (strpos($template, '[ua_click_counter') !== false) {
                $template = preg_replace('/\\[ua_click_counter[^\\]]*\\]/', $tracked_shortcode, $template, 1);
            } else {
                $template .= "\n" . $tracked_shortcode;
            }
        } else {
            if (strpos($template, 'uapm-download-free') === false) {
                $free_button_url = $free_url ?: $release_url;
                $free_button_label = $free_url
                    ? self::label('Завантажити FREE', 'Download FREE')
                    : self::label('Усі завантаження та версії', 'All downloads and releases');
                $template .= '<p class="uapm-download-actions"><a class="button uapm-download-free" href="' . esc_url($free_button_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($free_button_label) . '</a></p>';
            }
            if (strpos($template, 'uapm-download-pro') === false && $pro_url) {
                $template .= '<p class="uapm-download-actions"><a class="button uapm-download-pro" href="' . esc_url($pro_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Завантажити PRO', 'Download PRO')) . '</a></p>';
            }
        }
        if (strpos($template, '[upb_pay') === false && $buy_button !== '') {
            $template .= '<p class="uapm-buy-actions">' . $buy_button . '</p>';
        }
        $privat_url = $service && !empty($service['privat_konvert_url'])
            ? $service['privat_konvert_url']
            : (class_exists('\\UAPM\\PayBox\\UPB_Settings') ? \UAPM\PayBox\UPB_Settings::get('privat_default_url') : '');
        if ($service && !empty($service['enabled']) && !empty($service['privat_konvert_enabled']) && $privat_url && strpos($template, 'uapm-privat-discount-note') === false) {
            $template .= '<p class="uapm-privat-discount-note"><strong>Знижка 20%</strong> при оплаті через Приват Конверт — кнопка покупки відкриває обидва способи оплати.</p>';
        }
        if (strpos($template, '[uapm_project_screenshots') === false) {
            $template .= "\n[uapm_project_screenshots id=\"" . absint($project->id) . "\"]";
        }
        return wp_kses_post($template);
    }

    private static function cleanup_duplicate_generated_pages($project_id, $keep_page_id) {
        $records = get_posts(array(
            'post_type' => array('page','post'),
            'post_status' => array('publish','draft','pending','private','trash'),
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_key' => '_uapm_project_id',
            'meta_value' => absint($project_id),
            'no_found_rows' => true,
        ));
        $snapshots = get_option('uapm_project_post_generated_snapshots', array());
        $legacy_snapshot = isset($snapshots[$project_id]) ? (string) $snapshots[$project_id] : '';
        foreach ((array) $records as $duplicate_id) {
            $duplicate_id = absint($duplicate_id);
            if (!$duplicate_id || $duplicate_id === absint($keep_page_id)) continue;
            $content = (string) get_post_field('post_content', $duplicate_id);
            $stored_hash = (string) get_post_meta($duplicate_id, '_uapm_generated_content_hash', true);
            $current_hash = hash('sha256', $content);
            $uapm_generated = get_post_meta($duplicate_id, '_uapm_generated_by', true) === 'ua-project-manager'
                && $stored_hash !== '' && hash_equals($stored_hash, $current_hash);
            $legacy_generated = get_post_type($duplicate_id) === 'post'
                && $legacy_snapshot !== '' && hash_equals($legacy_snapshot, $content);
            if ($uapm_generated || $legacy_generated) wp_delete_post($duplicate_id, true);
        }
    }

    private static function sync_project_promo_banner($project_id) {
        if (!class_exists('UAPM_Advertising') || !class_exists('UAPM_Projects')) return;
        $project = UAPM_Projects::get($project_id);
        if (!$project) return;
        $extras = UAPM_Advertising::get_project_extras($project_id);
        $banner_html = (string) ($extras['project_banner_html'] ?? '');
        if ($banner_html !== '' && empty($extras['project_banner_auto'])) return;
        UAPM_Advertising::save_project_extras($project_id, array(
            'project_type' => $project->project_type,
            'project_banner_html' => $banner_html,
            'project_banner_visible' => ($banner_html === '' || !empty($extras['project_banner_visible'])) ? 1 : 0,
            'all_projects_url' => $extras['all_projects_url'] ?? 'https://uaserver.pp.ua/',
            'all_projects_visible' => !empty($extras['all_projects_visible']),
            'ads_available' => !empty($extras['ads_available']),
            'adsense_enabled' => !empty($extras['adsense_enabled']),
        ));
    }

    /**
     * Append only missing UAPM/Pay Box shortcodes from the generated project template.
     * Existing page copy and layout are preserved.
     */
    private static function append_missing_project_shortcodes($post_id, $generated_content) {
        $post = get_post(absint($post_id));
        if (!$post || !in_array($post->post_type, array('page','post'), true)) return;
        $required = array();
        if (preg_match_all('/\[(?:uapm_project_description|uapm_project_screenshots|uapm_project_field|upb_pay)\b[^\]]*\]/', (string) $generated_content, $matches)) {
            $required = array_values(array_unique($matches[0]));
        }
        if (!$required) return;
        $content = (string) $post->post_content;
        $missing = array();
        foreach ($required as $shortcode) {
            $already_present = false;
            if (preg_match('/^\[uapm_project_field\b/i', $shortcode) && preg_match('/\bfield=["\']([^"\']+)["\']/i', $shortcode, $field_match)) {
                $field = preg_quote($field_match[1], '/');
                $already_present = (bool) preg_match('/\[uapm_project_field\b[^\]]*\bfield=["\']' . $field . '["\'][^\]]*\]/i', $content);
            } else {
                $tag = preg_quote(strtok(substr($shortcode, 1), " \t]"), '/');
                $already_present = (bool) preg_match('/\[' . $tag . '\b[^\]]*\]/i', $content);
            }
            if (!$already_present) $missing[] = $shortcode;
        }
        if (!$missing) return;
        $updated = rtrim($content) . "\n\n" . implode("\n\n", $missing);
        wp_update_post(wp_slash(array('ID'=>absint($post_id),'post_content'=>$updated)));
    }

    private static function project_category_id() {
        $term = get_term_by('slug', 'proekty', 'category');
        if (!$term) $term = get_term_by('name', 'Проекти', 'category');
        if (!$term) $term = get_term_by('name', 'Проєкти', 'category');
        if (!$term) {
            $created = wp_insert_term('Проекти', 'category', array('slug' => 'proekty'));
            if (is_wp_error($created)) return 0;
            return absint($created['term_id']);
        }
        return absint($term->term_id);
    }

    private static function build_modular_content($project) {
        $id = absint($project->id);
        $fields = array('logo','title','description','free_pro','price','free_download','freemius_button','privat_discount_cta','privat_discount_payment','pro_download');
        $content = array();
        foreach ($fields as $field) $content[] = '[uapm_project_field id="' . $id . '" field="' . $field . '"]';
        $content[] = '[uapm_project_screenshots id="' . $id . '"]';
        return implode("\n\n", $content);
    }

    private static function project_service($project) {
        if (!class_exists('\\UAPM\\PayBox\\UPB_Services')) return null;
        $service = \UAPM\PayBox\UPB_Services::by_slug($project->slug);
        if (!$service && !empty($project->project_key)) $service = \UAPM\PayBox\UPB_Services::by_slug($project->project_key);
        if (!$service) {
            $map = get_option('uapm_paybox_project_map', array());
            $service_id = is_array($map) && isset($map[(int) $project->id]) ? absint($map[(int) $project->id]) : 0;
            if ($service_id) $service = \UAPM\PayBox\UPB_Services::get($service_id);
        }
        return $service;
    }

    private static function project_price_data($project) {
        $result = array('service'=>null,'pricing'=>array(),'original'=>0,'discounted'=>0,'currency'=>'UAH','original_label'=>'','discounted_label'=>'');
        $service = self::project_service($project);
        if (!$service || !class_exists('\\UAPM\\PayBox\\UPB_Freemius')) return $result;
        $pricing = \UAPM\PayBox\UPB_Freemius::service_pricing($service);
        $amount = !empty($pricing['uah_price']) ? (float) $pricing['uah_price'] : (float) ($pricing['usd_price'] ?? 0);
        $currency = !empty($pricing['uah_price']) ? 'UAH' : (!empty($pricing['usd_price']) ? 'USD' : 'UAH');
        if ($amount <= 0) {
            $raw = (string) ($service['price'] ?? '');
            $amount = (float) preg_replace('/[^0-9.]/', '', $raw);
            if (preg_match('/(?:\$|USD)/i', $raw)) {
                $currency = 'USD';
                $rate = \UAPM\PayBox\UPB_Freemius::nbu_usd_rate();
                if ($rate > 0) { $amount = ceil(($amount * $rate) / 10) * 10; $currency = 'UAH'; }
            }
        }
        if ($amount > 0) {
            $discounted = round($amount * 0.8, 'USD' === $currency ? 2 : 0);
            $result['original'] = $amount;
            $result['discounted'] = $discounted;
            $result['currency'] = $currency;
            $result['original_label'] = ('USD' === $currency ? '$' . number_format_i18n($amount, 2) : number_format_i18n($amount, 0) . ' грн');
            $result['discounted_label'] = ('USD' === $currency ? '$' . number_format_i18n($discounted, 2) : number_format_i18n($discounted, 0) . ' грн');
        }
        $result['service'] = $service;
        $result['pricing'] = $pricing;
        return $result;
    }

    public static function generate($project_id) {
        $project_id = absint($project_id);
        $project = UAPM_Projects::get($project_id);
        if (!$project) return new WP_Error('uapm_product_project', 'Проєкт не знайдено.');
        $canonical_slug = sanitize_title((string) ($project->slug ?: $project->project_key));
        if ($canonical_slug === '') return new WP_Error('uapm_product_slug', 'У проєкту відсутній канонічний slug.');

        $repository = '';
        $release = array();
        $repo_slug = $canonical_slug;
        if (!empty($project->github_repository)) {
            $repository = self::repository($project->github_repository);
            if (is_wp_error($repository)) return $repository;
            $parts = explode('/', $repository);
            $repo_slug = sanitize_title(end($parts));
            $release = self::release_data($repository);
        }
        $free_download = (string) UAPM_Projects::get_meta($project_id, 'free_download_url', UAPM_Projects::get_meta($project_id, 'product_page_free_download', ''));
        $pro_download = (string) UAPM_Projects::get_meta($project_id, 'pro_download_url', UAPM_Projects::get_meta($project_id, 'product_page_pro_download', ''));
        $release_download_url = !empty($release['release_url']) ? $release['release_url'] : ($repository ? 'https://github.com/' . $repository . '/releases' : '');
        if ($repository) {
            list($auto_free, $auto_pro) = self::project_download_urls($project, $repository, $repo_slug, $release['assets'] ?? array());
            $free_download = $free_download ?: $auto_free;
            $pro_download = $pro_download ?: $auto_pro;
        }
        if ($repository && class_exists('\\UAPM\\ClickCounter\\UACC_Embedded')) {
            \UAPM\ClickCounter\UACC_Embedded::sync_project_download_buttons($project_id, $project->name, $free_download ?: $release_download_url, $pro_download);
        }

        $category_id = self::project_category_id();
        if (!$category_id) return new WP_Error('uapm_project_category', 'Не вдалося знайти або створити категорію «Проекти».');
        $content = self::build_modular_content($project);
        $post_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        $existing = $post_id ? get_post($post_id) : null;
        if (!$existing || !in_array($existing->post_type, array('post','page'), true)) { $existing = null; $post_id = 0; }

        if (!$existing) {
            $found = get_posts(array(
                'post_type' => array('post','page'),
                'post_status' => array('draft','pending','private','publish'),
                'posts_per_page' => 1,
                'fields' => 'all',
                'meta_key' => '_uapm_project_id',
                'meta_value' => $project_id,
                'no_found_rows' => true,
            ));
            if ($found) { $existing = $found[0]; $post_id = absint($existing->ID); }
        }
        if (!$existing) {
            $matches = get_posts(array(
                'post_type' => array('post','page'),
                'post_status' => array('draft','pending','private','publish'),
                'name' => $canonical_slug,
                'posts_per_page' => 1,
                'no_found_rows' => true,
            ));
            if ($matches) {
                $owner = absint(get_post_meta($matches[0]->ID, '_uapm_project_id', true));
                if ($owner && $owner !== $project_id) return new WP_Error('uapm_product_alias_in_use', 'Канонічний slug уже належить іншому проєкту: ' . $canonical_slug);
                $existing = $matches[0];
                $post_id = absint($existing->ID);
            }
        }
        if ($existing) {
            $owner = absint(get_post_meta($post_id, '_uapm_project_id', true));
            if ($owner && $owner !== $project_id) return new WP_Error('uapm_product_post_owned', 'Запис уже пов’язаний з іншим проєктом; автоматичне об’єднання зупинено.');
            if ($existing->post_type === 'page') {
                $converted = wp_update_post(wp_slash(array('ID'=>$post_id,'post_type'=>'post','post_name'=>$canonical_slug,'post_category'=>array($category_id))), true);
                if (is_wp_error($converted) || !$converted) return is_wp_error($converted) ? $converted : new WP_Error('uapm_convert_post', 'Не вдалося перетворити стару сторінку на запис.');
                $existing = get_post($post_id);
            }
        }

        $is_manual = false;
        if ($existing) {
            $stored_hash = (string) get_post_meta($post_id, '_uapm_generated_content_hash', true);
            $current_hash = hash('sha256', (string) $existing->post_content);
            $is_manual = (trim((string) $existing->post_content) !== '') && ($stored_hash === '' || !hash_equals($stored_hash, $current_hash));
            if ($is_manual && $stored_hash === '') {
                $snapshots = get_option('uapm_project_post_generated_snapshots', array());
                if (isset($snapshots[$project_id]) && (string) $snapshots[$project_id] === (string) $existing->post_content) $is_manual = false;
            }
        }

        $post_data = array('post_type'=>'post','post_title'=>sanitize_text_field($project->name),'post_name'=>$canonical_slug,'post_excerpt'=>sanitize_textarea_field($project->description),'post_category'=>array($category_id));
        if ($existing) {
            $categories = wp_get_post_categories($post_id);
            if (!is_wp_error($categories)) $post_data['post_category'] = array_values(array_unique(array_merge(array_map('absint',(array)$categories),array($category_id))));
            $post_data['ID'] = $post_id;
            if (!$is_manual) $post_data['post_content'] = $content;
            else {
                $post_data['post_title'] = $existing->post_title ?: sanitize_text_field($project->name);
                $post_data['post_excerpt'] = $existing->post_excerpt;
            }
            $saved_id = wp_update_post(wp_slash($post_data), true);
        } else {
            $post_data['post_status'] = 'draft';
            $post_data['post_content'] = $content;
            $saved_id = wp_insert_post(wp_slash($post_data), true);
        }
        if (is_wp_error($saved_id) || !$saved_id) return is_wp_error($saved_id) ? $saved_id : new WP_Error('uapm_product_post_failed', 'Не вдалося створити запис продукту.');
        $saved_slug = (string) get_post_field('post_name', $saved_id);
        if ($saved_slug !== $canonical_slug) {
            return new WP_Error('uapm_product_slug_conflict', 'WordPress не зміг встановити канонічний slug "' . $canonical_slug . '". Поточний slug: "' . $saved_slug . '". Перевірте конфлікт записів або сторінок.');
        }

        update_post_meta($saved_id, '_uapm_project_id', $project_id);
        update_post_meta($saved_id, '_uapm_generated_by', 'ua-project-manager');
        if (!$is_manual || !$existing) update_post_meta($saved_id, '_uapm_generated_content_hash', hash('sha256', (string) get_post_field('post_content', $saved_id)));
        if ($is_manual && get_post_meta($saved_id, '_uapm_modular_layout_version', true) !== '1.5.30') {
            self::append_missing_project_shortcodes($saved_id, $content);
            update_post_meta($saved_id, '_uapm_modular_layout_version', '1.5.30');
        } elseif (!$is_manual || !$existing) {
            update_post_meta($saved_id, '_uapm_modular_layout_version', '1.5.30');
        }

        UAPM_Projects::save_meta($project_id, 'product_page_slug', $canonical_slug);
        UAPM_Projects::save_meta($project_id, 'product_page_id', absint($saved_id));
        UAPM_Projects::save_meta($project_id, 'product_page_url', get_permalink($saved_id));
        UAPM_Projects::save_meta($project_id, 'product_page_version', sanitize_text_field($release['version'] ?? $project->version));
        UAPM_Projects::save_meta($project_id, 'product_page_free_download', $free_download ?: $release_download_url);
        UAPM_Projects::save_meta($project_id, 'product_page_pro_download', $pro_download);
        UAPM_Projects::save_meta($project_id, 'product_page_logo_url', self::project_logo_url($project));
        UAPM_Projects::save_meta($project_id, 'product_page_generated_at', current_time('mysql'));
        self::cleanup_duplicate_generated_pages($project_id, absint($saved_id));
        self::sync_project_promo_banner($project_id);
        self::publish_generated_page($project_id);
        if (class_exists('UAPM_Project_Automation')) UAPM_Project_Automation::sync_project_menu($project_id);
        if (class_exists('UAPM_Email_Templates') && is_callable(array('UAPM_Email_Templates','save_project_template'))) UAPM_Email_Templates::save_project_template($project_id);
        return absint($saved_id);
    }

    /**
     * Publish only an untouched page generated by UAPM after its AI description is ready.
     * Human-edited drafts are deliberately left unchanged and unpublished.
     */
    public static function publish_generated_page($project_id) {
        $project_id = absint($project_id);
        $page_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        if (!$project_id || !$page_id) {
            return 0;
        }
        $page = get_post($page_id);
        if (!$page || $page->post_type !== 'post') return 0;
        if ($page->post_status === 'publish') return $page_id;
        if (!in_array($page->post_status, array('draft', 'pending'), true)) return 0;
        if (get_post_meta($page_id, '_uapm_generated_by', true) !== 'ua-project-manager') return 0;
        $stored_hash = (string) get_post_meta($page_id, '_uapm_generated_content_hash', true);
        $current_hash = hash('sha256', (string) $page->post_content);
        if ($stored_hash === '' || !hash_equals($stored_hash, $current_hash)) return 0;
        $published = wp_update_post(array('ID' => $page_id, 'post_status' => 'publish'), true);
        return is_wp_error($published) ? $published : absint($published);
    }

    /**
     * Read real product screenshots committed to the linked repository.
     * Supported locations: marketing-assets/screenshots/ and screenshots/.
     */
    private static function repository_screenshots($project) {
        if (empty($project->github_repository)) return array();
        $repository = self::repository($project->github_repository);
        if (is_wp_error($repository)) return array();
        $branch = !empty($project->github_branch) ? sanitize_text_field($project->github_branch) : 'main';
        $cache_key = 'uapm_project_shots_' . md5(strtolower($repository . ':' . $branch));
        $cached = get_transient($cache_key);
        if (is_array($cached)) return $cached;

        $github_token = self::github_api_token();
        $headers = array(
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'UA-Project-Manager-Screenshots',
            'X-GitHub-Api-Version' => '2022-11-28',
        );
        if ($github_token) $headers['Authorization'] = 'Bearer ' . sanitize_text_field($github_token);

        $images = array();
        foreach (array('marketing-assets/screenshots', 'screenshots') as $directory) {
            $url = 'https://api.github.com/repos/' . $repository . '/contents/' . $directory . '?ref=' . rawurlencode($branch);
            $response = wp_remote_get($url, array('timeout' => 5, 'redirection' => 1, 'headers' => $headers));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) continue;
            $items = json_decode(wp_remote_retrieve_body($response), true);
            if (!is_array($items)) continue;
            foreach ($items as $item) {
                if (($item['type'] ?? '') !== 'file' || empty($item['download_url']) || empty($item['name'])) continue;
                $extension = strtolower(pathinfo($item['name'], PATHINFO_EXTENSION));
                if (!in_array($extension, array('png', 'jpg', 'jpeg', 'webp', 'gif'), true)) continue;
                $images[] = array(
                    'name' => sanitize_text_field(pathinfo($item['name'], PATHINFO_FILENAME)),
                    'url' => esc_url_raw($item['download_url']),
                );
            }
            if ($images) break;
        }
        usort($images, static function ($a, $b) {
            return strnatcasecmp($a['name'], $b['name']);
        });
        set_transient($cache_key, $images, 30 * MINUTE_IN_SECONDS);
        return $images;
    }

    private static function render_screenshot_gallery($project) {
        $images = self::repository_screenshots($project);
        if (!$images) return '';
        $id = function_exists('wp_unique_id') ? wp_unique_id('uapm-gallery-') : 'uapm-gallery-' . absint($project->id);
        ob_start();
        ?>
        <section class="uapm-screenshot-gallery" id="<?php echo esc_attr($id); ?>" aria-label="<?php echo esc_attr(self::label('Скріншоти продукту', 'Product screenshots')); ?>">
            <h2><?php echo esc_html(self::label('Скріншоти', 'Screenshots')); ?></h2>
            <div class="uapm-gallery-grid">
                <?php foreach ($images as $index => $image): ?>
                    <button type="button" class="uapm-gallery-thumb" data-index="<?php echo (int) $index; ?>" aria-label="<?php echo esc_attr(self::label('Відкрити скріншот', 'Open screenshot') . ': ' . $image['name']); ?>">
                        <img src="<?php echo esc_url($image['url']); ?>" alt="<?php echo esc_attr($image['name']); ?>" loading="lazy">
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="uapm-gallery-lightbox" hidden role="dialog" aria-modal="true" aria-label="<?php echo esc_attr(self::label('Перегляд скріншотів', 'Screenshot viewer')); ?>">
                <button type="button" class="uapm-gallery-close" aria-label="<?php echo esc_attr(self::label('Закрити', 'Close')); ?>">&times;</button>
                <button type="button" class="uapm-gallery-prev" aria-label="<?php echo esc_attr(self::label('Попереднє фото', 'Previous image')); ?>">&#10094;</button>
                <img class="uapm-gallery-full" src="" alt="">
                <button type="button" class="uapm-gallery-next" aria-label="<?php echo esc_attr(self::label('Наступне фото', 'Next image')); ?>">&#10095;</button>
                <div class="uapm-gallery-count"></div>
            </div>
        </section>
        <style>
        #<?php echo esc_attr($id); ?>{clear:both;margin:36px 0 12px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-thumb{display:block;padding:0;border:1px solid #ddd;border-radius:12px;overflow:hidden;background:#f5f5f5;cursor:zoom-in;aspect-ratio:16/10}
        #<?php echo esc_attr($id); ?> .uapm-gallery-thumb img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .2s}
        #<?php echo esc_attr($id); ?> .uapm-gallery-thumb:hover img{transform:scale(1.04)}
        #<?php echo esc_attr($id); ?> .uapm-gallery-lightbox{position:fixed;inset:0;z-index:999999;background:rgba(0,0,0,.92);display:flex;align-items:center;justify-content:center;padding:56px 64px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-lightbox[hidden]{display:none}
        #<?php echo esc_attr($id); ?> .uapm-gallery-full{max-width:calc(100vw - 150px);max-height:calc(100vh - 120px);width:auto;height:auto;object-fit:contain;border-radius:8px;box-shadow:0 10px 50px rgba(0,0,0,.45)}
        #<?php echo esc_attr($id); ?> .uapm-gallery-close,#<?php echo esc_attr($id); ?> .uapm-gallery-prev,#<?php echo esc_attr($id); ?> .uapm-gallery-next{position:absolute;border:0;background:rgba(255,255,255,.16);color:#fff;border-radius:50%;width:44px;height:44px;font-size:28px;cursor:pointer}
        #<?php echo esc_attr($id); ?> .uapm-gallery-close{top:18px;right:20px;font-size:32px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-prev{left:16px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-next{right:16px}
        #<?php echo esc_attr($id); ?> .uapm-gallery-count{position:absolute;bottom:18px;left:0;right:0;text-align:center;color:#fff;font:14px Arial,sans-serif}
        @media(max-width:600px){#<?php echo esc_attr($id); ?> .uapm-gallery-lightbox{padding:48px 12px}#<?php echo esc_attr($id); ?> .uapm-gallery-full{max-width:calc(100vw - 76px);max-height:calc(100vh - 110px)}#<?php echo esc_attr($id); ?> .uapm-gallery-prev{left:4px}#<?php echo esc_attr($id); ?> .uapm-gallery-next{right:4px}}
        </style>
        <script>
        (function(){var root=document.getElementById(<?php echo wp_json_encode($id); ?>);if(!root||root.dataset.ready)return;root.dataset.ready='1';
        var thumbs=Array.prototype.slice.call(root.querySelectorAll('.uapm-gallery-thumb')),box=root.querySelector('.uapm-gallery-lightbox'),full=root.querySelector('.uapm-gallery-full'),count=root.querySelector('.uapm-gallery-count'),index=0;
        function show(n){index=(n+thumbs.length)%thumbs.length;var im=thumbs[index].querySelector('img');full.src=im.src;full.alt=im.alt;count.textContent=(index+1)+' / '+thumbs.length;}
        function open(n){show(n);box.hidden=false;document.body.style.overflow='hidden';root.querySelector('.uapm-gallery-close').focus();}
        function close(){box.hidden=true;document.body.style.overflow='';thumbs[index].focus();}
        thumbs.forEach(function(b){b.addEventListener('click',function(){open(Number(b.dataset.index)||0);});});
        root.querySelector('.uapm-gallery-close').addEventListener('click',close);
        root.querySelector('.uapm-gallery-prev').addEventListener('click',function(){show(index-1);});
        root.querySelector('.uapm-gallery-next').addEventListener('click',function(){show(index+1);});
        box.addEventListener('click',function(e){if(e.target===box)close();});
        document.addEventListener('keydown',function(e){if(box.hidden)return;if(e.key==='Escape')close();if(e.key==='ArrowLeft')show(index-1);if(e.key==='ArrowRight')show(index+1);});
        })();
        </script>
        <?php
        return ob_get_clean();
    }

    public static function render_screenshots_shortcode($atts) {
        $atts = shortcode_atts(array('id' => 0), $atts, 'uapm_project_screenshots');
        $project = class_exists('UAPM_Projects') ? UAPM_Projects::get(absint($atts['id'])) : null;
        return $project ? self::render_screenshot_gallery($project) : '';
    }

    public static function render_description_shortcode($atts) {
        $atts = shortcode_atts(array('id' => 0), $atts, 'uapm_project_description');
        $project_id = absint($atts['id']);
        $project = class_exists('UAPM_Projects') ? UAPM_Projects::get($project_id) : null;
        if (!$project) return '';
        $logo = self::project_logo_url($project);
        $short = (string) UAPM_Projects::get_meta($project_id, 'promo_short', $project->description);
        $description = (string) UAPM_Projects::get_meta($project_id, 'product_description', '');
        $custom_layout = strpos($description, '[uapm_project_field') !== false;
        if ($custom_layout) {
            ob_start();
            echo '<article class="uapm-product-description" style="max-width:100%;line-height:1.65">' . do_shortcode(wp_kses_post($description)) . '</article>';
            echo self::render_screenshot_gallery($project);
            return ob_get_clean();
        }
        $benefits = preg_split('/\r\n|\r|\n/', (string) UAPM_Projects::get_meta($project_id, 'pro_benefits', ''), -1, PREG_SPLIT_NO_EMPTY);
        $free_url = (string) UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        $pro_url = (string) UAPM_Projects::get_meta($project_id, 'product_page_pro_download', '');
        $price = '';
        if (class_exists('\\UAPM\\PayBox\\UPB_Services')) {
            $service = \UAPM\PayBox\UPB_Services::by_slug($project->slug);
            if ($service && class_exists('\\UAPM\\PayBox\\UPB_Freemius')) {
                $pricing = \UAPM\PayBox\UPB_Freemius::service_pricing($service);
                if (!empty($pricing['usd_price'])) {
                    $price = '$' . number_format_i18n((float) $pricing['usd_price'], 2);
                    if (!empty($pricing['uah_price'])) $price .= ' (≈ ' . number_format_i18n((float) $pricing['uah_price'], 0) . ' грн)';
                }
            }
        }
        $contacts = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $buy = function_exists('\\UAPM\\PayBox\\upb_service_id') ? do_shortcode('[upb_pay id="' . esc_attr($project->slug) . '" button="Придбати PRO"]') : '';
        ob_start();
        echo '<article class="uapm-product-description" style="max-width:100%;line-height:1.65">';
        if ($logo) echo '<div style="float:left;margin:0 18px 12px 0;max-width:120px"><img src="' . $logo . '" alt="' . esc_attr($project->name) . '" style="display:block;max-width:120px;height:auto"></div>';
        echo '<h1>' . esc_html($project->name) . '</h1>';
        if ($short) echo '<p>' . esc_html($short) . '</p>';
        echo '<div style="clear:both"></div>';
        if ($description) echo '<div class="uapm-product-long-description">' . wp_kses_post($description) . '</div>';
        if ($benefits) {
            echo '<h2>' . esc_html(self::label('Переваги PRO', 'PRO benefits')) . '</h2><ul>';
            foreach ($benefits as $benefit) echo '<li>' . esc_html(trim($benefit)) . '</li>';
            echo '</ul>';
        }
        if ($price) echo '<p><strong>' . esc_html(self::label('Ціна PRO:', 'PRO price:')) . '</strong> ' . esc_html($price) . '</p>';
        if ($buy) echo '<div class="uapm-product-buy">' . $buy . '</div>';
        if ($free_url || $pro_url) {
            echo '<p>';
            if ($free_url) echo '<a class="button uapm-download-free" href="' . esc_url($free_url) . '">' . esc_html(self::label('Скачати FREE', 'Download FREE')) . '</a>';
            if ($pro_url) echo ($free_url ? ' ' : '') . '<a class="button uapm-download-pro" href="' . esc_url($pro_url) . '">' . esc_html(self::label('Скачати PRO', 'Download PRO')) . '</a>';
            echo '</p>';
        }
        echo '<p><strong>' . esc_html(self::label('Версія:', 'Version:')) . '</strong> ' . esc_html($project->version) . '</p>';
        if (!empty($contacts['public_contact_name']) || !empty($contacts['public_contact_email']) || !empty($contacts['public_contact_phone'])) {
            echo '<div class="uapm-product-contacts"><h3>' . esc_html(self::label('Контакти', 'Contact')) . '</h3>';
            if (!empty($contacts['public_contact_name'])) echo '<p>' . esc_html($contacts['public_contact_name']) . '</p>';
            if (!empty($contacts['public_contact_email'])) echo '<p><a href="mailto:' . esc_attr($contacts['public_contact_email']) . '">' . esc_html($contacts['public_contact_email']) . '</a></p>';
            if (!empty($contacts['public_contact_phone'])) echo '<p>' . esc_html($contacts['public_contact_phone']) . '</p>';
            if (!empty($contacts['public_contact_url'])) echo '<p><a href="' . esc_url($contacts['public_contact_url']) . '">' . esc_html($contacts['public_contact_url']) . '</a></p>';
            echo '</div>';
        }
        echo '</article>';
        echo self::render_screenshot_gallery($project);
        return ob_get_clean();
    }

    private static function render_plan_data_items($data) {
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            if (is_array($decoded)) $data = $decoded;
            else return $data !== '' ? '<li>' . esc_html($data) . '</li>' : '';
        }
        if (!is_array($data) || !$data) return '';
        $html = '';
        foreach ($data as $key => $value) {
            $label = is_string($key) && !is_numeric($key) ? sanitize_text_field($key) : '';
            if (is_array($value)) {
                $nested = self::render_plan_data_items($value);
                if ($nested !== '') $html .= '<li>' . ($label !== '' ? '<strong>' . esc_html($label) . '</strong>' : '') . '<ul>' . $nested . '</ul></li>';
            } elseif (is_bool($value)) {
                if ($value) $html .= '<li>' . esc_html($label !== '' ? $label : 'Так') . '</li>';
            } elseif ($value !== null && (string) $value !== '') {
                $html .= '<li>' . ($label !== '' ? '<strong>' . esc_html($label) . ':</strong> ' : '') . esc_html((string) $value) . '</li>';
            }
        }
        return $html;
    }

    public static function render_project_field_shortcode($atts) {
        $atts = shortcode_atts(array('id'=>0,'field'=>''), $atts, 'uapm_project_field');
        $project_id = absint($atts['id']);
        $field = sanitize_key($atts['field']);
        $project = class_exists('UAPM_Projects') ? UAPM_Projects::get($project_id) : null;
        if (!$project) return '';
        $logo = self::project_logo_url($project);
        $contacts = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        switch ($field) {
            case 'title':
                return '<h1>' . esc_html($project->name) . '</h1>';
            case 'logo':
                return $logo ? '<p class="uapm-project-logo-wrap"><img src="' . esc_url($logo) . '" alt="' . esc_attr($project->name) . '" style="display:block;max-width:150px;height:auto"></p>' : '';
            case 'short':
                $value = (string) UAPM_Projects::get_meta($project_id, 'promo_short', $project->description);
                return $value ? '<p>' . esc_html($value) . '</p>' : '';
            case 'description':
                $description = (string) UAPM_Projects::get_meta($project_id, 'product_description', '');
                if ($description !== '') return '<div class="uapm-product-long-description">' . do_shortcode(wp_kses_post($description)) . '</div>';
                $description = (string) $project->description;
                return $description !== '' ? '<div class="uapm-product-long-description">' . wpautop(esc_html($description)) . '</div>' : '';
            case 'free_pro':
                $plans = class_exists('UAPM_Projects') ? UAPM_Projects::get_plans($project_id, true) : array();
                $html = '<section class="uapm-free-pro-conditions">';
                $rendered = false;
                foreach ((array) $plans as $plan) {
                    $type = sanitize_key((string) ($plan->plan_type ?? ''));
                    if (!in_array($type, array('free','pro'), true)) continue;
                    $rendered = true;
                    $html .= '<div class="uapm-product-plan uapm-product-plan--' . esc_attr($type) . '"><h2>' . esc_html(strtoupper($type)) . '</h2>';
                    if (!empty($plan->name)) $html .= '<h3>' . esc_html($plan->name) . '</h3>';
                    if (!empty($plan->description)) $html .= wpautop(esc_html($plan->description));
                    $features = self::render_plan_data_items(json_decode((string) ($plan->features ?? ''), true));
                    $limits = self::render_plan_data_items(json_decode((string) ($plan->limits_data ?? ''), true));
                    if ($features !== '') $html .= '<h4>Можливості</h4><ul>' . $features . '</ul>';
                    if ($limits !== '') $html .= '<h4>Умови та обмеження</h4><ul>' . $limits . '</ul>';
                    $html .= '</div>';
                }
                if (!$rendered) {
                    $free = (string) UAPM_Projects::get_meta($project_id, 'free_benefits', UAPM_Projects::get_meta($project_id, 'free_description', ''));
                    $pro = (string) UAPM_Projects::get_meta($project_id, 'pro_benefits', '');
                    if ($free !== '') $html .= '<div class="uapm-product-plan uapm-product-plan--free"><h2>FREE</h2>' . wpautop(esc_html($free)) . '</div>';
                    if ($pro !== '') $html .= '<div class="uapm-product-plan uapm-product-plan--pro"><h2>PRO</h2>' . wpautop(esc_html($pro)) . '</div>';
                    $rendered = ($free !== '' || $pro !== '');
                }
                return $rendered ? $html . '</section>' : '';
            case 'pro_benefits':
                $items = preg_split('/\r\n|\r|\n/', (string) UAPM_Projects::get_meta($project_id, 'pro_benefits', ''), -1, PREG_SPLIT_NO_EMPTY);
                if (!$items) return '';
                $html = '<ul>';
                foreach ($items as $item) $html .= '<li>' . esc_html(trim($item)) . '</li>';
                return $html . '</ul>';
            case 'price':
                $price_data = self::project_price_data($project);
                return !empty($price_data['original_label']) ? '<p class="uapm-project-price"><strong>' . esc_html(self::label('Ціна PRO:', 'PRO price:')) . '</strong> ' . esc_html($price_data['original_label']) . '</p>' : '';
            case 'buy_button':
                return do_shortcode('[upb_pay id="' . esc_attr($project->slug) . '" button="Придбати PRO"]');
            case 'freemius_button':
                $service = self::project_service($project);
                if (!$service || !class_exists('\\UAPM\\PayBox\\UPB_Freemius')) return '';
                $url = \UAPM\PayBox\UPB_Freemius::checkout_url($service);
                if (!$url) return '';
                $user = wp_get_current_user();
                if ($user && is_email($user->user_email)) $url = add_query_arg(array('user_email'=>$user->user_email,'readonly_user'=>'true'), $url);
                return '<p class="uapm-freemius-actions"><a class="button uapm-pay-freemius" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">Сплатити ПРО</a></p>';
            case 'privat_discount_cta':
                $price_data = self::project_price_data($project);
                $service = $price_data['service'];
                $privat_url = $service && !empty($service['privat_konvert_url']) ? $service['privat_konvert_url'] : (class_exists('\\UAPM\\PayBox\\UPB_Settings') ? \UAPM\PayBox\UPB_Settings::get('privat_default_url') : '');
                if (!$service || empty($service['enabled']) || empty($service['privat_konvert_enabled']) || !$privat_url || empty($price_data['original_label'])) return '';
                return '<p class="uapm-privat-cta"><a class="button" href="#uapm-privat-payment-' . $project_id . '">Отримати ПРО зі знижкою 20%</a></p>';
            case 'privat_discount_payment':
                $price_data = self::project_price_data($project);
                $service = $price_data['service'];
                $privat_url = $service && !empty($service['privat_konvert_url']) ? $service['privat_konvert_url'] : (class_exists('\\UAPM\\PayBox\\UPB_Settings') ? \UAPM\PayBox\UPB_Settings::get('privat_default_url') : '');
                if (!$service || empty($service['enabled']) || empty($service['privat_konvert_enabled']) || !$privat_url || empty($price_data['original_label'])) return '';
                $slug = sanitize_title($service['slug'] ?? $project->slug);
                $payment = do_shortcode('[upb_pay id="' . esc_attr($slug) . '" button="Оплатити через Приват Конверт зі знижкою 20%" privat_only="1"]');
                if (!$payment) return '';
                return '<section class="uapm-privat-payment" id="uapm-privat-payment-' . $project_id . '"><h2>Оплата ПРО через Приват Конверт</h2><p>Стандартна ціна: <del>' . esc_html($price_data['original_label']) . '</del></p><p><strong>До сплати зі знижкою 20%: ' . esc_html($price_data['discounted_label']) . '</strong></p>' . $payment . '</section>';
            case 'free_download':
            case 'pro_download':
                $meta = 'free_download' === $field ? 'product_page_free_download' : 'product_page_pro_download';
                $url = (string) UAPM_Projects::get_meta($project_id, $meta, '');
                if (!$url) return '';
                $label = 'free_download' === $field ? 'Скачати' : 'Скачати PRO';
                $class = 'free_download' === $field ? 'uapm-download-free' : 'uapm-download-pro';
                return '<p class="uapm-download-actions"><a class="button ' . esc_attr($class) . '" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($label) . '</a></p>';
            case 'contacts':
                $html = '<div class="uapm-product-contacts"><h3>' . esc_html(self::label('Контакти', 'Contact')) . '</h3>';
                if (!empty($contacts['public_contact_name'])) $html .= '<p>' . esc_html($contacts['public_contact_name']) . '</p>';
                if (!empty($contacts['public_contact_email'])) $html .= '<p><a href="mailto:' . esc_attr($contacts['public_contact_email']) . '">' . esc_html($contacts['public_contact_email']) . '</a></p>';
                if (!empty($contacts['public_contact_phone'])) $html .= '<p>' . esc_html($contacts['public_contact_phone']) . '</p>';
                if (!empty($contacts['public_contact_url'])) $html .= '<p><a href="' . esc_url($contacts['public_contact_url']) . '">' . esc_html($contacts['public_contact_url']) . '</a></p>';
                return $html . '</div>';
            case 'version':
                return '<p><strong>' . esc_html(self::label('Версія:', 'Version:')) . '</strong> ' . esc_html((string) UAPM_Projects::get_meta($project_id, 'product_page_version', $project->version)) . '</p>';
        }
        return '';
    }

    public static function save_description() {
        check_ajax_referer('uapm_save_product_description', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        $project_id = isset($_POST['project_id']) ? absint($_POST['project_id']) : 0;
        $project = UAPM_Projects::get($project_id);
        if (!$project) wp_send_json_error(array('message' => 'Проєкт не знайдено.'), 404);
        $content = isset($_POST['content']) ? wp_kses_post(wp_unslash($_POST['content'])) : '';
        UAPM_Projects::save_meta($project_id, 'product_description', $content);
        if (class_exists('UAPM_Product_Pages') && is_callable(array('UAPM_Product_Pages', 'generate'))) UAPM_Product_Pages::generate($project_id);
        if (class_exists('UAPM_Email_Templates') && is_callable(array('UAPM_Email_Templates', 'save_project_template'))) UAPM_Email_Templates::save_project_template($project_id);
        wp_send_json_success(array('message' => 'Опис продукту збережено.'));
    }

    public static function preview_description() {
        check_ajax_referer('uapm_preview_product_description', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error(array('message' => 'Недостатньо прав.'), 403);
        $project_id = isset($_POST['project_id']) ? absint($_POST['project_id']) : 0;
        $project = UAPM_Projects::get($project_id);
        if (!$project) wp_send_json_error(array('message' => 'Проєкт не знайдено.'), 404);
        $content = isset($_POST['content']) ? wp_kses_post(wp_unslash($_POST['content'])) : '';
        $custom_layout = strpos($content, '[uapm_project_field') !== false;
        if ($custom_layout) {
            $html = do_shortcode($content);
        } else {
            $html  = self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'logo'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'title'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'short'));
            $html .= '<div>' . do_shortcode($content) . '</div>';
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'pro_benefits'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'price'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'buy_button'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'free_download'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'pro_download'));
            $html .= self::render_project_field_shortcode(array('id' => $project_id, 'field' => 'contacts'));
        }
        wp_send_json_success(array('html' => wp_kses_post($html)));
    }

    public static function handle_generate() {
        if (!current_user_can('manage_options') && !current_user_can('uapm_manage_projects')) {
            wp_die(esc_html__('Access denied.', 'ua-project-manager'));
        }
        $project_id = isset($_POST['project_id']) ? absint($_POST['project_id']) : 0;
        check_admin_referer('uapm_generate_product_page_' . $project_id);
        $result = self::generate($project_id);
        $url = admin_url('admin.php?page=uapm-projects&edit_project=' . $project_id);
        $url = add_query_arg(is_wp_error($result) ? 'product_page_error' : 'product_page_updated', is_wp_error($result) ? rawurlencode($result->get_error_message()) : '1', $url);
        wp_safe_redirect($url);
        exit;
    }

    public static function handle_save_download_urls() {
        if (!current_user_can('manage_options') && !current_user_can('uapm_manage_projects')) wp_die('Недостатньо прав.');
        $project_id = absint($_POST['project_id'] ?? 0);
        check_admin_referer('uapm_save_project_download_urls_' . $project_id);
        $project = UAPM_Projects::get($project_id);
        if (!$project) wp_die('Проєкт не знайдено.');
        UAPM_Projects::save_meta($project_id, 'permanent_download_url', esc_url_raw(wp_unslash($_POST['permanent_download_url'] ?? '')));
        UAPM_Projects::save_meta($project_id, 'free_download_url', esc_url_raw(wp_unslash($_POST['free_download_url'] ?? '')));
        UAPM_Projects::save_meta($project_id, 'pro_download_url', esc_url_raw(wp_unslash($_POST['pro_download_url'] ?? '')));
        self::generate($project_id);
        wp_safe_redirect(add_query_arg(array('page' => 'uapm-projects', 'edit_project' => $project_id, 'download_urls_saved' => 1), admin_url('admin.php')));
        exit;
    }

    public static function schedule_project_posts_migration() {
        if (!current_user_can('manage_options') || !class_exists('UAPM_Projects')) return;
        if (get_option('uapm_project_posts_sync_1530') === 'completed') return;
        if (!is_array(get_option('uapm_project_posts_migration_queue_1530', null))) {
            $ids = array();
            $total = UAPM_Projects::count();
            for ($offset = 0; $offset < $total; $offset += 200) {
                $projects = UAPM_Projects::get_all(array('limit'=>200,'offset'=>$offset,'orderby'=>'id','order'=>'ASC'));
                if (!$projects) break;
                foreach ($projects as $project) if (($project->status ?? 'active') !== 'archived') $ids[] = absint($project->id);
            }
            update_option('uapm_project_posts_migration_queue_1530', $ids, false);
        }
        if (!wp_next_scheduled('uapm_sync_project_posts_v1530')) {
            update_option('uapm_project_posts_sync_1530', 'running', false);
            wp_schedule_single_event(time() + 8, 'uapm_sync_project_posts_v1530');
        }
    }

    public static function process_project_posts_migration() {
        $queue = get_option('uapm_project_posts_migration_queue_1530', array());
        if (!is_array($queue) || !$queue) {
            update_option('uapm_project_posts_sync_1530', 'completed', false);
            delete_option('uapm_project_posts_migration_queue_1530');
            return;
        }
        $project_id = absint(array_shift($queue));
        $project = UAPM_Projects::get($project_id);
        if ($project && ($project->status ?? 'active') !== 'archived') {
            global $wpdb;
            $canonical_slug = sanitize_title((string) ($project->slug ?: $project->project_key));
            if ($canonical_slug !== '' && (string) $project->project_key !== $canonical_slug) {
                $wpdb->update($wpdb->prefix . 'uapm_projects', array('project_key'=>$canonical_slug,'updated_at'=>current_time('mysql')), array('id'=>$project_id), array('%s','%s'), array('%d'));
            }
            if (function_exists('UAPM\\PayBox\\sync_project_to_paybox')) \UAPM\PayBox\sync_project_to_paybox($project_id);
            $result = self::generate($project_id);
            if (is_wp_error($result)) UAPM_Projects::save_meta($project_id, 'product_page_generation_status', $result->get_error_message());
            else {
                self::publish_generated_page($project_id);
                if (class_exists('UAPM_Project_Automation')) UAPM_Project_Automation::sync_project_menu($project_id);
                UAPM_Projects::save_meta($project_id, 'product_page_generation_status', 'Запис продукту синхронізовано: ' . current_time('mysql'));
            }
        }
        update_option('uapm_project_posts_migration_queue_1530', $queue, false);
        if ($queue) wp_schedule_single_event(time() + 8, 'uapm_sync_project_posts_v1530');
        else {
            update_option('uapm_project_posts_sync_1530', 'completed', false);
            delete_option('uapm_project_posts_migration_queue_1530');
        }
    }

    public static function schedule_missing_pages_migration() {
        if ((!current_user_can('manage_options') && !current_user_can('uapm_manage_projects')) || get_option('uapm_product_pages_sync_1529') === 'completed') return;
        if (!wp_next_scheduled('uapm_generate_missing_product_pages')) {
            update_option('uapm_product_pages_sync_1529', 'running', false);
            wp_schedule_single_event(time() + 10, 'uapm_generate_missing_product_pages');
        }
    }

    public static function process_missing_pages_migration() {
        $queue = get_option('uapm_product_pages_migration_queue', null);
        if (!is_array($queue)) {
            $queue = array();
            if (class_exists('UAPM_Projects')) {
                $total_projects = UAPM_Projects::count();
                for ($offset = 0; $offset < $total_projects; $offset += 200) {
                    $projects = UAPM_Projects::get_all(array('limit' => 200, 'offset' => $offset, 'orderby' => 'name', 'order' => 'ASC'));
                    if (!$projects) break;
                    foreach ($projects as $project) {
                        if (!empty($project->github_repository) && ($project->status ?? 'active') !== 'archived') {
                            $queue[] = absint($project->id);
                        }
                    }
                }
            }
            update_option('uapm_product_pages_migration_queue', $queue, false);
        }
        if (!$queue) {
            update_option('uapm_product_pages_sync_1529', 'completed', false);
            delete_option('uapm_product_pages_migration_queue');
            return;
        }
        $project_id = absint(array_shift($queue));
        self::generate($project_id);
        update_option('uapm_product_pages_migration_queue', $queue, false);
        if ($queue) {
            wp_schedule_single_event(time() + 15, 'uapm_generate_missing_product_pages');
        } else {
            update_option('uapm_product_pages_sync_1529', 'completed', false);
            delete_option('uapm_product_pages_migration_queue');
        }
    }

    public static function handle_upload_project_screenshots() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) wp_die('Недостатньо прав.');
        $project_id = absint($_POST['project_id'] ?? 0);
        $screenshot_nonce = sanitize_text_field(wp_unslash($_POST['uapm_screenshot_nonce'] ?? ''));
        if (!$project_id || !$screenshot_nonce || !wp_verify_nonce($screenshot_nonce, 'uapm_upload_project_screenshots_' . $project_id)) {
            wp_die('Перевірка безпеки не пройдена. Оновіть сторінку та повторіть завантаження.');
        }
        $project = UAPM_Projects::get($project_id);
        if (!$project || empty($project->github_repository)) wp_die('Проєкт або GitHub-репозиторій не знайдено.');
        $repository = self::repository($project->github_repository);
        if (is_wp_error($repository)) wp_die(esc_html($repository->get_error_message()));
        $github = class_exists('UAPM_GitHub') ? UAPM_GitHub::get_settings() : array();
        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $token = !empty($github['token']) ? $github['token'] : ($settings['github_token'] ?? '');
        if (!$token) {
            UAPM_Projects::save_meta($project_id, 'github_screenshots_sync_status', 'Для завантаження скриншотів потрібен GitHub token із правами Contents: Read and write.');
            wp_safe_redirect(add_query_arg(array('page'=>'uapm-projects','edit_project'=>$project_id,'uapm_notice'=>'error','uapm_message'=>rawurlencode('Потрібен GitHub token із правами Contents: Read and write.')), admin_url('admin.php')));
            exit;
        }
        $branch = !empty($project->github_branch) ? sanitize_text_field($project->github_branch) : 'main';
        $headers = array(
            'Authorization' => 'Bearer ' . sanitize_text_field($token),
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => 'UA-Project-Manager-Screenshot-Uploader',
            'Content-Type' => 'application/json',
        );
        $ids = isset($_POST['attachment_ids']) ? array_values(array_unique(array_filter(array_map('absint', (array) wp_unslash($_POST['attachment_ids']))))) : array();
        if (!$ids) {
            wp_safe_redirect(add_query_arg(array('page'=>'uapm-projects','edit_project'=>$project_id,'uapm_notice'=>'error','uapm_message'=>rawurlencode('Спочатку виберіть зображення у медіатеці.')), admin_url('admin.php')));
            exit;
        }
        $base = 'https://api.github.com/repos/' . $repository . '/contents/marketing-assets/screenshots/';
        $uploaded = 0;
        $failed = array();
        foreach ($ids as $attachment_id) {
            $file = get_attached_file($attachment_id);
            if (!$file || !is_file($file)) { $failed[] = $attachment_id . ': файл не знайдено'; continue; }
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (!in_array($extension, array('png','jpg','jpeg','webp','gif'), true)) { $failed[] = $attachment_id . ': непідтримуваний формат'; continue; }
            $size = filesize($file);
            if (!$size || $size > 15 * MB_IN_BYTES) { $failed[] = $attachment_id . ': файл більший за 15 МБ або порожній'; continue; }
            $filename = sanitize_file_name(pathinfo($file, PATHINFO_FILENAME) . '-' . $attachment_id . '.' . $extension);
            $path = 'marketing-assets/screenshots/' . $filename;
            $url = 'https://api.github.com/repos/' . $repository . '/contents/' . $path . '?ref=' . rawurlencode($branch);
            $check = wp_remote_get($url, array('timeout'=>15,'headers'=>$headers));
            if (!is_wp_error($check) && (int) wp_remote_retrieve_response_code($check) === 200) { $uploaded++; continue; }
            if (is_wp_error($check) || (int) wp_remote_retrieve_response_code($check) !== 404) { $failed[] = $filename . ': не вдалося перевірити GitHub'; continue; }
            $binary = file_get_contents($file);
            if (!is_string($binary)) { $failed[] = $filename . ': не вдалося прочитати файл'; continue; }
            $payload = array(
                'message' => 'Add product screenshot: ' . $filename,
                'content' => base64_encode($binary),
                'branch' => $branch,
            );
            $write = wp_remote_request('https://api.github.com/repos/' . $repository . '/contents/' . $path, array(
                'method' => 'PUT',
                'timeout' => 30,
                'headers' => $headers,
                'body' => wp_json_encode($payload),
            ));
            if (!is_wp_error($write) && in_array((int) wp_remote_retrieve_response_code($write), array(200,201), true)) $uploaded++;
            else $failed[] = $filename . ': GitHub не прийняв файл';
        }
        $status = 'Скриншотів у GitHub: ' . $uploaded . '.';
        if ($failed) $status .= ' Помилки: ' . implode('; ', array_slice($failed, 0, 5));
        UAPM_Projects::save_meta($project_id, 'github_screenshots_sync_status', $status);
        delete_transient('uapm_project_shots_' . md5(strtolower($repository . ':' . $branch)));
        $type = $failed ? 'warning' : 'success';
        wp_safe_redirect(add_query_arg(array('page'=>'uapm-projects','edit_project'=>$project_id,'uapm_notice'=>$type,'uapm_message'=>rawurlencode($status)), admin_url('admin.php')));
        exit;
    }

    public static function render_project_panel($project) {
        if (!is_object($project) || empty($project->github_repository)) {
            return;
        }
        $project_id = absint($project->id);
        $page_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        $page_url = $page_id ? (get_post_status($page_id) === 'publish' ? get_permalink($page_id) : get_preview_post_link($page_id)) : '';
        $edit_url = $page_id ? get_edit_post_link($page_id, 'raw') : '';
        $version = UAPM_Projects::get_meta($project_id, 'product_page_version', '');
        $free_download = UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        $pro_download = UAPM_Projects::get_meta($project_id, 'product_page_pro_download', '');
        $screenshots = self::repository_screenshots($project);
        $screenshot_count = count($screenshots);
        $logo_url = self::project_logo_url($project);
        $asset_status = (string) UAPM_Projects::get_meta($project_id, 'github_asset_sync_status', '');
        $screenshot_status = (string) UAPM_Projects::get_meta($project_id, 'github_screenshots_sync_status', '');
        $page_status = (string) UAPM_Projects::get_meta($project_id, 'product_page_generation_status', '');
        $tracked_buttons = class_exists('\\UAPM\\ClickCounter\\UACC_Embedded') ? \UAPM\ClickCounter\UACC_Embedded::get_project_buttons($project_id) : array();
        wp_enqueue_media();
        echo '<div class="uapm-form" style="margin-top:16px">';
        echo '<h2>🌐 ' . esc_html(self::label('Автоматична сторінка продукту', 'Automatic product page')) . '</h2>';
        if ($logo_url) echo '<p><img src="' . esc_url($logo_url) . '" alt="' . esc_attr($project->name) . '" style="width:96px;height:96px;object-fit:contain;border:1px solid #dcdcde;border-radius:12px;padding:6px;background:#fff"> <a href="' . esc_url($logo_url) . '" target="_blank" rel="noopener noreferrer">Логотип у GitHub</a></p>';
        if ($asset_status) echo '<p class="description">' . esc_html($asset_status) . '</p>';
        if ($page_status) echo '<p class="description">' . esc_html($page_status) . '</p>';
        echo '<p>' . esc_html(self::label('Після збереження GitHub-посилання менеджер створює чернетку сторінки продукту з описом, логотипом, скриншотами та відповідними посиланнями на завантаження.', 'Saving the GitHub URL creates a draft product page with platform-specific download links and the latest release details.')) . '</p>';
        echo '<p>' . esc_html(self::label('Кнопок завантаження Click Counter створено: ', 'Tracked download buttons created: ')) . count($tracked_buttons) . '</p>';
        echo '<p>' . esc_html(self::label('Скріншотів у GitHub: ', 'GitHub screenshots: ')) . absint($screenshot_count) . '</p>';
        if ($screenshot_status) echo '<p class="description">' . esc_html($screenshot_status) . '</p>';
        if ($screenshots) {
            echo '<div style="display:flex;flex-wrap:wrap;gap:8px;margin:10px 0">';
            foreach (array_slice($screenshots, 0, 8) as $shot) echo '<a href="' . esc_url($shot['url']) . '" target="_blank" rel="noopener noreferrer"><img src="' . esc_url($shot['url']) . '" alt="' . esc_attr($shot['name']) . '" style="width:112px;height:76px;object-fit:cover;border:1px solid #dcdcde;border-radius:6px"></a>';
            echo '</div>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0;padding:12px;background:#f8fafc;border:1px solid #dcdcde;border-radius:8px">';
        echo '<input type="hidden" name="action" value="uapm_upload_project_screenshots"><input type="hidden" name="project_id" value="' . $project_id . '">';
        wp_nonce_field('uapm_upload_project_screenshots_' . $project_id);
        echo '<div class="uapm-screenshot-ids"></div><button type="button" class="button uapm-select-project-screenshots">Вибрати скриншоти з медіатеки</button> <span class="uapm-selected-screenshot-count">Зображення не вибрано</span> ';
        echo '<button type="submit" class="button button-primary">Завантажити в GitHub</button>';
        echo '<p class="description">Вибирай реальні скриншоти інтерфейсу продукту. Вони будуть збережені в marketing-assets/screenshots/ у цьому репозиторії.</p>';
        echo '</form>';
        if ($page_id && $page_url) {
            echo '<p><strong>' . esc_html(self::label('Сторінку створено', 'Page created')) . '</strong>';
            if ($version) echo ' · ' . esc_html($version);
            echo ' · <a href="' . esc_url($edit_url) . '">' . esc_html(self::label('Редагувати чернетку', 'Edit draft')) . '</a>';
            echo ' · <a href="' . esc_url($page_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Переглянути', 'Preview')) . '</a></p>';
            if ($free_download) echo '<p><a href="' . esc_url($free_download) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Постійне посилання Free ZIP', 'Permanent Free ZIP link')) . '</a>';
            if ($pro_download) echo ' <a class="button" href="' . esc_url($pro_download) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Скачати PRO', 'Download PRO')) . '</a>';
            if ($free_download || $pro_download) echo '</p>';
        } else {
            echo '<p><span class="uapm-status uapm-status-pending">' . esc_html(self::label('Ще не створено', 'Not created yet')) . '</span></p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:14px">';
        echo '<input type="hidden" name="action" value="uapm_save_project_download_urls"><input type="hidden" name="project_id" value="' . $project_id . '">';
        wp_nonce_field('uapm_save_project_download_urls_' . $project_id);
        echo '<h3>Постійні посилання на завантаження</h3>';
        echo '<p><label>Загальне / постійне посилання<br><input type="url" class="large-text" name="permanent_download_url" value="' . esc_attr(UAPM_Projects::get_meta($project_id, 'permanent_download_url', '')) . '" placeholder="https://..."></label></p>';
        echo '<p><label>FREE завантаження<br><input type="url" class="large-text" name="free_download_url" value="' . esc_attr(UAPM_Projects::get_meta($project_id, 'free_download_url', '')) . '" placeholder="https://..."></label></p>';
        echo '<p><label>PRO завантаження<br><input type="url" class="large-text" name="pro_download_url" value="' . esc_attr(UAPM_Projects::get_meta($project_id, 'pro_download_url', '')) . '" placeholder="https://..."></label></p>';
        submit_button('Зберегти посилання', 'secondary', 'submit', false);
        echo '</form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_generate_product_page"><input type="hidden" name="project_id" value="' . $project_id . '">';
        wp_nonce_field('uapm_generate_product_page_' . $project_id);
        echo '<button type="submit" class="button button-secondary">' . esc_html(self::label('Створити / оновити чернетку зі свіжих даних GitHub', 'Create / refresh product page from GitHub')) . '</button>';
        echo '</form></div>';
    }

    private static function label($uk, $en) {
        return (function_exists('get_user_locale') ? strpos(get_user_locale(), 'uk') === 0 : strpos(get_locale(), 'uk') === 0) ? $uk : $en;
    }
}

