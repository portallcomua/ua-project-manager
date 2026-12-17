<?php
/**
 * Plugin Name: UA Project Manager
 * Plugin URI: https://uaserver.pp.ua/
 * Update URI: https://github.com/portallcomua/ua-project-manager
 * Description: Central management system for UA projects, plugins, releases, licenses, payments and integrations.
 * Version: 1.5.10
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * Text Domain: ua-project-manager
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('UAPM_VERSION')) {
    define('UAPM_VERSION', '1.5.10'); // Fix global Cloud Agent class references in the namespaced Telegram handler.
}

if (!defined('UAPM_DB_VERSION')) {
    define('UAPM_DB_VERSION', '1.6.5');
}

if (!defined('UAPM_FILE')) {
    define('UAPM_FILE', __FILE__);
}

if (!defined('UAPM_PATH')) {
    define('UAPM_PATH', plugin_dir_path(__FILE__));
}

if (!defined('UAPM_URL')) {
    define('UAPM_URL', plugin_dir_url(__FILE__));
}

if (!defined('UAPM_BASENAME')) {
    define('UAPM_BASENAME', plugin_basename(__FILE__));
}

final class UAPM_Plugin {

    private static $instance = null;
    private $loaded = array();
    private $errors = array();
    private $initialized = false;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        add_action('plugins_loaded', array($this, 'load_plugin'), 20);
    }

    public function load_plugin() {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;

        $this->load_modules();
        $this->initialize_modules();

        if (class_exists('UAPM_Installer')) {
            $installed_version = get_option('uapm_db_version', '');

            if (version_compare($installed_version, UAPM_DB_VERSION, '<')) {
                UAPM_Installer::activate();
                // Promo Publisher can be preloaded by a standalone copy.