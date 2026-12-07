<?php
if (!defined('ABSPATH')) exit;

/** Skip callables whose reference semantics would change when wrapped. */
function wpbb_callback_reflection($callback) {
    try {
        if (is_array($callback)) $reflection = new ReflectionMethod($callback[0], $callback[1]);
        elseif (is_string($callback) && strpos($callback, '::') !== false) $reflection = new ReflectionMethod($callback);
        elseif (is_object($callback) && !($callback instanceof Closure)) $reflection = new ReflectionMethod($callback, '__invoke');
        else $reflection = new ReflectionFunction($callback);
        if ($reflection->returnsReference()) return null;
        foreach ($reflection->getParameters() as $parameter) {
            if ($parameter->isPassedByReference()) return null;
        }
        return $reflection;
    } catch (Throwable $error) {
        return null;
    }
}

/** Attribute activity to the nearest identifiable component frame. */
function wpbb_lab_attribution_site($frames) {
    $roots = [
        'mu-plugin' => WPMU_PLUGIN_DIR,
        'plugin' => WP_PLUGIN_DIR,
        'theme' => get_theme_root(),
    ];
    foreach ($GLOBALS['wp_theme_directories'] ?? [] as $index => $directory) {
        $roots['theme:' . $index] = $directory;
    }
    foreach ($roots as &$root) {
        $root = rtrim(wp_normalize_path($root), '/') . '/';
    }
    unset($root);

    foreach ($frames as $frame) {
        $file = wp_normalize_path($frame['file'] ?? '');
        foreach ($roots as $kind => $root) {
            if (strpos($file, $root) !== 0) continue;
            $relative = substr($file, strlen($root));
            $owner = explode('/', $relative, 2)[0];
            if (in_array($owner, ['wpblackbox', 'wpblackbox-loader.php', 'gtg-blackbox', 'gtg-blackbox-lite', 'gtg-adminlogic', 'gtg-adminlogic-pro'], true)) continue;
            if ($kind === 'plugin' && $owner === $relative && substr($owner, -4) === '.php') {
                $owner = substr($owner, 0, -4);
            }
            return [
                'component' => explode(':', $kind, 2)[0] . '/' . $owner,
                'file' => $relative,
                'line' => (int) ($frame['line'] ?? 0),
            ];
        }
    }
    return ['component' => 'core / unknown', 'file' => null, 'line' => null];
}

function wpbb_lab_attribution_start() {
    $sites = [];
    $components = [];
    $selects = [];
    $duplicates = [];
    $omitted_selects = 0;
    $dropped = 0;
    $dropped_ms = 0.0;
    $template = null;
    $observe_template = static function ($file, $observation) use (&$template) {
        if (!is_string($file) || $file === '') return;
        $file = wp_normalize_path($file);
        $block = $file === wp_normalize_path(ABSPATH . WPINC . '/template-canvas.php');
        $block_id = $block ? (string) ($GLOBALS['_wp_current_template_id'] ?? '') : '';
        $site = wpbb_lab_attribution_site([['file' => $file]]);
        $source = explode('/', $site['component'], 2)[0];
        $template = [
            'type' => $block ? 'block' : 'classic',
            'source' => $block ? 'block_canvas' : ($source === 'core ' ? 'core_or_unknown' : $source),
            'observation' => $observation,
            'fingerprint' => hash_hmac('sha256', $file . "\0" . $block_id, wp_salt('auth')),
        ];
    };
    if (version_compare($GLOBALS['wp_version'] ?? '0', '6.9', '>=')) {
        add_action('wp_before_include_template', static function ($file) use ($observe_template) {
            $observe_template($file, 'before_include');
        }, PHP_INT_MAX);
    } else {
        add_filter('template_include', static function ($file) use ($observe_template) {
            $observe_template($file, 'include_filter');
            return $file;
        }, PHP_INT_MAX);
    }
    add_filter('log_query_custom_data', static function ($data, $sql, $seconds) use (
        &$sites, &$components, &$selects, &$duplicates, &$omitted_selects, &$dropped, &$dropped_ms
    ) {
        $site = wpbb_lab_attribution_site(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
        $component = $site['component'];
        $ms = $seconds * 1000;
        if (!isset($components[$component])) $components[$component] = ['count' => 0, 'ms' => 0];
        $components[$component]['count']++;
        $components[$component]['ms'] += $ms;
        // Fixed operation names prevent arbitrary SQL text from entering the report.
        preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE|SHOW|CREATE|ALTER|DROP)\b/i', $sql, $match);
        $site['operation'] = strtoupper($match[1] ?? 'OTHER');
        if ($site['operation'] === 'SELECT') {
            if (strlen($sql) <= 32768) {
                // Group within the observed component and keep keys in request memory.
                $select_key = $component . '|' . hash('sha256', $sql);
                if (isset($selects[$select_key])) {
                    if (!isset($duplicates[$component])) {
                        $duplicates[$component] = ['groups' => 0, 'repeat_count' => 0, 'repeat_ms' => 0.0];
                    }
                    $duplicates[$component]['groups'] += (int) !$selects[$select_key];
                    $duplicates[$component]['repeat_count']++;
                    $duplicates[$component]['repeat_ms'] += $ms;
                    $selects[$select_key] = true;
                } elseif (count($selects) < 400) {
                    $selects[$select_key] = false;
                } else {
                    $omitted_selects++;
                }
            } else {
                $omitted_selects++;
            }
        }
        $key = implode('|', $site);
        if (!isset($sites[$key])) {
            if (count($sites) >= 400) {
                $dropped++;
                $dropped_ms += $ms;
                return $data;
            }
            $sites[$key] = $site + ['count' => 0, 'ms' => 0];
        }
        $sites[$key]['count']++;
        $sites[$key]['ms'] += $ms;
        return $data;
    }, 10, 3);

    return static function ($phases, $elapsed) use (
        &$sites, &$components, &$duplicates, &$omitted_selects, &$dropped, &$dropped_ms, &$template
    ) {
        uasort($sites, static function ($a, $b) { return $b['ms'] <=> $a['ms']; });
        $retained = array_slice(array_values($sites), 0, 30);
        $previous = 'mu_agent';
        $start = 0.0;
        $windows = [];
        foreach ($phases + ['shutdown_observation' => $elapsed] as $phase => $end) {
            $windows[] = ['after' => $previous, 'through' => $phase, 'ms' => round(max(0, $end - $start), 2)];
            $previous = $phase;
            $start = $end;
        }
        $cache = is_object($GLOBALS['wp_object_cache'] ?? null) ? get_object_vars($GLOBALS['wp_object_cache']) : [];
        $cache_stats = ['persistent' => (bool) wp_using_ext_object_cache()];
        foreach (['cache_hits', 'cache_misses'] as $counter) {
            $cache_stats[$counter] = is_int($cache[$counter] ?? null) ? $cache[$counter] : null;
        }
        return [
            'phase_windows' => $windows,
            'template' => $template,
            'object_cache' => $cache_stats,
            'page_cache_configured' => wpbb_lab_page_cache_configured(),
            'query_components' => $components,
            'duplicate_selects' => (object) $duplicates,
            'untracked_select_count' => $omitted_selects,
            'top_query_sites' => $retained,
            'omitted_site_query_count' => $dropped + array_sum(array_column(array_slice($sites, 30), 'count')),
            'omitted_site_query_ms' => round($dropped_ms + array_sum(array_column(array_slice($sites, 30), 'ms')), 3),
            'captured_query_count' => array_sum(array_column($components, 'count')),
        ];
    };
}

/** Observe WordPress HTTP calls without storing their URLs, arguments or bodies. */
function wpbb_http_attribution_start() {
    $pending = [];
    $completed = [];
    $next_id = 0;
    $skipped = 0;
    add_filter('http_request_args', static function ($args) use (&$pending, &$next_id, &$skipped) {
        if ($next_id >= 60) {
            unset($args['_wpbb_http_observation']);
            $skipped++;
            return $args;
        }
        $id = ++$next_id;
        $args['_wpbb_http_observation'] = $id;
        $site = wpbb_lab_attribution_site(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 30)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
        $pending[$id] = ['owner' => $site['component'], 'start' => hrtime(true)];
        return $args;
    }, PHP_INT_MAX);

    $complete = static function ($response, $args, $intercepted) use (&$pending, &$completed) {
        $id = $args['_wpbb_http_observation'] ?? null;
        if (!is_int($id) || !isset($pending[$id])) return;
        $started = $pending[$id];
        unset($pending[$id]);
        $status = (int) wp_remote_retrieve_response_code($response);
        $outcome = 'response';
        if (is_wp_error($response)) {
            $outcome = in_array($response->get_error_code(), ['wpbb_lab_network_blocked', 'http_request_not_executed'], true)
                ? 'blocked' : 'error';
        } elseif ($status < 100 || $status > 599) {
            $outcome = 'unclassified';
        }
        $completed[] = [
            'owner' => $started['owner'], 'ms' => round((hrtime(true) - $started['start']) / 1e6, 3),
            'outcome' => $outcome, 'status' => $outcome === 'response' ? $status : null,
            'intercepted' => $intercepted,
        ];
    };
    add_filter('pre_http_request', static function ($response, $args) use ($complete) {
        if ($response !== false) $complete($response, $args, true);
        return $response;
    }, PHP_INT_MAX, 2);
    add_action('http_api_debug', static function ($response, $context, $transport, $args) use ($complete) {
        if ($context === 'response') $complete($response, $args, false);
    }, PHP_INT_MAX, 4);

    return static function () use (&$pending, &$completed, &$skipped) {
        return ['requests' => $completed, 'unfinished' => count($pending), 'skipped' => $skipped];
    };
}
