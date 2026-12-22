<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * GitHub Releases updater for UA Project Manager.
 *
 * Supports the native WordPress Update URI API (WordPress 5.8+),
 * keeps transient compatibility fallbacks, avoids rate-limit storms,
 * and exposes manual check + diagnostics in wp-admin.
 */
class UAPM_Updater {

    private static $cache = array();
    private static $last_diag = array();
    private const REPOSITORY = 'portallcomua/ua-project-manager';
    private const CACHE_TTL = 900;
    private const CACHE_ERR_TTL = 300;
    private const CACHE_KEY = 'uapm_github_release_180';
    private const ERR_CACHE_KEY = 'uapm_github_release_err_180';
    private const DIAG_KEY = 'uapm_github_update_diag';

    public static function init() {
        // Native WordPress Update URI API for github.com.
        add_filter('update_plugins_github.com', array(__CLASS__, 'github_update'), 10, 4);

        // Compatibility fallback when WordPress saves the update_plugins transient.
        add_filter('pre_set_site_transient_update_plugins', array(__CLASS__, 'check_updates'));

        // Cache-only repair when the Plugins screen reads an already-saved transient.
        // Never performs remote HTTP requests inside a read filter.
        add_filter('site_transient_update_plugins', array(__CLASS__, 'inject_cached_update'), 20);

        add_filter('plugins_api', array(__CLASS__, 'plugin_information'), 20, 3);
        add_filter('upgrader_source_selection', array(__CLASS__, 'fix_dir'), 10, 4);
        add_filter('http_request_args', array(__CLASS__, 'tune_download_request'), 10, 2);
        add_action('upgrader_process_complete', array(__CLASS__, 'clear_cache'), 10, 2);

        add_action('load-plugins.php', array(__CLASS__, 'refresh_plugins_screen_update'), 1);
        add_action('load-update-core.php', array(__CLASS__, 'refresh_update_core_screen'), 1);

        // Keep GitHub releases discoverable without requiring a manual "Check for updates".
        add_filter('cron_schedules', array(__CLASS__, 'register_update_cron_schedule'));
        add_action('init', array(__CLASS__, 'ensure_update_check_schedule'), 30);
        add_action('uapm_github_update_check', array(__CLASS__, 'run_scheduled_update_check'));

        add_filter('plugin_row_meta', array(__CLASS__, 'add_plugin_row_links'), 10, 2);
        add_action('admin_post_uapm_check_update', array(__CLASS__, 'handle_manual_check'));
        add_action('admin_notices', array(__CLASS__, 'render_manual_check_notice'));
    }

    /**
     * Register a lightweight 15-minute background update-check interval.
     */
    public static function register_update_cron_schedule($schedules) {
        if (!isset($schedules['uapm_every_15_minutes'])) {
            $schedules['uapm_every_15_minutes'] = array(
                'interval' => 15 * MINUTE_IN_SECONDS,
                'display' => 'Every 15 minutes (UA Project Manager)',
            );
        }
        return $schedules;
    }

    /**
     * Ensure the recurring check exists. WordPress Cron runs it on normal site traffic.
     */
    public static function ensure_update_check_schedule() {
        if (!wp_next_scheduled('uapm_github_update_check')) {
            wp_schedule_event(time() + 60, 'uapm_every_15_minutes', 'uapm_github_update_check');
        }
    }

    /**
     * Refresh the WordPress plugin update transient from the latest GitHub release.
     */
    public static function run_scheduled_update_check() {
        self::sync_update_transient(false);
    }

    private static function find_plugin_file($plugins = null) {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (!is_array($plugins)) {
            $plugins = get_plugins();
        }
        if (defined('UAPM_BASENAME') && isset($plugins[UAPM_BASENAME])) {
            return UAPM_BASENAME;
        }
        foreach ($plugins as $file => $data) {
            if (
                basename($file) === 'ua-project-manager.php' &&
                stripos(wp_strip_all_tags($data['Name'] ?? ''), 'UA Project Manager') !== false
            ) {
                return $file;
            }
        }
        return '';
    }

    public static function clear_release_caches() {
        self::$cache = array();
        delete_transient(self::CACHE_KEY . '_' . md5(self::REPOSITORY));
        delete_transient(self::ERR_CACHE_KEY . '_' . md5(self::REPOSITORY));
        delete_transient('uapm_github_screen_check');
    }

    public static function refresh_update_core_screen() {
        if (!current_user_can('update_plugins')) {
            return;
        }
        $force = !empty($_GET['force-check']);
        if ($force) {
            self::clear_release_caches();
        }
        self::sync_update_transient($force);
    }

    public static function refresh_plugins_screen_update() {
        if (!current_user_can('update_plugins')) {
            return;
        }
        if (get_transient('uapm_github_screen_check')) {
            return;
        }
        set_transient('uapm_github_screen_check', 1, 120);

        $force = !empty($_GET['uapm_force_update_check']);
        if ($force) {
            self::clear_release_caches();
        }
        self::sync_update_transient($force);
    }

    public static function sync_update_transient($force = false) {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        $plugin_file = self::find_plugin_file($plugins);
        if ($plugin_file === '' || empty($plugins[$plugin_file])) {
            return self::get_diagnostics();
        }

        $release = self::get_remote_release(self::REPOSITORY, $force);
        $plugin_data = $plugins[$plugin_file];
        $local_version = !empty($plugin_data['Version'])
            ? sanitize_text_field($plugin_data['Version'])
            : (defined('UAPM_VERSION') ? UAPM_VERSION : '0.0.0');

        $diag = self::get_diagnostics();
        $diag['local_version'] = $local_version;
        $diag['plugin_file'] = $plugin_file;

        if (!$release) {
            $diag['has_update'] = false;
            set_transient(self::DIAG_KEY, $diag, DAY_IN_SECONDS);
            return $diag;
        }

        $remote_version = self::get_release_version($release);
        $diag['remote_version'] = $remote_version;
        $diag['has_update'] = ($remote_version !== '' && version_compare($remote_version, $local_version, '>'));
        $diag['download_url'] = self::get_download_url($release);
        $diag['release_url'] = !empty($release['html_url'])
            ? esc_url_raw($release['html_url'])
            : 'https://github.com/' . self::REPOSITORY . '/releases/latest';
        set_transient(self::DIAG_KEY, $diag, DAY_IN_SECONDS);

        if (!$diag['has_update']) {
            return $diag;
        }

        $update = self::build_update_response($plugin_file, $plugin_data, $release);
        if (!$update) {
            return $diag;
        }

        $transient = get_site_transient('update_plugins');
        if (!is_object($transient)) {
            $transient = new stdClass();
        }
        if (!isset($transient->checked) || !is_array($transient->checked)) {
            $transient->checked = array();
        }
        if (!isset($transient->response) || !is_array($transient->response)) {
            $transient->response = array();
        }
        if (!isset($transient->no_update) || !is_array($transient->no_update)) {
            $transient->no_update = array();
        }

        $transient->checked[$plugin_file] = $local_version;
        $transient->response[$plugin_file] = $update;
        unset($transient->no_update[$plugin_file]);
        set_site_transient('update_plugins', $transient);

        return $diag;
    }

    public static function get_diagnostics() {
        if (!empty(self::$last_diag)) {
            return self::$last_diag;
        }
        $saved = get_transient(self::DIAG_KEY);
        return is_array($saved) ? $saved : array();
    }

    public static function handle_manual_check() {
        if (!current_user_can('update_plugins')) {
            wp_die('Недостатньо прав для перевірки оновлень.');
        }
        check_admin_referer('uapm_check_update', 'uapm_check_update_nonce');

        self::clear_release_caches();
        $diag = self::sync_update_transient(true);

        set_transient('uapm_manual_update_notice_' . get_current_user_id(), $diag, 120);

        $redirect = wp_get_referer();
        if (!$redirect) {
            $redirect = admin_url('plugins.php');
        }
        $redirect = remove_query_arg(array('uapm_update_checked'), $redirect);
        $redirect = add_query_arg('uapm_update_checked', '1', $redirect);
        if (strpos($redirect, 'page=uapm-settings') !== false && strpos($redirect, '#') === false) {
            $redirect .= '#uapm-updater-settings';
        }
        wp_safe_redirect($redirect);
        exit;
    }

    public static function render_manual_check_notice() {
        if (empty($_GET['uapm_update_checked']) || !current_user_can('update_plugins')) {
            return;
        }
        $diag = get_transient('uapm_manual_update_notice_' . get_current_user_id());
        if (!is_array($diag)) {
            return;
        }
        delete_transient('uapm_manual_update_notice_' . get_current_user_id());

        $local = esc_html($diag['local_version'] ?? (defined('UAPM_VERSION') ? UAPM_VERSION : ''));
        $remote = esc_html($diag['remote_version'] ?? '');
        $source = esc_html($diag['source'] ?? '');
        $error = esc_html($diag['error'] ?? '');

        if (!empty($diag['has_update']) && $remote !== '') {
            $plugins_url = esc_url(admin_url('plugins.php'));
            echo '<div class="notice notice-info is-dismissible"><p><strong>UA Project Manager:</strong> доступна нова версія <strong>' . $remote . '</strong> (встановлено ' . $local . ($source ? ', джерело: ' . $source : '') . '). <a href="' . $plugins_url . '">Перейти до «Плагіни» та оновити зараз</a>.</p></div>';
        } elseif ($error !== '') {
            echo '<div class="notice notice-error is-dismissible"><p><strong>UA Project Manager:</strong> не вдалося перевірити оновлення на GitHub. Причина: ' . $error . '</p></div>';
        } else {
            echo '<div class="notice notice-success is-dismissible"><p><strong>UA Project Manager:</strong> встановлено актуальну версію <strong>' . $local . '</strong>' . ($remote !== '' ? ' (GitHub: ' . $remote . ')' : '') . ($source ? ' · джерело: ' . $source : '') . '.</p></div>';
        }
    }

    public static function add_plugin_row_links($links, $file) {
        if (!current_user_can('update_plugins')) {
            return $links;
        }
        $is_our_plugin = (defined('UAPM_BASENAME') && $file === UAPM_BASENAME)
            || basename($file) === 'ua-project-manager.php';
        if (!$is_our_plugin) {
            return $links;
        }
        $check_url = wp_nonce_url(
            admin_url('admin-post.php?action=uapm_check_update'),
            'uapm_check_update',
            'uapm_check_update_nonce'
        );
        $links[] = '<a href="' . esc_url($check_url) . '">Перевірити оновлення</a>';
        return $links;
    }

    public static function render_diagnostics_section() {
        $diag = self::get_diagnostics();
        $local = defined('UAPM_VERSION') ? UAPM_VERSION : '';
        $remote = !empty($diag['remote_version']) ? (string) $diag['remote_version'] : '';
        $source = !empty($diag['source']) ? (string) $diag['source'] : '';
        $checked_at = !empty($diag['checked_at']) ? (string) $diag['checked_at'] : '';
        $error = !empty($diag['error']) ? (string) $diag['error'] : '';
        $has_update = !empty($diag['has_update']) && $remote !== '' && version_compare($remote, $local, '>');
        $release_url = !empty($diag['release_url'])
            ? (string) $diag['release_url']
            : 'https://github.com/' . self::REPOSITORY . '/releases/latest';
        $download_url = !empty($diag['download_url'])
            ? (string) $diag['download_url']
            : 'https://github.com/' . self::REPOSITORY . '/releases/latest/download/ua-project-manager.zip';
        ?>
        <div class="uapm-settings-section" id="uapm-updater-settings">
            <h2>Оновлення плагіна (GitHub Releases)</h2>
            <p class="description">Плагін перевіряє релізи напряму з GitHub (API → швидкий HTTP-редирект → HTML fallback) і інтегрується в стандартне вікно <strong>Плагіни → Оновити зараз</strong>.</p>
            <table class="widefat striped" style="max-width:760px;margin:10px 0 14px">
                <tbody>
                    <tr><th style="width:220px">Встановлена версія</th><td><strong><?php echo esc_html($local); ?></strong></td></tr>
                    <tr><th>Остання версія на GitHub</th><td><?php echo $remote !== '' ? '<strong>' . esc_html($remote) . '</strong>' : '<em>Ще не перевірено або немає відповіді</em>'; ?></td></tr>
                    <?php if ($source !== ''): ?>
                        <tr><th>Джерело перевірки</th><td><?php echo esc_html($source); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($checked_at !== ''): ?>
                        <tr><th>Остання перевірка</th><td><?php echo esc_html($checked_at); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($error !== ''): ?>
                        <tr><th>Остання помилка</th><td style="color:#b32d2e"><?php echo esc_html($error); ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php wp_nonce_field('uapm_check_update', 'uapm_check_update_nonce'); ?>
            <p>
                <button type="submit" class="button button-secondary" name="action" value="uapm_check_update" formaction="<?php echo esc_url(admin_url('admin-post.php')); ?>" formmethod="post">Перевірити оновлення зараз</button>
                <?php if ($has_update): ?>
                    <a class="button button-primary" href="<?php echo esc_url(admin_url('plugins.php')); ?>">Перейти до «Плагіни» та оновити</a>
                <?php endif; ?>
                <a class="button" href="<?php echo esc_url($download_url); ?>" target="_blank" rel="noopener">Завантажити останній ZIP</a>
                <a class="button button-link" href="<?php echo esc_url($release_url); ?>" target="_blank" rel="noopener">Сторінка релізу</a>
            </p>
        </div>
        <?php
    }

    public static function tune_download_request($args, $url) {
        if (!is_string($url)) {
            return $args;
        }
        $is_uapm_github = strpos($url, 'github.com/' . self::REPOSITORY . '/') !== false
            || strpos($url, 'release-assets.githubusercontent.com/') !== false
            || strpos($url, 'objects.githubusercontent.com/') !== false;
        if (!$is_uapm_github) {
            return $args;
        }
        if (empty($args['timeout']) || (int) $args['timeout'] < 60) {
            $args['timeout'] = 60;
        }
        if (!isset($args['redirection']) || (int) $args['redirection'] < 5) {
            $args['redirection'] = 5;
        }
        return $args;
    }

    private static function get_repository_from_plugin_data($plugin_data) {
        $update_uri = '';
        if (isset($plugin_data['UpdateURI'])) {
            $update_uri = trim((string) $plugin_data['UpdateURI']);
        } elseif (isset($plugin_data['Update URI'])) {
            $update_uri = trim((string) $plugin_data['Update URI']);
        }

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

    private static function build_synthetic_release($repository, $tag) {
        $tag = rawurldecode(html_entity_decode(trim((string) $tag), ENT_QUOTES, 'UTF-8'));
        $ver = ltrim($tag, 'vV');
        if (!preg_match('/^\d+\.\d+\.\d+(?:[-+][a-zA-Z0-9.-]+)?$/', $ver)) {
            return null;
        }
        return array(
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

    private static function get_remote_release($repository = self::REPOSITORY, $force = false) {
        $repository = trim(sanitize_text_field($repository), '/');

        if (!preg_match('/^[a-zA-Z0-9_.-]+\/[a-zA-Z0-9_.-]+$/', $repository)) {
            return false;
        }

        if (!$force && array_key_exists($repository, self::$cache)) {
            return self::$cache[$repository];
        }

        $transient_key = self::CACHE_KEY . '_' . md5($repository);
        $err_key = self::ERR_CACHE_KEY . '_' . md5($repository);

        if (!$force) {
            $cached = get_transient($transient_key);
            if (is_array($cached) && !empty($cached['tag_name'])) {
                self::$cache[$repository] = $cached;
                return $cached;
            }
            $cached_err = get_transient($err_key);
            if (is_string($cached_err) && $cached_err !== '') {
                self::$cache[$repository] = false;
                return false;
            }
        }

        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $github_settings = class_exists('UAPM_GitHub') ? UAPM_GitHub::get_settings() : array();

        $headers = array(
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'UA-Project-Manager/' . (defined('UAPM_VERSION') ? UAPM_VERSION : '1.5.25'),
            'X-GitHub-Api-Version' => '2022-11-28',
        );

        $parts = explode('/', $repository);
        $url = 'https://api.github.com/repos/' . rawurlencode($parts[0]) . '/' . rawurlencode($parts[1]) . '/releases/latest';

        $request_args = array(
            'timeout' => 15,
            'redirection' => 3,
            'headers' => $headers,
        );

        $release = null;
        $source = '';
        $errors = array();

        // 1. Public GitHub REST API first (so a stale saved token never blocks public updates).
        $response = wp_remote_get($url, $request_args);
        if (is_wp_error($response)) {
            $errors[] = 'API: ' . $response->get_error_message();
        } else {
            $code = (int) wp_remote_retrieve_response_code($response);
            if ($code === 200) {
                $decoded = json_decode(wp_remote_retrieve_body($response), true);
                if (is_array($decoded) && !empty($decoded['tag_name'])) {
                    $release = $decoded;
                    $source = 'GitHub API';
                } else {
                    $errors[] = 'API: некоректний JSON';
                }
            } else {
                $errors[] = 'API HTTP ' . $code;
                // Retry with token only if anonymous access returned 403/404.
                if (in_array($code, array(403, 404), true)) {
                    $token_value = !empty($github_settings['token'])
                        ? $github_settings['token']
                        : (!empty($settings['github_token']) ? $settings['github_token'] : '');
                    if ($token_value !== '') {
                        $token_args = $request_args;
                        $token_args['headers']['Authorization'] = 'Bearer ' . sanitize_text_field($token_value);
                        $retry = wp_remote_get($url, $token_args);
                        if (!is_wp_error($retry) && (int) wp_remote_retrieve_response_code($retry) === 200) {
                            $decoded = json_decode(wp_remote_retrieve_body($retry), true);
                            if (is_array($decoded) && !empty($decoded['tag_name'])) {
                                $release = $decoded;
                                $source = 'GitHub API (token)';
                            }
                        } elseif (!is_wp_error($retry)) {
                            $errors[] = 'API token HTTP ' . (int) wp_remote_retrieve_response_code($retry);
                        }
                    }
                }
            }
        }

        // 2. Fast rate-limit-free Location redirect check (does not consume REST API quota).
        if (!is_array($release) || empty($release['tag_name'])) {
            $latest_url = 'https://github.com/' . $repository . '/releases/latest';
            $redirect_res = wp_remote_get($latest_url, array(
                'timeout' => 15,
                'redirection' => 0,
                'headers' => array(
                    'User-Agent' => 'UA-Project-Manager-Updater/1.3',
                ),
            ));
            if (is_wp_error($redirect_res)) {
                $errors[] = 'Redirect: ' . $redirect_res->get_error_message();
            } else {
                $r_code = (int) wp_remote_retrieve_response_code($redirect_res);
                $location = (string) wp_remote_retrieve_header($redirect_res, 'location');
                $repo_q = preg_quote($repository, '~');
                if ($location !== '' && preg_match('~/' . $repo_q . '/releases/tag/([^"\'?#/<>&]+)~i', $location, $m)) {
                    $synthetic = self::build_synthetic_release($repository, $m[1]);
                    if ($synthetic) {
                        $release = $synthetic;
                        $source = 'GitHub Redirect';
                    }
                } elseif ($r_code === 200) {
                    // 3. Secondary HTML fallback if an intermediary followed the redirect.
                    $body = (string) wp_remote_retrieve_body($redirect_res);
                    if (preg_match('~/' . $repo_q . '/releases/tag/([^"\'?#/<>&\\\\]+)~i', $body, $m)) {
                        $synthetic = self::build_synthetic_release($repository, $m[1]);
                        if ($synthetic) {
                            $release = $synthetic;
                            $source = 'GitHub HTML';
                        }
                    } else {
                        $errors[] = 'HTML: тег релізу не знайдено';
                    }
                } else {
                    $errors[] = 'Redirect HTTP ' . $r_code;
                }
            }
        }

        $diag = array(
            'checked_at' => current_time('mysql'),
            'local_version' => defined('UAPM_VERSION') ? UAPM_VERSION : '',
            'remote_version' => '',
            'source' => $source,
            'error' => '',
            'has_update' => false,
        );

        if (
            !is_array($release) ||
            empty($release['tag_name']) ||
            !empty($release['draft']) ||
            !empty($release['prerelease'])
        ) {
            $err_msg = !empty($errors) ? implode(' | ', $errors) : 'Реліз не знайдено або позначено як draft/prerelease.';
            $diag['error'] = $err_msg;
            self::$last_diag = $diag;
            self::$cache[$repository] = false;
            set_transient($err_key, $err_msg, self::CACHE_ERR_TTL);
            set_transient(self::DIAG_KEY, $diag, DAY_IN_SECONDS);
            return false;
        }

        $diag['remote_version'] = self::get_release_version($release);
        $diag['release_url'] = !empty($release['html_url'])
            ? esc_url_raw($release['html_url'])
            : 'https://github.com/' . $repository . '/releases/latest';
        $diag['download_url'] = self::get_download_url($release);
        $diag['has_update'] = ($diag['remote_version'] !== '' && $diag['local_version'] !== '' && version_compare($diag['remote_version'], $diag['local_version'], '>'));

        self::$last_diag = $diag;
        self::$cache[$repository] = $release;
        delete_transient($err_key);
        set_transient($transient_key, $release, self::CACHE_TTL);
        set_transient(self::DIAG_KEY, $diag, DAY_IN_SECONDS);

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

    private static function get_download_url($release) {
        if (!empty($release['assets']) && is_array($release['assets'])) {
            $preferred = array('ua-project-manager.zip');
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
            if (is_string($content) && preg_match('/^Tested up to:\s*([0-9.]+)/mi', $content, $match)) {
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
            'slug' => 'ua-project-manager',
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

    public static function github_update($update, $plugin_data, $plugin_file, $locales = array()) {
        $is_our_plugin = defined('UAPM_BASENAME') && $plugin_file === UAPM_BASENAME;
        if (!$is_our_plugin && self::get_repository_from_plugin_data($plugin_data) !== self::REPOSITORY) {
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

    public static function check_updates($transient) {
        return self::apply_update_to_transient($transient, false);
    }

    public static function inject_cached_update($transient) {
        return self::apply_update_to_transient($transient, true);
    }

    private static function apply_update_to_transient($transient, $cache_only = false) {
        if (!is_object($transient)) {
            return $transient;
        }

        if (!isset($transient->checked) || !is_array($transient->checked)) {
            $transient->checked = array();
        }
        if (!isset($transient->response) || !is_array($transient->response)) {
            $transient->response = array();
        }
        if (!isset($transient->no_update) || !is_array($transient->no_update)) {
            $transient->no_update = array();
        }

        if ($cache_only) {
            $release = self::$cache[self::REPOSITORY] ?? get_transient(self::CACHE_KEY . '_' . md5(self::REPOSITORY));
            if (!is_array($release) || empty($release['tag_name'])) {
                return $transient;
            }
        } else {
            $release = self::get_remote_release(self::REPOSITORY);
            if (!$release) {
                return $transient;
            }
        }

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        $plugin_file = self::find_plugin_file($plugins);
        if ($plugin_file === '' || empty($plugins[$plugin_file])) {
            return $transient;
        }

        $plugin_data = $plugins[$plugin_file];
        $local_version = isset($plugin_data['Version'])
            ? sanitize_text_field($plugin_data['Version'])
            : '0.0.0';
        if ($local_version === '') {
            return $transient;
        }

        $transient->checked[$plugin_file] = $local_version;

        $remote_version = self::get_release_version($release);
        if ($remote_version === '' || !version_compare($remote_version, $local_version, '>')) {
            return $transient;
        }

        $update = self::build_update_response($plugin_file, $plugin_data, $release);
        if ($update) {
            $transient->response[$plugin_file] = $update;
            unset($transient->no_update[$plugin_file]);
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
        $plugin_file = self::find_plugin_file($plugins);
        if ($plugin_file === '' || empty($plugins[$plugin_file])) {
            return $result;
        }

        $plugin_data = $plugins[$plugin_file];
        $is_our_plugin = defined('UAPM_BASENAME') && $plugin_file === UAPM_BASENAME;
        if (!$is_our_plugin && self::get_repository_from_plugin_data($plugin_data) !== self::REPOSITORY) {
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
            self::clear_release_caches();
            delete_site_transient('update_plugins');
        }
    }
}
