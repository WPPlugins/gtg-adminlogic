<?php
if (!defined('ABSPATH')) exit;

/**
 * Fingerprint the early entry files that can change a prepared experiment.
 * Null means the runtime could not be verified within the inspection budget.
 */
function wpbb_lab_early_runtime() {
    $files = [
        'database' => WP_CONTENT_DIR . '/db.php',
        'object_cache' => WP_CONTENT_DIR . '/object-cache.php',
    ];
    if (wpbb_lab_page_cache_configured()) {
        $files['page_cache'] = WP_CONTENT_DIR . '/advanced-cache.php';
    }
    $mu_plugins = wp_get_mu_plugins();
    if (count($mu_plugins) > 32) return null;
    foreach ($mu_plugins as $file) {
        $files['mu/' . basename($file)] = $file;
    }
    $remaining = 2 * 1024 * 1024;
    $digests = [];
    foreach ($files as $component => $path) {
        $digest = wpbb_lab_entry_digest($path, $remaining);
        if ($digest === null || ($digest === false && !in_array($component, ['database', 'object_cache'], true))) {
            return null;
        }
        $digests[$component] = $digest;
    }
    if (wp_using_ext_object_cache() && $digests['object_cache'] === false) return null;
    return $digests;
}

/** Read a bounded local PHP entry file and reject changes during inspection. */
function wpbb_lab_entry_digest($path, &$remaining) {
    clearstatcache(true, $path);
    $identity = @lstat($path);
    if ($identity === false) return false;
    if (($identity['mode'] & 0170000) !== 0100000 || $identity['size'] > $remaining) return null;

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Inspect a local file through one bounded stream.
    $stream = @fopen($path, 'rb');
    if (!$stream) return null;
    $fields = array_flip(['dev', 'ino', 'mode', 'size', 'mtime', 'ctime']);
    $expected = array_intersect_key($identity, $fields);
    try {
        $opened = fstat($stream);
        if (!$opened || $expected !== array_intersect_key($opened, $fields)) return null;
        $hash = hash_init('sha256');
        $bytes = @hash_update_stream($hash, $stream, $identity['size'] + 1);
        clearstatcache(true, $path);
        $current = @lstat($path);
        if ($bytes !== $identity['size'] || !$current || $expected !== array_intersect_key($current, $fields)) {
            return null;
        }
        $remaining -= $bytes;
        return hash_final($hash);
    } finally {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the bounded stream on every exit.
        fclose($stream);
    }
}

/** Reconstruct a prior BlackBox context for read-only historical evidence when requested. */
function wpbb_lab_context($version = null, $historical_blackbox = false, &$sections = null, $native_catalog = null) {
    $version = $version ?? WPBB_VERSION;
    $early_runtime = [];
    if (defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB === true) {
        $early_runtime = wpbb_lab_early_runtime();
        if ($early_runtime === null) return null;
    }
    $plugins = [];
    foreach (get_option('active_plugins', []) as $plugin) {
        $header = get_file_data(WP_PLUGIN_DIR . '/' . $plugin, ['version' => 'Version']);
        $plugins[$plugin] = $historical_blackbox && $version && $plugin === plugin_basename(__DIR__ . '/wpblackbox.php')
            ? $version : $header['version'];
    }
    $theme = wp_get_theme();
    $parts = [
        wpbb_lab_fingerprint(), $version, PHP_VERSION, get_bloginfo('version'),
        $theme->get_stylesheet(), $theme->get('Version'), $plugins, (bool) wp_using_ext_object_cache(),
        wpbb_lab_page_cache_configured(), $early_runtime,
    ];
    if (!is_multisite() && version_compare($version, '0.8.0-rc.7.dev.1', '>=')) {
        $change = get_option('wpbb_adaptive_generation', '');
        $generation = is_array($change) ? ($change['id'] ?? '') : $change;
        $parent = $theme->parent();
        $parent_identity = $parent ? [$parent->get_stylesheet(), $parent->get('Version')] : [];
        $parts[] = $generation;
        $parts[] = $parent_identity;
        $integrations = null;
        if (!(defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB === true)
            && version_compare($version, '0.8.0-rc.7.dev.16', '>=')) {
            require_once __DIR__ . '/native-correction.php';
            $integrations = wpbb_native_corrections_supported() ? ($native_catalog ?? wpbb_native_callback_catalog()) : [];
            foreach ($integrations as &$entry) unset($entry['label']);
            unset($entry);
            ksort($integrations);
            $parts[] = $integrations;
        }
        if (func_num_args() >= 3) {
            $groups = [
                'site' => $parts[0], 'wordpress' => array_slice($parts, 1, 3),
                'theme' => [$parts[4], $parts[5], $parent_identity], 'plugins' => $plugins,
                'runtime' => array_slice($parts, 7, 3), 'site_changes' => $generation,
            ];
            if ($integrations !== null) $groups['correction_integrations'] = $integrations;
            $sections = array_map(static function ($group) { return hash('sha256', serialize($group)); }, $groups);
        }
    } elseif (version_compare($version, '0.8.0-beta.4', '>=') && !empty($early_runtime)) {
        $parts[] = get_option('wpbb_adaptive_generation', '');
    }
    $context = wp_json_encode($parts);
    return is_string($context) ? hash('sha256', $context) : null;
}

function wpbb_intelligence_result() {
    if (!wpbb_lab_allowed()) return [];
    $context = wpbb_lab_context();
    $result = get_option('wpbb_lab_intelligence', []);
    if (!$context || ($result['context'] ?? null) !== $context) $result = [];
    if (!defined('WPBB_SCOPED_BROWSER_WORKER') || WPBB_SCOPED_BROWSER_WORKER !== true) return $result;
    foreach (wpbb_scoped_browser_jobs() as $proof) {
        $row = wpbb_combined_browser_recommendation($proof);
        if (!$row) continue;
        $published = wpbb_investigation_receipt_stamp($result['utc'] ?? null);
        if ($published < time() - DAY_IN_SECONDS) $result = [];
        $result['context'] = $context;
        $result['utc'] = $result['utc'] ?? $row['browser']['utc'];
        $result['candidates'][] = $row;
        break;
    }
    return $result;
}

function wpbb_intelligence_panel($names = []) {
    if (!wpbb_lab_allowed()) return;
    $result = wpbb_intelligence_result();
    echo '<section id="wpbb-intelligence"><h3>Lab recommendations</h3>';
    $rows = $result['candidates'] ?? [];
    if (!$rows) {
        echo '<p>No current browser-verified recommendations. Dashboard trials that pass server checks appear under Investigations until separate storefront verification is complete.</p></section>';
        return;
    }
    echo '<p>Local lab evidence collected ';
    wpbb_evidence_time($result['utc']);
    echo '.</p>';
    foreach ($result['database_candidates'] ?? [] as $finding) {
        echo '<details data-status="review"><summary>' . esc_html('Database review · ' . $finding['kind'])
            . '</summary><p>' . esc_html($finding['risk']) . '</p><p>' . esc_html($finding['proposed_test']) . '</p></details>';
    }
    foreach ($rows as $row) {
        $status = $row['status'];
        $target = wpbb_component_label($names, $row['target']);
        echo '<details data-status="' . esc_attr($status) . '"><summary>'
            . esc_html(($status === 'recommended' ? 'Verified' : ucfirst($status)) . ' · ' . wpbb_page_name($row['page']) . ' · ' . $target)
            . '</summary><p>' . esc_html($row['reason']) . '</p>';
        if ($status === 'recommended') {
            echo '<p class="wpbb-verified-gain">' . esc_html($row['gain']) . '</p>'
                . '<p>Signed requests, storefront browser checks and baseline recovery passed. You can disable an applied lab policy at any time.</p>';
            if (isset($row['metrics'])) {
                $rows = [];
                foreach (['ms' => 'HTTP median (ms)', 'request_php_ms' => 'PHP median (ms)', 'peak_memory_bytes' => 'Peak allocated memory', 'db_queries' => 'Database queries'] as $key => $label) {
                    $a = $row['metrics']['baseline'][$key] ?? null;
                    $b = $row['metrics']['exclude'][$key] ?? null;
                    $rows[] = [$label, $key === 'peak_memory_bytes' && $a !== null ? size_format($a) : $a,
                        $key === 'peak_memory_bytes' && $b !== null ? size_format($b) : $b];
                }
                wpbb_rows(['Measurement', 'Baseline', 'Trial'], $rows);
            }
            echo '<details><summary>Advanced details · exact correction</summary><pre>'
                . esc_html(wp_json_encode($row['plan'], JSON_PRETTY_PRINT)) . '</pre></details>';
            wpbb_lab_policy_candidate_form($row, $result);
        }
        echo '</details>';
    }
    echo '</section>';
}
