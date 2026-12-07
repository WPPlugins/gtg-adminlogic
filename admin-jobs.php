<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/dashboard-status.php';

require_once __DIR__ . '/optimization.php';
require_once __DIR__ . '/investigation-history.php';
require_once __DIR__ . '/route-profile.php';

const WPBB_JOB_OPTION = 'wpbb_dashboard_job';
const WPBB_JOB_LEASE = 35;
const WPBB_JOB_DURATION = 1800;
const WPBB_BACKGROUND_SCAN_DURATION = 5400;
const WPBB_JOB_TRIALS = 6;
const WPBB_JOB_CRON = 'wpbb_continue_diagnostic';
const WPBB_JOB_RETRIES = 3;

function wpbb_job_raw() {
    return wpbb_admin_option_raw(WPBB_JOB_OPTION);
}

function wpbb_admin_option_raw($option) {
    global $wpdb;
    return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
}

function wpbb_job_replace($previous, $next) {
    return wpbb_admin_option_replace(WPBB_JOB_OPTION, $previous, $next);
}

/** Publish an administrator state transition only while its exact revision is current. */
function wpbb_admin_option_replace($option, $previous, $next, $autoload = null) {
    global $wpdb;
    $value = maybe_serialize($next);
    $loading = $autoload === null ? '' : ($autoload ? 'yes' : 'no');
    $updated = $previous === null
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap job state and lease-guarded report publication must be atomic and uncached.
        ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
            VALUES (%s, %s, %s)", $option, $value, $loading ?: 'no'))
        : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options}
            SET option_value = %s, autoload = COALESCE(NULLIF(%s, ''), autoload)
            WHERE option_name = %s AND BINARY option_value = BINARY %s", $value, $loading, $option, $previous));
    if ($updated !== 1) return false;
    wpbb_admin_option_invalidate($option);
    return true;
}

function wpbb_admin_option_invalidate($option) {
    foreach ([$option, 'notoptions', 'alloptions'] as $key) wp_cache_delete($key, 'options');
}

function wpbb_job_read() {
    $job = get_option(WPBB_JOB_OPTION, []);
    return is_array($job) ? $job : [];
}

/** A failed or cancelled scan requires an explicit administrator restart. */
function wpbb_scan_needs_restart($job) {
    return ($job['type'] ?? '') === 'scan' && in_array(wpbb_job_progress($job)['state'],
        ['interrupted', 'expired', 'cancelled', 'save_failed'], true);
}

function wpbb_stopped_scan_archive($job) {
    $stopped = (array) ($job['stopped_scans'] ?? []);
    if (wpbb_scan_needs_restart($job) && function_exists('wpbb_stopped_scan_export')) {
        $snapshot = wpbb_stopped_scan_export($job);
        if ($snapshot) $stopped = [$job['id'] => $snapshot] + $stopped;
    }
    return array_slice($stopped, 0, 5, true);
}

function wpbb_job_start($type, $job, $selection = '', $limit = WPBB_JOB_TRIALS, $route_budget = WPBB_ROUTE_BUDGET) {
    if (in_array(wpbb_job_progress($job)['state'], ['running', 'save_failed'], true)) {
        return new WP_Error('busy', 'Finish or cancel the current investigation before starting another.');
    }
    if ($type !== 'scan' && wpbb_scan_needs_restart($job)) return new WP_Error('scan_required', 'Restart the stopped analysis before investigating corrections.');
    $routes = wpbb_scan_routes();
    $archive = is_array($job['archive'] ?? null) ? $job['archive'] : [];
    if (($job['type'] ?? '') === 'optimize' && wpbb_investigation_id($job['id'] ?? null)) {
        $state = wpbb_job_progress($job)['state'];
        if (!empty($job['results']) || in_array($state, ['interrupted', 'expired', 'cancelled'], true)) {
            $archive = array_slice(array_merge([array_intersect_key($job, array_flip([
                'id', 'created', 'finished', 'state', 'results', 'owner', 'context', 'source_scan',
                'source_scan_id', 'route_fingerprints', 'message', 'browser_history',
            ])) + ['results' => []]], $archive), 0, 5);
            $archive[0]['state'] = $state;
        }
    }
    if ($archive) {
        $evidence = get_option('wpbb_lab_intelligence', []);
        foreach (wpbb_investigation_receipts($archive, $evidence) as $batch_key => $receipts) {
            foreach ($receipts as $trial_key => $receipt) {
                if ($receipt['identified']) $archive[$batch_key]['browser_history'][$trial_key] = $receipt;
            }
        }
    }
    $next = [
        'stopped_scans' => wpbb_stopped_scan_archive($job),
        'id' => bin2hex(random_bytes(16)), 'type' => $type === 'combine' ? 'optimize' : $type, 'owner' => get_current_user_id(),
        'state' => 'running', 'created' => time(), 'expires' => time() + WPBB_JOB_DURATION,
        'position' => 0, 'lease' => 0, 'routes' => $routes, 'tasks' => [], 'archive' => $archive,
        'activity_rows' => $type === 'scan' ? [] : array_filter($job['activity_rows'] ?? [], static function ($row) {
            return $row['state'] === 'complete';
        }),
    ];
    if (isset($job['revalidation_context'])) $next['revalidation_context'] = $job['revalidation_context'];
    if ($type === 'scan') {
        $sections = [];
        $next['ai_context'] = wpbb_lab_context(null, false, $sections);
        $next['context'] = wpbb_lab_allowed() ? $next['ai_context'] : null;
        $next['context_sections'] = $sections;
        $deep = wpbb_agent_ready() && defined('AUTH_KEY');
        $next['background'] = !is_multisite()
            && !(defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB === true);
        $profile_routes = $routes;
        if (!is_multisite()) {
            $catalog = wpbb_diagnostic_catalog($routes, $route_budget);
            $routes = $next['routes'] = $catalog['urls'];
            $profile_routes = array_intersect_key($profile_routes, $routes);
            $next['route_labels'] = $catalog['labels'];
            $next['route_classes'] = $catalog['classes'];
            $next['protected_routes'] = $catalog['protected'];
            $next['route_budget'] = $route_budget;
        }
        if ($next['background'] || $next['context'] !== null) {
            $next['route_fingerprints'] = wpbb_scan_route_fingerprints($routes);
        }
        if ($next['background'] && count($routes) > 6) {
            $next['expires'] = $next['created'] + WPBB_BACKGROUND_SCAN_DURATION;
        }
        for ($i = 0; $i < 3; $i++) {
            foreach ($routes as $page => $url) $next['tasks'][] = [$page, 'ordinary'];
        }
        if ($deep && empty($next['background'])) {
            foreach ($profile_routes as $page => $url) {
                foreach (['light', 'instrumented', 'native', 'tick'] as $mode) $next['tasks'][] = [$page, $mode];
            }
        }
        if (!empty($next['background'])) {
            foreach (array_keys($routes) as $page) $next['tasks'][] = [$page, 'content_profile'];
        }
        $next['tasks'][] = ['site', 'inventory'];
    } else {
        $prepared = wpbb_optimization_ready();
        $native = !$prepared && $type === 'optimize' && wpbb_native_corrections_supported();
        if (!$native && !$prepared) return new WP_Error('unavailable', 'Verified corrective trials are unavailable with the current runtime or page-cache configuration. Diagnostic findings remain available; no correction was applied.');
        $history = get_option('wpbb_history', []);
        $report = $history[0] ?? [];
        $stamp = strtotime($report['generated_utc'] ?? '');
        if (!$stamp || time() - $stamp > DAY_IN_SECONDS || $stamp > time() + MINUTE_IN_SECONDS
            || ($report['environment_fingerprint'] ?? '') !== wpbb_lab_fingerprint()) {
            return new WP_Error('scan_required', 'Run a fresh diagnostic scan before investigating opportunities.');
        }
        $context = wpbb_lab_context();
        if ($context === null || ($report[$native ? 'ai_context' : 'scan_context'] ?? null) !== $context) {
            return new WP_Error('scan_required', 'The site configuration changed. Run a fresh diagnostic scan.');
        }
        if ($native) {
            $routes = wpbb_resolve_sampled_routes(array_keys($report['scan_route_fingerprints'] ?? []));
            $next['routes'] = $routes;
            $next['native'] = true;
            $next['background'] = true;
            $next['ai_context'] = $context;
        }
        $fingerprints = wpbb_scan_route_fingerprints($routes);
        $sampled_routes = array_intersect_key($report['scan_route_fingerprints'] ?? [], $routes);
        if (($sampled_routes || $native || $type === 'combine') && $sampled_routes !== $fingerprints) {
            return new WP_Error('scan_required', 'The sampled pages changed or need route proof. Run a fresh diagnostic scan.');
        }
        $next['route_fingerprints'] = $fingerprints;
        $next['context'] = $context;
        $next['source_scan'] = $report['generated_utc'];
        $next['route_labels'] = $report['scan_route_labels'] ?? [];
        $next['source_scan_id'] = wpbb_investigation_id($report['dashboard_job'] ?? null);
        $candidates = $native ? wpbb_native_candidates($report, $routes) : wpbb_optimization_discover($report, $routes);
        if ($native && !empty($job['revalidate_correction'])) {
            $scope = $job['revalidate_correction'];
            $candidates = array_values(array_filter($candidates, static function ($candidate) use ($scope) {
                return $candidate['page'] === $scope['page'] && $candidate['plan']['path'] === $scope['path']
                    && array_intersect_key($candidate['native_entry'], $scope['entry']) === $scope['entry'];
            }));
        }
        $next['candidate_count'] = count($candidates);
        $eligible = array_values(array_filter($candidates, static function ($row) { return $row['status'] === 'eligible'; }));
        if ($selection === '') {
            $eligible = array_values(array_filter($eligible, static function ($row) { return !isset($row['scoped_fixture']); }));
        }
        $next['eligible_count'] = count($eligible);
        if ($type === 'combine') {
            $pair = wpbb_optimization_pair($archive, $next, $eligible);
            if (!$pair) return new WP_Error('pair_unavailable', 'Complete two eligible investigations on the same route and scan before comparing them.');
            $next['selected'] = [$pair];
            $next['results'] = [];
            foreach (['baseline', 'a', 'b', 'exclude', 'a', 'exclude', 'baseline', 'b', 'b', 'baseline', 'exclude', 'a', 'recovery'] as $arm) {
                $next['tasks'][] = [0, $arm];
            }
            return $next;
        }
        $tested = [];
        foreach ($archive as $batch) {
            if (($batch['source_scan'] ?? null) !== $next['source_scan'] || ($batch['context'] ?? null) !== $context) continue;
            foreach ($batch['results'] as $result) $tested[$result['page'] . ':' . $result['target']] = true;
        }
        $remaining = array_values(array_filter($eligible, static function ($row) use ($tested) {
            return empty($tested[$row['page'] . ':' . $row['target']]);
        }));
        if ($selection !== '') {
            $remaining = array_values(array_filter($eligible, static function ($row) use ($selection) {
                return wpbb_adaptive_candidate_id($row) === $selection;
            }));
            if (!$remaining) return new WP_Error('candidate_unavailable', 'This opportunity no longer qualifies. Review the current assessment.');
        }
        $next['selected'] = array_slice($remaining, 0, $limit);
        foreach ($next['selected'] as &$candidate) {
            $candidate['target_entries'] = wpbb_adaptive_target_entries($candidate['plan']);
        }
        unset($candidate);
        $next['remaining'] = max(0, count($remaining) - count($next['selected']));
        $next['results'] = [];
        foreach ($next['selected'] as $index => $candidate) {
            foreach (['baseline', 'exclude', 'exclude', 'baseline', 'baseline', 'exclude', 'recovery'] as $arm) {
                $next['tasks'][] = [$index, $arm];
            }
        }
        if (!$next['tasks']) {
            $next['state'] = 'complete';
            $next['finished'] = time();
            $next['message'] = 'No remaining candidates passed the trial gates for this scan.';
        }
    }
    return $next;
}

/** Keep only coarse change categories, never option values, URLs, or fingerprints. */
function wpbb_scan_changed_sections($before, $after) {
    $labels = [
        'site' => 'website address or environment',
        'wordpress' => 'WordPress, PHP or plugin version',
        'theme' => 'active theme',
        'plugins' => 'active plugins or versions',
        'runtime' => 'cache or runtime configuration',
        'site_changes' => 'content or storefront settings',
        'correction_integrations' => 'correction integration files',
    ];
    $changed = [];
    foreach ($labels as $key => $label) {
        if (($before[$key] ?? null) !== ($after[$key] ?? null)) $changed[] = $label;
    }
    return $changed;
}

/** Route order is presentation, while route identity and membership are evidence. */
function wpbb_scan_route_map_changed($before, $after) {
    ksort($before);
    ksort($after);
    return $before !== $after;
}

function wpbb_scan_record_drift(&$job, $sections, $routes_changed) {
    $changed = wpbb_scan_changed_sections($job['context_sections'] ?? [], $sections);
    if ($routes_changed) $changed[] = 'sampled pages or their URLs';
    $job['state'] = 'interrupted';
    $job['interruption'] = 'context_changed';
    $job['changed_areas'] = $changed;
    $job['message'] = $changed ? 'The scan stopped after detecting a change in ' . implode(', ', $changed) . '.'
        : 'The scan detected a change it could not attribute to a specific area.';
}

function wpbb_job_step_scan(&$job, $page, $mode, &$activity_state = null) {
    if ($mode === 'inventory') {
        $deep = [];
        foreach ($job['deep'] ?? [] as $label => $modes) {
            $deep[$label] = wpbb_deep_result($modes['light'] ?? ['profile' => null], $modes['instrumented'] ?? ['profile' => null]);
            foreach (['native', 'tick'] as $optional) {
                if (!empty($modes[$optional])) $deep[$label][$optional . '_probe'] = $modes[$optional];
            }
        }
        $report = wpbb_report([
            'performance' => wpbb_performance($job['ordinary'] ?? []),
            'deep_profile' => $deep ?: ['status' => 'Profiling agent unavailable'],
        ], static function ($phase) use (&$job) {
            wpbb_inventory_activity($job, $phase);
        });
        $sections = [];
        $ai_context = wpbb_lab_context(null, false, $sections);
        $current = $job['context'] === null ? null : $ai_context;
        $report['scan_context'] = $current;
        $routes_changed = false;
        if (!empty($job['route_fingerprints'])) {
            $routes = isset($job['route_budget']) || !empty($job['background'])
                ? wpbb_resolve_sampled_routes(array_keys($job['routes']))
                : wpbb_scan_routes();
            $after = wpbb_scan_route_fingerprints($routes);
            $routes_changed = wpbb_scan_route_map_changed($job['route_fingerprints'], $after);
            $route_changes = [];
            foreach ($job['route_fingerprints'] as $key => $fingerprint) {
                if (($after[$key] ?? null) !== $fingerprint) $route_changes[] = ['route' => $key, 'reason' => !isset($routes[$key]) ? 'route_unavailable' : ($routes[$key] !== ($job['routes'][$key] ?? null) ? 'url_changed' : 'identity_changed')];
            }
        }
        $job['change_evidence'] = function_exists('wpbb_scan_change_evidence') ? wpbb_scan_change_evidence($job) : ['coverage' => 'unavailable'];
        $report['configuration_changes'] = $job['change_evidence'];
        $report['configuration_changes']['route_changes'] = $route_changes ?? [];
        $report['scan_plan'] = wpbb_scan_plan_summary($job);
        $report['assessment_build'] = WPBB_BUILD;
        $report['scan_activity'] = array_values($job['activity_rows'] ?? []);
        $drift = $current !== $job['context'] || ($job['ai_context'] ?? null) !== $ai_context || $routes_changed;
        if ($drift) {
            $changed = wpbb_scan_changed_sections($job['context_sections'] ?? [], $sections);
            if ($routes_changed) $changed[] = 'sampled pages or their URLs';
            $report['configuration_changes']['outcome'] = 'measurements_saved_revalidation_required';
            $report['configuration_changes']['changed_areas'] = $changed;
            $report['scan_context'] = null;
            $report['ai_context'] = null;
            $report['diagnostic_only'] = true;
            $job['diagnostic_only'] = true;
            $job['investigate_after_scan'] = false;
            $job['review_done'] = true;
            $job['message'] = 'Measurements saved. Configuration changed during analysis; corrective investigation requires a fresh assessment.';
        } else {
            $report['configuration_changes']['outcome'] = 'context_check_passed';
            $report['ai_context'] = $ai_context;
        }
        $report['context_sections'] = $job['context_sections'] ?? [];
        $report['dashboard_job'] = $job['id'];
        $report['scan_route_fingerprints'] = $job['route_fingerprints'] ?? [];
        $report['scan_route_labels'] = $job['route_labels'] ?? [];
        $report['scan_route_classes'] = $job['route_classes'] ?? [];
        $report['scan_protected_routes'] = $job['protected_routes'] ?? [];
        $report['content_profile'] = $job['content_profile'] ?? [];
        $report['investigation_status'] = wpbb_profile_investigation_status($report, $job['routes']);
        $report['investigation_findings'] = wpbb_profile_investigation_findings($report, $job['routes']);
        unset($job['ordinary'], $job['deep'], $job['content_profile']);
        return $report;
    }
    $url = $job['routes'][$page];
    $activity_state = 'warning';
    if ($mode === 'ordinary') {
        $expanded = !in_array($page, ['home', 'shop'], true);
        $sample = wpbb_single_performance([$page => $url],
            $expanded || !empty($job['background']), $expanded ? 0 : 3)[$page];
        $job['ordinary'][$page]['samples'][] = $sample;
        $activity_state = ($sample['http_status'] ?? 0) !== 200 || !empty($sample['error_page_indicators']['wordpress_critical_error']) ? 'failed' : (($sample['elapsed_ms'] ?? 0) > 2000 ? 'warning' : 'complete');
    } elseif ($mode === 'content_profile') {
        $successes = wpbb_performance([$page => $job['ordinary'][$page] ?? ['samples' => []]])[$page]['success_count'];
        $profile = $successes >= 2 ? wpbb_content_profile_send($job, $page) : ['state' => 'unavailable', 'reason' => 'ordinary_requests_failed'];
        $job['content_profile'][$page] = $profile;
        $profile_state = $profile['state'] ?? '';
        $activity_state = $profile_state === 'measured' ? 'complete'
            : ($profile_state === 'interrupted' ? 'failed' : 'warning');
    } elseif (wpbb_agent_ready() && defined('AUTH_KEY')
        && ($mode !== 'native' || !empty($job['deep'][$page]['light']['profile']['native_profile']['available_engine']))
        && ($mode !== 'tick' || wpbb_lab_tick_module() !== null)) {
        $probe = wpbb_deep_probe($url, $mode);
        $job['deep'][$page][$mode] = $probe;
        $activity_state = !empty($probe['profile']) ? 'complete'
            : (empty($probe['http_status']) ? 'failed' : 'warning');
    }
    return null;
}

function wpbb_job_step_optimization(&$job, $index, $arm, &$activity_state = null) {
    $native = !empty($job['native']);
    $ready = $native ? wpbb_native_corrections_supported() : wpbb_optimization_ready();
    $routes = $native ? wpbb_resolve_sampled_routes(array_keys($job['routes'])) : wpbb_scan_routes();
    if (!$ready || wpbb_lab_context() !== $job['context']
        || (!empty($job['route_fingerprints']) && wpbb_scan_route_fingerprints($routes) !== $job['route_fingerprints'])) {
        $job['state'] = 'interrupted';
        $job['message'] = 'The site configuration changed. Run a fresh scan before continuing.';
        return;
    }
    $candidate = $job['selected'][$index];
    if (isset($candidate['scoped_fixture'])) {
        $report = get_option('wpbb_history', [])[0] ?? [];
        if (wpbb_scoped_browser_fixture($candidate, $report) !== $candidate['scoped_fixture']) {
            $job['state'] = 'interrupted';
            $job['message'] = 'The reviewed fixture or its route evidence changed. Run a fresh scan before retrying.';
            return;
        }
    }
    if (array_key_exists('target_entries', $candidate) && ($candidate['target_entries'] === null
        || wpbb_adaptive_target_entries($candidate['plan']) !== $candidate['target_entries'])) {
        $job['state'] = 'interrupted';
        $job['message'] = 'A target plugin entry file changed. Collect fresh evidence before retrying.';
        return;
    }
    $url = $job['routes'][$candidate['page']];
    $pair = isset($candidate['standalone']);
    if ($pair) {
        $graph = wpbb_adaptive_dependency_graph(wpbb_lab_plugin_requirements(get_option('active_plugins', [])));
        if (wpbb_adaptive_dependency_issue($graph, $candidate['plan']['plugins']) !== '') {
            $job['state'] = 'interrupted';
            $job['message'] = 'An active dependency changed. Run a fresh scan before comparing these corrections.';
            return;
        }
    }
    $plan = $candidate['standalone'][$arm] ?? $candidate['plan'];
    if ($pair && isset($candidate['standalone'][$arm])) $plan['retain'] = $candidate['standalone'][$arm === 'a' ? 'b' : 'a'];
    $exclude = in_array($arm, ['a', 'b', 'exclude'], true);
    $sample = $native ? wpbb_content_profile_send($job, $candidate['page'], true)
        : wpbb_lab_sample($url, $exclude ? 'exclude' : 'baseline', true, null, $plan);
    $activity_state = empty($sample['valid']) ? 'failed' : 'complete';
    $job['samples'][$arm][] = $sample;
    if (empty($sample['valid']) || $arm === 'recovery') {
        if (empty($sample['valid'])) {
            $result = ['status' => 'rejected', 'reason' => 'The signed request failed its HTTP, PHP or correction proof. Remaining samples for this trial were skipped.'];
        } elseif ($pair) {
            $result = wpbb_optimization_evaluate_pair($job['samples']);
        } else {
            $asset_trial = isset($candidate['scoped_fixture']) && in_array($candidate['kind'], ['scripts', 'styles'], true);
            if ($native && ($candidate['native_entry']['strategy'] ?? null) === 'wpforms_assets') $asset_trial = true;
            $result = wpbb_optimization_evaluate($job['samples'], $asset_trial);
            if ($native && $result['status'] === 'awaiting_browser') {
                $result['reason'] = $asset_trial
                    ? 'Repeated signed checks passed. Desktop and mobile must confirm lower asset transfer before approval.'
                    : 'Repeated signed requests and the recovery check passed. Desktop and mobile verification are required before approval.';
            }
        }
        $job['results'][] = $result + $candidate + ['samples' => $job['samples'], 'utc' => gmdate('c')];
        unset($job['samples']);
        $job['position'] = $pair ? count($job['tasks']) - 1 : ($index + 1) * 7 - 1;
    }
}

/** Report the frozen task plan without exposing URLs, titles or post IDs. */
function wpbb_scan_plan_summary($job) {
    if (($job['type'] ?? '') !== 'scan') return [];
    $counts = [];
    foreach ($job['tasks'] ?? [] as $task) {
        $mode = $task[1];
        $counts[$mode] = ($counts[$mode] ?? 0) + 1;
    }
    $classes = array_count_values(array_values($job['route_classes'] ?? []));
    return ['route_budget' => (int) ($job['route_budget'] ?? WPBB_ROUTE_BUDGET),
        'routes' => count($job['routes'] ?? []), 'route_classes' => $classes,
        'checks' => $counts, 'total' => count($job['tasks'] ?? []),
        'origin' => $job['scan_origin'] ?? 'unspecified',
        'protected_route_classes' => array_values($job['protected_routes'] ?? [])];
}

function wpbb_job_progress($job) {
    $status = $job['state'] ?? 'idle';
    if ($status === 'running' && $job['expires'] <= time()) $status = 'expired';
    if ($status === 'publishing') {
        $status = $job['expires'] <= time() && $job['lease'] <= time() ? 'save_failed' : 'running';
    }
    $counts = array_count_values(array_column($job['results'] ?? [], 'status'));
    $activity = wpbb_job_activity($job, $status);
    $id = wpbb_investigation_id($job['id'] ?? null);
    $stopped_download = $id && ($job['type'] ?? '') === 'scan' && in_array($status, ['interrupted', 'expired', 'cancelled', 'save_failed'], true)
        ? wp_nonce_url(add_query_arg('job_id', rawurlencode($id),
            admin_url('admin-post.php?action=wpbb_export_stopped_scan')), 'wpbb_export_stopped_' . $id)
        : '';
    $plan = wpbb_scan_plan_summary($job);
    $plan_text = $plan ? sprintf('%d pages (maximum %d); %d response checks, %d other checks. Source: %s.', $plan['routes'], $plan['route_budget'], $plan['checks']['ordinary'] ?? 0, $plan['total'] - ($plan['checks']['ordinary'] ?? 0), $plan['origin']) : '';
    return [
        'planText' => $plan_text,
        'stoppedScanUrl' => html_entity_decode($stopped_download, ENT_QUOTES, 'UTF-8'),
        'id' => $job['id'] ?? '', 'type' => $job['type'] ?? '', 'state' => $status,
        'activity' => $activity,
        'activityRows' => wpbb_job_activity_rows($job, $status, $activity),
        'done' => $job['position'] ?? 0, 'total' => count($job['tasks'] ?? []),
        'candidates' => $job['candidate_count'] ?? 0, 'eligible' => $job['eligible_count'] ?? 0,
        'later' => $job['remaining'] ?? 0, 'selected' => count($job['selected'] ?? []), 'experiments' => count($job['results'] ?? []),
        'rejected' => ($counts['rejected'] ?? 0) + ($counts['inconclusive'] ?? 0),
        'awaiting' => $counts['awaiting_browser'] ?? 0,
        'verified' => $counts['recommended'] ?? 0, 'message' => $job['message'] ?? '',
    ];
}

function wpbb_job_schedule($job, $delay = 1) {
    if (!empty($job['background']) && wpbb_job_progress($job)['state'] === 'running'
        && !wp_next_scheduled(WPBB_JOB_CRON, [$job['id']])) {
        wp_schedule_single_event(time() + $delay, WPBB_JOB_CRON, [$job['id']]);
    }
}

function wpbb_job_unschedule($id) {
    wp_clear_scheduled_hook(WPBB_JOB_CRON, [$id]);
}

function wpbb_job_save_start($raw, $previous, $next) {
    if (!wpbb_job_replace($raw, $next)) return false;
    if (!empty($previous['background'])) wpbb_job_unschedule($previous['id']);
    wpbb_job_schedule($next);
    return true;
}

/**
 * Compare the job lease in the history write itself. A cancelled or expired
 * publisher cannot write a report after another request replaces its lease.
 */
function wpbb_job_store_history($previous, $history, $lease) {
    global $wpdb;
    $value = maybe_serialize($history);
    $updated = $previous === null
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap job state and lease-guarded report publication must be atomic and uncached.
        ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
            SELECT 'wpbb_history', %s, 'no' FROM {$wpdb->options}
            WHERE option_name = %s AND BINARY option_value = BINARY %s", $value, WPBB_JOB_OPTION, $lease))
        : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} AS target
            INNER JOIN {$wpdb->options} AS job ON job.option_name = %s AND BINARY job.option_value = BINARY %s
            SET target.option_value = %s WHERE target.option_name = 'wpbb_history'
            AND BINARY target.option_value = BINARY %s", WPBB_JOB_OPTION, $lease, $value, $previous));
    if ($updated !== 1) return false;
    wpbb_admin_option_invalidate('wpbb_history');
    return true;
}

function wpbb_job_complete_report($raw, $job) {
    wpbb_activity_record($job['activity_rows'], wpbb_job_step_activity($job, 'publish', 'complete'));
    unset($job['pending_report'], $job['publish_attempts']);
    $job['state'] = 'complete';
    $job['finished'] = time();
    $job['lease'] = 0;
    if (empty($job['diagnostic_only']) && !empty($job['investigate_after_scan']) && $job['expires'] > time()) {
        $next = wpbb_job_start('optimize', $job, '', !empty($job['assisted_review']) ? WPBB_JOB_TRIALS : 1);
        if (is_wp_error($next)) {
            $job['message'] = 'The scan was saved. ' . $next->get_error_message();
        } else {
            $next['activity_rows'] = $job['activity_rows'];
            $next['owner'] = $job['owner'];
            if (!empty($job['assisted_review'])) $next['assisted_review'] = true;
            if (isset($job['revalidate_correction'])) {
                $next['message'] = 'The scan was saved. Repeating measurements for the earlier correction.';
            }
            $next['message'] = $next['message'] ?? 'The scan was saved. Investigating the highest-ranked eligible opportunity.';
            $job = $next;
        }
    }
    if (!wpbb_job_replace($raw, $job)) return wpbb_job_read();
    if (defined('WPBB_REVALIDATION_CRON')) wpbb_revalidation_schedule();
    wpbb_job_schedule($job);
    return $job;
}

function wpbb_job_publish($raw, $job) {
    if ($job['lease'] > time()) return $job;
    $attempts = $job['publish_attempts'] ?? 0;
    $may_write = $attempts < WPBB_JOB_RETRIES && $job['expires'] > time();
    // Claim the job before reconciling History so a superseded writer cannot publish after the read.
    $job['lease'] = time() + WPBB_JOB_LEASE;
    $job['lease_id'] = bin2hex(random_bytes(8));
    if ($may_write) $job['publish_attempts'] = $attempts + 1;
    if (!wpbb_job_replace($raw, $job)) return wpbb_job_read();
    $leased = maybe_serialize($job);
    $history_raw = wpbb_admin_option_raw('wpbb_history');
    $history = maybe_unserialize($history_raw);
    $history = is_array($history) ? $history : [];
    if (in_array($job['id'], array_column($history, 'dashboard_job'), true)) {
        return wpbb_job_complete_report($leased, $job);
    }
    if ($may_write && wpbb_job_store_history($history_raw, array_slice(
        array_merge([$job['pending_report']], $history), 0, 5
    ), $leased)) {
        return wpbb_job_complete_report($leased, $job);
    }
    wpbb_activity_record($job['activity_rows'], wpbb_job_step_activity($job, 'publish', 'failed'));
    if (!$may_write || $job['publish_attempts'] >= WPBB_JOB_RETRIES) $job['state'] = 'save_failed';
    $job['lease'] = 0;
    return wpbb_job_replace($leased, $job) ? $job : wpbb_job_read();
}

function wpbb_job_advance($raw, $job) {
    if (($job['state'] ?? '') === 'publishing') return wpbb_job_publish($raw, $job);
    if (wpbb_job_progress($job)['state'] !== 'running' || $job['lease'] > time()) return $job;
    if (($job['step_attempts'] ?? 0) >= WPBB_JOB_RETRIES) {
        $job['state'] = 'interrupted';
        $job['message'] = 'The same step stopped repeatedly. Check the site and start a fresh investigation.';
        $job['finished'] = time();
        $job['lease'] = 0;
        return wpbb_job_replace($raw, $job) ? $job : wpbb_job_read();
    }
    if (!empty($job['lease']) && !empty($job['step_attempts'])) {
        wpbb_activity_record($job['activity_rows'], wpbb_job_step_activity($job, $job['position'], 'warning'));
    }
    $job['lease'] = time() + WPBB_JOB_LEASE;
    $job['lease_id'] = bin2hex(random_bytes(8));
    $job['step_attempts'] = ($job['step_attempts'] ?? 0) + 1;
    if (!wpbb_job_replace($raw, $job)) return wpbb_job_read();
    $leased = maybe_serialize($job);
    $report = null;
    $position = $job['position'];
    $activity_state = 'complete';
    try {
        [$item, $mode] = $job['tasks'][$job['position']];
        if ($job['type'] === 'scan') $report = wpbb_job_step_scan($job, $item, $mode, $activity_state);
        else wpbb_job_step_optimization($job, $item, $mode, $activity_state);
    } catch (Throwable $error) {
        $activity_state = 'failed';
        $report = null;
        $job['state'] = 'interrupted';
        $job['message'] = 'The current step could not finish. Check the site diagnostics and start again.';
    }
    if ($job['state'] === 'interrupted' && $activity_state !== 'failed') $activity_state = 'warning';
    for ($skipped = $position + 1; $skipped <= $job['position']; $skipped++) {
        wpbb_activity_record($job['activity_rows'], wpbb_job_step_activity($job, $skipped, 'warning'));
    }
    if (($mode ?? '') !== 'inventory') wpbb_activity_record($job['activity_rows'], wpbb_job_step_activity($job, $position, $activity_state));
    $job['position']++;
    if ($job['position'] >= count($job['tasks']) && $job['state'] === 'running') {
        if ($report !== null) {
            $job['state'] = 'publishing';
            $job['pending_report'] = $report;
        } elseif ($job['type'] === 'scan') {
            $job['state'] = 'interrupted';
            $job['message'] = 'The scan processed its checks but produced no complete report.';
        } else {
            $job['state'] = 'complete';
        }
    }
    if ($job['state'] !== 'running') {
        $job['finished'] = time();
        if ($job['type'] === 'scan' && $job['state'] === 'interrupted' && function_exists('wpbb_scan_change_evidence')) {
            $job['change_evidence'] = $job['change_evidence'] ?? wpbb_scan_change_evidence($job);
        }
    }
    $job['lease'] = 0;
    unset($job['step_attempts']);
    if (!wpbb_job_replace($leased, $job)) return wpbb_job_read();
    return $job['state'] === 'publishing' ? wpbb_job_publish(maybe_serialize($job), $job) : $job;
}

add_action(WPBB_JOB_CRON, static function ($id) {
    if (!wpbb_investigation_id($id)) return;
    $raw = wpbb_job_raw();
    $job = maybe_unserialize($raw);
    if (!empty($job['background']) && $id === ($job['id'] ?? null)
        && (wpbb_job_progress($job)['state'] === 'running' || $job['state'] === 'publishing')) {
        // WordPress removes this single event before dispatching it. Leave a retry before claiming work.
        $previous_position = $job['position'];
        wpbb_job_schedule($job, MINUTE_IN_SECONDS);
        $job = wpbb_job_advance($raw, $job);
    } else {
        wpbb_job_unschedule($id);
        return;
    }
    if ($id !== ($job['id'] ?? null) || wpbb_job_progress($job)['state'] !== 'running') {
        wpbb_job_unschedule($id);
    } elseif ($job['state'] === 'running' && $job['position'] > $previous_position) {
        // A successful step can yield to the next visitor-triggered cron pass. Stalled workers keep the retry delay.
        wpbb_job_unschedule($id);
        wpbb_job_schedule($job);
    }
});

function wpbb_revalidation_needed($report, &$changed = []) {
    $previous = $report['ai_context'] ?? $report['scan_context'] ?? null;
    if (!is_string($previous)) return null;
    $context = wpbb_lab_context(null, false, $sections);
    if ($context === null || $context === $previous) return null;
    if (!empty($report['context_sections']) && is_array($sections)) {
        $changed = array_keys(array_diff_assoc($sections, $report['context_sections']));
    }
    return $context;
}

if (defined('WPBB_REVALIDATION_CRON')) {
    add_action(WPBB_REVALIDATION_CRON, static function () {
        if (!wpbb_revalidation_supported()) return;
        $history = get_option('wpbb_history', []);
        if (empty($history[0])) return;
        wpbb_revalidation_schedule();
        $context = wpbb_revalidation_needed($history[0]);
        if ($context === null) return;
        $raw = wpbb_job_raw();
        $previous = maybe_unserialize($raw);
        $previous = is_array($previous) ? $previous : [];
        if (!empty($previous['diagnostic_only']) || wpbb_scan_needs_restart($previous) || ($previous['revalidation_context'] ?? null) === $context) return;

        $correction = wpbb_revalidation_correction();
        $next = wpbb_job_start('scan', $previous, '', WPBB_JOB_TRIALS, WPBB_ROUTE_BUDGET);
        if (is_wp_error($next) || $next['ai_context'] !== $context) return;
        $next['scan_origin'] = 'scheduled_revalidation';
        $next['owner'] = $previous['owner'] ?? 0;
        $next['revalidation_context'] = $context;
        $next['message'] = 'Website changes made previous findings historical. A follow-up diagnostic scan is running.';
        if ($correction) {
            $next['investigate_after_scan'] = true;
            $next['revalidate_correction'] = $correction;
            $next['message'] = 'Website changes made the earlier correction historical. GTG AdminLogic will repeat its page tests.';
        }
        wpbb_job_save_start($raw, $previous, $next);
    });
}

function wpbb_revalidation_correction() {
    if (!wpbb_native_corrections_supported()) return null;
    require_once __DIR__ . '/native-verification.php';
    $key = wpbb_native_worker_key();
    if (!$key) return null;
    $key_id = hash('sha256', $key);
    $state = get_option(WPBB_NATIVE_VERIFICATION, []);
    $receipts = wpbb_native_verifier_receipts($state);
    $selected = get_option(WPBB_NATIVE_RULE, [])['id'] ?? '';
    $receipts = ($selected && isset($receipts[$selected]) ? [$selected => $receipts[$selected]] : []) + $receipts;
    foreach ($receipts as $receipt) {
        if (($receipt['state'] ?? null) !== 'passed' || ($receipt['worker'] ?? null) !== $key_id) continue;
        $scope = array_intersect_key($receipt['scope'], array_flip(['page', 'path', 'entry']));
        $scope['entry'] = array_intersect_key($scope['entry'], array_flip(['name', 'hook', 'priority', 'class', 'source']));
        return $scope;
    }
    return null;
}

function wpbb_dashboard_post_allowed($nonce) {
    if (!current_user_can('manage_options') || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'POST'
        || !is_string($_POST['_wpnonce'] ?? null)
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), $nonce)) return false;
    $origin = $_SERVER['HTTP_ORIGIN'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') return false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    if ($origin === '') return true;
    $site = wp_parse_url(admin_url());
    $expected = $site['scheme'] . '://' . $site['host'] . (isset($site['port']) ? ':' . $site['port'] : '');
    return $origin === $expected;
}

function wpbb_job_response($job, $message = '', $code = 200) {
    $tab = ($job['type'] ?? '') === 'optimize' ? 'corrective' : 'overview';
    if (is_string($_POST['wpbb_json'] ?? null)) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action.
        $progress = wpbb_job_progress($job);
        if ($code < 400) $progress['headerActivity'] = wpbb_dashboard_activity($progress);
        if ($message !== '') $progress['message'] = $message;
        wp_send_json($progress, $code);
    }
    if ($code >= 400) wp_die(esc_html($message), 'GTG AdminLogic', ['response' => absint($code), 'back_link' => true]);
    wp_safe_redirect(admin_url('admin.php?page=wpblackbox&tab=' . $tab));
    exit;
}

add_action('admin_post_wpbb_scoped_browser_queue', static function () {
    $job = isset($_POST['job_id']) && is_string($_POST['job_id']) ? wpbb_investigation_id(sanitize_text_field(wp_unslash($_POST['job_id']))) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action.
    $index = isset($_POST['trial_index']) && is_string($_POST['trial_index']) ? wp_unslash($_POST['trial_index']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    if (!$job || !preg_match('/^[0-5]$/D', $index) || !wpbb_lab_policy_admin_allowed()
        || !wpbb_dashboard_post_allowed('wpbb_scoped_browser_queue_' . $job . '_' . $index)) {
        wp_die('Forbidden', '', ['response' => 403]);
    }
    if (!wpbb_scoped_browser_queue($job, (int) $index)) {
        wp_die('The browser request could not be queued. Reopen the investigation and review the current verification status.',
            'GTG AdminLogic', ['response' => 409, 'back_link' => true]);
    }
    wp_safe_redirect(wpbb_investigation_url($job, (int) $index));
    exit;
});

add_action('admin_post_wpbb_dashboard_job', static function () {
    if (!wpbb_dashboard_post_allowed('wpbb_dashboard_job')) wpbb_job_response([], 'Your administrator session or request could not be verified. Reload GTG AdminLogic and try again.', 403);
    $command = isset($_POST['command']) && is_string($_POST['command']) ? wp_unslash($_POST['command']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $id = isset($_POST['job_id']) && is_string($_POST['job_id']) ? wp_unslash($_POST['job_id']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $raw = wpbb_job_raw();
    $job = maybe_unserialize($raw);
    $job = is_array($job) ? $job : [];
    if ($command === 'status') {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by wpbb_dashboard_post_allowed above.
        $view = isset($_POST['wpbb_view']) && is_string($_POST['wpbb_view']) ? sanitize_key(wp_unslash($_POST['wpbb_view'])) : '';
        $progress = wpbb_job_progress($job);
        $progress['headerActivity'] = wpbb_dashboard_activity($progress);
        if (in_array($view, ['assessment', 'improvements'], true) && function_exists('wpbb_experience_summary')) {
            $report = wpbb_redact_diagnostic_logs(get_option('wpbb_history', [])[0] ?? null);
            $progress['stage'] = wpbb_experience_flow($report, $job);
            $level = ob_get_level();
            $owns_buffer = true;
            ob_start(static function ($output, $phase) use (&$owns_buffer) {
                if ($phase & PHP_OUTPUT_HANDLER_FINAL) $owns_buffer = false;
                return $output;
            });
            try {
                if ($view === 'assessment') wpbb_experience_summary($report, $job);
                else wpbb_experience_improvements($report, $job);
                if ($owns_buffer && ob_get_level() === $level + 1) {
                    $progress['html'] = ob_get_contents();
                }
            } finally {
                if ($owns_buffer && ob_get_level() === $level + 1) ob_end_clean();
            }
        }
        wp_send_json($progress);
    }
    if (in_array($command, ['scan', 'optimize', 'scan_then_investigate', 'combine'], true)) {
        $selection = $_POST['candidate'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        $limit = $_POST['trial_limit'] ?? (string) WPBB_JOB_TRIALS; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        $route_limit = $_POST['route_limit'] ?? (string) WPBB_ROUTE_BUDGET; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        $selection = is_string($selection) ? wp_unslash($selection) : null;
        $limit = is_string($limit) ? wp_unslash($limit) : null;
        $route_limit = is_string($route_limit) ? wp_unslash($route_limit) : null;
        if (!is_string($selection) || !preg_match('/^(?:[a-f0-9]{64})?$/D', $selection)
            || !is_string($limit) || !in_array($limit, array_map('strval', range(1, WPBB_JOB_TRIALS)), true)
            || !is_string($route_limit) || !in_array($route_limit, array_map('strval', WPBB_ROUTE_BUDGETS), true)) {
            wpbb_job_response($job, 'The investigation selection is invalid.', 400);
        }
        $assisted = $_POST['wpbb_assisted'] ?? '0'; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        $assisted = is_string($assisted) ? wp_unslash($assisted) : null;
        if (!in_array($assisted, ['0', '1'], true)) {
            wpbb_job_response($job, 'The investigation selection is invalid.', 400);
        }
        $automatic = $command === 'scan_then_investigate' || ($command === 'scan' && $assisted === '1');
        $can_investigate = $automatic && (wpbb_optimization_ready() || wpbb_native_corrections_supported());
        if ($command === 'scan_then_investigate' && !$can_investigate) {
            wpbb_job_response($job, 'Verified corrective trials are unavailable with the current runtime or page-cache configuration. Diagnostic findings remain available; no correction was applied.', 409);
        }
        $next = wpbb_job_start($automatic ? 'scan' : $command, $job, $selection, (int) $limit, (int) $route_limit);
        if (is_wp_error($next)) wpbb_job_response($job, $next->get_error_message(), 409);
        if ($next['type'] === 'scan') $next['scan_origin'] = 'manual';
        if ($can_investigate) $next['investigate_after_scan'] = true;
        if ($can_investigate && $command === 'scan') $next['assisted_review'] = true;
        if (!wpbb_job_save_start($raw, $job, $next)) wpbb_job_response($job, 'Another request changed this investigation. Reload its progress.', 409);
        wpbb_job_response($next);
    }
    if (!in_array($command, ['step', 'cancel'], true) || !preg_match('/^[a-f0-9]{32}$/D', $id) || $id !== ($job['id'] ?? null)) {
        wpbb_job_response($job, 'This investigation has changed. Reload the dashboard for its current status.', 409);
    }
    $state = wpbb_job_progress($job)['state'];
    if (!in_array($state, ['running', 'save_failed'], true)) wpbb_job_response($job);
    if ($command === 'cancel') {
        if ($job['state'] === 'publishing' && $state === 'running') {
            wpbb_job_response($job, 'The investigation is saving its results. Resume to finish saving.', 409);
        }
        if ($state === 'save_failed') {
            $history = maybe_unserialize(wpbb_admin_option_raw('wpbb_history'));
            if (is_array($history) && in_array($id, array_column($history, 'dashboard_job'), true)) {
                $next = wpbb_job_complete_report($raw, $job);
                if (!empty($job['background'])
                    && ($id !== ($next['id'] ?? null) || wpbb_job_progress($next)['state'] !== 'running')) {
                    wpbb_job_unschedule($id);
                }
                wpbb_job_response($next);
            }
        }
        $job['state'] = 'cancelled';
        $job['finished'] = time();
        if (($job['type'] ?? '') !== 'scan') unset($job['samples'], $job['ordinary'], $job['deep'], $job['content_profile']);
        if (($job['type'] ?? '') === 'scan' && is_array($job['pending_report'] ?? null)) {
            $job['stopped_report'] = wpbb_diagnostic_export($job['pending_report'], [], true);
        }
        unset($job['pending_report'], $job['publish_attempts']);
        if (!wpbb_job_replace($raw, $job)) wpbb_job_response($job, 'The current step changed. Try cancelling again.', 409);
        if (!empty($job['background'])) wpbb_job_unschedule($id);
        wpbb_job_response($job);
    }
    if ($state === 'save_failed') {
        $job['state'] = 'publishing';
        $job['expires'] = time() + WPBB_JOB_DURATION;
        $job['lease'] = 0;
        $job['publish_attempts'] = 0;
        if (!wpbb_job_replace($raw, $job)) wpbb_job_response(wpbb_job_read());
        $raw = maybe_serialize($job);
    }
    wpbb_job_schedule($job);
    $next = wpbb_job_advance($raw, $job);
    if (!empty($job['background']) && ($id !== ($next['id'] ?? null) || wpbb_job_progress($next)['state'] !== 'running')) {
        wpbb_job_unschedule($id);
    }
    wpbb_job_response($next);
});
