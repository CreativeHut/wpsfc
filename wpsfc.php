<?php
/**
 * Plugin Name: WP Screaming Frog Spider Cleaner
 * Description: Batch SEO hygiene tasks for WordPress sites using curated Screaming Frog CSVs via WP-CLI. Intuitive admin interface to generate cli commands and view logs.
 * Version: 1.0.0
 * Author: Creative Hut
 * Author URI: https://creativehut.com.br
 * Text Domain: wpsfc
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) exit;

define('WPSFC_VERSION', '1.0.0');
define('WPSFC_PATH', plugin_dir_path(__FILE__));
define('WPSFC_SLUG', 'wpsfc');

require_once WPSFC_PATH . 'includes/class-wpsfc-utils.php';
require_once WPSFC_PATH . 'includes/class-wpsfc-runner.php';
require_once WPSFC_PATH . 'includes/class-wpsfc-csv.php';
require_once WPSFC_PATH . 'includes/class-wpsfc-admin.php';

require_once WPSFC_PATH . 'tasks/class-task-status-code.php';
require_once WPSFC_PATH . 'tasks/class-task-multi-h1.php';
require_once WPSFC_PATH . 'tasks/class-task-missing-alt.php';
require_once WPSFC_PATH . 'tasks/class-task-missing-sizes.php';

add_action('admin_menu', ['WPSFC_Admin', 'register_menu']);

add_action('init', function () {
    load_plugin_textdomain('wpsfc', false, dirname(plugin_basename(__FILE__)) . '/lang');
});

if (defined('WP_CLI') && WP_CLI) {
    require_once WPSFC_PATH . 'includes/class-wpsfc-cli.php';
    WPSFC_CLI::register();
}
