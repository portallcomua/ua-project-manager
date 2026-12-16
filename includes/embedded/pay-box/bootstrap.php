<?php
namespace UAPM\PayBox;

if (!defined('ABSPATH')) {
    exit;
}

define(__NAMESPACE__ . '\\UPB_VERSION', '1.3.15');
define(__NAMESPACE__ . '\\UPB_GITHUB', 'portallcomua/UA-Pay-Box');
define(__NAMESPACE__ . '\\UPB_FILE', \UAPM_FILE);
define(__NAMESPACE__ . '\\UPB_DIR', __DIR__ . '/');
define(__NAMESPACE__ . '\\UPB_URL', \UAPM_URL . 'includes/embedded/pay-box/');

$files = array(
    'class-upb-util.php',
    'class-upb-settings.php',
    'class-upb-installer.php',
    'class-upb-services.php',
    'class-upb-premium.php',
    'class-upb-snippet.php',
    'class-upb-frontend.php',
    'class-upb-rest.php',
    'class-upb-freemius.php',
    'class-upb-sms.php',
    'class-upb-push.php',
    'sms-functions.php',
    'class-upb-devices.php',
    'functions.php',
    'compat.php',
    'class-upb-admin.php',
);

foreach ($files as $file) {
    require_once __DIR__ . '/' . $file;
}

function sync_project_to_paybox($project_id, $project_data = array()) {
    if (!class_exists('UAPM_Projects')) {
        return 0;
    }

    $project = \UAPM_Projects::get(absint($project_id));
    if (!$project) {
        return 0;
    }

    $slug = sanitize_title(!empty($project->project_key) ? $project->project_key : $project->slug);
    if ($slug === '') {
        return 0;
    }

    $map = get_option('uapm_paybox_project_map', array());
    $map = is_array($map) ? $map : array();

    $service = null;
    $service_id = isset($map[$project_id]) ? absint($map[$project_id]) : 0;
    $all_services = UPB_Services::all();
    if ($service_id) {
        $service = UPB_Services::get($service_id);
        if ($service && (($service['service_type'] ?? 'license') !== 'license')) {
            $service = null;
            $service_id = 0;
        }
    }
    if (!$service) {
        $service = UPB_Services::by_slug($slug);
    }
    if (!$service && !empty($project->slug) && $project->slug !== $slug) {
        $service = UPB_Services::by_slug($project->slug);
    }
    if (!$service) {
        $service = UPB_Services::by_name($project->name);
    }

    if ($service && !empty($service['id'])) {
        $service_id = (int) $service['id'];
        // Keep the Pay Box record aligned with the main project while preserving its Freemius credentials and price.
        $service_data = wp_parse_args($service, UPB_Services::defaults());
        $service_data['name'] = sanitize_text_field($project->name);
        $slug_conflict = false;
        foreach ((array) $all_services as $other_id => $other_service) {
            if ((int) $other_id === $service_id || (($other_service['service_type'] ?? 'license') !== 'license')) continue;
            if (sanitize_title((string) ($other_service['slug'] ?? '')) === $slug) { $slug_conflict = true; break; }
        }
        if (!$slug_conflict) {
            $service_data['slug'] = $slug;
        } else {
            update_option('uapm_paybox_project_sync_warning_' . (int) $project_id, 'Аліас Pay Box зайнятий іншим продуктом; автоматичне перейменування зупинено для захисту чужого продукту.', false);
        }
        $service_data['description'] = sanitize_textarea_field((string) $project->description);
        if (!$slug_conflict) {
            delete_option('uapm_paybox_project_sync_warning_' . (int) $project_id);
        }
        if ($project->status === 'archived') { $service_data['enabled'] = 0; }
        UPB_Services::save($service_id, $service_data);
    } else {
        // Reuse an existing service by its old slug or unique name, then align its slug to the canonical project slug.
        if (!$service) {
            if (!empty($project->slug) && $project->slug !== $slug) {
                $service = UPB_Services::by_slug($project->slug);
            }
            if (!$service) {
                $service = UPB_Services::by_name($project->name);
            }
        }
        if ($service && !empty($service['id'])) {
            $service_id = (int) $service['id'];
            $conflict = false;
            foreach ((array) $all_services as $other_id => $other_service) {
                if ((int) $other_id !== $service_id && (($other_service['service_type'] ?? 'license') === 'license') && sanitize_title((string) ($other_service['slug'] ?? '')) === $slug) { $conflict = true; break; }
            }
            if (!$conflict) {
                $service_data = wp_parse_args($service, UPB_Services::defaults());
                $service_data['slug'] = $slug;
                $service_data['name'] = sanitize_text_field($project->name);
                $service_data['description'] = sanitize_textarea_field((string) $project->description);
                UPB_Services::save($service_id, $service_data);
            } else {
                update_option('uapm_paybox_project_sync_warning_' . (int) $project_id, 'Аліас Pay Box зайнятий іншим продуктом; автоматичне перейменування зупинено для захисту чужого продукту.', false);
            }
        } else {
        // Create one service for a genuinely new project name; repeated names reuse the same record.
        $service_id = UPB_Services::register($slug, $project->name, array(
            'description' => (string) $project->description,
            'enabled' => 0,
        ));
        }
    }

    if (!$service_id) {
        return 0;
    }

    if ($service_id) {
        $map[(int) $project_id] = (int) $service_id;
        update_option('uapm_paybox_project_map', $map, false);
        do_action('uapm_paybox_service_synced', (int) $project_id, (int) $service_id);
    }

    return (int) $service_id;
}

function sync_existing_projects_to_paybox() {
    if (!current_user_can('manage_options') || get_option('uapm_paybox_projects_synced_v5')) {
        return;
    }
    if (!class_exists('UAPM_Projects')) {
        return;
    }

    global $wpdb;
    $offset = 0;
    do {
        $projects = \UAPM_Projects::get_all(array('limit' => 200, 'offset' => $offset));
        foreach ((array) $projects as $project) {
            $project_id = absint($project->id ?? 0);
            if (!$project_id) { continue; }
            $canonical_slug = sanitize_title((string) ($project->slug ?? ''));
            $project_updates = array();
            if ($canonical_slug !== '' && (string) ($project->project_key ?? '') !== $canonical_slug) {
                $project_updates['project_key'] = $canonical_slug;
            }
            $product_page_url = (string) \UAPM_Projects::get_meta($project_id, 'product_page_url', '');
            $main_website_url = (string) ($project->website_url ?? '');
            $same_page_url = $product_page_url !== '' && $main_website_url !== ''
                && untrailingslashit($product_page_url) === untrailingslashit($main_website_url);
            if (!$same_page_url && $product_page_url !== '' && $main_website_url !== '' && function_exists('url_to_postid')) {
                $product_page_id = url_to_postid($product_page_url);
                $website_page_id = url_to_postid($main_website_url);
                $same_page_url = $product_page_id > 0 && $product_page_id === $website_page_id;
            }
            // Old versions mirrored product_page_url into website_url; remove only confirmed duplicates.
            if ($same_page_url) {
                $project_updates['website_url'] = '';
            }
            if ($project_updates) {
                $project_updates['updated_at'] = current_time('mysql');
                $wpdb->update($wpdb->prefix . 'uapm_projects', $project_updates, array('id' => $project_id));
            }
            sync_project_to_paybox($project_id, (array) $project);
            // Queue the product-page/menu refresh so existing projects adopt the canonical system slug.
            if (class_exists('\\UAPM_Project_Automation') && is_callable(array('\\UAPM_Project_Automation', 'schedule_project_sync'))) {
                \\UAPM_Project_Automation::schedule_project_sync($project_id);
            }
        }
        $count = count((array) $projects);
        $offset += $count;
    } while ($count === 200);

    update_option('uapm_paybox_projects_synced_v5', 1, false);
}

add_action('uapm_project_created', __NAMESPACE__ . '\\sync_project_to_paybox', 10, 2);
add_action('uapm_project_updated', __NAMESPACE__ . '\\sync_project_to_paybox', 10, 2);
add_action('uapm_project_archived', function ($project_id) {
    sync_project_to_paybox($project_id);
}, 10, 1);
function deactivate_standalone_paybox() {
    if (!current_user_can('activate_plugins')) {
        return;
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $active = (array) get_option('active_plugins', array());
    $current = defined('UAPM_BASENAME') ? \UAPM_BASENAME : 'ua-project-manager/ua-project-manager.php';
    $hit = array();
    foreach (get_plugins() as $file => $data) {
        if ($file === $current || !in_array($file, $active, true)) {
            continue;
        }
        $name = strtolower(wp_strip_all_tags($data['Name'] ?? ''));
        $path = strtolower($file);
        if (0 === strpos($path, 'ua-pay-box/') || 0 === strpos($name, 'ua pay box') || 0 === strpos($name, 'universal pay box')) {
            deactivate_plugins($file, true);
            $hit[] = $file;
        }
    }
    if ($hit) {
        set_transient('uapm_deactivated_paybox_notice', implode(', ', $hit), 60);
    }
}

add_action('admin_init', __NAMESPACE__ . '\\deactivate_standalone_paybox', 5);
add_action('admin_notices', function () {
    $hit = get_transient('uapm_deactivated_paybox_notice');
    if ($hit && current_user_can('activate_plugins')) {
        delete_transient('uapm_deactivated_paybox_notice');
        echo '<div class="notice notice-success is-dismissible"><p><strong>UA Project Manager (Pay Box):</strong> Автономний плагін ' . esc_html($hit) . ' автоматично вимкнено без втрати даних (послуги та ліцензії збережено). Видаліть стару папку лише через FTP або файловий менеджер хостингу (не натискайте «Видалити» у WordPress).</p></div>';
    }
});

add_action('admin_init', __NAMESPACE__ . '\\sync_existing_projects_to_paybox', 30);

add_action('plugins_loaded', function () {
    UPB_Installer::maybe_upgrade();
    UPB_Frontend::init();
    UPB_Rest::init();
    UPB_Freemius::init();
    UPB_SMS::init();
    UPB_Push::init();
    UPB_Devices::init();

    if (is_admin()) {
        UPB_Admin::init();
    }
}, 21);
