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

    public static function init() {
        add_action('admin_post_uapm_generate_product_page', array(__CLASS__, 'handle_generate'));
    }

    public static function on_project_saved($project_id, $data = array()) {
        $project = UAPM_Projects::get($project_id);
        if (!$project || empty($project->github_repository) || $project->project_type !== 'wordpress') {
            return;
        }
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

    private static function release_data($repository) {
        $cache_key = 'uapm_product_release_' . md5(strtolower($repository));
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }
        $response = wp_remote_get('https://api.github.com/repos/' . $repository . '/releases/latest', array(
            'timeout' => 15,
            'redirection' => 2,
            'headers' => array(
                'Accept' => 'application/vnd.github+json',
                'User-Agent' => 'UA-Project-Manager-Product-Pages',
                'X-GitHub-Api-Version' => '2022-11-28',
            ),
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

    private static function fetch_template($repository, $branch) {
        $branch = $branch ? sanitize_text_field($branch) : 'main';
        $paths = array(
            'marketing-assets/product-page-wp.html',
            'product-page-wp.html',
            'marketing-assets/product-page.html',
            'product-page.html',
        );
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
        } elseif (in_array($repo_slug, array('ua-forms', 'ua-admin-menu'), true)) {
            $free_url = $free_url ?: 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($repo_slug . '.zip');
            $pro_url = $pro_url ?: 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($repo_slug . '-pro.zip');
        } else {
            $free_url = $free_url ?: 'https://github.com/' . $repository . '/releases/latest/download/' . rawurlencode($repo_slug . '.zip');
        }
        return array($free_url, $pro_url);
    }

    private static function build_content($project, $repository, $release) {
        $repo_parts = explode('/', $repository);
        $repo_slug = sanitize_title(end($repo_parts));
        list($free_url, $pro_url) = self::download_urls($repository, $repo_slug, $release['assets'] ?? array());
        $release_url = !empty($release['release_url']) ? $release['release_url'] : 'https://github.com/' . $repository . '/releases';
        $wporg_url = UAPM_Projects::get_meta($project->id, 'wporg_url', '');
        $price = '';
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
        $template = self::fetch_template($repository, $project->github_branch ?? 'main');
        if ($template === '') {
            $description = trim((string) $project->description);
            $template = '<h1>{{PLUGIN_NAME}}</h1><p>{{DESCRIPTION}}</p><p><a href="{{FREE_DOWNLOAD_URL}}">Завантажити Free</a></p><p><a href="{{PRO_DOWNLOAD_URL}}">Завантажити PRO</a></p><p>Версія: {{VERSION}}</p><p><a href="{{REPOSITORY_URL}}">GitHub</a></p>{{WPORG_BUTTON}}';
        }
        $wporg_button = $wporg_url ? '<p><a href="' . esc_url($wporg_url) . '">Переглянути у WordPress.org</a></p>' : '';
        $replacements = array(
            '{{PLUGIN_NAME}}' => esc_html($project->name),
            '{{DESCRIPTION}}' => esc_html((string) $project->description),
            '{{VERSION}}' => esc_html((string) ($release['version'] ?? $project->version)),
            '{{FREE_DOWNLOAD_URL}}' => esc_url($free_url),
            '{{PRO_DOWNLOAD_URL}}' => esc_url($pro_url),
            '{{REPOSITORY_URL}}' => esc_url('https://github.com/' . $repository),
            '{{RELEASES_URL}}' => esc_url($release_url),
            '{{PRICE}}' => esc_html($price),
            '{{PRICE_LINE}}' => $price ? '<p><strong>' . esc_html(self::label('Ціна:', 'Price:')) . '</strong> ' . esc_html($price) . '</p>' : '',
            '{{FREE_DOWNLOAD_BUTTON}}' => $free_url ? '<p><a href="' . esc_url($free_url) . '">' . esc_html(self::label('Завантажити Free', 'Download Free')) . '</a></p>' : '',
            '{{PRO_DOWNLOAD_BUTTON}}' => $pro_url ? '<p><a href="' . esc_url($pro_url) . '">' . esc_html(self::label('Завантажити PRO', 'Download PRO')) . '</a></p>' : '',
            '{{BUY_BUTTON}}' => $buy_button,
            '{{WPORG_BUTTON}}' => $wporg_button,
        );
        $template = str_replace(array_keys($replacements), array_values($replacements), $template);
        return wp_kses_post($template);
    }

    public static function generate($project_id) {
        $project = UAPM_Projects::get($project_id);
        if (!$project || empty($project->github_repository) || $project->project_type !== 'wordpress') {
            return new WP_Error('uapm_product_project', 'Для автоматичної сторінки потрібен WordPress-проєкт із посиланням на GitHub.');
        }
        $repository = self::repository($project->github_repository);
        if (is_wp_error($repository)) {
            return $repository;
        }
        $release = self::release_data($repository);
        $repo_parts = explode('/', $repository);
        $repo_slug = sanitize_title(end($repo_parts));
        list($free_download, $pro_download) = self::download_urls($repository, $repo_slug, $release['assets'] ?? array());
        $content = self::build_content($project, $repository, $release);
        $page_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        $existing = $page_id ? get_post($page_id) : null;
        if (!$existing) {
            $found = get_posts(array(
                'post_type' => 'page',
                'post_status' => array('draft', 'pending', 'private', 'publish'),
                'numberposts' => 1,
                'meta_key' => '_uapm_project_id',
                'meta_value' => absint($project_id),
            ));
            $existing = $found ? $found[0] : null;
            $page_id = $existing ? absint($existing->ID) : 0;
        }
        if ($existing && $existing->post_status === 'publish') {
            UAPM_Projects::save_meta($project_id, 'product_page_id', $page_id);
            UAPM_Projects::save_meta($project_id, 'product_page_url', get_permalink($page_id));
            UAPM_Projects::save_meta($project_id, 'product_page_version', sanitize_text_field($release['version'] ?? $project->version));
            UAPM_Projects::save_meta($project_id, 'product_page_free_download', $free_download);
            UAPM_Projects::save_meta($project_id, 'product_page_pro_download', $pro_download);
            return $page_id;
        }
        $post_data = array(
            'post_type' => 'page',
            'post_status' => 'draft',
            'post_title' => sanitize_text_field($project->name),
            'post_name' => sanitize_title($project->slug),
            'post_content' => $content,
            'post_excerpt' => sanitize_textarea_field($project->description),
        );
        if ($page_id) {
            $post_data['ID'] = $page_id;
            $saved_id = wp_update_post($post_data, true);
        } else {
            $saved_id = wp_insert_post($post_data, true);
        }
        if (is_wp_error($saved_id) || !$saved_id) {
            return is_wp_error($saved_id) ? $saved_id : new WP_Error('uapm_product_page_failed', 'Не вдалося створити сторінку продукту.');
        }
        update_post_meta($saved_id, '_uapm_project_id', absint($project_id));
        update_post_meta($saved_id, '_uapm_generated_by', 'ua-project-manager');
        UAPM_Projects::save_meta($project_id, 'product_page_id', absint($saved_id));
        UAPM_Projects::save_meta($project_id, 'product_page_url', get_permalink($saved_id));
        UAPM_Projects::save_meta($project_id, 'product_page_version', sanitize_text_field($release['version'] ?? $project->version));
        UAPM_Projects::save_meta($project_id, 'product_page_free_download', $free_download);
        UAPM_Projects::save_meta($project_id, 'product_page_pro_download', $pro_download);
        UAPM_Projects::save_meta($project_id, 'product_page_generated_at', current_time('mysql'));
        return absint($saved_id);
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

    public static function render_project_panel($project) {
        if (!is_object($project) || empty($project->github_repository) || $project->project_type !== 'wordpress') {
            return;
        }
        $project_id = absint($project->id);
        $page_id = absint(UAPM_Projects::get_meta($project_id, 'product_page_id', 0));
        $page_url = $page_id ? (get_post_status($page_id) === 'publish' ? get_permalink($page_id) : get_preview_post_link($page_id)) : '';
        $edit_url = $page_id ? get_edit_post_link($page_id, 'raw') : '';
        $version = UAPM_Projects::get_meta($project_id, 'product_page_version', '');
        $free_download = UAPM_Projects::get_meta($project_id, 'product_page_free_download', '');
        $pro_download = UAPM_Projects::get_meta($project_id, 'product_page_pro_download', '');
        echo '<div class="uapm-form" style="margin-top:16px">';
        echo '<h2>🌐 ' . esc_html(self::label('Автоматична сторінка продукту', 'Automatic product page')) . '</h2>';
        echo '<p>' . esc_html(self::label('Після збереження GitHub-посилання менеджер створює чернетку сторінки WordPress із описом продукту та посиланнями на останні Free/PRO ZIP у GitHub Releases.', 'Saving the GitHub URL creates a WordPress draft page with product details and links to the latest Free/PRO ZIP assets.')) . '</p>';
        if ($page_id && $page_url) {
            echo '<p><strong>' . esc_html(self::label('Сторінку створено', 'Page created')) . '</strong>';
            if ($version) echo ' · ' . esc_html($version);
            echo ' · <a href="' . esc_url($edit_url) . '">' . esc_html(self::label('Редагувати чернетку', 'Edit draft')) . '</a>';
            echo ' · <a href="' . esc_url($page_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Переглянути', 'Preview')) . '</a></p>';
            if ($free_download) echo '<p><a href="' . esc_url($free_download) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Постійне посилання Free ZIP', 'Permanent Free ZIP link')) . '</a>';
            if ($pro_download) echo ' · <a href="' . esc_url($pro_download) . '" target="_blank" rel="noopener noreferrer">' . esc_html(self::label('Постійне посилання PRO ZIP', 'Permanent PRO ZIP link')) . '</a>';
            if ($free_download || $pro_download) echo '</p>';
        } else {
            echo '<p><span class="uapm-status uapm-status-pending">' . esc_html(self::label('Ще не створено', 'Not created yet')) . '</span></p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_generate_product_page"><input type="hidden" name="project_id" value="' . $project_id . '">';
        wp_nonce_field('uapm_generate_product_page_' . $project_id);
        echo '<button type="submit" class="button button-secondary">' . esc_html(self::label('Створити / оновити чернетку зі свіжих даних GitHub', 'Create / refresh draft from GitHub')) . '</button>';
        echo '</form></div>';
    }

    private static function label($uk, $en) {
        return (function_exists('get_user_locale') ? strpos(get_user_locale(), 'uk') === 0 : strpos(get_locale(), 'uk') === 0) ? $uk : $en;
    }
}

