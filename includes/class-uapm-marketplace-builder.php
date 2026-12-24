<?php
/**
 * Builds marketplace distribution archives from GitHub source.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) { exit; }

final class UAPM_Marketplace_Builder {
    public static function build($repository, $branch, $project_type = '') {
        if (!class_exists('ZipArchive')) {
            return new WP_Error('uapm_zip_unavailable', 'На сервері PHP не ввімкнено розширення ZipArchive.');
        }
        $repository = trim((string) $repository);
        $branch = trim((string) $branch);
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repository) || $branch === '') {
            return new WP_Error('uapm_invalid_repository', 'Некоректний GitHub-репозиторій або гілка.');
        }
        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $headers = array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'UA-Project-Manager-Marketplace-Builder');
        if (!empty($settings['github_token'])) { $headers['Authorization'] = 'Bearer ' . trim((string) $settings['github_token']); }
        $response = wp_remote_get('https://api.github.com/repos/' . $repository . '/zipball/' . rawurlencode($branch), array('timeout' => 90, 'redirection' => 5, 'headers' => $headers));
        if (is_wp_error($response)) { return $response; }
        $status = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        if ($status !== 200 || !$body) {
            return new WP_Error('uapm_marketplace_download', 'Не вдалося отримати архів GitHub (HTTP ' . $status . ').');
        }
        if (strlen($body) > 52428800) {
            return new WP_Error('uapm_marketplace_too_large', 'Архів репозиторію перевищує ліміт 50 МБ.');
        }
        $tmp = wp_tempnam('uapm-marketplace-source.zip');
        if (!$tmp || file_put_contents($tmp, $body) === false) {
            return new WP_Error('uapm_marketplace_temp', 'Не вдалося зберегти тимчасовий архів.');
        }
        $source = new ZipArchive();
        if ($source->open($tmp) !== true) {
            @unlink($tmp);
            return new WP_Error('uapm_marketplace_zip', 'GitHub повернув некоректний ZIP-архів.');
        }
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) {
            $source->close(); @unlink($tmp);
            return new WP_Error('uapm_marketplace_uploads', $upload['error']);
        }
        $build_root = trailingslashit($upload['basedir']) . 'uapm-marketplace-builds';
        if (!wp_mkdir_p($build_root)) {
            $source->close(); @unlink($tmp);
            return new WP_Error('uapm_marketplace_directory', 'Не вдалося створити каталог збірок.');
        }
        if (!file_exists(trailingslashit($build_root) . 'index.php')) {
            file_put_contents(trailingslashit($build_root) . 'index.php', "<?php // Silence is golden.\\n");
        }
        if (!file_exists(trailingslashit($build_root) . '.htaccess')) {
            file_put_contents(trailingslashit($build_root) . '.htaccess', "Options -Indexes\\n");
        }
        $slug = sanitize_title(str_replace('/', '-', $repository));
        $version = gmdate('Ymd-His');
        $directory = trailingslashit($upload['basedir']) . 'uapm-marketplace-builds/' . $slug . '/' . $version;
        if (!wp_mkdir_p($directory)) {
            $source->close(); @unlink($tmp);
            return new WP_Error('uapm_marketplace_directory', 'Не вдалося створити каталог збірок.');
        }
        $root = '';
        for ($i = 0; $i < $source->numFiles; $i++) {
            $name = $source->getNameIndex($i);
            if ($name && strpos($name, '/') !== false) { $root = strtok($name, '/') . '/'; break; }
        }
        $is_wordpress = (strpos(strtolower($project_type), 'wordpress') !== false || in_array(strtolower($project_type), array('wordpress', 'wp-plugin', 'wp-theme'), true));
        $targets = array('envato', 'templatemonster');
        if ($is_wordpress) { array_unshift($targets, 'wordpress-org'); }
        $built = array();
        foreach ($targets as $target) {
            $filename = $slug . '-' . $target . '.zip';
            $destination = trailingslashit($directory) . $filename;
            $package = new ZipArchive();
            if ($package->open($destination, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                continue;
            }
            $added = 0;
            for ($i = 0; $i < $source->numFiles; $i++) {
                $entry = $source->getNameIndex($i);
                if (!$entry || substr($entry, -1) === '/') { continue; }
                $relative = $root !== '' && strpos($entry, $root) === 0 ? substr($entry, strlen($root)) : $entry;
                $relative = str_replace('\\', '/', $relative);
                if ($relative === '' || $relative[0] === '/' || preg_match('#(^|/)\.\.?(/|$)#', $relative)) { continue; }
                $lower = strtolower($relative);
                if (preg_match('#(^|/)(\.git|\.github|node_modules)(/|$)#', $lower)) { continue; }
                if (preg_match('#(^|/)\.env(?:\.|$)#', $lower) || preg_match('#\.(log|tmp|cache)$#', $lower)) { continue; }
                if ($target === 'wordpress-org') {
                    if (preg_match('#(^|/)(tests?|test-data|\.vscode|\.idea)(/|$)#', $lower)) { continue; }
                    if (preg_match('#\.(psd|ai|sketch|fig)$#', $lower)) { continue; }
                    if (preg_match('#(^|/)(phpunit\.xml|\.distignore|package-lock\.json|yarn\.lock)$#', $lower)) { continue; }
                }
                $contents = $source->getFromIndex($i);
                if ($contents === false) { continue; }
                if ($package->addFromString($slug . '/' . $relative, $contents)) { $added++; }
            }
            $package->close();
            if ($added > 0 && file_exists($destination) && filesize($destination) > 0) {
                $built[$target] = array(
                    'file' => $filename,
                    'url' => trailingslashit($upload['baseurl']) . 'uapm-marketplace-builds/' . rawurlencode($slug) . '/' . rawurlencode($version) . '/' . rawurlencode($filename),
                    'size' => (int) filesize($destination),
                    'files' => $added,
                    'created_at' => current_time('mysql'),
                );
            } else {
                @unlink($destination);
            }
        }
        $source->close();
        @unlink($tmp);
        if (!$built) { return new WP_Error('uapm_marketplace_empty', 'Не вдалося сформувати жоден архів. Перевірте структуру репозиторію та права на uploads.'); }
        return array('repository' => $repository, 'branch' => $branch, 'version' => $version, 'targets' => $built);
    }
}
