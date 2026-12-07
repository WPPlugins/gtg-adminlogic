<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/route-discovery.php';
require_once __DIR__ . '/native-correction.php';
require_once __DIR__ . '/evidence.php';

const WPBB_CONTENT_PROFILE_HEADER = 'X-WPBB-Content-Profile';
const WPBB_CONTENT_PROFILE_OPTION = 'wpbb_content_profile_';

/** Sample registered presentation work during an authenticated diagnostic request. */
function wpbb_profile_presentation_hooks(&$observed) {
    global $wp_filter;
    require_once __DIR__ . '/lab-attribution.php';
    $remaining = 80;
    foreach (['wp_head', 'wp_footer'] as $name) {
        $hook = $wp_filter[$name] ?? null;
        if (!$hook instanceof WP_Hook) continue;
        foreach ($hook->callbacks as $priority => $entries) {
            foreach ($entries as $key => $entry) {
                if ($remaining-- <= 0) return;
                $callback = $entry['function'];
                $reflection = wpbb_callback_reflection($callback);
                if (!$reflection || !$reflection->getFileName()) continue;
                $source = wpbb_lab_attribution_site([['file' => $reflection->getFileName()]]);
                $component = $source['component'];
                if (!preg_match('~^(?:plugin|theme)/[a-zA-Z0-9_-]{1,80}$~D', $component)) continue;
                $hook->callbacks[$priority][$key]['function'] = static function (...$args) use ($callback, $component, &$observed) {
                    $start = hrtime(true);
                    try {
                        return $callback(...$args);
                    } finally {
                        $sample = $observed[$component] ?? ['calls' => 0, 'ms' => 0.0];
                        $sample['calls']++;
                        $sample['ms'] += (hrtime(true) - $start) / 1000000;
                        $observed[$component] = $sample;
                    }
                };
            }
        }
    }
}

/** Keep counts and timings for the dependencies observed inside this signed sample. */
function wpbb_profile_http_summary($capture) {
    $components = [];
    foreach ($capture()['requests'] as $row) {
        $owner = $row['owner'];
        if (!preg_match('~^(?:plugin|theme)/[a-zA-Z0-9_-]{1,80}$~D', $owner)) $owner = 'core_or_other';
        $work = $components[$owner] ?? ['calls' => 0, 'ms' => 0.0, 'failures' => 0, 'intercepted' => 0];
        $work['calls']++;
        $work['ms'] += $row['ms'];
        if ($row['outcome'] !== 'response' || $row['status'] >= 400) $work['failures']++;
        if ($row['intercepted']) $work['intercepted']++;
        $components[$owner] = $work;
    }
    uasort($components, static function ($left, $right) { return $right['ms'] <=> $left['ms']; });
    return array_slice($components, 0, 12, true);
}

function wpbb_profile_request_target($url) {
    $parts = wp_parse_url($url);
    return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

function wpbb_content_profile_send($job, $page, $trial = false) {
    $probe = bin2hex(random_bytes(16));
    $url = add_query_arg('wpbb_content_probe', $probe, $job['routes'][$page]);
    $origin = wpbb_public_scan_origin(home_url('/'));
    if ($origin === null || wpbb_public_scan_origin($url) !== $origin) return ['state' => 'unavailable', 'reason' => 'origin_mismatch'];
    $claim = implode('.', [time(), $probe, $job['id'], $job['lease_id']]);
    $signature = hash_hmac('sha256', $claim . ':' . wpbb_profile_request_target($url), wp_salt('auth'));
    // A server-side, single-use ticket permits diagnostic-only requests when a proxy strips custom headers.
    if (!$trial) set_transient('wpbb_profile_ticket_' . $probe, $claim . '.' . $signature, 30);
    $start = microtime(true);
    $response = wp_safe_remote_get($url, [
        'timeout' => 8, 'redirection' => 0, 'limit_response_size' => 1048576,
        'headers' => [WPBB_CONTENT_PROFILE_HEADER => $claim . '.' . $signature, 'Cache-Control' => 'no-cache, no-store, max-age=0', 'Pragma' => 'no-cache'],
    ]);
    $elapsed = round((microtime(true) - $start) * 1000, 2);
    if (!$trial) delete_transient('wpbb_profile_ticket_' . $probe);
    $cache = wpbb_diagnostic_cache_status(wp_remote_retrieve_header($response, 'cf-cache-status'));
    $result = get_transient(WPBB_CONTENT_PROFILE_OPTION . $probe);
    if ($result !== false) delete_transient(WPBB_CONTENT_PROFILE_OPTION . $probe);
    if (!is_array($result) || ($result['route'] ?? null) !== $job['route_fingerprints'][$page]
        || ($result['lease'] ?? null) !== $job['lease_id']) {
        return $trial ? ['valid' => false] : ['state' => 'unavailable',
            'reason' => is_wp_error($response) ? 'transport_error' : (is_array($result) ? 'receipt_mismatch' : 'no_signed_receipt'),
            'http_status' => (int) wp_remote_retrieve_response_code($response), 'cache_status' => $cache, 'elapsed_ms' => $elapsed];
    }
    if ($trial) return wpbb_native_trial_sample($response, $result, $elapsed);
    unset($result['route'], $result['lease']);
    $result['cache_status'] = $cache;
    $result['elapsed_ms'] = $elapsed;
    if (($result['state'] ?? null) === 'interrupted') return $result;
    if (wp_remote_retrieve_response_code($response) !== 200) return ['state' => 'unavailable', 'reason' => 'http_status', 'http_status' => (int) wp_remote_retrieve_response_code($response)];
    return $result;
}

function wpbb_content_profile_receive() {
    $raw_header = isset($_SERVER['HTTP_X_WPBB_CONTENT_PROFILE']) && is_string($_SERVER['HTTP_X_WPBB_CONTENT_PROFILE'])
        ? wp_unslash($_SERVER['HTTP_X_WPBB_CONTENT_PROFILE']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $header = sanitize_text_field($raw_header);
    if ($header !== $raw_header) return;
    $fallback = false;
    $nonce = isset($_GET['wpbb_content_probe']) && is_string($_GET['wpbb_content_probe']) ? sanitize_text_field(wp_unslash($_GET['wpbb_content_probe'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce.
    if ($header === '' && preg_match('/^[a-f0-9]{32}$/D', $nonce)) {
        $header = get_transient('wpbb_profile_ticket_' . $nonce);
        $fallback = true;
    }
    if (!is_string($header) || !preg_match('/^([0-9]{10})\.([a-f0-9]{32})\.([a-f0-9]{32})\.([a-f0-9]{16})\.([a-f0-9]{64})$/D', $header, $parts)
        || abs(time() - (int) $parts[1]) > 30 || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'GET'
        || !empty($_COOKIE) || !empty($_SERVER['HTTP_AUTHORIZATION'])
        || !empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_X_WP_NONCE']) || isset($_SERVER['HTTP_CART_TOKEN'])
        || ($_GET['wpbb_content_probe'] ?? '') !== $parts[2]) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    [, $stamp, $probe, $scan, $lease, $signature] = $parts;
    // WordPress adds slashes before wp_loaded. Authenticate the original request target.
    if (!is_string($_SERVER['REQUEST_URI'] ?? null)) return;
    $target = wp_unslash($_SERVER['REQUEST_URI']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $claim = implode('.', [$stamp, $probe, $scan, $lease]);
    if (!hash_equals(hash_hmac('sha256', $claim . ':' . $target, wp_salt('auth')), $signature)) return;

    // Read the current lease directly: a persistent options cache can retain an earlier job revision.
    global $wpdb;
    $job = maybe_unserialize($wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'wpbb_dashboard_job')));
    if (!is_array($job)) return;
    if (($job['id'] ?? null) !== $scan || ($job['lease_id'] ?? null) !== $lease || $job['lease'] <= time()
        || $job['expires'] <= time() || ($job['state'] ?? null) !== 'running' || empty($job['background'])
        || !is_string($job['ai_context'] ?? null)) return;
    if ($fallback && ($job['type'] ?? '') !== 'scan') return;
    if (wpbb_lab_context() !== $job['ai_context']) return;
    [$page, $mode] = $job['tasks'][$job['position']] ?? ['', ''];
    $trial = null;
    if (!empty($job['native']) && ($job['type'] ?? null) === 'optimize'
        && in_array($mode, ['baseline', 'exclude', 'recovery'], true) && wpbb_native_corrections_supported()) {
        $trial = $job['selected'][$page] ?? null;
        $page = $trial['page'] ?? '';
        if (!$trial || !isset($trial['native_entry'])) return;
    } elseif ($mode !== 'content_profile' || ($job['type'] ?? '') !== 'scan') {
        return;
    }
    if (!isset($job['routes'][$page], $job['route_fingerprints'][$page])
        || wpbb_profile_request_target(add_query_arg('wpbb_content_probe', $probe, $job['routes'][$page])) !== $target) return;
    $routes = wpbb_resolve_sampled_routes(array_keys($job['routes']));
    $route = wpbb_scan_route_fingerprints(array_intersect_key($routes, [$page => true]))[$page] ?? null;
    if ($route !== $job['route_fingerprints'][$page] || !wpbb_lab_claim_probe($probe, $stamp)) return;

    // A signed, current, single-use request reached WordPress. Never cache its response.
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    wpbb_content_profile_capture($probe, $lease, $route, $trial['native_entry'] ?? null, $mode === 'exclude');
}

function wpbb_content_profile_capture($probe, $lease, $route, $entry = null, $exclude = false, $complete = null) {
    add_action('send_headers', 'nocache_headers', PHP_INT_MAX);
    $started = microtime(true);
    $queries = get_num_queries();
    $query_work = [];
    $query_count = 0;
    $query_ms = 0.0;
    if ($entry === null) {
        global $wpdb;
        require_once __DIR__ . '/lab-attribution.php';
        // Respect the site's existing query logging configuration.
        add_filter('log_query_custom_data', static function ($data, $sql, $seconds) use (&$query_work, &$query_count, &$query_ms) {
            $query_count++;
            $ms = max(0, (float) $seconds * 1000);
            $query_ms += $ms;
            if ($query_count > 1500) return $data;
            $owner = wpbb_lab_attribution_site(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30))['component']; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
            if (!preg_match('~^(?:plugin|theme)/[a-zA-Z0-9_-]{1,80}$~D', $owner)) $owner = 'core_or_other';
            if (!isset($query_work[$owner])) $query_work[$owner] = ['calls' => 0, 'ms' => 0.0];
            $query_work[$owner]['calls']++;
            $query_work[$owner]['ms'] += $ms;
            return $data;
        }, 10, 3);
    }
    $errors = ['warnings' => 0, 'notices' => 0, 'deprecations' => 0];
    $categories = [
        E_WARNING => 'warnings', E_USER_WARNING => 'warnings', E_NOTICE => 'notices',
        E_USER_NOTICE => 'notices', E_DEPRECATED => 'deprecations', E_USER_DEPRECATED => 'deprecations',
    ];
    $observer = static function ($level) use (&$errors, $categories) {
        $category = $categories[$level];
        $errors[$category] = min(1000, $errors[$category] + 1);
        return false;
    };
    $previous_handler = set_error_handler($observer, array_sum(array_keys($categories))); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
    if ($previous_handler !== null) {
        // PHP does not expose the registration mask of an existing handler.
        restore_error_handler();
        if (($entry['strategy'] ?? null) === 'wpforms_assets'
            && wpbb_native_wpforms_full_error_handler($previous_handler)) {
            $observer = static function ($level, $message, $file, $line) use ($previous_handler, $observer, $categories) {
                if (isset($categories[$level])) $observer($level);
                return $previous_handler($level, $message, $file, $line);
            };
            set_error_handler($observer); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
        } else {
            $observer = null;
            $errors = array_fill_keys(array_keys($errors), null);
        }
    }
    $observations = [];
    $presentation_work = [];
    $http_capture = null;
    if ($entry === null) {
        require_once __DIR__ . '/lab-attribution.php';
        $http_capture = wpbb_http_attribution_start();
    }
    $trial_observation = ['calls' => 0, 'ms' => 0.0];
    $wrapped = false;
    // Declarations must already exist at wp_loaded in both diagnostic and ordinary requests.
    $catalog = wpbb_native_corrections_supported() ? wpbb_native_callback_catalog() : [];
    add_action('wp', static function () use ($entry, $exclude, $catalog, &$observations, &$presentation_work, &$trial_observation, &$wrapped) {
        if ($entry === null) {
            wpbb_native_observe_callbacks($catalog, $observations);
            wpbb_profile_presentation_hooks($presentation_work);
        } elseif (($catalog[$entry['name']] ?? null) === $entry && wpbb_native_route_class() === $entry['class']) {
            $wrapped = wpbb_native_bind_correction($entry, $exclude, $trial_observation);
        }
    }, PHP_INT_MAX);
    add_action('shutdown', static function () use ($probe, $lease, $route, $started, $queries, &$errors, $observer,
        $entry, $exclude, &$observations, &$presentation_work, $http_capture, &$trial_observation, &$wrapped, $complete, &$query_work, &$query_count, &$query_ms) {
        $last_error = error_get_last();
        $fatal = in_array($last_error['type'] ?? null, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
        if ($observer !== null) {
            $current = set_error_handler($observer, 0); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
            restore_error_handler();
            if ($current !== $observer) $errors = array_fill_keys(array_keys($errors), null);
        }
        $metrics = [
            'state' => $fatal ? 'interrupted' : 'measured', 'lease' => $lease, 'route' => $route,
            'php_error_observation' => ['fatal' => $fatal] + $errors,
            'php_ms' => round((microtime(true) - $started) * 1000, 2),
            'peak_memory_bytes' => memory_get_peak_usage(true), 'db_queries' => get_num_queries() - $queries,
        ];
        if ($entry !== null) {
            if (($entry['strategy'] ?? null) === 'wpforms_assets') {
                $asset_count = wpbb_native_wpforms_asset_count(wpbb_asset_evidence());
                $metrics['native_asset_strategy'] = 'wpforms_assets';
                $metrics['native_proof'] = $wrapped && $trial_observation['calls'] > 0
                    && ($exclude ? $asset_count === 0 : $asset_count > 0);
            } else {
                $metrics['native_proof'] = $wrapped && $trial_observation['calls'] === 1;
            }
        } elseif (!$fatal && http_response_code() === 200) {
            uasort($query_work, static function ($a, $b) { return $b['ms'] <=> $a['ms']; });
            $metrics['query_work'] = array_slice($query_work, 0, 12, true);
            $metrics['query_ms'] = round($query_ms, 2);
            $metrics['query_samples'] = $query_count;
            $metrics['assets'] = wpbb_asset_evidence();
            if (isset($observations[WPBB_NATIVE_WPFORMS_ASSETS])) {
                $observations[WPBB_NATIVE_WPFORMS_ASSETS]['asset_count'] = wpbb_native_wpforms_asset_count($metrics['assets']);
            }
            $metrics['native_callbacks'] = $observations;
            uasort($presentation_work, static function ($left, $right) { return $right['ms'] <=> $left['ms']; });
            $metrics['presentation_work'] = array_slice($presentation_work, 0, 12, true);
            $measurements = wpbb_profile_http_summary($http_capture);
            if ($measurements) $metrics['http_work'] = $measurements;
        }
        if ($complete !== null) $complete($metrics);
        else set_transient(WPBB_CONTENT_PROFILE_OPTION . $probe, $metrics, 90);
    }, PHP_INT_MAX);
}

/** Explain missing evidence without asserting an unverified root cause. */
function wpbb_profile_failure_message($profile) {
    $messages = [
        'origin_mismatch' => 'The profiling URL did not match the website origin.',
        'transport_error' => 'The signed request failed at the HTTP transport. Check loopback connectivity.',
        'receipt_mismatch' => 'The profiling receipt did not match the current route or job lease.',
        'no_signed_receipt' => 'No signed PHP receipt was returned. A cache, proxy, request filter or rejected probe may be responsible.',
        'http_status' => 'The signed request returned a non-success HTTP status.',
        'ordinary_requests_failed' => 'Profiling was skipped because fewer than two ordinary page requests succeeded.',
    ];
    return $messages[$profile['reason'] ?? ''] ?? 'The profiling request returned no evidence. Check loopback access and caching.';
}

/** Explicitly account for slow routes; measurements never imply correction eligibility. */
function wpbb_profile_investigation_status($report, $routes) {
    $out = [];
    foreach ($report['performance'] ?? [] as $page => $row) {
        if (($row['success_count'] ?? 0) < 2 || ($row['median_ms'] ?? 0) < 2000) continue;
        $profile = $report['content_profile'][$page] ?? [];
        $state = 'profile_unavailable';
        if (!empty($report['diagnostic_only'])) $state = 'revalidation_required';
        elseif (($profile['state'] ?? '') === 'measured') {
            if (!isset($routes[$page]) || wpbb_optimization_path($routes[$page]) === null
                || !in_array($report['scan_route_classes'][$page] ?? '', ['home', 'page', 'post', 'public_page'], true)) $state = 'route_not_supported';
            elseif (!wpbb_native_corrections_supported() && !wpbb_optimization_ready()) $state = 'read_only_investigation';
            else $state = 'candidate_review_required';
        }
        $out[$page] = $state;
    }
    return $out;
}

/** Read-only findings are independent of permission to run a corrective trial. */
function wpbb_profile_investigation_findings($report, $routes) {
    $out = [];
    foreach (wpbb_profile_investigation_status($report, $routes) as $page => $status) {
        $profile = $report['content_profile'][$page] ?? [];
        $blockers = wpbb_optimization_ready() ? [] : wpbb_native_correction_blockers();
        if (!isset($routes[$page]) || wpbb_optimization_path($routes[$page]) === null
            || !in_array($report['scan_route_classes'][$page] ?? '', ['home', 'page', 'post', 'public_page'], true)) $blockers[] = 'route_scope_unsupported';
        if (!empty($report['diagnostic_only'])) $blockers[] = 'revalidation_required';
        $finding = ['blockers' => $blockers, 'evidence_state' => ($profile['state'] ?? '') === 'measured' ? 'measured' : 'unavailable', 'verified_correction' => false];
        if ($finding['evidence_state'] === 'measured') {
            foreach (['php_ms', 'db_queries', 'query_ms', 'query_samples'] as $key) {
                if (isset($profile[$key]) && is_numeric($profile[$key]) && is_finite((float)$profile[$key]) && $profile[$key] >= 0) $finding[$key] = $profile[$key];
            }
            foreach (['query_work', 'presentation_work', 'http_work'] as $group) {
                $rows = [];
                foreach ((array)($profile[$group] ?? []) as $owner => $work) {
                    if (!is_string($owner) || !preg_match('~^(?:core_or_other|(?:plugin|theme)/[a-zA-Z0-9_-]{1,80})$~D', $owner) || !is_array($work)) continue;
                    $ms = $work['ms'] ?? null;
                    if (!is_numeric($ms) || !is_finite((float)$ms) || $ms < 0) continue;
                    $rows[$owner] = round((float)$ms, 2);
                }
                arsort($rows, SORT_NUMERIC);
                if ($rows) $finding[$group . '_ms'] = array_slice($rows, 0, 5, true);
            }
        }
        if ($finding['evidence_state'] === 'measured') {
            $finding['next_action'] = $blockers ? 'isolated_trial_required' : 'review_supported_candidates';
            $finding['candidate_evidence_only'] = true;
        }
        $out[$page] = $finding;
    }
    return $out;
}
