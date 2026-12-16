<?php
/**
 * Plugin Name: UA Cloud Agent Bridge
 * Description: Легкий міст для віддаленого редагування файлів теми/плагінів і Custom CSS з центрального UA Project Manager.
 * Version: 1.0.0
 * Author: UA Project Manager
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */
if (!defined('ABSPATH')) { exit; }

final class UAPM_Cloud_Agent_Bridge {
    const VERSION = '1.0.0';

    public static function init() {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
    }

    public static function register_routes() {
        register_rest_route('uapm-cloud-agent/v1', '/bridge/files', array(
            array('methods' => 'GET',  'callback' => array(__CLASS__, 'rest_files'), 'permission_callback' => array(__CLASS__, 'permission')),
            array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_files'), 'permission_callback' => array(__CLASS__, 'permission')),
        ));
        register_rest_route('uapm-cloud-agent/v1', '/bridge/custom-css', array(
            array('methods' => 'GET',  'callback' => array(__CLASS__, 'rest_custom_css'), 'permission_callback' => array(__CLASS__, 'permission')),
            array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_custom_css'), 'permission_callback' => array(__CLASS__, 'permission')),
        ));
    }

    public static function permission() {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            return new WP_Error('uapm_bridge_forbidden', 'Потрібна адміністративна автентифікація (manage_options).', array('status' => 403));
        }
        return true;
    }

    private static function content_root() {
        $dir = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : (ABSPATH . 'wp-content');
        $real = realpath($dir);
        return $real ? rtrim(str_replace('\\', '/', $real), '/') : rtrim(str_replace('\\', '/', $dir), '/');
    }

    private static function backup_dir() {
        $root = dirname(rtrim(ABSPATH, '/\\')) . '/uapm-bridge-backups';
        if (!is_dir($root) && !@wp_mkdir_p($root)) {
            // Never fall back to a public uploads directory: on Nginx, .htaccess
            // is ignored and source backups could become directly downloadable.
            return new WP_Error('uapm_bridge_backup_dir', 'Не вдалося створити приватний каталог резервних копій поза публічним web-root.');
        }
        @chmod($root, 0700);
        if (!file_exists($root . '/index.php')) {
            @file_put_contents($root . '/index.php', "<?php\n// Silence is golden.\n");
        }
        return $root;
    }

    private static function safe_path($scope, $rel_path = '', $must_exist = true) {
        $scope = sanitize_key($scope);
        if (!in_array($scope, array('themes', 'plugins', 'uploads'), true)) {
            return new WP_Error('uapm_file_scope', 'Дозволено працювати лише в wp-content/themes, plugins або uploads.');
        }
        $scope_dir = self::content_root() . '/' . $scope;
        $real_scope = realpath($scope_dir);
        if (!$real_scope || is_link($scope_dir)) {
            return new WP_Error('uapm_file_scope_missing', 'Каталог wp-content/' . $scope . ' відсутній або є симлінком.');
        }
        $real_scope = rtrim(str_replace('\\', '/', $real_scope), '/');
        $raw_rel = str_replace('\\', '/', (string) $rel_path);
        if ($raw_rel !== '' && ($raw_rel[0] === '/' || preg_match('/^[A-Za-z]:\//', $raw_rel))) {
            return new WP_Error('uapm_file_traversal', 'Абсолютні шляхи файлів заборонені.');
        }
        $rel = trim($raw_rel, '/');
        if ($rel !== '' && (strpos($rel, "\0") !== false || preg_match('#(^|/)\.{1,2}(/|$)#', $rel))) {
            return new WP_Error('uapm_file_traversal', 'Некоректний відносний шлях файлу.');
        }
        $lower = strtolower($rel);
        foreach (array('.git', '.env', 'wp-config.php', '.htaccess', 'php.ini', '.user.ini', 'ua-cloud-agent-bridge') as $blocked) {
            if ($lower !== '' && strpos($lower, $blocked) !== false) {
                return new WP_Error('uapm_file_protected', 'Файл або каталог захищений від змін.');
            }
        }
        if ($rel === '') {
            return array('abs' => $real_scope, 'rel' => $scope, 'subpath' => '');
        }
        $cursor = $real_scope;
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return new WP_Error('uapm_file_traversal', 'Некоректний сегмент шляху.');
            }
            $cursor .= '/' . $seg;
            if (is_link($cursor)) {
                return new WP_Error('uapm_file_symlink', 'Символічні посилання заборонені.');
            }
            if (file_exists($cursor)) {
                $rc = realpath($cursor);
                if (!$rc) { return new WP_Error('uapm_file_path', 'Не вдалося канонізувати шлях.'); }
                $rc = str_replace('\\', '/', $rc);
                if ($rc !== $real_scope && strpos($rc, $real_scope . '/') !== 0) {
                    return new WP_Error('uapm_file_escape', 'Вихід за межі дозволеного каталогу заблоковано.');
                }
                $cursor = $rc;
            } elseif ($must_exist) {
                return new WP_Error('uapm_file_missing', 'Файл або каталог не знайдено: ' . $scope . '/' . $rel);
            }
        }
        return array('abs' => $cursor, 'rel' => $scope . '/' . $rel, 'subpath' => $rel);
    }

    private static function php_syntax_check($code) {
        if (!function_exists('token_get_all')) { return true; }
        try {
            $tokens = @token_get_all((string) $code, TOKEN_PARSE);
        } catch (Throwable $e) {
            return new WP_Error('uapm_php_syntax', 'Помилка синтаксису PHP: ' . $e->getMessage());
        }
        if (!is_array($tokens)) {
            return new WP_Error('uapm_php_syntax', 'Не вдалося розібрати PHP-код.');
        }
        return true;
    }

    public static function rest_files($request) {
        $action = sanitize_key($request->get_param('action') ?: ($request->get_method() === 'POST' ? 'file_write' : 'file_list'));
        $p = $request->get_method() === 'POST' ? (array) $request->get_json_params() : $request->get_query_params();
        $scope = sanitize_key($p['scope'] ?? 'themes');
        $path = (string) ($p['path'] ?? '');

        if ($action === 'file_list') {
            $res = self::safe_path($scope, $path, true);
            if (is_wp_error($res)) { return $res; }
            if (!is_dir($res['abs'])) { return new WP_Error('uapm_not_dir', 'Шлях не є каталогом.'); }
            $items = array();
            foreach ((array) @scandir($res['abs']) as $entry) {
                if ($entry === '.' || $entry === '..' || $entry === '.git') { continue; }
                $full = $res['abs'] . '/' . $entry;
                $items[] = array(
                    'name' => $entry,
                    'path' => ltrim(($res['subpath'] ? $res['subpath'] . '/' : '') . $entry, '/'),
                    'type' => is_dir($full) ? 'dir' : 'file',
                    'size' => is_file($full) ? (int) filesize($full) : 0,
                    'modified' => date('Y-m-d H:i:s', (int) @filemtime($full)),
                );
                if (count($items) >= 200) { break; }
            }
            return rest_ensure_response(array('scope' => $scope, 'path' => $res['rel'], 'active_theme' => get_stylesheet(), 'count' => count($items), 'items' => $items));
        }

        if ($action === 'file_read') {
            $res = self::safe_path($scope, $path, true);
            if (is_wp_error($res)) { return $res; }
            if (!is_file($res['abs'])) { return new WP_Error('uapm_not_file', 'Шлях не є файлом.'); }
            $size = (int) filesize($res['abs']);
            if ($size > 250000) { return new WP_Error('uapm_file_too_large', 'Максимум 250KB.'); }
            $content = @file_get_contents($res['abs']);
            if ($content === false) { return new WP_Error('uapm_read_fail', 'Помилка читання.'); }
            return rest_ensure_response(array('scope' => $scope, 'rel_path' => $res['rel'], 'size' => $size, 'sha256' => hash('sha256', $content), 'content' => $content));
        }

        if ($action === 'file_rollback') {
            $bid = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($p['backup_id'] ?? ''));
            $dir = self::backup_dir();
            if (is_wp_error($dir)) { return $dir; }
            $meta_f = $dir . '/' . $bid . '.meta.json';
            $bak_f = $dir . '/' . $bid . '.bak';
            if ($bid === '' || !is_file($meta_f) || !is_file($bak_f)) {
                return new WP_Error('uapm_backup_missing', 'Резервну копію не знайдено.');
            }
            $meta = json_decode((string) file_get_contents($meta_f), true);
            $parts = explode('/', (string) ($meta['rel_path'] ?? ''), 2);
            $chk = self::safe_path($parts[0] ?? 'themes', $parts[1] ?? '', false);
            if (is_wp_error($chk)) { return $chk; }
            if (empty($meta['existed'])) {
                @unlink($chk['abs']);
                return rest_ensure_response(array('rolled_back' => true, 'removed_new_file' => true, 'rel_path' => $chk['rel'], 'backup_id' => $bid));
            }
            $data = file_get_contents($bak_f);
            if ($data === false || @file_put_contents($chk['abs'], $data, LOCK_EX) === false) {
                return new WP_Error('uapm_rollback_fail', 'Не вдалося відновити файл.');
            }
            return rest_ensure_response(array('rolled_back' => true, 'rel_path' => $chk['rel'], 'backup_id' => $bid));
        }

        if ($action === 'file_write') {
            if ($path === '') { return new WP_Error('uapm_path', 'Вкажи path файлу.'); }
            $content = (string) ($p['content'] ?? '');
            if (strlen($content) > 300000) { return new WP_Error('uapm_limit', 'Максимум 300KB.'); }
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!in_array($ext, array('css', 'js', 'php', 'html', 'htm', 'txt', 'json', 'svg', 'md'), true)) {
                return new WP_Error('uapm_ext', 'Недозволене розширення: .' . $ext);
            }
            $res = self::safe_path($scope, $path, false);
            if (is_wp_error($res)) { return $res; }
            if ($ext === 'php') {
                $syn = self::php_syntax_check($content);
                if (is_wp_error($syn)) { return $syn; }
            }
            $bdir = self::backup_dir();
            if (is_wp_error($bdir)) { return $bdir; }
            $bid = gmdate('Ymd_His') . '_' . substr(hash('sha256', $res['rel'] . microtime(true)), 0, 10);
            $existed = is_file($res['abs']);
            $before = $existed ? (string) @file_get_contents($res['abs']) : '';
            $backup_ok = @file_put_contents($bdir . '/' . $bid . '.bak', $before, LOCK_EX);
            $meta_ok = @file_put_contents($bdir . '/' . $bid . '.meta.json', wp_json_encode(array('backup_id' => $bid, 'rel_path' => $res['rel'], 'existed' => $existed)), LOCK_EX);
            if ($backup_ok === false || $meta_ok === false) {
                @unlink($bdir . '/' . $bid . '.bak');
                @unlink($bdir . '/' . $bid . '.meta.json');
                return new WP_Error('uapm_backup_write', 'Не вдалося зберегти приватну резервну копію; файл не змінено.');
            }
            @chmod($bdir . '/' . $bid . '.bak', 0600);
            @chmod($bdir . '/' . $bid . '.meta.json', 0600);
            if (!is_dir(dirname($res['abs'])) && !wp_mkdir_p(dirname($res['abs']))) {
                return new WP_Error('uapm_mkdir', 'Не вдалося створити каталог.');
            }
            if (@file_put_contents($res['abs'], $content, LOCK_EX) === false) {
                return new WP_Error('uapm_write_fail', 'Не вдалося записати файл.');
            }
            if ($ext === 'php') {
                $probe = wp_safe_remote_get(home_url('/'), array('timeout' => 12));
                $code = is_wp_error($probe) ? 0 : (int) wp_remote_retrieve_response_code($probe);
                $body = is_wp_error($probe) ? '' : (string) wp_remote_retrieve_body($probe);
                if (is_wp_error($probe) || $code >= 500 || stripos($body, 'Fatal error:') !== false || stripos($body, 'Parse error:') !== false) {
                    if ($existed) { @file_put_contents($res['abs'], $before, LOCK_EX); } else { @unlink($res['abs']); }
                    return new WP_Error('uapm_php_auto_rollback', 'Виконано авто-відкат PHP через HTTP ' . $code);
                }
            }
            return rest_ensure_response(array('written' => true, 'rel_path' => $res['rel'], 'size' => strlen($content), 'backup' => array('backup_id' => $bid, 'rel_path' => $res['rel'])));
        }
        return new WP_Error('uapm_unknown_op', 'Невідома операція.');
    }

    public static function rest_custom_css($request) {
        $p = $request->get_method() === 'POST' ? (array) $request->get_json_params() : $request->get_query_params();
        $stylesheet = sanitize_key($p['stylesheet'] ?? get_stylesheet());
        if ($request->get_method() === 'GET') {
            return rest_ensure_response(array('stylesheet' => $stylesheet, 'css' => (string) wp_get_custom_css($stylesheet)));
        }
        $mode = sanitize_key($p['mode'] ?? 'replace');
        $dir = self::backup_dir();
        if (is_wp_error($dir)) { return $dir; }

        if ($mode === 'rollback') {
            $bid = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($p['backup_id'] ?? ''));
            $meta_file = $dir . '/' . $bid . '.meta.json';
            $backup_file = $dir . '/' . $bid . '.bak';
            if ($bid === '' || !is_file($meta_file) || !is_file($backup_file)) {
                return new WP_Error('uapm_css_backup_missing', 'Резервну копію CSS не знайдено.');
            }
            $meta = json_decode((string) file_get_contents($meta_file), true);
            if (!is_array($meta) || ($meta['type'] ?? '') !== 'custom_css' || ($meta['stylesheet'] ?? '') !== $stylesheet) {
                return new WP_Error('uapm_css_backup_invalid', 'Резервна копія не відповідає вибраній темі.');
            }
            $css = file_get_contents($backup_file);
            if ($css === false) { return new WP_Error('uapm_css_backup_read', 'Не вдалося прочитати резервну копію CSS.'); }
            $updated = wp_update_custom_css_post($css, array('stylesheet' => $stylesheet));
            if (is_wp_error($updated)) { return $updated; }
            return rest_ensure_response(array('updated' => true, 'rolled_back' => true, 'stylesheet' => $stylesheet, 'backup_id' => $bid));
        }

        $current = (string) wp_get_custom_css($stylesheet);
        $css = (string) ($p['css'] ?? '');
        if ($mode === 'append') { $css = rtrim($current) . "\n\n" . ltrim($css); }
        if (!in_array($mode, array('replace', 'append'), true)) {
            return new WP_Error('uapm_css_mode', 'Невідомий режим CSS.');
        }
        $bid = gmdate('Ymd_His') . '_' . substr(hash('sha256', $stylesheet . microtime(true)), 0, 10);
        $backup_file = $dir . '/' . $bid . '.bak';
        $meta_file = $dir . '/' . $bid . '.meta.json';
        if (@file_put_contents($backup_file, $current, LOCK_EX) === false ||
            @file_put_contents($meta_file, wp_json_encode(array('backup_id' => $bid, 'type' => 'custom_css', 'stylesheet' => $stylesheet)), LOCK_EX) === false) {
            @unlink($backup_file);
            @unlink($meta_file);
            return new WP_Error('uapm_css_backup_write', 'Не вдалося створити резервну копію CSS; стилі не змінено.');
        }
        @chmod($backup_file, 0600);
        @chmod($meta_file, 0600);
        $updated = wp_update_custom_css_post($css, array('stylesheet' => $stylesheet));
        if (is_wp_error($updated)) { return $updated; }
        return rest_ensure_response(array('updated' => true, 'stylesheet' => $stylesheet, 'bytes' => strlen((string) wp_get_custom_css($stylesheet)), 'backup' => array('backup_id' => $bid, 'stylesheet' => $stylesheet)));
    }
}
UAPM_Cloud_Agent_Bridge::init();
