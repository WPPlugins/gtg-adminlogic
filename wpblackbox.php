<?php
/**
 * Plugin Name: GTG AdminLogic Lite
 * Description: Analyze website health, performance, plugin relationships, database health and available PHP errors.
 * Version: 1.0.6
 * Author: Gorrie Technology Group, Inc.
 * Plugin URI: https://gorrie.us/adminlogic/
 * Text Domain: gtg-adminlogic
 * Requires at least: 7.0
 * Requires PHP: 7.4
 * License: GPL-3.0
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 */
if (!defined('ABSPATH')) exit;

$wpbb_previous_entries = ['wpblackbox/wpblackbox.php', 'gtg-blackbox/wpblackbox.php', 'gtg-blackbox-lite/wpblackbox.php', 'gtg-adminlogic-pro/wpblackbox.php'];
if (defined('WPBB_VERSION')
    || array_intersect($wpbb_previous_entries, (array) get_option('active_plugins', []))
    || (is_multisite() && array_intersect($wpbb_previous_entries, array_keys((array) get_site_option('active_sitewide_plugins', []))))) {
    unset($wpbb_previous_entries);
    register_activation_hook(__FILE__, static function () {
        wp_die(esc_html__('Deactivate the other AdminLogic or earlier BlackBox edition in Plugins before activating this edition.', 'gtg-adminlogic'),
            esc_html__('GTG AdminLogic Lite', 'gtg-adminlogic'), ['response' => 409, 'back_link' => true]);
    });
    add_action('admin_notices', static function () {
        $screen = get_current_screen();
        if ($screen && $screen->id === 'plugins' && current_user_can('activate_plugins')) {
            echo '<div class="notice notice-warning is-dismissible"><p>' .
                esc_html__('Deactivate the other AdminLogic or earlier BlackBox edition in Plugins before using this edition. Your saved data stays on this website.', 'gtg-adminlogic') .
                '</p></div>';
        }
    });
    return;
}

unset($wpbb_previous_entries);

define('WPBB_VERSION', '1.0.6');
define('WPBB_BUILD', 'lite-1.0.6-directory.6');
define('WPBB_DIRECTORY_EDITION', true);
require_once __DIR__ . '/plugin-runtime.php';
