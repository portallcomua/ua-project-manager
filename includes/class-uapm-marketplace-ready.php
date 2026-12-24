<?php
/**
 * Marketplace readiness checks and packaging preparation.
 *
 * @package UA_Project_Manager
 */

if (!defined('ABSPATH')) {
    exit;
}

final class UAPM_Marketplace_Ready {

    const OPTION = 'uapm_marketplace_profiles';

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'register_menu'), 30);
        add_action('admin_post_uapm_marketplace_scan', array(__CLASS__, 'handle_scan'));
        add_action('admin_post_uapm_marketplace_scan_all', array(__CLASS__, 'handle_scan_all'));
        add_action('admin_post_uapm_marketplace_build', array(__CLASS__, 'handle_build'));
    }

    public static function register_menu() {
        $capability = current_user_can('uapm_manage_projects') ? 'uapm_manage_projects' : 'manage_options';
        add_submenu_page(
            'uapm',
            'Маркетплейси та готовність',
            'Маркетплейси',
            $capability,
            'uapm-marketplaces',
            array(__CLASS__, 'render_page')
        );
    }

    private static function profiles() {
        $profiles = get_option(self::OPTION, array());
        return is_array($profiles) ? $profiles : array();
    }

    public static function handle_scan() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        check_admin_referer('uapm_marketplace_scan');
        $repo = isset($_POST['repository']) ? sanitize_text_field(wp_unslash($_POST['repository'])) : '';
        $repo = preg_replace('/^https:\/\/github\.com\//i', '', trim($repo));
        $repo = trim($repo, '/');
        if (!preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repo)) {
            self::redirect_notice('Вкажіть репозиторій у форматі portallcomua/plugin-name.', 'error');
        }
        $result = self::scan_repository($repo);
        $profiles = self::profiles();
        $profiles[$repo] = $result;
        update_option(self::OPTION, $profiles, false);
        self::redirect_notice('Перевірку завершено. Результат: ' . $result['score'] . '%.', 'success');
    }

    public static function handle_scan_all() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        check_admin_referer('uapm_marketplace_scan_all');
        if (!class_exists('UAPM_Projects')) {
            self::redirect_notice('Модуль проєктів недоступний.', 'error');
        }
        $projects = UAPM_Projects::get_all(array('limit' => 200, 'orderby' => 'name', 'order' => 'ASC'));
        $profiles = self::profiles();
        $scanned = 0;
        $skipped = 0;
        foreach ((array) $projects as $project) {
            $repository = isset($project->github_repository) ? trim((string) $project->github_repository) : '';
            $repository = preg_replace('#^https?://github\\.com/#i', '', $repository);
            $repository = preg_replace('/\\.git$/i', '', $repository);
            $repository = trim($repository, '/');
            if (!preg_match('/^[A-Za-z0-9_.-]+\\/[A-Za-z0-9_.-]+$/', $repository)) {
                $skipped++;
                continue;
            }
            $profiles[$repository] = self::scan_repository($repository);
            $profiles[$repository]['project_id'] = isset($project->id) ? absint($project->id) : 0;
            $profiles[$repository]['project_name'] = isset($project->name) ? sanitize_text_field($project->name) : $repository;
            $profiles[$repository]['project_type'] = isset($project->project_type) ? sanitize_text_field($project->project_type) : ($profiles[$repository]['product_type'] ?? '');
            $scanned++;
        }
        update_option(self::OPTION, $profiles, false);
        self::redirect_notice(sprintf('Перевірено проєктів: %1$d. Пропущено без коректного GitHub-репозиторію: %2$d.', $scanned, $skipped), $scanned ? 'success' : 'warning');
    }

    public static function handle_build() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        check_admin_referer('uapm_marketplace_build');
        $repo = isset($_POST['repository']) ? sanitize_text_field(wp_unslash($_POST['repository'])) : '';
        $repo = preg_replace('#^https?://github\\.com/#i', '', trim($repo));
        $repo = preg_replace('/\\.git$/i', '', $repo);
        $repo = trim($repo, '/');
        $branch = isset($_POST['branch']) ? sanitize_text_field(wp_unslash($_POST['branch'])) : 'main';
        $type = isset($_POST['project_type']) ? sanitize_text_field(wp_unslash($_POST['project_type'])) : '';
        if (!class_exists('UAPM_Marketplace_Builder')) {
            self::redirect_notice('Модуль збірки архівів не завантажено.', 'error');
        }
        $build = UAPM_Marketplace_Builder::build($repo, $branch, $type);
        $profiles = self::profiles();
        if (is_wp_error($build)) {
            $profiles[$repo]['build_error'] = $build->get_error_message();
            update_option(self::OPTION, $profiles, false);
            self::redirect_notice('Помилка збірки: ' . $build->get_error_message(), 'error');
        }
        $profiles[$repo]['builds'] = $build['targets'];
        $profiles[$repo]['build_version'] = $build['version'];
        $profiles[$repo]['build_error'] = '';
        update_option(self::OPTION, $profiles, false);
        self::redirect_notice('Архіви створено: ' . implode(', ', array_keys($build['targets'])) . '. Це підготовлені пакети, а не підтвердження проходження перевірки маркетплейсу.', 'success');
    }

    private static function redirect_notice($message, $type) {
        set_transient('uapm_marketplace_notice_' . get_current_user_id(), array('message' => $message, 'type' => $type), 60);
        wp_safe_redirect(admin_url('admin.php?page=uapm-marketplaces'));
        exit;
    }

    private static function github_get($url) {
        $settings = class_exists('UAPM_Settings') ? UAPM_Settings::get_all() : array();
        $token = isset($settings['github_token']) ? trim((string) $settings['github_token']) : '';
        $headers = array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'UA-Project-Manager-Marketplace-Readiness');
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $response = wp_remote_get($url, array('timeout' => 25, 'redirection' => 3, 'headers' => $headers));
        if (is_wp_error($response)) {
            return $response;
        }
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code !== 200 || !is_array($body)) {
            $message = is_array($body) && !empty($body['message']) ? $body['message'] : 'GitHub API request failed.';
            return new WP_Error('uapm_marketplace_github', $message . ' (HTTP ' . absint($code) . ')');
        }
        return $body;
    }

    private static function scan_repository($repo) {
        $repository = self::github_get('https://api.github.com/repos/' . $repo);
        if (is_wp_error($repository)) {
            return array('repository' => $repo, 'score' => 0, 'error' => $repository->get_error_message(), 'checks' => array(), 'scanned_at' => current_time('mysql'));
        }
        $branch = !empty($repository['default_branch']) ? $repository['default_branch'] : 'main';
        $tree = self::github_get('https://api.github.com/repos/' . $repo . '/git/trees/' . rawurlencode($branch) . '?recursive=1');
        if (is_wp_error($tree)) {
            return array('repository' => $repo, 'score' => 0, 'error' => $tree->get_error_message(), 'checks' => array(), 'scanned_at' => current_time('mysql'));
        }
        $paths = array();
        foreach ((array) ($tree['tree'] ?? array()) as $item) {
            if (!empty($item['path'])) {
                $paths[] = strtolower($item['path']);
            }
        }
        $has = function ($pattern) use ($paths) {
            foreach ($paths as $path) {
                if (preg_match($pattern, $path)) {
                    return true;
                }
            }
            return false;
        };
        $is_wp = $has('/\.php$/') && ($has('/readme\.txt$/') || $has('/plugin\.php$/'));
        $is_joomla = $has('/\.xml$/') && ($has('/administrator\//') || $has('/site\//') || $has('/components\//') || $has('/plugins\//'));
        $checks = array();
        $checks[] = array('label' => 'Визначено тип продукту (WordPress / Joomla)', 'ok' => $is_wp || $is_joomla, 'weight' => 5);
        if ($is_wp) {
            $checks[] = array('label' => 'WordPress readme.txt', 'ok' => $has('/(^|\/)readme\.txt$/'), 'weight' => 10);
            $checks[] = array('label' => 'Головний PHP-файл плагіна', 'ok' => $has('/\.php$/'), 'weight' => 5);
            $checks[] = array('label' => 'Ліцензія GPL сумісна (перевірити вручну)', 'ok' => $has('/(^|\/)(license|licence)(\.md|\.txt)?$/') || $has('/readme\.txt$/'), 'weight' => 5);
        }
        if ($is_joomla) {
            $checks[] = array('label' => 'XML manifest Joomla', 'ok' => $has('/\.xml$/'), 'weight' => 10);
            $checks[] = array('label' => 'Інструкція README', 'ok' => $has('/(^|\/)readme(\.md|\.txt|\.html)?$/'), 'weight' => 8);
        }
        $checks[] = array('label' => 'Англомовна документація (docs / documentation)', 'ok' => $has('/(^|\/)(docs|documentation)\//') || $has('/(^|\/)index\.html$/') || $has('/documentation\.pdf$/'), 'weight' => 12);
        $checks[] = array('label' => 'Thumbnail / іконка продукту', 'ok' => $has('/(thumbnail|icon|logo)[^\/]*\.(png|jpe?g|webp|svg)$/'), 'weight' => 8);
        $checks[] = array('label' => 'Preview / банер маркетплейсу', 'ok' => $has('/(preview|banner|cover)[^\/]*\.(png|jpe?g|webp)$/'), 'weight' => 8);
        $checks[] = array('label' => 'Скріншоти інтерфейсу', 'ok' => $has('/(screenshot|screenshots|preview-images)\//'), 'weight' => 8);
        $checks[] = array('label' => 'Ліцензії сторонніх бібліотек', 'ok' => $has('/(^|\/)(third-party-licenses|licenses|vendor)\//'), 'weight' => 6);
        $checks[] = array('label' => 'Автоматизовані тести або CI workflow', 'ok' => $has('/\.github\/workflows\//') || $has('/(^|\/)(phpunit|tests)\//'), 'weight' => 8);
        $checks[] = array('label' => 'Публічне Live Demo посилання', 'ok' => false, 'weight' => 8, 'manual' => true);
        $checks[] = array('label' => 'Перевірити видалення внутрішньої монетизації та реклами для marketplace build', 'ok' => false, 'weight' => 7, 'manual' => true);
        $checks[] = array('label' => 'Перевірити безпеку, права, SQL та сумісність вручну/тестами', 'ok' => false, 'weight' => 10, 'manual' => true);
        $total = 0;
        $earned = 0;
        foreach ($checks as $check) {
            $total += $check['weight'];
            if (!empty($check['ok'])) {
                $earned += $check['weight'];
            }
        }
        return array(
            'repository' => $repo,
            'branch' => $branch,
            'product_type' => $is_wp && $is_joomla ? 'WordPress + Joomla' : ($is_wp ? 'WordPress' : ($is_joomla ? 'Joomla' : 'Не визначено')),
            'score' => $total ? (int) round(($earned / $total) * 100) : 0,
            'checks' => $checks,
            'scanned_at' => current_time('mysql'),
            'error' => ''
        );
    }

    public static function render_page() {
        if (!current_user_can('uapm_manage_projects') && !current_user_can('manage_options')) {
            wp_die('Недостатньо прав.');
        }
        $profiles = self::profiles();
        $notice = get_transient('uapm_marketplace_notice_' . get_current_user_id());
        delete_transient('uapm_marketplace_notice_' . get_current_user_id());
        echo '<div class="wrap"><h1>Маркетплейси — готовність продуктів</h1>';
        echo '<p>Перевірка GitHub-репозиторіїв і контрольний список підготовки збірок для WordPress.org, Envato CodeCanyon та TemplateMonster.</p>';
        if (is_array($notice) && !empty($notice['message'])) {
            echo '<div class="notice notice-' . esc_attr($notice['type']) . '"><p>' . esc_html($notice['message']) . '</p></div>';
        }
        echo '<div class="card" style="max-width:850px;padding:16px;margin:18px 0"><h2>Перевірити всі проєкти</h2>';
        echo '<p>Перевіряються проєкти, зареєстровані в UAPM, для яких указано GitHub-репозиторій. Максимум 200 за один запуск.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="uapm_marketplace_scan_all">';
        wp_nonce_field('uapm_marketplace_scan_all');
        echo '<button class="button button-primary">Перевірити всі зареєстровані проєкти</button></form></div>';
        echo '<div class="card" style="max-width:850px;padding:16px;margin:18px 0"><h2>Перевірити репозиторій</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="uapm_marketplace_scan">';
        wp_nonce_field('uapm_marketplace_scan');
        echo '<p><label for="uapm-market-repo">GitHub repository (owner/name)</label><br><input class="regular-text" id="uapm-market-repo" name="repository" placeholder="portallcomua/plugin-name" required></p>';
        echo '<p><button class="button button-primary">Запустити аналіз готовності</button></p></form>';
        echo '<p class="description">Використовується GitHub API. Для приватних репозиторіїв потрібен GitHub token у налаштуваннях UAPM.</p></div>';
        if (!$profiles) {
            echo '<p>Ще немає результатів перевірки. Почніть із репозиторію плагіна або компонента Joomla.</p>';
        }
        foreach ($profiles as $repo => $profile) {
            echo '<div class="card" style="max-width:1050px;padding:16px;margin:16px 0">';
            echo '<h2><a href="' . esc_url('https://github.com/' . rawurlencode($repo)) . '" target="_blank" rel="noopener">' . esc_html($repo) . '</a></h2>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0;padding:12px;background:#f6f7f7">';
            echo '<input type="hidden" name="action" value="uapm_marketplace_build">';
            wp_nonce_field('uapm_marketplace_build');
            echo '<input type="hidden" name="repository" value="' . esc_attr($repo) . '">';
            echo '<input type="hidden" name="branch" value="' . esc_attr(isset($profile['branch']) ? $profile['branch'] : 'main') . '">';
            echo '<input type="hidden" name="project_type" value="' . esc_attr(isset($profile['project_type']) ? $profile['project_type'] : (isset($profile['product_type']) ? $profile['product_type'] : '')) . '">';
            echo '<button class="button button-secondary">Створити архіви для доступних маркетплейсів</button></form>';
            if (!empty($profile['build_error'])) { echo '<div class="notice notice-error inline"><p>' . esc_html($profile['build_error']) . '</p></div>'; }
            if (!empty($profile['builds']) && is_array($profile['builds'])) {
                echo '<p><strong>Остання збірка:</strong></p><ul>';
                foreach ($profile['builds'] as $target => $artifact) {
                    if (empty($artifact['url'])) { continue; }
                    echo '<li><a href="' . esc_url($artifact['url']) . '" target="_blank" rel="noopener">' . esc_html($target . ' — ' . ($artifact['file'] ?? 'ZIP')) . '</a> (' . size_format(absint($artifact['size'] ?? 0)) . ')</li>';
                }
                echo '</ul>';
            }
            if (!empty($profile['error'])) {
                echo '<div class="notice notice-error inline"><p>' . esc_html($profile['error']) . '</p></div>';
            } else {
                echo '<p><strong>Тип:</strong> ' . esc_html($profile['product_type']) . ' &nbsp; <strong>Гілка:</strong> ' . esc_html($profile['branch']) . ' &nbsp; <strong>Готовність:</strong> ' . absint($profile['score']) . '%</p>';
                echo '<div style="height:12px;background:#dcdcde;border-radius:8px;max-width:700px;overflow:hidden"><div style="height:12px;width:' . absint($profile['score']) . '%;background:' . ($profile['score'] >= 90 ? '#00a32a' : '#dba617') . '"></div></div>';
                echo '<table class="widefat striped" style="max-width:1000px;margin-top:14px"><thead><tr><th>Перевірка</th><th style="width:130px">Статус</th></tr></thead><tbody>';
                foreach ((array) $profile['checks'] as $check) {
                    $status = !empty($check['ok']) ? '<span style="color:#008a20">Готово</span>' : (!empty($check['manual']) ? '<span style="color:#996800">Потрібна перевірка</span>' : '<span style="color:#b32d2e">Відсутнє</span>');
                    echo '<tr><td>' . esc_html($check['label']) . '</td><td>' . $status . '</td></tr>';
                }
                echo '</tbody></table>';
                echo '<p class="description">Оновлено: ' . esc_html($profile['scanned_at']) . '. Це попередній статичний аналіз структури репозиторію, не сертифікація маркетплейсу.</p>';
            }
            echo '</div>';
        }
        echo '</div>';
    }
}

UAPM_Marketplace_Ready::init();
