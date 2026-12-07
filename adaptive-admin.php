<?php
if (!defined('ABSPATH')) exit;

function wpbb_adaptive_policy_evidence($row, $result) {
    $browser = $row['browser'] ?? [];
    $plan = wpbb_lab_plan($row['plan'] ?? null);
    $combined = ($browser['kind'] ?? null) === 'combined_chrome';
    if (!$plan || wpbb_scoped_browser_plan_reserved($plan) || !is_array($browser) || ($browser['schema'] ?? null) !== 1 || ($browser['status'] ?? null) !== 'passed'
        || (!$combined && ($browser['kind'] ?? null) !== 'isolated_chrome')) return null;
    $browser_time = wpbb_investigation_receipt_stamp($browser['utc'] ?? null);
    $now = time();
    if (!$browser_time || $browser_time < $now - DAY_IN_SECONDS) return null;
    $job = wpbb_job_read();
    $job_id = $browser['job'] ?? null;
    if (!is_string($job_id) || !preg_match('/^[a-f0-9]{32}$/D', $job_id)) return null;
    $report = get_option('wpbb_history', [])[0] ?? [];
    $context = $result['context'] ?? null;
    if (!$context || ($report['scan_context'] ?? null) !== $context) return null;
    $page = $row['page'] ?? '';
    $routes = wpbb_scan_routes();
    $url = $routes[$page] ?? '';
    $route = wpbb_scan_route_fingerprints(array_intersect_key($routes, [$page => true]))[$page] ?? null;
    $request = $report['deep_profile'][$page]['profile']['adaptive_usage']['request'] ?? [];
    if (!$url || wpbb_optimization_path($url) !== $plan['path'] || ($request['audience'] ?? null) !== 'anonymous'
        || !is_string($route) || $route !== ($report['scan_route_fingerprints'][$page] ?? null)) return null;
    $class = $request['class'] ?? 'unknown';
    if (!is_string($class)) return null;
    $scope = wpbb_adaptive_early_request(['REQUEST_URI' => $plan['path'], 'REQUEST_METHOD' => 'GET'], [], [], [$plan['path'] => $class]);
    if (!$scope['eligible']) return null;
    if ($combined) {
        $id = wpbb_investigation_id($browser['id'] ?? null);
        $proof = $id ? wpbb_scoped_browser_jobs()[$id] ?? [] : [];
        if (!$proof || wpbb_combined_browser_recommendation($proof) !== $row) return null;
    }
    foreach (array_merge([$job], $job['archive'] ?? []) as $batch) {
        if (($batch['id'] ?? null) !== $job_id || ($batch['context'] ?? null) !== $context
            || ($batch['route_fingerprints'][$page] ?? null) !== $route) continue;
        foreach ($batch['results'] ?? [] as $trial) {
            $trial_time = wpbb_investigation_receipt_stamp($trial['utc'] ?? null);
            if (isset($trial['scoped_fixture']) || (($trial['kind'] ?? null) === 'combination') !== $combined
                || ($combined && ($batch['results'][$proof['index']] ?? []) !== $trial)
                || ($trial['status'] ?? null) !== 'awaiting_browser' || ($trial['page'] ?? null) !== $page
                || ($trial['plan'] ?? null) !== $plan || ($trial['metrics'] ?? []) != ($row['metrics'] ?? [])
                || !$trial_time || $trial_time < $now - DAY_IN_SECONDS || $trial_time > $browser_time
                || !is_array($trial['target_entries'] ?? null) || wpbb_adaptive_target_entries($plan) !== $trial['target_entries']) continue;
            return ['route_class' => $class, 'target_entries' => $trial['target_entries'], 'evidence' => [
                'trial' => $job_id, 'trial_utc' => gmdate('c', $trial_time), 'browser_utc' => gmdate('c', $browser_time),
                'browser' => 'isolated_chrome', 'metrics' => $trial['metrics'],
                'benefit_ms' => $trial['gain_ms'], 'scope' => 'exact_anonymous_get',
                'conditions' => 'original_request_context', 'rollback' => 'disable_rule',
            ]];
        }
    }
    return null;
}

add_action('admin_post_wpbb_adaptive_toggle', static function () {
    if (!wpbb_lab_policy_admin_allowed() || !wpbb_dashboard_post_allowed('wpbb_adaptive_toggle')) {
        wp_die('Forbidden', '', ['response' => 403]);
    }
    // These fields follow the capability, POST method, nonce and origin checks above.
    // phpcs:disable WordPress.Security.NonceVerification.Missing
    $mode = isset($_POST['mode']) && is_string($_POST['mode']) ? wp_unslash($_POST['mode']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $revision = isset($_POST['revision']) && is_string($_POST['revision']) ? wp_unslash($_POST['revision']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    // phpcs:enable WordPress.Security.NonceVerification.Missing
    if (!in_array($mode, ['on', 'off'], true) || !preg_match('/^[0-9]{1,18}$/D', $revision)) wpbb_lab_policy_admin_redirect('rejected', true);
    $stored = get_option(WPBB_LAB_POLICY_OPTION, null);
    $set = wpbb_adaptive_policy_set($stored);
    if ($revision !== (string) ($set['revision'] ?? 0) || ($stored && !$set && ($stored['schema'] ?? null) !== 1)) {
        wpbb_lab_policy_admin_redirect('rejected', true);
    }
    $changed = wpbb_adaptive_policy_toggle($stored, $mode === 'on');
    if ($changed) {
        foreach ($set['rules'] ?? [] as $record) wpbb_lab_policy_log('suspended', $record, 'adaptive_disabled');
        if (($stored['schema'] ?? null) === 1) wpbb_lab_policy_log('disabled', $stored, 'adaptive_disabled');
    }
    wpbb_lab_policy_admin_redirect($changed ? ($mode === 'on' ? 'enabled' : 'disabled') : 'rejected', true);
});

function wpbb_adaptive_assessment($report) {
    static $assessment = null;
    if ($assessment !== null) return $assessment;
    $routes = wpbb_scan_routes();
    $trials = $report ? wpbb_optimization_discover($report, $routes) : [];
    $current = $report && wpbb_optimization_ready()
        && ($report['scan_context'] ?? '') === wpbb_lab_context()
        && strtotime($report['generated_utc'] ?? '') >= time() - DAY_IN_SECONDS;
    return $assessment = [
        'routes' => $routes, 'matrix' => wpbb_adaptive_usage_matrix($report ?? []),
        'report_current' => $current, 'trials' => $trials, 'verified' => wpbb_intelligence_result(),
        'graph' => wpbb_adaptive_dependency_graph(wpbb_lab_plugin_requirements(get_option('active_plugins', []))),
    ];
}

function wpbb_adaptive_rule_states($stored, $set, $blocked) {
    $states = [];
    $rules = $set['rules'] ?? [];
    if (!$set && ($stored['schema'] ?? null) === 1) {
        $path = $stored['plan']['path'] ?? '';
        $rules[is_string($path) ? $path : ''] = $stored;
    }
    foreach ($rules as $path => $record) {
        $state = wpbb_lab_policy_state($record, WPBB_VERSION);
        $eligible = !isset($record['route_class']) || wpbb_adaptive_early_request(
            ['REQUEST_URI' => $path, 'REQUEST_METHOD' => 'GET'], [], [], [$path => $record['route_class']]
        )['eligible'];
        if ($state === 'stale' || ((!$eligible || $blocked) && in_array($state, ['active', 'pending'], true))) {
            $state = 'suspended';
        }
        $states[$path] = $state;
    }
    return $states;
}

function wpbb_adaptive_status($verified = null) {
    $prepared = wpbb_lab_policy_allowed();
    $stored = get_option(WPBB_LAB_POLICY_OPTION, null);
    $set = wpbb_adaptive_policy_set($stored);
    $emergency = wpbb_lab_policy_emergency_stop();
    $invalid = $stored !== null && !$set && wpbb_lab_policy_state($stored, null) === 'invalid';
    if ($emergency) $execution = 'Disabled by the emergency stop.';
    elseif ($set && !$set['enabled']) $execution = 'Disabled by an administrator.';
    elseif (!$prepared) $execution = 'This site’s current settings pause automated corrections.';
    elseif (PHP_SAPI !== 'cli-server') $execution = 'Execution requires the isolated lab runtime.';
    elseif (wpbb_lab_page_cache_configured()) $execution = 'Execution is paused while full-page caching is configured.';
    elseif (!get_option('wpbb_agent_enabled')) $execution = 'Execution is paused while the profiling agent is disabled.';
    elseif ($invalid) $execution = 'Saved policy data is invalid. Execution is paused.';
    else $execution = '';
    $states = wpbb_adaptive_rule_states($stored, $set, $execution !== '');
    $counts = array_count_values($states);
    $proofs = $proof_routes = $approvals = $routes = [];
    if ($prepared) {
        $verified = $verified ?? wpbb_intelligence_result();
        foreach ($verified['candidates'] ?? [] as $index => $row) {
            if (($row['status'] ?? '') !== 'recommended') continue;
            $key = wpbb_lab_policy_candidate_key($row, $verified);
            if (!$key || !wpbb_adaptive_policy_evidence($row, $verified)) continue;
            $path = $row['plan']['path'];
            $proofs[$index] = true;
            $proof_routes[$path] = $proof_routes[$path] ?? $index;
            if ($execution !== '') continue;
            if (!wpbb_lab_policy_approval_available($row, $verified, $stored, true)) continue;
            $proof_routes[$path] = $index;
            $approvals[$index] = $key;
            $routes[$path] = true;
        }
    }
    if ($execution === '') {
        $execution = ($counts['active'] ?? 0) > 0 ? 'Enforcing rules on eligible anonymous requests.' : 'No rules are currently enforced.';
    }
    $native = !$prepared && wpbb_native_corrections_supported();
    if (!$prepared) {
        $rule = get_option(WPBB_NATIVE_RULE, []);
        $state = wpbb_native_rule_state($rule);
        if ($state) $counts = [$state => 1];
    }
    if ($native) {
        $trial = wpbb_native_verified_trial();
        if ($trial) $proofs = [true];
        if (wpbb_native_approval_available($trial, $rule)) $routes = [$trial['scope']['path'] => true];
        $execution = $state === 'active' ? 'An approved correction is active for signed-out visitors.'
            : 'Tests are available when a site integration declares optional page work.';
    }
    return compact('prepared', 'native', 'stored', 'set', 'emergency', 'invalid', 'execution', 'states', 'counts', 'proofs', 'proof_routes', 'approvals', 'routes');
}

function wpbb_adaptive_status_view($status, $overview = false) {
    $counts = $status['counts'];
    echo '<section class="' . ($overview ? 'wpbb-card' : 'wpbb-panel') . '"><h2>GTG Adaptive Loading</h2>'
        . '<p class="wpbb-status">' . esc_html($status['prepared'] ? 'Prepared isolated lab' : ($status['native'] ? 'WordPress correction trials' : 'Assessment only')) . '</p>'
        . '<p>' . esc_html($status['execution']) . '</p>';
    echo '<dl class="wpbb-current-status">';
    wpbb_status_item('Active rules', $counts['active'] ?? 0);
    wpbb_status_item('Pending anonymous checks', $counts['pending'] ?? 0);
    if (!empty($counts['overdue'])) wpbb_status_item('Overdue checks', $counts['overdue']);
    wpbb_status_item('Suspended rules', $counts['suspended'] ?? 0);
    wpbb_status_item('Expired rules', $counts['expired'] ?? 0);
    wpbb_status_item('Current verified trials', count($status['proofs']));
    wpbb_status_item('Exact routes open for approval', count($status['routes']));
    echo '</dl>';
    if ($status['invalid']) echo '<p>Saved policy data could not be read.</p>';
    if ($status['proofs'] && !$status['routes']) echo '<p>Approval is unavailable for the current trial evidence.</p>';
    if ($overview) {
        echo '<p><a href="' . esc_url(wpbb_dashboard_url('adaptive')) . '">Review Adaptive Loading</a></p>';
    }
    echo '</section>';
}

function wpbb_adaptive_decision_notice($status, $action, $id, $event) {
    if ($action === 'rejected') return 'The change could not be applied. Check whether its test is still current and the duration is valid.';
    if ($id === null && $action === 'disabled' && ($status['set']['enabled'] ?? null) === false) {
        return 'Adaptive Loading is off. Approved changes are paused.';
    }
    if (!wpbb_investigation_id($id)) return '';
    if (!in_array($action, ['staged', 'checked', 'disabled'], true)) return '';
    foreach ($status['set']['rules'] ?? [] as $route => $record) {
        if (($record['id'] ?? null) !== $id) continue;
        if ($action === 'disabled') return '';
        $state = $status['states'][$route] ?? '';
        if ($state === 'active') return 'The tested change is active for this page.';
        if ($state === 'pending') return 'Checking the page before applying the change.';
        return 'The change is inactive. Review the latest test before applying it again.';
    }
    $route = $event['path'] ?? null;
    if (($event['id'] ?? null) !== $id || !is_string($route)) {
        return $action === 'checked' ? 'The change could not be confirmed. Review the current rules below.' : '';
    }
    if (in_array($status['states'][$route] ?? null, ['active', 'pending'], true)) return '';
    $reason = $event['reason'] ?? '';
    if ($action === 'disabled' && $reason === 'administrator_disabled') {
        return 'Change undone. This page has returned to normal loading.';
    }
    if ($action === 'checked' && $reason !== '' && $reason !== 'administrator_disabled') {
        return 'The page check failed. GTG AdminLogic undid the change. Review the test before trying again.';
    }
    return '';
}

function wpbb_adaptive_view($report, $job) {
    $assessment = wpbb_adaptive_assessment($report);
    $verified = $assessment['verified'];
    $names = wpbb_component_names($report ?? []);
    $status = wpbb_adaptive_status($verified);
    if (!$status['prepared']) {
        wpbb_native_view();
        echo '<details class="wpbb-panel"><summary>Advanced evidence and test controls</summary>';
        wpbb_adaptive_status_view($status);
        wpbb_scan_form();
        $latest = wpbb_investigation_dashboard_batches($job, $verified)[0]['results'] ?? [];
        foreach (array_slice($latest, 0, 12) as $row) wpbb_trial_view($row, $names);
        echo '</details>';
        return;
    }
    echo '<section class="wpbb-panel" id="wpbb-adaptive-recommendations"><h2>Recommended changes</h2>';
    $action = is_string($_GET['policy'] ?? null) ? wp_unslash($_GET['policy']) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only administrator view selection; no state mutation; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $rule = isset($_GET['rule']) ? (is_string($_GET['rule']) ? wp_unslash($_GET['rule']) : '') : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only administrator view selection; no state mutation; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $notice = wpbb_adaptive_decision_notice($status, $action, $rule, get_option(WPBB_LAB_POLICY_EVENT, []));
    if ($notice !== '') echo '<p role="status" data-wpbb-decision>' . esc_html($notice) . '</p>';
    $recommendations = array_filter($verified['candidates'] ?? [], static function ($row) { return ($row['status'] ?? '') === 'recommended'; });
    if (!$recommendations) echo '<p>No verified changes are ready to review. Run a site check or review the tests already underway.</p>';
    foreach ($recommendations as $index => $row) {
        $page = wpbb_page_name($row['page']);
        $plugins = $row['plan']['plugins'] ?? [];
        $label = $plugins ? implode(' and ', array_map(static function ($file) use ($names) {
            return wpbb_component_label($names, $file);
        }, $plugins)) : wpbb_component_label($names, $row['target']);
        echo '<article class="wpbb-card" id="wpbb-adaptive-recommendation-' . esc_attr($index) . '"><h3>'
            . esc_html($page . ' · ' . $label) . '</h3><p><b>' . esc_html($row['gain']) . '</b></p>';
        if (isset($status['approvals'][$index])) {
            echo '<p>This change applies when visitors open the tested page while signed out of the isolated lab. You can undo it from this screen.</p>';
            wpbb_lab_policy_approval_form($status['approvals'][$index], true);
        } elseif (isset($status['proofs'][$index])) {
            echo '<p>The test passed. Approval is currently unavailable for this page.</p>';
        } else {
            echo '<p>Run fresh checks before applying this change.</p>';
        }
        echo '<details><summary>What was tested</summary><p>' . esc_html($row['reason']) . '</p>';
        if (isset($row['plan']['path'])) echo '<p>Route <code>' . esc_html($row['plan']['path']) . '</code></p>';
        echo '</details></article>';
    }
    echo '</section>';
    if ($status['prepared']) wpbb_adaptive_rules_view($status);
    echo '<details class="wpbb-panel"><summary>Advanced evidence and test controls</summary>';
    wpbb_adaptive_status_view($status);
    if ($report) wpbb_adaptive_matrix($report, $assessment, $status['proofs']);
    wpbb_scan_form();
    echo '<h3>Optimization opportunities</h3>';
    if ($assessment['report_current']) wpbb_dashboard_job_form('optimize', 'Investigate opportunities', true, '', '', true);
    if (!$assessment['trials']) echo '<p>Run a site check to discover opportunities.</p>';
    foreach (array_slice($assessment['trials'], 0, 18) as $row) {
        wpbb_adaptive_opportunity($row, $assessment['report_current']);
    }
    echo '<h3>Investigation results</h3>';
    $latest = wpbb_investigation_dashboard_batches($job, $verified)[0]['results'] ?? [];
    if (!$latest) echo '<p>Completed trials and their outcomes will appear here.</p>';
    foreach (array_slice($latest, 0, 12) as $row) wpbb_trial_view($row, $names);
    echo '</details>';
}

function wpbb_adaptive_matrix($report, $assessment, $proofs) {
    $columns = ['home' => 'Homepage', 'shop' => 'Shop', 'product' => 'Product', 'cart' => 'Cart',
        'checkout' => 'Checkout', 'events' => 'Events', 'dealer_locator' => 'Dealer locator',
        'admin' => 'Administration', 'cron' => 'Background processing'];
    $verified = [];
    foreach (array_keys($proofs) as $index) {
        $candidate = $assessment['verified']['candidates'][$index];
        foreach ($candidate['plan']['plugins'] ?? [] as $file) $verified[$file][$candidate['page']] = true;
    }
    $candidates = [];
    foreach ($assessment['trials'] as $row) {
        if ($row['kind'] === 'plugin') $candidates[$row['target']][$row['page']] = $row;
    }
    $rows = [];
    foreach (array_slice($report['plugins'], 0, 100) as $plugin) {
        if (!$plugin['active']) continue;
        $file = $plugin['file'];
        $cells = [wpbb_plugin_display_name($file, $plugin['name'])];
        foreach (array_keys($columns) as $page) {
            $observed = $assessment['matrix'][$file][$page] ?? [];
            $candidate = $candidates[$file][$page] ?? [];
            $cells[] = isset($verified[$file][$page]) ? 'Trial verified'
                : (!empty($candidate['dependency_protected']) ? 'Protected'
                : (!empty($observed['signals']) ? 'Content reference observed'
                : (($candidate['status'] ?? '') === 'eligible' && $assessment['report_current'] ? 'Candidate for investigation'
                : (($observed['state'] ?? '') === 'observed_execution' ? 'Observed active'
                : ($observed ? 'Unresolved' : 'Not sampled')))));
        }
        $rows[] = $cells;
    }
    echo '<details><summary>Plugin loading matrix</summary>';
    wpbb_rows(array_merge(['Plugin'], array_values($columns)), $rows);
    echo '</details>';
}

function wpbb_adaptive_opportunity($row, $current) {
    $kinds = ['plugin' => 'Plugin', 'callback' => 'Function', 'styles' => 'Stylesheet', 'scripts' => 'JavaScript'];
    $name = $row['kind'] === 'plugin' ? wpbb_plugin_display_name($row['target'], $row['name']) : $row['name'];
    echo '<details><summary>' . esc_html($name . ' · ' . wpbb_page_name($row['page']) . ' · ' . $kinds[$row['kind']])
        . '</summary><p>' . esc_html($row['reason']) . '</p>';
    if (!empty($row['observation'])) {
        wpbb_rows(['Measured interval', 'Observed callback self time'], [[
            wpbb_metric($row['observation']['load_ms'] ?? null, ' ms'), wpbb_metric($row['observation']['self_ms'] ?? null, ' ms')
        ]]);
    }
    if ($current && $row['status'] === 'eligible') {
        wpbb_dashboard_job_form('optimize', 'Investigate this opportunity', false, '', wpbb_adaptive_candidate_id($row));
    }
    echo '</details>';
}

function wpbb_adaptive_rules_view($status) {
    $stored = $status['stored'];
    $set = $status['set'];
    echo '<section class="wpbb-panel" id="wpbb-adaptive-recovery"><h2>Manage and undo changes</h2>';
    if (($stored['schema'] ?? null) === 1) {
        wpbb_lab_policy_panel('', reset($status['states']) ?: 'invalid');
    } elseif (!$status['invalid'] && empty($set['rules'])) {
        echo '<p>No adaptive rules have been approved.</p>';
    }
    foreach ($set['rules'] ?? [] as $route => $record) {
        $state = $status['states'][$route];
        $benefit = is_numeric($record['evidence']['benefit_ms'] ?? null) ? $record['evidence']['benefit_ms'] . ' ms' : 'unavailable';
        echo '<details' . (in_array($state, ['pending', 'active'], true) ? ' open' : '') . '><summary>'
            . esc_html(wpbb_page_name($record['route_class']) . ' · ' . ucfirst($state))
            . '</summary><p>' . esc_html('Exact route ' . $route . ' · Reviewed improvement ' . $benefit . ' · Approval '
                . (is_int($record['created'] ?? null) ? gmdate('Y-m-d H:i', $record['created']) . ' UTC' : 'time unavailable')) . '</p>';
        if ($state === 'suspended' || $state === 'expired') {
            if (isset($status['proof_routes'][$route])) {
                echo '<p><a href="#wpbb-adaptive-recommendation-' . esc_attr(rawurlencode((string) $status['proof_routes'][$route]))
                    . '">Review the current trial and approval status for this route</a>.</p>';
            } else {
                echo '<p>Run a fresh scan and verify this route before approving a new rule.</p>';
            }
        }
        if ($state === 'pending') {
            echo '<p data-wpbb-policy-check="' . esc_attr($route) . '" role="status">Checking the anonymous page before activation…</p>';
        }
        if (wpbb_lab_policy_admin_allowed()) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
                . '<input type="hidden" name="action" value="wpbb_policy_disable">'
                . '<input type="hidden" name="policy_id" value="' . esc_attr($record['id']) . '">';
            wp_nonce_field('wpbb_policy_disable_' . $record['id']);
            submit_button('Undo this change', 'secondary', 'submit', false);
            echo '</form>';
        }
        echo '</details>';
    }
    echo '<h3>Recovery controls</h3>';
    if (wpbb_lab_policy_admin_allowed() && !$status['emergency'] && !$status['invalid']) {
        $enabled = $set['enabled'] ?? true;
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="wpbb_adaptive_toggle">'
            . '<input type="hidden" name="mode" value="' . esc_attr($enabled ? 'off' : 'on') . '">'
            . '<input type="hidden" name="revision" value="' . esc_attr($set['revision'] ?? 0) . '">';
        wp_nonce_field('wpbb_adaptive_toggle');
        submit_button($enabled ? 'Disable Adaptive Loading' : 'Enable new approvals', 'secondary', 'submit', false);
        echo '</form>';
    }
    $history = get_option(WPBB_LAB_POLICY_HISTORY, []);
    if (is_array($history) && $history) {
        echo '<details><summary>Policy history</summary>';
        $items = [];
        foreach ($history as $event) {
            if (!is_array($event)) continue;
            $items[] = [ucfirst($event['event'] ?? ''), $event['path'] ?? '', $event['utc'] ?? '', str_replace('_', ' ', $event['reason'] ?? '')];
        }
        wpbb_rows(['Event', 'Route', 'Recorded', 'Reason'], $items);
        echo '</details>';
    }
    echo '</section>';
}

function wpbb_adaptive_plugin_view($report) {
    $assessment = wpbb_adaptive_assessment($report);
    $candidates = [];
    foreach ($assessment['trials'] as $row) {
        if ($row['kind'] === 'plugin') $candidates[$row['target']][] = $row;
    }
    $verified = [];
    foreach ($assessment['verified']['candidates'] ?? [] as $row) {
        if (($row['status'] ?? '') === 'recommended') $verified[$row['target']][] = wpbb_page_name($row['page']);
    }
    $names = wpbb_component_names($report);
    $plugins = array_slice($report['plugins'], 0, 250);
    usort($plugins, static function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
    echo '<section class="wpbb-panel" data-wpbb-plugins><h2>Plugin Intelligence Scorecards</h2>'
        . '<p><label>Search plugins <input type="search" data-wpbb-plugin-search></label> '
        . '<label>Show <select data-wpbb-plugin-filter><option value="">All plugins</option><option value="active">Active</option>'
        . '<option value="inactive">Inactive</option><option value="impact">Measured processing</option>'
        . '<option value="protected">Protected components</option><option value="candidate">Investigation opportunities</option>'
        . '<option value="verified">Verified opportunities</option></select></label> '
        . '<label>Sort <select data-wpbb-plugin-sort><option value="name">Name</option><option value="cost">Observed cost</option></select></label></p><div data-wpbb-plugin-list>';
    foreach ($plugins as $plugin) {
        $file = $plugin['file'];
        $rows = $candidates[$file] ?? [];
        $first = $rows[0] ?? null;
        $flags = [$plugin['active'] ? 'active' : 'inactive'];
        if ($first) $flags[] = 'impact';
        if (!empty($first['dependency_protected'])) $flags[] = 'protected';
        if ($rows && in_array('eligible', array_column($rows, 'status'), true)) $flags[] = 'candidate';
        if (isset($verified[$file])) $flags[] = 'verified';
        $name = wpbb_component_label($names, $file);
        echo '<details data-wpbb-plugin="' . esc_attr($name) . '" data-flags="' . esc_attr(implode(' ', $flags))
            . '" data-cost="' . esc_attr($first['score'] ?? 0) . '"><summary>' . esc_html($name . ' · ' . ucfirst($flags[0])) . '</summary>';
        wpbb_rows(['Version', 'Activation', 'Best observed cost signal'], [[
            $plugin['version'], ucfirst($flags[0]), $first ? wpbb_metric($first['score'], ' ms') : 'Unavailable'
        ]]);
        foreach (['requires' => 'Depends on', 'dependents' => 'Used by'] as $key => $label) {
            foreach ($assessment['graph'][$key][$file] ?? [] as $related => $source) {
                echo '<p>' . esc_html($label . ' ' . wpbb_component_label($names, $related) . ' (' . $source . ')') . '</p>';
            }
        }
        if (!empty($assessment['graph']['unresolved'][$file])) echo '<p>Some dependency relationships need review.</p>';
        foreach ($rows as $row) wpbb_adaptive_opportunity($row, $assessment['report_current']);
        if (isset($verified[$file])) echo '<p>' . esc_html('Verified opportunities on ' . implode(', ', $verified[$file])) . '</p>';
        if (!$rows) echo '<p>Request participation has limited coverage.</p>';
        echo '</details>';
    }
    echo '</div></section>';
}
