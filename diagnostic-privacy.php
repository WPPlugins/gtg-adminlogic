<?php
if (!defined('ABSPATH')) exit;

/** Count fixed error categories without retaining the originating message. */
function wpbb_error_categories($lines) {
    $patterns = [
        'parse_error' => '/parse error/i',
        'memory_limit' => '/allowed memory/i',
        'execution_limit' => '/maximum execution/i',
        'uncaught_exception' => '/uncaught/i',
        'fatal_error' => '/fatal error/i',
    ];
    $counts = array_fill_keys(array_keys($patterns), 0);
    foreach ($lines as $line) {
        if (!is_string($line)) continue;
        foreach ($patterns as $category => $pattern) {
            if (!preg_match($pattern, $line)) continue;
            $counts[$category]++;
            break;
        }
    }
    return $counts;
}

/** Classify bounded PHP log lines without storing messages or their hashes. */
function wpbb_php_log_activity($lines, $now) {
    $counts = array_fill_keys(['fatal', 'warning', 'notice', 'deprecation'], 0);
    $activity = ['last_24_hours' => $counts, 'older' => $counts, 'undated' => $counts, 'repeated_entries' => 0];
    $seen = [];
    foreach ($lines as $line) {
        if (!preg_match('/^(?:\[([^\]]{1,56})\] )?PHP (Fatal error|Parse error|Warning|Notice|Deprecated): (.+)$/iD', $line, $entry)) continue;
        $type = ['warning' => 'warning', 'notice' => 'notice', 'deprecated' => 'deprecation'][strtolower($entry[2])] ?? 'fatal';
        $bucket = 'undated';
        if (preg_match('/^\d{2}-[a-z]{3}-\d{4} \d{2}:\d{2}:\d{2} (?:UTC|[+-]\d{2}:?\d{2})$/iD', $entry[1])) {
            $stamp = strtotime($entry[1]);
            if ($stamp !== false && $stamp <= $now + 60) $bucket = $stamp >= $now - 86400 ? 'last_24_hours' : 'older';
        }
        $activity[$bucket][$type]++;
        $signature = hash('sha256', $type . ':' . $entry[3]);
        if (isset($seen[$signature])) $activity['repeated_entries']++;
        $seen[$signature] = true;
    }
    return $activity;
}

function wpbb_site_error_logs() {
    $roots = array_filter([realpath(ABSPATH), realpath(WP_CONTENT_DIR)]);
    $configured = defined('WPBB_SITE_PHP_LOG') && is_string(WPBB_SITE_PHP_LOG) && path_is_absolute(wp_normalize_path(WPBB_SITE_PHP_LOG))
        ? WPBB_SITE_PHP_LOG : null;
    $sources = ['WordPress debug log' => WP_CONTENT_DIR . '/debug.log', 'Site PHP error log' => ini_get('error_log'),
        'Host-configured site log' => $configured];
    $seen = [];
    $logs = [];
    foreach ($sources as $name => $path) {
        if (!is_string($path) || !path_is_absolute(wp_normalize_path($path))) continue;
        clearstatcache(true, $path);
        $resolved = realpath($path);
        if ($resolved === false || isset($seen[$resolved])) continue;
        $in_site = false;
        foreach ($roots as $root) {
            if (strpos(wp_normalize_path($resolved), trailingslashit(wp_normalize_path($root))) === 0) $in_site = true;
        }
        // An operator can name an exact private log outside the document root.
        if (!$in_site && ($name !== 'Host-configured site log' || ($configured === null || wp_normalize_path($resolved) !== wp_normalize_path($configured)))) continue;
        $identity = @stat($resolved);
        if (!$identity || ($identity['mode'] & 0170000) !== 0100000) continue;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read a bounded tail of a local file. WP_Filesystem reads the whole file.
        $handle = @fopen($resolved, 'rb');
        if (!$handle) continue;
        try {
            $stats = fstat($handle);
            clearstatcache(true, $path);
            if (!$stats || ($stats['mode'] & 0170000) !== 0100000 || $stats['dev'] !== $identity['dev']
                || $stats['ino'] !== $identity['ino'] || realpath($path) !== $resolved) continue;
            $offset = max(0, $stats['size'] - 32768);
            if (fseek($handle, $offset) !== 0) continue;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Limit the read even if the log grows after it was opened.
            $sample = fread($handle, 32768);
            if ($sample === false) continue;
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the bounded stream on every exit.
            fclose($handle);
        }
        $seen[$resolved] = true;
        $sampled_bytes = strlen($sample);
        if ($offset > 0) {
            $first_line_end = strpos($sample, "\n");
            $sample = $first_line_end === false ? '' : substr($sample, $first_line_end + 1);
        }
        $lines = preg_split('/\r?\n/', $sample);
        if ($sample !== '' && substr($sample, -1) !== "\n") array_pop($lines);
        $logs[] = [
            'source' => $name, 'sampled_bytes' => $sampled_bytes,
            'matching_lines_by_category' => wpbb_error_categories($lines),
            'activity' => wpbb_php_log_activity($lines, time()),
        ];
    }
    return $logs;
}

/** Keep only the shared diagnostic HTTP fields from current and legacy records. */
function wpbb_project_http_profile($profile) {
    if (!is_array($profile['http_requests'] ?? null)) return $profile;
    $requests = [];
    foreach (array_slice($profile['http_requests'], 0, 60) as $row) {
        if (!is_array($row) || !is_numeric($row['ms'] ?? null) || !is_finite((float) $row['ms'])) continue;
        $owner = $row['owner'] ?? '';
        $status = $row['status'] ?? null;
        $code = is_int($status) && $status >= 100 && $status <= 599 ? $status : null;
        $outcome = $row['outcome'] ?? ($code !== null ? 'response' : ($status === 'error' ? 'error' : 'unclassified'));
        $requests[] = [
            'owner' => is_string($owner) && preg_match('~^[a-zA-Z0-9_./ -]{1,160}$~D', $owner)
                ? $owner : 'core / unknown',
            'ms' => max(0.0, (float) $row['ms']), 'status' => $code,
            'outcome' => in_array($outcome, ['response', 'blocked', 'error', 'unclassified'], true) ? $outcome : 'unclassified',
            'intercepted' => is_bool($row['intercepted'] ?? null) ? $row['intercepted'] : null,
        ];
    }
    $profile['http_requests'] = $requests;
    return $profile;
}

/** Retain the small set of cache outcomes exposed by the request diagnostics. */
function wpbb_diagnostic_cache_status($value) {
    if (!is_string($value)) return null;
    $status = strtoupper($value);
    return in_array($status, ['HIT', 'MISS', 'BYPASS', 'EXPIRED', 'STALE', 'DYNAMIC',
        'UPDATING', 'REVALIDATED', 'UNKNOWN'], true) ? $status : null;
}

function wpbb_diagnostic_cache_age($value) {
    if (is_int($value) && $value >= 0) return $value;
    return is_string($value) && preg_match('/^[0-9]{1,9}$/D', $value) ? (int) $value : null;
}

function wpbb_project_performance_sample($sample) {
    if (!is_array($sample)) return $sample;
    unset($sample['error_message']);
    if (isset($sample['error'])) $sample['error'] = 'http_request_failed';
    if (isset($sample['cache_headers'])) {
        $sample['cache_headers'] = [
            'age' => wpbb_diagnostic_cache_age($sample['cache_headers']['age'] ?? null),
            'cf_cache_status' => wpbb_diagnostic_cache_status($sample['cache_headers']['cf_cache_status'] ?? null),
        ];
    }
    return $sample;
}

/** Project old saved log and HTTP fields when displaying or exporting the report. */
function wpbb_redact_diagnostic_logs($report) {
    if (!is_array($report)) return $report;
    if (is_array($report['accessible_error_logs'] ?? null)) {
        $report['accessible_error_logs'] = array_map(static function ($log) {
            if (!is_array($log) || !array_key_exists('recent_matching_lines', $log)) return $log;
            return [
                'source' => 'Earlier PHP log sample',
                'matching_lines_by_category' => wpbb_error_categories((array) $log['recent_matching_lines']),
            ];
        }, $report['accessible_error_logs']);
    }
    if (isset($report['extended']['failed_action_log_samples'])) {
        $report['extended']['failed_action_log_summary'] = [
            'sampled_records' => count((array) $report['extended']['failed_action_log_samples']),
        ];
        unset($report['extended']['failed_action_log_samples']);
    }
    if (is_array($report['extended']['admin_profile'] ?? null)) {
        $report['extended']['admin_profile'] = wpbb_project_http_profile($report['extended']['admin_profile']);
    }
    if (is_array($report['performance'] ?? null)) {
        foreach ($report['performance'] as &$route) {
            $route = wpbb_project_performance_sample($route);
            if (is_array($route['samples'] ?? null)) {
                $route['samples'] = array_map('wpbb_project_performance_sample', $route['samples']);
            }
        }
        unset($route);
    }
    if (is_array($report['deep_profile'] ?? null)) {
        foreach ($report['deep_profile'] as &$route) {
            if (isset($route['cache_status'])) $route['cache_status'] = wpbb_diagnostic_cache_status($route['cache_status']);
            if (is_array($route['profile'] ?? null)) $route['profile'] = wpbb_project_http_profile($route['profile']);
            foreach (['light_probe', 'native_probe', 'tick_probe'] as $mode) {
                if (isset($route[$mode]['cache_status'])) {
                    $route[$mode]['cache_status'] = wpbb_diagnostic_cache_status($route[$mode]['cache_status']);
                }
                if (is_array($route[$mode]['profile'] ?? null)) {
                    $route[$mode]['profile'] = wpbb_project_http_profile($route[$mode]['profile']);
                }
            }
        }
        unset($route);
    }
    return $report;
}

function wpbb_diagnostic_numbers($source, $keys) {
    $result = [];
    foreach ($keys as $key) {
        $value = is_array($source) ? ($source[$key] ?? null) : null;
        if (is_string($value) && preg_match('/^[0-9]{1,18}(?:\.[0-9]{1,6})?$/D', $value)) {
            $value += 0;
        }
        if (is_int($value) || (is_float($value) && is_finite($value))) $result[$key] = $value;
    }
    return $result;
}

function wpbb_diagnostic_error_evidence($report) {
    $counts = wpbb_error_categories([]);
    $logs = 0;
    $activity = null;
    foreach ((array) ($report['accessible_error_logs'] ?? []) as $log) {
        $sample = wpbb_diagnostic_numbers($log['matching_lines_by_category'] ?? [], array_keys($counts));
        if (!$sample) continue;
        $logs++;
        foreach ($sample as $type => $count) $counts[$type] += $count;
        if (!is_array($log['activity'] ?? null)) continue;
        $activity = $activity ?? wpbb_php_log_activity([], 0);
        foreach (['last_24_hours', 'older', 'undated'] as $window) {
            foreach (wpbb_diagnostic_numbers($log['activity'][$window] ?? [], array_keys($activity[$window])) as $type => $count) {
                $activity[$window][$type] += $count;
            }
        }
        $activity['repeated_entries'] += wpbb_diagnostic_numbers($log['activity'], ['repeated_entries'])['repeated_entries'] ?? 0;
    }
    $generated = $report['generated_utc'] ?? null;
    $stamp = is_string($generated) ? strtotime($generated) : false;
    $now = time();
    $freshness = $stamp !== false && $stamp <= $now + 60
        ? ($stamp >= $now - 86400 ? 'current' : 'historical') : 'timestamp_unavailable';
    return ['state' => $logs ? 'sampled' : 'unavailable', 'sources_sampled' => $logs,
        'counts' => $logs ? $counts : null, 'activity' => $activity, 'freshness' => $logs ? $freshness : null];
}

function wpbb_diagnostic_export_routes($report) {
    $routes = [];
    $next = 1;
    foreach (array_keys($report['performance'] ?? []) as $page) {
        if (in_array($page, ['home', 'shop', 'product', 'cart', 'checkout', 'search', 'event_archive'], true)) {
            $routes[$page] = $page;
        } elseif (is_string($page) && preg_match('/^(?:simple_product|variable_product|product_category|event|post)_[0-9]+$/D', $page)) {
            $routes[$page] = substr($page, 0, strrpos($page, '_'));
        } elseif (is_string($page) && preg_match('/^public_page_[0-9]+$/D', $page) && $next <= 12) {
            $routes[$page] = 'public_content_' . $next++;
        }
    }
    return $routes;
}

/** Build both downloads from fixed schemas of measurements and aggregate evidence. */
function wpbb_export_scan_activity($rows, $detailed = true) {
    $out = [];
    foreach (array_slice((array) $rows, 0, 96) as $row) {
        if (!in_array($row['state'] ?? '', ['complete','warning','failed'], true)) continue;
        if (!$detailed && $row['state'] === 'complete') continue;
        // Route labels may contain private titles; export only state and fixed check index here.
        if (!preg_match('/^[a-f0-9]{32}:check:([0-9]+)$/D', $row['id'] ?? '', $m)) continue;
        $entry = ['check_index' => (int) $m[1] + 1, 'state' => $row['state']];
        // Detail is generated from fixed messages and numeric measurements, never route labels.
        if (is_string($row['detail'] ?? null) && strlen($row['detail']) <= 250) $entry['detail'] = $row['detail'];
        $out[] = $entry;
    }
    return $out;
}

function wpbb_diagnostic_export($report, $intelligence, $detailed = false) {
    $errors = wpbb_diagnostic_error_evidence($report);
    $output = [
        'schema' => 3, 'scope' => $detailed ? 'diagnostic_details' : 'diagnostic_summary', 'wpblackbox_version' => WPBB_VERSION,
        'product' => 'GTG AdminLogic', 'edition' => 'Lite', 'publisher' => 'Gorrie Technology Group, Inc.',
        'performance' => [], 'database' => [], 'error_counts' => $errors['counts'], 'php_log_evidence' => $errors,
        'corrective_results' => ['recommended' => 0, 'rejected' => 0],
    ];
    $changes = $report['configuration_changes'] ?? ['coverage' => 'not_recorded_in_this_assessment'];
    if (!$detailed) {
        $changes['recent_triggers'] = array_slice($changes['events'] ?? [], -5);
        unset($changes['events']);
    }
    $output['configuration_changes'] = $changes;
    $output['diagnostic_only'] = !empty($report['diagnostic_only']);
    if ($output['diagnostic_only']) $intelligence = [];
    $output['build'] = $report['assessment_build'] ?? 'unknown';
    if (isset($report['scan_plan'])) $output['scan_plan'] = $report['scan_plan'];
    $output['scan_activity'] = wpbb_export_scan_activity($report['scan_activity'] ?? [], $detailed);
    $generated = $report['generated_utc'] ?? '';
    if (is_string($generated) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $generated)) {
        $output['generated_utc'] = $generated;
    }
    foreach (['wordpress', 'php'] as $key) {
        $value = $report[$key] ?? '';
        if (is_string($value) && preg_match('/^\d+(?:\.\d+){1,3}$/D', $value)) $output[$key] = $value;
    }
    if (is_array($report['plugins'] ?? null)) $output['plugin_count'] = count($report['plugins']);
    $routes = wpbb_diagnostic_export_routes($report);
    $profile_source = $detailed && !empty($report['content_profile']) && function_exists('wpbb_browser_observation_source')
        ? wpbb_browser_observation_source($report) : null;
    foreach ($routes as $page => $label) {
        $route = $report['performance'][$page];
        $measurements = wpbb_diagnostic_numbers($route, [
            'http_status', 'elapsed_ms', 'median_ms', 'min_ms', 'max_ms', 'success_count', 'failed_count',
        ]);
        if (!$measurements) continue;
        if ($detailed) {
            $measurements['requests'] = [];
            foreach (array_slice((array) ($route['samples'] ?? []), 0, 9) as $sample) {
                $numbers = wpbb_diagnostic_numbers($sample, ['http_status', 'elapsed_ms', 'html_bytes_sampled']);
                if ($numbers) { $numbers['attempt'] = count($measurements['requests']) + 1; $numbers['outcome'] = wpbb_request_outcome($sample); $measurements['requests'][] = $numbers; }
            }
            $profile = $report['content_profile'][$page] ?? [];
            $state = $profile['state'] ?? '';
            $sample = $profile['php_error_observation'] ?? [];
            $measurements['signed_php_sample'] = ['state' => in_array($state, ['measured', 'interrupted'], true) ? $state : 'unavailable',
                'fatal' => is_bool($sample['fatal'] ?? null) ? $sample['fatal'] : null];
            if (in_array($state, ['measured', 'interrupted'], true) && !isset($profile_source['routes'][$page])) {
                $measurements['signed_php_sample']['state'] = 'historical';
                $measurements['signed_php_sample']['recorded_state'] = $state;
            }
            if (in_array($profile['reason'] ?? '', ['origin_mismatch', 'transport_error', 'receipt_mismatch', 'no_signed_receipt', 'http_status', 'ordinary_requests_failed'], true)) {
                $measurements['signed_php_sample']['reason'] = $profile['reason'];
                $measurements['signed_php_sample'] += wpbb_diagnostic_numbers($profile, ['http_status']);
            }
            foreach (['warnings', 'notices', 'deprecations'] as $category) {
                $value = $sample[$category] ?? null;
                $measurements['signed_php_sample'][$category] = is_int($value) && $value >= 0 && $value <= 1000 ? $value : null;
            }
            $measurements['signed_php_sample'] += wpbb_diagnostic_numbers($profile, ['php_ms', 'peak_memory_bytes', 'db_queries', 'query_ms', 'query_samples']);
            foreach (array_slice((array) ($profile['presentation_work'] ?? []), 0, 12, true) as $component => $work) {
                if (!is_string($component) || !preg_match('~^(?:plugin|theme)/[a-zA-Z0-9_-]{1,80}$~D', $component)) continue;
                $fields = wpbb_diagnostic_numbers($work, ['calls', 'ms']);
                if ($fields) $measurements['signed_php_sample']['presentation_work'][$component] = $fields;
            }
            foreach (array_slice((array) ($profile['query_work'] ?? []), 0, 12, true) as $component => $work) {
                if (!is_string($component) || ($component !== 'core_or_other' && !preg_match('~^(?:plugin|theme)/[a-zA-Z0-9_-]{1,80}$~D', $component))) continue;
                $fields = wpbb_diagnostic_numbers($work, ['calls', 'ms']);
                if ($fields) $measurements['signed_php_sample']['query_work'][$component] = $fields;
            }
            $cache = wpbb_diagnostic_cache_status($profile['cache_status'] ?? null);
            if ($cache !== null) $measurements['signed_php_sample']['cache_status'] = $cache;
            foreach (array_slice((array) ($profile['http_work'] ?? []), 0, 12, true) as $component => $work) {
                if (!is_string($component) || ($component !== 'core_or_other'
                    && !preg_match('~^(?:plugin|theme)/[a-zA-Z0-9_-]{1,80}$~D', $component))) continue;
                $fields = wpbb_diagnostic_numbers($work, ['calls', 'ms', 'failures', 'intercepted']);
                if ($fields) $measurements['signed_php_sample']['http_work'][$component] = $fields;
            }
        }
        $status = $report['investigation_status'][$page] ?? '';
        if (in_array($status, ['profile_unavailable', 'revalidation_required', 'runtime_not_supported', 'read_only_investigation', 'route_not_supported', 'candidate_review_required'], true)) $measurements['investigation_status'] = $status;
        if (isset($report['investigation_findings'][$page])) $measurements['investigation_findings'] = $report['investigation_findings'][$page];
        $output['performance'][$label] = $measurements;
    }
    $health = $report['database_health'] ?? [];
    foreach ([
        'autoload' => ['records', 'value_bytes', 'site_health_limit_bytes'],
        'expired_transients' => ['timeout_records', 'value_records', 'value_bytes'],
        'revisions' => ['records'],
        'postmeta_sample' => ['sampled', 'missing_parent', 'limit'],
        'scheduled_hooks' => ['events', 'hooks', 'hooks_without_callback_in_this_context'],
    ] as $group => $fields) {
        $values = wpbb_diagnostic_numbers($health[$group] ?? [], $fields);
        if ($values) $output['database'][$group] = $values;
    }
    $ownership = wpbb_database_ownership_summary($report);
    if ($ownership) {
        unset($ownership['labels']);
        $output['database']['ownership'] = $ownership;
    }
    if ($detailed) $output['correction_evidence'] = [];
    foreach (array_slice((array) ($intelligence['candidates'] ?? []), 0, 50) as $candidate) {
        $status = $candidate['status'] ?? '';
        if (!is_string($status) || !isset($output['corrective_results'][$status])) continue;
        $output['corrective_results'][$status]++;
        $page = $candidate['page'] ?? '';
        if (!$detailed || !is_string($page) || !isset($routes[$page])) continue;
        $item = ['route' => $routes[$page], 'status' => $status, 'measurements' => []];
        foreach (['baseline', 'exclude'] as $arm) {
            $result = wpbb_diagnostic_numbers($candidate['metrics'][$arm] ?? [],
                ['ms', 'request_php_ms', 'peak_memory_bytes', 'db_queries']);
            if ($result) $item['measurements'][$arm] = $result;
        }
        $transfer = wpbb_diagnostic_numbers($candidate['browser_asset_transfer'] ?? [],
            ['desktop_baseline', 'desktop_exclude', 'mobile_baseline', 'mobile_exclude']);
        if (count($transfer) === 4) $item['browser_asset_transfer_bytes'] = $transfer;
        $output['correction_evidence'][] = $item;
    }
    return $output;
}
