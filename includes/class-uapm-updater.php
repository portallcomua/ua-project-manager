<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * GitHub Releases updater for UA Project Manager.
 *
 * Supports the native WordPress Update URI API (WordPress 5.8+)
 * and keeps the legacy transient filter as a compatibility fallback.
 */
class UAPM_Updater {

    private static $cache = array();
    private const REPOSITORY = 'portallcomua/ua-project-manager';
    private const CACHE_TTL = 900;
    private const CACHE_KEY = 'uapm_github_release_158';

    public static function init() {
        // Native WordPress Update URI API for github.com.
        add_filter(
            'update_plugins_github.com',
            array(__CLASS__, 'github_update'),
            10,
            4
        );

        // Compatibility fallback for older WordPress installations.
        add_filter(
            'pre_set_site_transient_update_plugins',
            array(__CLASS__, 'check_updates')
        );

        add_filter('plugins_api', array(__CLASS__, 'plugin_information'), 20, 3);
        add_filter('plugin_action_links_' . (defined('UAPM_BASENAME') ? UAPM_BASENAME : 'ua-project-manager/ua-project-manager.php'), array(__CLASS__, 'plugin_action_links'));
        // Use the native WordPress update row; no manual GitHub-check link is injected.
        add_action('admin_post_uapm_force_github_update', array(__CLASS__, 'force_check'));
        add_action('admin_notices', array(__CLASS__, 'force_check_notice'));
        add_filter('upgrader_source_selection', array(__CLASS__, 'fix_dir'), 10, 4);
        add_action('upgrader_process_complete', array(__CLASS__, 'clear_cache'), 10, 2);
    }

    public static function plugin_action_links($links) {
        if (!current_user_can('update_plugins')) return $links;
        $url = wp_nonce_url(
            admin_url('admin-post.php?action=uapm_force_github_update'),
            'uapm_force_github_update'
        );
        $links[] = '<a href="' . esc_url($url) . '">' . esc_html__('Перевірити оновлення', 'ua-project-manager') . '</a>';
        return $links;
    }

    public static function force_check() {
        if (!current_user_can('update_plugins')) wp_die('Недостатньо прав для перевірки оновлень.');
        check_admin_referer('uapm_force_github_update');
        self::$cache = array();
        delete_transient(self::CACHE_KEY . '_' . md5(self::REPOSITORY));
        delete_site_transient('update_plugins');
        if (function_exists('wp_clean_plugins_cache')) wp_clean_plugins_cache(true);

        // Fetch the release first, then let WordPress build its normal update list.
        $release = self::get_remote_release(self::REPOSITORY, true);
        wp_update_plugins();

        $version = $release ? self::get_release_version($release) : '';
        $updates = get_site_transient('update_plugins');
        $plugin_file = defined('UAPM_BASENAME') ? UAPM_BASENAME : 'ua-project-manager/ua-project-manager.php';
        $available = is_object($updates)
            && !empty($updates->response)
            && isset($updates->response[$plugin_file]);

        set_transient('uapm_github_check_result', array(
            'status' => !$release ? 'error' : ($available ? 'available' : 'current'),
            'version' => $version,
        ), 5 * MINUTE_IN_SECONDS);

        wp_safe_redirect(admin_url('plugins.php?uapm_github_checked=1'));
        exit;
    }

    public static function force_check_notice() {
        if (!current_user_can('update_plugins') || empty($_GET['uapm_github_checked'])) return;
        $result = get_transient('uapm_github_check_result');
        delete_transient('uapm_github_check_result');
        $status = is_array($result) && !empty($result['status']) ? $result['status'] : 'error';
        $version = is_array($result) && !empty($result['version']) ? sanitize_text_field($result['version']) : '';
        if ($status === 'available') {
            $message = sprintf('Знайдено UA Project Manager %s. Відкрийте список плагінів і натисніть «Оновити зараз».', $version);
            $class = 'notice-success';
        } elseif ($status === 'current') {
            $message = sprintf('UA Project Manager актуальний. Останній реліз GitHub: %s.', $version);
            $class = 'notice-success';
        } else {
            $message = 'Не вдалося отримати останній реліз UA Project Manager із GitHub. Перевірте доступність GitHub із сервера та повторіть перевірку.';
            $class = 'notice-error';
        }
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    private static function get_repository_from_plugin_data($plugin_data) {
        $update_uri = isset($plugin_data['UpdateURI'])
            ? trim((string) $plugin_data['UpdateURI'])
            : '';

        if ($update_uri === '') {
            return '';
        }

        $host = strtolower((string) wp_parse_url($update_uri, PHP_URL_HOST));
        $path = trim((string) wp_parse_url($update_uri, PHP_URL_PATH), '/');

        if ($host !== 'github.com') {
            return '';
        }

        $path = preg_replace('#\.git$#i', '', $path);

        if (strcasecmp($path, self::REPOSITORY) !== 0) {
            return '';
        }

        return self::REPOSITORY;
    }

    private static function get_remote_release($repository = self::REPOSITORY, $force = false) {
        $repository = trim(sanitize_text_field($repository), '/');

        if (!preg_match('/^[a-zA-Z0-9_.-]+\/[a-zA-Z0-9_.-]+$/', $repository)) {
            return false;
        }

        if (!$force && array_key_exists($repository, self::$cache)) {
            return self::$cache[$repository];
        }

        $transient_key = self::CACHE_KEY . '_' . md5($repository);

        if (!$force) {
            $cached = get_transient($transient_key);

            if (is_array($cached) && !empty($cached['tag_name'])) {
                self::$cache[$repository] = $cached;
                return $cached;
            }
        }

        $settings = class_exists('UAPM_Settings')
            ? UAPM_Settings::get_all()
            : array();
        $github_settings = class_exists('UAPM_GitHub') ? UAPM_GitHub::get_settings() : array();

        $headers = array(
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'UA-Project-Manager/' . (defined('UAPM_VERSION') ? UAPM_VERSION : '1.1.3'),
            'X-GitHub-Api-Version' => '2022-11-28',
        );

        $url = 'https://api.github.com/repos/' . rawurlencode(explode('/', $repository)[0])
            . '/' . rawurlencode(explode('/', $repository)[1]) . '/releases/latest';

        // Public releases must be checked anonymously first. A stale saved token
        // must never prevent WordPress from discovering updates for this public repo.
        $request_args = array(
            'timeout' => 20,
            'redirection' => 3,
            'headers' => $headers,
        );
        $response = wp_remote_get($url, $request_args);

        // Retry with a configured token only when anonymous access is rate-limited
        // or forbidden. Ignore an invalid token (401) and keep the public response.
        if (!is_wp_error($response) && in_array((int) wp_remote_retrieve_response_code($response), array(403, 404), true)) {
            $settings = class_exists('UAPM_Settings')
                ? UAPM_Settings::get_all()
                : array();

            if (!empty($github_settings['token']) || !empty($settings['github_token'])) {
                $token_headers = $headers;
                $token_value = !empty($github_settings['token']) ? $github_settings['token'] : $settings['github_token'];
                $token_headers['Authorization'] = 'Bearer ' . sanitize_text_field($token_value);
                $token_args = $request_args;
                $token_args['headers'] = $token_headers;
                $retry = wp_remote_get($url, $token_args);

                if (!is_wp_error($retry) && (int) wp_remote_retrieve_response_code($retry) !== 401) {
                    $response = $retry;
                }
            }
        }

        $release = null;
        if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
            $release = json_decode(wp_remote_retrieve_body($response), true);
        }

        // Fallback to GitHub HTML release redirect when REST API rate limit is hit on shared hosting.
        if (!is_array($release) || empty($release['tag_name'])) {
            $page = wp_remote_get('https://github.com/' . $repository . '/releases/latest', array(
                'timeout' => 20,
                'redirection' => 5,
                'headers' => array('Accept' => 'text/html', 'User-Agent' => 'UA-Project-Manager-Updater/1.2'),
            ));
            if (!is_wp_error($page) && (int) wp_remote_retrieve_response_code($page) === 200) {
                $body = (string) wp_remote_retrieve_body($page);
                $repo_q = preg_quote($repository, '~');
                if (preg_match('~/' . $repo_q . '/releases/tag/([^"?#/<>]+)~i', $body, $m)) {
                    $tag = rawurldecode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
                    $ver = ltrim($tag, 'vV');
                    if (preg_match('/^\d+\.\d+\.\d+$/', $ver)) {
                        $release = array(
                            'tag_name' => $tag,
                            'html_url' => 'https://github.com/' . $repository . '/releases/tag/' . rawurlencode($tag),
                            'zipball_url' => 'https://github.com/' . $repository . '/archive/refs/tags/' . rawurlencode($tag) . '.zip',
                            'assets' => array(
                                array(
                                    'name' => 'ua-project-manager.zip',
                                    'browser_download_url' => 'https://github.com/' . $repository . '/releases/download/' . rawurlencode($tag) . '/ua-project-manager.zip',
                                ),
                            ),
                        );
                    }
                }
            }
        }

        if (
            !is_array($release) ||
            empty($release['tag_name']) ||
            !empty($release['draft']) ||
            !empty($release['prerelease'])
        ) {
            self::$cache[$repository] = false;
            return false;
        }

        self::$cache[$repository] = $release;
        set_transient($transient_key, $release, self::CACHE_TTL);

        return $release;
    }

    private static function get_release_version($release) {
        if (empty($release['tag_name'])) {
            return '';
        }

        $version = ltrim(sanitize_text_field($release['tag_name']), 'vV');

        return preg_match('/^\d+(?:\.\d+){1,3}(?:[-+][a-zA-Z0-9.-]+)?$/', $version)
            ? $version
            : '';
    }

    /**
     * Prefer the stable ZIP asset whose filename never changes.
     * Fall back to the versioned release ZIP, then GitHub's source archive.
     */
    private static function get_download_url($release) {
        if (!empty($release['assets']) && is_array($release['assets'])) {
            $preferred = array(
                'ua-project-manager.zip',
            );

            $version = self::get_release_version($release);

            if ($version !== '') {
                $preferred[] = 'ua-project-manager-' . $version . '.zip';
            }

            foreach ($preferred as $wanted_name) {
                foreach ($release['assets'] as $asset) {
                    if (
                        !empty($asset['name']) &&
                        $asset['name'] === $wanted_name &&
                        !empty($asset['browser_download_url'])
                    ) {
                        return esc_url_raw($asset['browser_download_url']);
                    }
                }
            }
        }

        if (!empty($release['zipball_url'])) {
            return esc_url_raw($release['zipball_url']);
        }

        return '';
    }

    private static function get_tested_wp_version() {
        $readme = dirname(__DIR__) . '/readme.txt';
        if (is_readable($readme)) {
            $content = file_get_contents($readme);
            if (is_string($content) && preg_match('/^Tested up to:\\s*([0-9.]+)/mi', $content, $match)) {
                return sanitize_text_field($match[1]);
            }
        }
        return get_bloginfo('version');
    }

    private static function build_update_response($plugin_file, $plugin_data, $release) {
        $version = self::get_release_version($release);
        $package = self::get_download_url($release);

        if ($version === '' || $package === '') {
            return false;
        }

        return (object) array(
            'id' => 'https://github.com/' . self::REPOSITORY,
            'slug' => dirname($plugin_file),
            'plugin' => $plugin_file,
            'version' => $version,
            'new_version' => $version,
            'url' => !empty($release['html_url'])
                ? esc_url_raw($release['html_url'])
                : 'https://github.com/' . self::REPOSITORY . '/releases/latest',
            'package' => $package,
            'tested' => self::get_tested_wp_version(),
            'requires' => !empty($plugin_data['RequiresWP']) ? $plugin_data['RequiresWP'] : '6.0',
            'requires_php' => !empty($plugin_data['RequiresPHP']) ? $plugin_data['RequiresPHP'] : '7.4',
            'icons' => array(),
            'banners' => array(),
        );
    }

    /**
     * Native Update URI callback.
     *
     * WordPress calls this filter for plugins declaring a github.com Update URI.
     */
    public static function github_update($update, $plugin_data, $plugin_file, $locales = array()) {
        if (self::get_repository_from_plugin_data($plugin_data) !== self::REPOSITORY) {
            return $update;
        }

        $release = self::get_remote_release(self::REPOSITORY);

        if (!$release) {
            return $update;
        }

        $remote_version = self::get_release_version($release);
        $local_version = !empty($plugin_data['Version'])
            ? sanitize_text_field($plugin_data['Version'])
            : '0.0.0';

        if ($remote_version === '' || !version_compare($remote_version, $local_version, '>')) {
            return $update;
        }

        return self::build_update_response($plugin_file, $plugin_data, $release) ?: $update;
    }

    /**
     * Legacy fallback. The native Update URI filter above is the primary path.
     */
    public static function check_updates($transient) {
        if (!is_object($transient) || empty($transient->checked) || !is_array($transient->checked)) {
            return $transient;
        }

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugins = get_plugins();

        foreach ($plugins as $plugin_file => $plugin_data) {
            if (defined('UAPM_BASENAME') && $plugin_file !== UAPM_BASENAME) {
                continue;
            }

            if (self::get_repository_from_plugin_data($plugin_data) !== self::REPOSITORY) {
                continue;
            }

            $release = self::get_remote_release(self::REPOSITORY);

            if (!$release) {
                continue;
            }

            $remote_version = self::get_release_version($release);
            $local_version = isset($plugin_data['Version']) ? $plugin_data['Version'] : '0.0.0';

            if ($remote_version === '' || !version_compare($remote_version, $local_version, '>')) {
                continue;
            }

            $update = self::build_update_response($plugin_file, $plugin_data, $release);

            if ($update) {
                if (!isset($transient->response) || !is_array($transient->response)) {
                    $transient->response = array();
                }
                $transient->response[$plugin_file] = $update;
            }
        }

        return $transient;
    }

    public static function plugin_information($result, $action, $args) {
        if ($action !== 'plugin_information' || empty($args->slug)) {
            return $result;
        }

        $requested_slug = sanitize_key($args->slug);
        $valid_slugs = array('ua-project-manager', 'github-com-portallcomua-ua-project-manager');

        if (!in_array($requested_slug, $valid_slugs, true)) {
            return $result;
        }

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugins = get_plugins();
        $plugin_file = defined('UAPM_BASENAME') ? UAPM_BASENAME : 'ua-project-manager/ua-project-manager.php';

        if (empty($plugins[$plugin_file])) {
            return $result;
        }

        $plugin_data = $plugins[$plugin_file];

        if (self::get_repository_from_plugin_data($plugin_data) !== self::REPOSITORY) {
            return $result;
        }

        $release = self::get_remote_release(self::REPOSITORY);

        if (!$release) {
            return $result;
        }

        $version = self::get_release_version($release);
        $download_link = self::get_download_url($release);

        if ($version === '' || $download_link === '') {
            return $result;
        }

        return (object) array(
            'name' => !empty($plugin_data['Name']) ? $plugin_data['Name'] : 'UA Project Manager',
            'slug' => 'ua-project-manager',
            'version' => $version,
            'author' => !empty($plugin_data['Author']) ? $plugin_data['Author'] : 'UA Tools',
            'homepage' => !empty($release['html_url']) ? esc_url_raw($release['html_url']) : 'https://github.com/' . self::REPOSITORY,
            'download_link' => $download_link,
            'requires' => !empty($plugin_data['RequiresWP']) ? $plugin_data['RequiresWP'] : '6.0',
            'requires_php' => !empty($plugin_data['RequiresPHP']) ? $plugin_data['RequiresPHP'] : '7.4',
            'sections' => array(
                'description' => !empty($plugin_data['Description']) ? $plugin_data['Description'] : '',
                'changelog' => !empty($release['body']) ? wp_kses_post($release['body']) : '',
            ),
        );
    }

    public static function fix_dir($source, $remote_source, $upgrader, $hook_extra) {
        $plugin_file = !empty($hook_extra['plugin']) ? (string) $hook_extra['plugin'] : '';
        $is_ours = $plugin_file !== '' && defined('UAPM_BASENAME') && $plugin_file === UAPM_BASENAME;
        if (!$is_ours && !file_exists(trailingslashit($source) . 'ua-project-manager.php')) {
            return $source;
        }

        // WordPress expects the installed plugin directory to keep its original
        // basename; hard-coding "ua-project-manager" breaks nonstandard installs.
        $plugin_dir = $plugin_file !== '' ? dirname($plugin_file) : 'ua-project-manager';
        if ($plugin_dir === '.' || $plugin_dir === DIRECTORY_SEPARATOR || $plugin_dir === '') {
            $plugin_dir = 'ua-project-manager';
        }
        $plugin_dir = sanitize_file_name($plugin_dir);
        $target = trailingslashit($remote_source) . trailingslashit($plugin_dir);
        if (untrailingslashit($source) === untrailingslashit($target)) {
            return $source;
        }

        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->move($source, $target, true)) {
            return $target;
        }
        return $source;
    }

    public static function clear_cache($upgrader, $options) {
        if (
            !empty($options['action']) &&
            $options['action'] === 'update' &&
            (!isset($options['type']) || $options['type'] === 'plugin')
        ) {
            self::$cache = array();
            delete_transient(self::CACHE_KEY . '_' . md5(self::REPOSITORY));
            delete_site_transient('update_plugins');
        }
    }
}
