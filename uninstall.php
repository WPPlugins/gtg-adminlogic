<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
if (!defined('ABSPATH') || WP_UNINSTALL_PLUGIN !== plugin_basename(__DIR__ . '/wpblackbox.php') || is_multisite()
    || array_intersect(['wpblackbox/wpblackbox.php', 'gtg-blackbox/wpblackbox.php', 'gtg-blackbox-lite/wpblackbox.php', 'gtg-adminlogic-pro/wpblackbox.php'], (array) get_option('active_plugins', []))) return;

// Keep the maintenance journal available for a later restore.
if (get_option('wpbb_uninstall_erase_diagnostics') === 'yes') delete_option('wpbb_history');
foreach (['wpbb_uninstall_erase_diagnostics', 'wpbb_cloud_connection', 'wpbb_ai_state',
    'wpbb_native_verifier_key', 'wpbb_native_probe_key', 'wpbb_lifecycle_activity', 'wpbb_scan_change_journal'] as $wpbb_option) {
    delete_option($wpbb_option);
}
delete_transient('wpbb_native_verifier_last_seen');
