<?php
/**
 * Plugin Name: UA Project Manager PRO
 * Plugin URI: https://uaserver.pp.ua/
 * Update URI: https://github.com/portallcomua/ua-project-manager
 * Description: Розширене керування проєктами, задачами, оплатами, SEO та рекламними матеріалами.
 * Version: 1.0.0
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * Text Domain: ua-project-pro
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */
if (!defined('ABSPATH')) { exit; }

define('UAPPRO_VERSION', '1.0.0');
define('UAPP_FILE', __FILE__);
define('UAPP_DIR', plugin_dir_path(__FILE__));
define('UAPP_URL', plugin_dir_url(__FILE__));
define('UAPP_BASENAME', plugin_basename(__FILE__));
define('UAPP_REPOSITORY', 'portallcomua/ua-project-manager');
define('UAPP_RELEASE_PREFIX', 'pro-');

require_once UAPP_DIR . 'includes/class-uapp-core.php';

register_activation_hook(__FILE__, array('UAPP_Core', 'activate'));
add_action('plugins_loaded', array('UAPP_Core', 'init'), 30);
