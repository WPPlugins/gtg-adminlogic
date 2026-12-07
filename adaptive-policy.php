<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/adaptive-request.php';

const WPBB_ADAPTIVE_RULE_LIMIT = 12;

function wpbb_adaptive_policy_set($value) {
    if (!is_array($value) || ($value['schema'] ?? null) !== 2 || !is_bool($value['enabled'] ?? null)
        || !is_int($value['revision'] ?? null) || $value['revision'] < 1
        || !is_array($value['rules'] ?? null) || count($value['rules']) > WPBB_ADAPTIVE_RULE_LIMIT) return null;
    foreach ($value['rules'] as $path => $record) {
        if (!is_string($path) || !is_array($record) || wpbb_lab_policy_state($record, null) === 'invalid'
            || ($record['plan']['path'] ?? null) !== $path || !is_string($record['route_class'] ?? null)
            || !is_array($record['evidence'] ?? null) || !is_array($record['target_entries'] ?? null)) return null;
    }
    return $value;
}

function wpbb_adaptive_policy_replace_rule($previous, $next) {
    // Retry unrelated updates without reviving a disabled or superseded revision.
    for ($attempt = 0; $attempt < 4; $attempt++) {
        wp_cache_delete(WPBB_LAB_POLICY_OPTION, 'options');
        $stored = get_option(WPBB_LAB_POLICY_OPTION, null);
        $set = wpbb_adaptive_policy_set($stored);
        $path = $previous['plan']['path'];
        if (!$set || (!$set['enabled'] && $next !== null) || ($set['rules'][$path] ?? null) !== $previous) return false;
        if ($next === null) unset($set['rules'][$path]);
        else $set['rules'][$path] = $next;
        $set['revision']++;
        if (wpbb_lab_policy_replace($stored, $set)) return true;
    }
    return false;
}

function wpbb_adaptive_policy_can_stage($stored, $path) {
    $set = wpbb_adaptive_policy_set($stored);
    if (!$set) return $stored === null || in_array(wpbb_lab_policy_state($stored, WPBB_VERSION), ['expired', 'stale'], true);
    return $set['enabled']
        && (count($set['rules']) < WPBB_ADAPTIVE_RULE_LIMIT || isset($set['rules'][$path]))
        && !in_array(wpbb_lab_policy_state($set['rules'][$path] ?? null, WPBB_VERSION), ['pending', 'active'], true);
}

function wpbb_adaptive_policy_stage($record) {
    $stored = get_option(WPBB_LAB_POLICY_OPTION, null);
    $path = $record['plan']['path'];
    if (!wpbb_adaptive_policy_can_stage($stored, $path)) return false;
    $set = wpbb_adaptive_policy_set($stored) ?? ['schema' => 2, 'revision' => 0, 'enabled' => true, 'rules' => []];
    $set['rules'][$path] = $record;
    $set['revision']++;
    return $stored === null ? wpbb_lab_policy_insert($set) : wpbb_lab_policy_replace($stored, $set);
}

function wpbb_adaptive_policy_toggle($stored, $enabled) {
    $set = wpbb_adaptive_policy_set($stored);
    if (!$set) {
        if ($stored !== null && ($stored['schema'] ?? null) !== 1) return false;
        $set = ['schema' => 2, 'revision' => 0, 'enabled' => !$enabled, 'rules' => []];
    }
    if ($set['enabled'] === $enabled) return false;
    $set['enabled'] = $enabled;
    $set['revision']++;
    foreach ($set['rules'] as &$record) $record['suspended'] = true;
    unset($record);
    return $stored === null ? wpbb_lab_policy_insert($set) : wpbb_lab_policy_replace($stored, $set);
}


function wpbb_adaptive_target_entries($plan) {
    $remaining = 2 * 1024 * 1024;
    $entries = [];
    $root = realpath(WP_PLUGIN_DIR);
    if ($root === false) return null;
    $root = trailingslashit(wp_normalize_path($root));
    foreach ($plan['plugins'] as $plugin) {
        $path = $root . $plugin;
        $resolved = realpath($path);
        if ($resolved === false || strpos(wp_normalize_path($resolved), $root) !== 0) return null;
        $digest = wpbb_lab_entry_digest($path, $remaining);
        if (!is_string($digest)) return null;
        $entries[$plugin] = $digest;
    }
    return $entries;
}
