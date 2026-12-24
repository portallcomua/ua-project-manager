<?php
/**
 * Project type registry for UA Project Manager.
 *
 * @package UA_Project_Manager
 */
if (!defined('ABSPATH')) { exit; }

final class UAPM_Project_Types {
    const OPTION = 'uapm_project_types';

    public static function defaults() {
        return array(
            'wordpress' => array('label' => 'WordPress-плагін / тема', 'active' => 1),
            'android'   => array('label' => 'Android-застосунок', 'active' => 1),
            'windows'   => array('label' => 'Програма для Windows', 'active' => 1),
            'web'       => array('label' => 'Вебсайт / вебсервіс', 'active' => 1),
            'other'     => array('label' => 'Інший тип', 'active' => 1),
        );
    }

    public static function get_types($include_inactive = true) {
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) { $saved = array(); }
        $types = self::defaults();
        foreach ($saved as $key => $item) {
            $key = sanitize_key($key);
            if (!$key || !is_array($item) || empty($item['label'])) { continue; }
            $types[$key] = array(
                'label' => sanitize_text_field($item['label']),
                'active' => isset($item['active']) ? (int) !empty($item['active']) : 1,
            );
        }
        if (!$include_inactive) {
            foreach ($types as $key => $item) {
                if (empty($item['active'])) { unset($types[$key]); }
            }
        }
        $out = array();
        foreach ($types as $key => $item) { $out[$key] = $item['label']; }
        return $out;
    }

    public static function register_type($label) {
        $label = sanitize_text_field((string) $label);
        $label = function_exists('mb_substr') ? mb_substr(trim($label), 0, 50) : substr(trim($label), 0, 50);
        if ($label === '') { return ''; }
        $types = self::get_types();
        foreach ($types as $key => $existing) {
            if (strcasecmp($existing, $label) === 0) { return $key; }
        }
        $key = sanitize_title($label);
        if ($key === '') { $key = sanitize_key(remove_accents($label)); }
        if ($key === '') { $key = 'custom-' . substr(md5($label), 0, 8); }
        $base = $key;
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) { $saved = array(); }
        $n = 2;
        while (isset($types[$key]) && strcasecmp($types[$key], $label) !== 0) {
            $key = $base . '-' . $n++;
        }
        $saved[$key] = array('label' => $label, 'active' => 1);
        update_option(self::OPTION, $saved, false);
        return $key;
    }

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'register_menu'), 35);
        add_action('admin_post_uapm_add_project_type', array(__CLASS__, 'handle_add'));
    }

    public static function register_menu() {
        $cap = current_user_can('uapm_manage_settings') ? 'uapm_manage_settings' : 'manage_options';
        add_submenu_page('uapm', 'Типи проєктів', 'Типи проєктів', $cap, 'uapm-project-types', array(__CLASS__, 'render_page'));
    }

    public static function handle_add() {
        if (!current_user_can('uapm_manage_settings') && !current_user_can('manage_options')) { wp_die('Недостатньо прав.'); }
        check_admin_referer('uapm_add_project_type');
        $label = isset($_POST['type_label']) ? sanitize_text_field(wp_unslash($_POST['type_label'])) : '';
        if ($label === '') {
            set_transient('uapm_project_type_notice', 'Вкажіть назву нового типу.', 60);
        } else {
            self::register_type($label);
            set_transient('uapm_project_type_notice', 'Тип проєкту додано до загального переліку.', 60);
        }
        wp_safe_redirect(admin_url('admin.php?page=uapm-project-types'));
        exit;
    }

    public static function render_page() {
        if (!current_user_can('uapm_manage_settings') && !current_user_can('manage_options')) { wp_die('Недостатньо прав.'); }
        $types = self::get_types();
        $notice = get_transient('uapm_project_type_notice');
        delete_transient('uapm_project_type_notice');
        echo '<div class="wrap"><h1>Типи проєктів</h1>';
        if ($notice) { echo '<div class="notice notice-success"><p>' . esc_html($notice) . '</p></div>'; }
        echo '<p>Створюйте власні типи один раз — вони автоматично з’являтимуться у формах усіх проєктів.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:620px">';
        echo '<input type="hidden" name="action" value="uapm_add_project_type">';
        wp_nonce_field('uapm_add_project_type');
        echo '<p><label for="uapm-project-type-label"><strong>Новий тип</strong></label><br>';
        echo '<input class="regular-text" id="uapm-project-type-label" name="type_label" maxlength="50" placeholder="Joomla-компонент" required></p>';
        echo '<p><button class="button button-primary">Додати тип</button></p></form>';
        echo '<h2>Загальний перелік</h2><table class="widefat striped" style="max-width:800px"><thead><tr><th>Назва</th><th>Системний ключ</th></tr></thead><tbody>';
        foreach ($types as $key => $label) {
            echo '<tr><td>' . esc_html($label) . '</td><td><code>' . esc_html($key) . '</code></td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
UAPM_Project_Types::init();
