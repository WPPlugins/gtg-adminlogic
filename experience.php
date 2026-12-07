<?php
if (!defined('ABSPATH')) exit;

/** Present only conclusions supported by the saved samples. */
function wpbb_experience_findings($report) {
    $findings = [];
    $routes = $report['performance'] ?? [];
    $failed = array_sum(array_column($routes, 'failed_count'));
    $success = array_sum(array_column($routes, 'success_count'));
    if ($failed) {
        $findings[] = [
            'title' => 'Some page checks did not succeed', 'level' => $success ? 'Needs attention' : 'High priority',
            'discovery' => sprintf('%d page requests did not return a successful response during this analysis.', $failed),
            'why' => 'Visitors may have trouble opening the affected pages. This check does not establish the cause.',
            'next' => 'Check whether the problem repeats before changing the website.',
            'action' => 'GTG AdminLogic can repeat the page checks and compare them with this analysis.',
            'approval' => 'No approval is needed for analysis. Website changes require your approval.',
            'details' => 'performance',
        ];
    }
    $slow = [];
    foreach ($routes as $page => $route) {
        if (($route['success_count'] ?? 0) >= 2 && ($route['median_ms'] ?? 0) >= 2000) {
            $slow[] = wpbb_page_name($page, $report);
        }
    }
    if ($slow) {
        $findings[] = [
            'title' => 'Some pages took longer to respond', 'level' => 'Needs attention',
            'discovery' => sprintf('%d pages regularly took at least two seconds for the server to respond in this analysis.', count($slow)),
            'why' => 'Visitors can wait longer for those pages to begin appearing. This check measures the server response, and the cause is still unknown.',
            'next' => 'Check for eligible improvements on the affected pages.',
            'action' => 'GTG AdminLogic tests supported changes and shows the measured result and safety status before you decide.',
            'approval' => 'Tests require no approval. Applying a change requires your approval.',
            'details' => 'performance',
        ];
    }
    $overlaps = array_filter($report['investigation']['possible_overlap'] ?? [], static function ($group) {
        return count($group['plugins'] ?? []) > 1;
    });
    if ($overlaps) {
        $findings[] = [
            'title' => 'Some plugins may overlap', 'level' => 'Review when convenient',
            'discovery' => sprintf('%d groups of active plugins provide related capabilities.', count($overlaps)),
            'why' => 'Overlapping features can contribute to a conflict when they are configured to do the same work. The assessment did not confirm a conflict.',
            'next' => 'Check the related features under Plugins before deciding whether to change anything.',
            'action' => 'AdminLogic lists the related components and any recorded dependencies.',
            'approval' => 'Reading the evidence makes no website changes.',
            'details' => 'plugins',
        ];
    }
    $log = wpbb_diagnostic_error_evidence($report);
    $fatals = $log['activity']['last_24_hours']['fatal'] ?? null;
    if ($fatals) {
        $findings[] = [
            'title' => 'The website logged serious errors', 'level' => 'High priority',
            'discovery' => sprintf('%d serious errors were recorded in the sampled log during the preceding 24 hours.', $fatals),
            'why' => 'An error of this kind can interrupt a page or feature. A log entry alone does not prove a current outage.',
            'next' => 'Review the repeated errors first.',
            'action' => 'GTG AdminLogic can summarize the pattern and keep private log contents out of the report.',
            'approval' => 'No approval is needed to review. Repairing a plugin or theme is a separate decision.',
            'details' => 'errors',
        ];
    }
    $failed_tasks = (int) (array_column($report['action_scheduler'] ?? [], 'count', 'status')['failed'] ?? 0);
    if ($failed_tasks > 0) {
        $findings[] = [
            'title' => 'Some scheduled work has failed', 'level' => 'Needs attention',
            'discovery' => 'The saved analysis recorded failed background tasks.',
            'why' => 'Scheduled tasks can handle maintenance and integrations. A failed task needs review before anyone retries or removes it.',
            'next' => 'Check whether the failures are ongoing.',
            'action' => 'GTG AdminLogic can report the failures and help identify which integration owns them.',
            'approval' => 'Analysis requires no approval. GTG AdminLogic does not retry or remove these tasks automatically.',
            'details' => 'database',
        ];
    }
    $ownership = wpbb_database_ownership_summary($report);
    if (!empty($ownership['groups']['unidentified'])) {
        $findings[] = [
            'title' => 'Unidentified database tables', 'level' => 'Review when convenient',
            'discovery' => 'The analysis could not identify which feature owns these tables.',
            'why' => 'These tables may still be in use. Unknown ownership does not establish that they are unnecessary or safe to remove.',
            'next' => 'Keep the unidentified data until ownership is confirmed.',
            'action' => 'GTG AdminLogic can show known associations and protect unidentified data from cleanup.',
            'approval' => 'There is no cleanup recommendation for these tables.',
            'details' => 'database',
        ];
    }
    return $findings;
}

function wpbb_experience_key($item) {
    return hash('sha256', serialize([$item['page'] ?? '', $item['plan'] ?? [], $item['kind'] ?? '']));
}

function wpbb_experience_opportunities($report, $job, $status, $verified) {
    $items = [];
    $plans = [];
    $report_id = $report['dashboard_job'] ?? null;
    $report_time = $report['generated_utc'] ?? null;
    $available = wpbb_optimization_ready() || wpbb_native_corrections_supported();
    $batches = ($job['type'] ?? '') === 'optimize' ? [$job] : [];
    $current_batches = array_filter(array_merge($batches, $job['archive'] ?? []),
        static function ($batch) use ($report_id, $report_time) {
            return $report_time && ($batch['source_scan'] ?? null) === $report_time
                && (empty($batch['source_scan_id']) || $batch['source_scan_id'] === $report_id);
        });
    $current_ids = array_column($current_batches, 'id');
    $native_trials = $status['native'] ? wpbb_native_current_trials() : [];
    $receipts = $native_trials ? wpbb_native_verifier_receipts(get_option(WPBB_NATIVE_VERIFICATION, [])) : [];
    foreach ($verified['candidates'] ?? [] as $index => $row) {
        if (!isset($status['proofs'][$index]) || !in_array($row['browser']['job'] ?? null, $current_ids, true)) continue;
        $key = wpbb_experience_key($row);
        $state = $status['states'][$row['plan']['path'] ?? ''] ?? '';
        $items[$key] = ['row' => $row, 'state' => in_array($state, ['active', 'pending'], true) ? $state
            : (isset($status['approvals'][$index]) ? 'approval' : 'verified'), 'index' => $index];
        $plans[serialize($row['plan'] ?? [])] = true;
    }
    $rule = $native_trials ? get_option(WPBB_NATIVE_RULE, []) : [];
    $worker_key = $native_trials ? wpbb_native_worker_key() : null;
    $key_id = $worker_key ? hash('sha256', $worker_key) : null;
    foreach ($native_trials as $id => $trial) {
        $row = $trial['trial'];
        $receipt = $receipts[$id] ?? [];
        $receipt = $key_id && wpbb_native_verifier_matches($trial, $receipt, $key_id) ? $receipt : [];
        $state = ($rule['id'] ?? '') === $id ? wpbb_native_rule_state($rule) : '';
        $key = wpbb_experience_key($row);
        $plans[serialize($row['plan'] ?? [])] = true;
        if (in_array(wpbb_native_verifier_state($receipt), ['failed', 'expired'], true)
            && !wpbb_native_worker_retry_available($receipt)) continue;
        if (!in_array($state, ['active', 'pending'], true)) {
            $state = ($receipt['state'] ?? '') !== 'passed' ? 'verification'
                : (wpbb_native_approval_available($trial, $rule) ? 'approval' : 'verified');
        }
        $items[$key] = ['row' => $row, 'native' => $trial, 'receipt' => $receipt, 'state' => $state];
    }
    foreach ($current_batches as $batch) {
        $seen = [];
        foreach ($batch['results'] ?? [] as $row) {
            $key = wpbb_experience_key($row);
            $seen[$key] = true;
            if (isset($items[$key]) || isset($plans[serialize($row['plan'] ?? [])])
                || isset($row['native_entry']) || ($row['status'] ?? '') !== 'awaiting_browser') continue;
            $items[$key] = ['row' => $row, 'state' => 'verification', 'job' => $batch['id'] ?? '',
                'automatic' => !empty($batch['assisted_review'])];
        }
        if (($batch['state'] ?? '') === 'running' && wpbb_job_progress($batch)['state'] === 'running') {
            foreach ($batch['selected'] ?? [] as $row) {
                $key = wpbb_experience_key($row);
                if (!isset($seen[$key]) && !isset($items[$key])) $items[$key] = ['row' => $row, 'state' => 'investigation'];
            }
        }
    }
    if ($report && $available) {
        $candidates = wpbb_optimization_ready() ? wpbb_adaptive_assessment($report)['trials']
            : wpbb_native_candidates($report, array_intersect_key(wpbb_diagnostic_catalog()['urls'], $report['scan_route_fingerprints'] ?? []));
        $tested = [];
        foreach ($current_batches as $batch) {
            foreach ($batch['results'] ?? [] as $row) $tested[wpbb_experience_key($row)] = true;
        }
        foreach ($candidates as $row) {
            $key = wpbb_experience_key($row);
            if (($row['status'] ?? '') === 'eligible' && !isset($row['scoped_fixture'])
                && !isset($tested[$key]) && !isset($items[$key])
                && !isset($plans[serialize($row['plan'] ?? [])])) {
                $items[$key] = ['row' => $row, 'state' => 'eligible'];
            }
        }
    }
    return $items;
}

function wpbb_experience_context($report, $job) {
    static $result = null;
    if ($result !== null) return $result;
    $verified = wpbb_intelligence_result();
    $status = wpbb_adaptive_status($verified);
    $outdated = false;
    $changed = [];
    $recheck = null;
    if ($report) {
        if (!is_multisite()) $recheck = wpbb_revalidation_needed($report, $changed);
        $outdated = $recheck !== null || !empty($report['diagnostic_only']);
        // Rendering the assessment must not enqueue a new diagnostic scan.
        $outdated = $outdated || ($report['environment_fingerprint'] ?? '') !== wpbb_lab_fingerprint()
            || !wpbb_ai_recent(strtotime($report['generated_utc'] ?? ''));
    }
    $items = $outdated ? [] : wpbb_experience_opportunities($report, $job, $status, $verified);
    $counts = array_count_values(array_column($items, 'state'));
    $scheduled = $recheck !== null && wpbb_revalidation_supported() && wp_next_scheduled(WPBB_REVALIDATION_CRON);
    return $result = compact('status', 'outdated', 'items', 'counts', 'changed', 'scheduled');
}

function wpbb_experience_flow($report, $job) {
    $progress = wpbb_job_progress($job);
    $context = wpbb_experience_context($report, $job);
    $counts = $context['counts'];
    if ($progress['state'] === 'running') return $progress['type'] === 'scan' ? 'Analyzing' : 'Investigation';
    if (!empty($counts['verification']) || !empty($counts['pending'])) return 'Verification';
    if (!empty($counts['approval'])) return 'Approval';
    if (!empty($context['status']['counts']['active'])) return 'Active Monitoring';
    return $report ? 'Analysis Complete' : 'Ready';
}

function wpbb_experience_findings_view($findings, $link = true) {
    foreach ($findings as $finding) {
        echo '<article class="wpbb-finding"><h4>' . esc_html($finding['title']) . '</h4><p class="wpbb-state">'
            . esc_html($finding['level']) . '</p><p>' . esc_html($finding['discovery']) . '</p><dl>';
        foreach (['why' => 'Why it matters', 'next' => 'Recommended next step', 'action' => 'What GTG AdminLogic can do', 'approval' => 'Approval'] as $key => $label) {
            wpbb_status_item($label, $finding[$key]);
        }
        echo '</dl>';
        if ($link) echo '<details><summary>Technical details</summary><p><a href="'
            . esc_url(wpbb_dashboard_url($finding['details'])) . '">Open the supporting measurements</a></p></details>';
        echo '</article>';
    }
}

function wpbb_experience_summary($report, $job) {
    $context = wpbb_experience_context($report, $job);
    $counts = $context['counts'];
    $states = $context['status']['counts'];
    $findings = $report && !$context['outdated'] ? wpbb_experience_findings($report) : [];
    echo '<div data-wpbb-live="assessment"' . (!empty($counts['verification']) || !empty($counts['pending']) ? ' data-wpbb-watching' : '') . '>';
    echo '<p class="wpbb-state" data-wpbb-flow>' . esc_html(wpbb_experience_flow($report, $job)) . '</p>';
    if ($report) {
        $routes = $report['performance'] ?? [];
        echo '<section class="wpbb-analysis-result"><h2>' . esc_html(!empty($report['diagnostic_only']) ? 'Measurements saved — revalidation required' : ($context['outdated'] ? 'Previous analysis' : 'Analysis complete')) . '</h2><p>Last successful analysis ';
        wpbb_evidence_time($report['generated_utc'] ?? '');
        echo '.</p>';
        if ($context['outdated']) {
            echo '<p class="wpbb-state">Outdated findings</p>';
            $labels = ['site' => 'website address or environment', 'wordpress' => 'WordPress, the plugin or PHP version',
                'theme' => 'active theme', 'plugins' => 'active plugins or versions', 'runtime' => 'caching or site files',
                'site_changes' => 'public content or website settings',
                'correction_integrations' => 'files used by an integration that supports corrective checks'];
            $changes = array_intersect_key($labels, array_flip($context['changed']));
            if ($changes) echo '<p>' . esc_html('Changed since the last assessment: ' . implode(', ', $changes) . '.') . '</p>';
            echo $context['scheduled']
                ? '<p>WordPress is scheduled to check again. You can also start an analysis now.</p>'
                : '<p>A new analysis is needed before approving changes.</p>';
        }
        echo '<dl class="wpbb-current-status">';
        wpbb_status_item('Pages checked', count($routes));
        wpbb_status_item('Successful responses', array_sum(array_column($routes, 'success_count')));
        wpbb_status_item('Failed responses', array_sum(array_column($routes, 'failed_count')));
        echo '</dl></section>';
    }
    echo '<div class="wpbb-grid wpbb-owner-cards"><section class="wpbb-card"><h2>GTG Intelligence</h2><h3>Current priorities</h3>';
    if ($findings) {
        wpbb_experience_findings_view($findings);
    } else {
        echo '<p>' . esc_html(!$report ? 'Analyze your website to see what needs attention.'
            : ($context['outdated'] ? 'A fresh analysis will identify current priorities.'
                : 'No urgent problems were identified in the checks shown here.')) . '</p>';
    }
    echo '</section><section class="wpbb-card"><h2>GTG Adaptive Loading</h2><h3>Website improvements</h3><dl class="wpbb-current-status">';
    wpbb_status_item('Discovered opportunities', count($context['items']));
    wpbb_status_item('Awaiting verification', ($counts['verification'] ?? 0) + ($counts['pending'] ?? 0));
    wpbb_status_item('Awaiting approval', $counts['approval'] ?? 0);
    wpbb_status_item('Active corrections', $states['active'] ?? 0);
    echo '</dl>';
    if (!empty($states['active'])) {
        echo '<p><a href="' . esc_url(wpbb_dashboard_url('adaptive') . '#wpbb-adaptive-recovery')
            . '">Manage active corrections and recovery</a></p>';
    }
    if ($report && !$context['outdated']) {
        foreach ($context['items'] as $item) {
            $row = $item['row'];
            if (!isset($row['metrics']['baseline']['ms'], $row['metrics']['exclude']['ms'])
                || ($row['native_entry']['strategy'] ?? '') === 'wpforms_assets') continue;
            echo '<p><strong>' . esc_html(wpbb_page_name($row['page'], $report)) . '</strong> ';
            wpbb_experience_measurement($row);
            echo '</p>';
            break;
        }
    }
    if ($report || !empty($states['active'])) {
        echo '<p><a class="button" href="' . esc_url(wpbb_dashboard_url('adaptive')) . '">'
            . (!empty($counts['approval']) ? 'Review changes for approval' : 'Review website improvements') . '</a></p>';
    }
    echo '</section></div></div>';
}

function wpbb_experience_measurement($row) {
    $before = $row['metrics']['baseline']['ms'] ?? null;
    $after = $row['metrics']['exclude']['ms'] ?? null;
    if (is_numeric($before) && is_numeric($after) && $before > 0 && $after >= 0) {
        echo '<span class="wpbb-benefit">' . esc_html(sprintf('%s before, %s during the test.', wpbb_experience_seconds($before), wpbb_experience_seconds($after))) . '</span>';
        if ($before > $after && ($row['native_entry']['strategy'] ?? '') !== 'wpforms_assets') {
            echo ' <strong>' . esc_html(sprintf('%s%% shorter server response in this test.',
                number_format_i18n(is_numeric($row['gain_percent'] ?? null) ? $row['gain_percent'] : 100 * ($before - $after) / $before, 1))) . '</strong>';
        }
        return;
    }
    if (in_array($row['status'] ?? '', ['awaiting_browser', 'recommended'], true) && isset($row['gain'])) {
        echo '<span class="wpbb-benefit">' . esc_html($row['gain']) . '</span>';
        return;
    }
    echo '<span>No measured benefit yet.</span>';
}

function wpbb_experience_seconds($value) {
    return number_format_i18n($value / 1000, 2) . ' seconds';
}

function wpbb_experience_improvements($report, $job) {
    $context = wpbb_experience_context($report, $job);
    $names = wpbb_component_names($report ?? []);
    $status = $context['status'];
    $labels = [
        'eligible' => 'Ready to investigate', 'investigation' => 'Investigation', 'verification' => 'Verification required',
        'verified' => 'Verified · approval unavailable', 'approval' => 'Awaiting your approval',
        'pending' => 'Checking before activation', 'active' => 'Active Monitoring',
    ];
    echo '<div data-wpbb-live="improvements"' . (!empty($context['counts']['verification']) || !empty($context['counts']['pending'])
        || !empty($status['counts']['pending']) ? ' data-wpbb-watching' : '') . '><section class="wpbb-panel" id="wpbb-adaptive-recommendations"><h2>Current opportunities</h2>';
    if ($context['outdated']) echo '<p>This analysis is out of date. Analyze the website again before approving a change.</p>';
    if (!$context['items'] && !$context['outdated']) echo '<p>No current improvements are ready. Opportunities appear here when an analysis finds eligible work.</p>';
    foreach ($context['items'] as $key => $item) {
        $row = $item['row'];
        $state = $item['state'];
        $plugins = array_map(static function ($file) use ($names) { return wpbb_component_label($names, $file); }, $row['plan']['plugins'] ?? []);
        if (!$plugins) {
            $source = explode('/', $row['native_entry']['source'] ?? '', 2)[0];
            $owner = $source !== '' ? $source : ($row['name'] ?? '');
            if ($owner !== '' && (isset($names[$owner]) || $source !== '')) {
                $plugins = [wpbb_component_label($names, $owner)];
            }
        }
        $page = wpbb_page_name($row['page'] ?? '', $report ?? []);
        echo '<article class="wpbb-card wpbb-opportunity" data-wpbb-opportunity-key="' . esc_attr($key)
            . '" data-wpbb-opportunity="' . esc_attr($state) . '"><h3>'
            . esc_html('Reduce optional work on ' . $page) . '</h3><p class="wpbb-state">'
            . esc_html($labels[$state]) . '</p>';
        if ($plugins) {
            echo '<ul aria-label="Affected plugins">';
            foreach (array_unique($plugins) as $plugin) echo '<li>' . esc_html($plugin) . '</li>';
            echo '</ul>';
        }
        $description = ($row['native_entry']['strategy'] ?? '') === 'wpforms_assets'
            ? 'Load form files only on pages that use them.'
            : 'Load this page with less optional plugin work while keeping its regular features available.';
        echo '<p>' . esc_html($description) . '</p>';
        if (!empty($row['native_entry']['label']) && ($row['native_entry']['strategy'] ?? '') !== 'wpforms_assets') {
            echo '<p>' . esc_html($row['native_entry']['label']) . '</p>';
        }
        echo '<p>';
        if (!isset($item['native']) || ($row['native_entry']['strategy'] ?? '') !== 'wpforms_assets') {
            wpbb_experience_measurement($row);
        }
        if (isset($item['native']) && ($row['native_entry']['strategy'] ?? '') === 'wpforms_assets') {
            $receipt = $item['receipt'];
            $transfer = ($receipt['state'] ?? '') === 'passed' ? ($receipt['transfer'] ?? []) : [];
            if (!empty($transfer['desktop_baseline']) && !empty($transfer['mobile_baseline'])) {
                echo ' ' . esc_html(sprintf('The browser loaded %s less form data on desktop and %s less on mobile.',
                    size_format($transfer['desktop_baseline'], 1), size_format($transfer['mobile_baseline'], 1)));
            } else {
                echo 'The browser has yet to verify how much the page can save.';
            }
        }
        echo '</p>';
        if ($state === 'approval') {
            echo '<p>Browser safety checks passed. Approve the tested change to apply it. You can restore normal loading.</p>';
            if (isset($item['native'])) {
                echo '<p>Desktop and mobile checks covered this public page and its navigation. Interactive forms, checkout and private pages have separate checks.</p>';
                wpbb_native_form('approve', 'Approve tested change', $item['native']['id']);
            }
            elseif (isset($status['approvals'][$item['index']])) wpbb_lab_policy_approval_form($status['approvals'][$item['index']], true);
        } elseif (in_array($state, ['active', 'pending'], true)) {
            echo '<p>This change has your approval. You can restore normal loading under Manage changes.</p>';
        } elseif ($state === 'verification' && isset($item['native'])) {
            wpbb_native_browser_status_view($item['native'], $item['receipt']);
        } elseif ($state === 'verification') {
            $worker = get_option('wpbb_beta_verifier_status', []);
            $supported = !empty($item['automatic']) && in_array($row['page'], ['home', 'shop'], true)
                && ($row['plan']['plugins'] ?? []) === ['the-events-calendar/the-events-calendar.php'];
            $ready = $supported && !empty($worker['seen']) && $worker['seen'] >= time() - 90;
            $attempted = $supported && ($worker['job'] ?? '') === ($item['job'] ?? '') && ($worker['state'] ?? '') === 'finished';
            echo '<p>' . esc_html($attempted ? 'Browser checks finished without proof for this change. Normal loading continues.'
                : ($ready ? 'GTG AdminLogic will continue the browser checks. Approval opens only after they pass.'
                    : 'Browser checks must pass before you can approve this change. Normal loading continues.')) . '</p>';
        } elseif ($state === 'eligible' || $state === 'investigation') {
            echo '<p>GTG AdminLogic can test this opportunity without making a permanent change. Approval is required before it can be applied.</p>';
            if ($state === 'eligible' && wpbb_job_progress($job)['state'] !== 'running') {
                wpbb_dashboard_job_form('optimize', 'Test this improvement', false, '', wpbb_adaptive_candidate_id($row));
            }
        } else {
            echo '<p>Browser safety checks passed. Approval is currently unavailable.</p>';
        }
        echo '<details><summary>Technical details</summary>';
        wpbb_trial_view($row, $names);
        echo '</details></article>';
    }
    echo '</section>';
    if ($status['prepared']) {
        echo '<details class="wpbb-panel"' . (!empty($status['counts']['pending']) ? ' open' : '') . '><summary>Manage changes and recovery history</summary>';
        wpbb_adaptive_rules_view($status);
        echo '</details>';
    } else {
        echo '<details class="wpbb-panel"><summary>Manage changes and browser verification</summary>';
        wpbb_native_view(true);
        echo '</details>';
    }
    echo '</div>';
}
