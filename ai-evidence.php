<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/database-health.php';
require_once __DIR__ . '/diagnostic-privacy.php';

const WPBB_AI_SCHEMA = 1;

/** Convert numeric evidence to a bounded JSON number without copying source text. */
function wpbb_ai_number($value, $signed = false) {
    if (!is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > 1e15
        || (!$signed && $value < 0)) return null;
    return round((float) $value, 2);
}

/** Keep display labels and explanations separate from the provider payload. */
function wpbb_ai_fact(&$assessment, $kind, $data, $title, $summary, $focus) {
    $id = 'e' . (count($assessment['facts']) + 1);
    $assessment['facts'][$id] = ['id' => $id, 'kind' => $kind, 'data' => $data, 'focus' => array_keys($focus)];
    $assessment['display'][$id] = compact('kind', 'title', 'summary', 'focus');
}

function wpbb_ai_scan_context($report, $current) {
    if (!$current || ($report['environment_fingerprint'] ?? '') !== wpbb_lab_fingerprint()) return null;
    $recorded = $report['ai_context'] ?? $report['scan_context'] ?? null;
    if ($recorded === $current) return $current;
    if (wpbb_lab_allowed() && $recorded && $recorded === wpbb_lab_context('0.8.0-beta.2', true)) return $recorded;
    return null;
}

/** Reuse signed results for explanation. Only current intelligence feeds policy controls. */
function wpbb_ai_correction_sources($job, $context, $prepared) {
    if (!$context) return [[], []];
    $trials = [];
    $seen = [];
    $batches = ($job['type'] ?? '') === 'optimize' ? [$job] : [];
    foreach (array_merge($batches, $job['archive'] ?? []) as $batch) {
        if (($batch['context'] ?? null) !== $context) continue;
        foreach ($batch['results'] ?? [] as $row) {
            $key = ($row['target'] ?? '') . '|' . ($row['page'] ?? '');
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $trials[] = $row;
        }
    }
    if (!wpbb_lab_allowed()) return [$trials, []];
    $stamp = strtotime($prepared['utc'] ?? '');
    if (($prepared['context'] ?? null) !== $context || !wpbb_ai_recent($stamp)) return [$trials, []];
    return [$trials, $prepared];
}

function wpbb_ai_recent($stamp) {
    return $stamp && $stamp > time() - DAY_IN_SECONDS && $stamp <= time() + MINUTE_IN_SECONDS;
}

function wpbb_ai_trial_fact($row, $status) {
    $change = array_keys(array_filter(array_intersect_key($row['plan'] ?? [], array_flip(['plugins', 'callbacks', 'scripts', 'styles']))));
    $metrics = [];
    $baseline = $row['metrics']['baseline'] ?? [];
    $exclude = $row['metrics']['exclude'] ?? [];
    foreach (['ms', 'request_php_ms', 'peak_memory_bytes', 'db_queries'] as $key) {
        $metrics[$key] = [wpbb_ai_number($baseline[$key] ?? null), wpbb_ai_number($exclude[$key] ?? null)];
    }
    $modeled_gain = $row['gain'] ?? '';
    $transfer = $marginal = null;
    if (!$baseline && in_array($status, ['verified', 'historical_verified'], true)) {
        if (preg_match('/^HTTP median ([0-9.]+) → ([0-9.]+) ms/', $modeled_gain, $match)) {
            $metrics['ms'] = [wpbb_ai_number($match[1]), wpbb_ai_number($match[2])];
        }
        if (preg_match('/^([0-9,]+) fewer transferred asset bytes$/D', $modeled_gain, $match)) {
            $transfer = wpbb_ai_number(str_replace(',', '', $match[1]));
        }
        if (preg_match('/([0-9.]+) ms faster than the better standalone correction$/D', $modeled_gain, $match)) {
            $marginal = wpbb_ai_number($match[1]);
        }
    }
    [$before, $after] = $metrics['ms'];
    $gain = $before === null || $after === null ? null : round($before - $after, 1);
    $threshold = !$baseline || $before === null ? null : wpbb_optimization_gain_threshold($before);
    $findings = [];
    if ($threshold !== null && $gain !== null && $gain < $threshold) $findings[] = 'below_gain_threshold';
    $wins = wpbb_optimization_pair_gains($row['samples'] ?? []);
    if ($threshold !== null && $wins && (wpbb_median($wins) < $threshold || min($wins) <= 0)) $findings[] = 'not_repeatable';
    if ($baseline && $exclude && wpbb_optimization_regression($baseline, $exclude)) $findings[] = 'resource_regression';
    if ($status === 'rejected') {
        $reasons = [
            'A page heading or storefront marker changed between requests.' => 'storefront_integrity',
            'The sampled page size changed beyond the integrity tolerance.' => 'page_size',
        ];
        $findings[] = $reasons[$row['reason'] ?? ''] ?? 'request_proof';
    }
    if ($status === 'inconclusive' && !$findings) $findings[] = 'insufficient_repeatable_evidence';
    return [
        'route' => $row['page'], 'status' => $status, 'change' => $change, 'metrics' => $metrics, 'gain_ms' => $gain,
        'transfer_saving_bytes' => $transfer, 'combined_gain_ms' => $marginal,
        'gain_percent' => $gain === null || !$before ? null : round(100 * $gain / $before, 1),
        'minimum_gain_ms' => $threshold === null ? null : round($threshold, 1), 'findings' => $findings,
    ];
}

function wpbb_ai_correction_summary($result) {
    $labels = [
        'verified' => 'Signed and storefront browser checks passed. Applying the route policy requires explicit administrator approval. Disable the policy to restore baseline loading. The policy also expires automatically.',
        'historical_verified' => 'Signed and storefront browser checks passed in Beta 2. Repeat verification in the current version before approving a route policy.',
        'awaiting_browser' => 'Signed requests passed. Verify storefront interactions before considering approval.',
        'eligible' => 'The route passed discovery gates. Run a signed trial and verify storefront interactions before considering approval.',
        'review' => 'Review usage and dependencies before considering a scoped trial.',
        'rejected' => 'The trial failed verification. Keep baseline loading.',
        'inconclusive' => 'The trial did not establish a repeatable benefit. Keep baseline loading.',
    ];
    $message = wpbb_page_name($result['route']) . ' · ' . $labels[$result['status']];
    if ($result['gain_ms'] !== null) {
        $message .= sprintf(' Server median %.1f → %.1f ms. Measured difference %.1f ms (%.1f%%).',
            $result['metrics']['ms'][0], $result['metrics']['ms'][1], $result['gain_ms'], $result['gain_percent']);
    }
    if ($result['minimum_gain_ms'] !== null) $message .= sprintf(' Minimum required gain %.1f ms.', $result['minimum_gain_ms']);
    if ($result['transfer_saving_bytes'] !== null) $message .= sprintf(' The browser measured %s less asset transfer.', size_format($result['transfer_saving_bytes'], 1));
    if ($result['combined_gain_ms'] !== null) $message .= sprintf(' The combination improved on the better standalone trial by %.1f ms.', $result['combined_gain_ms']);
    if (isset($result['load_ms'], $result['callback_ms'])) {
        $message .= sprintf(' Observed %.1f ms initial loading and %.1f ms callback self time.', $result['load_ms'], $result['callback_ms']);
    }
    $reasons = [
        'below_gain_threshold' => 'The change fell below the larger of 10 ms and 5% of baseline.',
        'not_repeatable' => 'The paired requests failed the repeatability gate.',
        'resource_regression' => 'PHP time, peak memory or query count exceeded its regression tolerance.',
        'storefront_integrity' => 'A heading or storefront marker changed.',
        'page_size' => 'Page size moved beyond the integrity tolerance.',
        'request_proof' => 'An HTTP, PHP or signed correction check failed.',
        'insufficient_repeatable_evidence' => 'The saved samples do not establish a repeatable gain.',
    ];
    foreach ($result['findings'] as $reason) $message .= ' ' . $reasons[$reason];
    return $message;
}

function wpbb_ai_corrections(&$assessment, $report, $job, $context, $current, $prepared, $names, $fresh) {
    [$trials, $prepared] = wpbb_ai_correction_sources($job, $context, $prepared);
    $groups = [];
    foreach ($prepared['candidates'] ?? [] as $row) {
        if (($row['status'] ?? '') !== 'recommended' || !in_array($row['page'], ['home', 'shop'], true)) continue;
        $status = $context === $current ? 'verified' : 'historical_verified';
        $groups[$row['target']][$row['page']] = wpbb_ai_trial_fact($row, $status);
    }
    foreach ($trials as $row) {
        if (isset($row['scoped_fixture']) || !in_array($row['page'] ?? '', ['home', 'shop'], true) || !wpbb_ai_recent(strtotime($row['utc'] ?? ''))
            || !in_array($row['status'] ?? '', ['awaiting_browser', 'rejected', 'inconclusive'], true)
            || isset($groups[$row['target']][$row['page']])) continue;
        $groups[$row['target']][$row['page']] = wpbb_ai_trial_fact($row, $row['status']);
    }
    $other = [];
    if ($fresh) {
        foreach (wpbb_optimization_discover($report, wpbb_scan_routes()) as $row) {
            if (isset($row['scoped_fixture'])) continue;
            if ($row['kind'] !== 'plugin') {
                $kind = $row['kind'];
                $route = $row['page'];
                if (in_array($kind, ['callback', 'scripts', 'styles'], true) && in_array($route, ['home', 'shop'], true)) {
                    $other[$kind][$route] = ($other[$kind][$route] ?? 0) + 1;
                }
                continue;
            }
            if (!in_array($row['page'], ['home', 'shop'], true)
                || isset($groups[$row['target']][$row['page']]) || (count($groups) >= 12 && !isset($groups[$row['target']]))) continue;
            $groups[$row['target']][$row['page']] = wpbb_ai_trial_fact($row, $row['status']) + [
                'load_ms' => wpbb_ai_number($row['observation']['load_ms']),
                'callback_ms' => wpbb_ai_number($row['observation']['self_ms']),
                'local_reason' => $row['reason'],
            ];
        }
    }
    foreach (array_slice($groups, 0, 12, true) as $target => $routes) {
        $summary = [];
        $changes = [];
        foreach ($routes as &$route) {
            $changes = array_merge($changes, $route['change']);
            $summary[] = wpbb_ai_correction_summary($route)
                . (isset($route['local_reason']) ? ' ' . $route['local_reason'] : '');
            unset($route['local_reason']);
        }
        unset($route);
        $verified = in_array('verified', array_column($routes, 'status'), true);
        $prior = in_array('historical_verified', array_column($routes, 'status'), true);
        $actions = ['plugins' => 'loads the page without the targeted plugin', 'callbacks' => 'skips the targeted callbacks',
            'scripts' => 'withholds the targeted scripts', 'styles' => 'withholds the targeted stylesheets'];
        $scope = implode(', ', array_intersect_key($actions, array_fill_keys($changes, true)));
        wpbb_ai_fact($assessment, 'correction', ['routes' => array_values($routes)],
            wpbb_component_label($names, $target), $summary, [
                'scope' => ($scope ? 'The correction ' . $scope . ' on the tested route. ' : 'Review the exact plan and protected resources first. ')
                    . 'Other routes and WordPress administration keep their ordinary loading. Storefront verification covers the interactions listed in the lab proof.',
                'risk' => 'Plugin initialization, callbacks and assets can add request work. Check declared requirements, printed assets and dynamic features. Measured changes apply to the tested route and runtime.',
                'decision' => $verified ? 'Review the browser-verified route in the Corrective Plan.' : ($prior
                    ? 'Prioritize re-verification if the same routes still need optimization.'
                    : 'Use the route decision and its evidence to choose the next investigation.'),
            ]);
    }
    $reviews = [
        'callback' => ['Callback discovery', 'Review what each expensive callback does before testing suppression.'],
        'scripts' => ['Script discovery', 'Check downstream scripts, attached code and browser interactions before testing unload.'],
        'styles' => ['Stylesheet discovery', 'Review layout, responsive behavior and linked styles before testing unload.'],
    ];
    foreach ($other as $kind => $routes) {
        $summary = [];
        foreach ($routes as $route => $count) $summary[] = sprintf('%s · %d leads for manual review.', wpbb_page_name($route), $count);
        wpbb_ai_fact($assessment, 'candidate_group', ['type' => $kind, 'route_counts' => $routes],
            $reviews[$kind][0], $summary, ['investigate' => $reviews[$kind][1]]);
    }

}

function wpbb_ai_plugin_facts(&$assessment, $report, $names) {
    $timing = [];
    $declared = array_column($report['dependencies'] ?? [], 'declared_dependencies', 'plugin');
    foreach ($report['plugins'] ?? [] as $plugin) {
        if (empty($plugin['active'])) continue;
        $file = $plugin['file'];
        $slug = preg_replace('/\.php$/D', '', explode('/', $file, 2)[0]);
        $component = 'plugin/' . $slug;
        foreach (['home', 'shop'] as $page) {
            $profile = $report['deep_profile'][$page]['profile'] ?? [];
            $callback = $profile['callback_profile'] ?? [];
            $self = wpbb_ai_number($callback['component_self_ms'][$component] ?? $callback['owner_self_ms'][$slug] ?? null);
            $load = wpbb_ai_number($profile['plugin_load_intervals_ms'][$file] ?? null);
            if ($self === null && $load === null) continue;
            $printed = $linked = 0;
            foreach ($profile['asset_inventory'] ?? [] as $assets) {
                foreach ($assets as $asset) {
                    if (($asset['component'] ?? '') !== $component || empty($asset['printed'])) continue;
                    $printed++;
                    if (!empty($asset['dependencies']) || !empty($asset['required_by_printed_asset'])) $linked++;
                }
            }
            $timing[$file][$page] = ['route' => $page, 'callback_ms' => $self, 'load_ms' => $load,
                'printed_assets' => $printed, 'linked_assets' => $linked];
        }
    }
    uasort($timing, static function ($a, $b) {
        $cost = static function ($rows) { return max(array_merge([0], array_column($rows, 'callback_ms'), array_column($rows, 'load_ms'))); };
        return $cost($b) <=> $cost($a);
    });
    foreach (array_slice($timing, 0, 8, true) as $file => $pages) {
        $summary = [];
        $requires = $declared[$file] ?? [];
        foreach ($pages as $page => $row) {
            $summary[] = sprintf('%s · %s callback self time, %s initial loading interval, %d printed assets and %d with a recorded dependency link.',
                wpbb_page_name($page), wpbb_metric($row['callback_ms'], ' ms'), wpbb_metric($row['load_ms'], ' ms'),
                $row['printed_assets'], $row['linked_assets']);
        }
        $summary[] = $requires ? 'Declared requirements · ' . implode(', ', array_map(static function ($slug) use ($names) {
            return wpbb_component_label($names, $slug);
        }, $requires)) . '.' : 'The plugin header lists no requirements. Dynamic dependencies may still exist.';
        wpbb_ai_fact($assessment, 'plugin', ['routes' => array_values($pages), 'declared_requirements' => count($requires)],
            wpbb_component_label($names, $file), $summary, [
                'cost' => 'This component did measurable work in the sampled requests. Use a controlled experiment to determine how much request time a change would save.',
                'dependencies' => 'Review asset links and declared requirements alongside widgets, integrations and browser interactions before testing conditional loading.',
            ]);
    }
    foreach (array_slice($report['investigation']['possible_overlap'] ?? [], 0, 4) as $overlap) {
        $members = array_slice($overlap['plugins'] ?? [], 0, 8);
        if (count($members) < 2) continue;
        $labels = array_map(static function ($slug) use ($names) { return wpbb_component_label($names, $slug); }, $members);
        $rules = [];
        foreach ($members as $slug) {
            $activity = $report['investigation']['redirect_activity'][$slug] ?? [];
            if ($activity) $rules[] = wpbb_ai_number($activity['active_rules'] ?? null);
        }
        $summary = ['These components have related features. The inventory alone cannot establish that both handle the same work or that they conflict.'];
        if ($rules) $summary[] = 'Compare the observed redirect module states and enabled rule counts in Advanced Details.';
        wpbb_ai_fact($assessment, 'overlap', ['components' => count($members), 'active_redirect_rule_counts' => $rules],
            implode(' and ', $labels), $summary, ['investigate' => 'Check configured features and reproduce a conflict on the affected route before changing either component.']);
    }
    $residual = count($report['investigation']['suspected_orphaned_data'] ?? []);
    if ($residual) wpbb_ai_fact($assessment, 'residual', ['possible_families' => $residual], 'Possible residual plugin data',
        [sprintf('%d historical plugin families match local names or prefixes. Confirm current ownership and usage before treating the data as residual.', $residual)],
        ['ownership' => 'Active integrations, renamed components and shared schemas can legitimately use older names.']);
}

function wpbb_ai_database_fact(&$assessment, $report) {
    $health = $report['database_health'] ?? [];
    $ownership = wpbb_database_ownership_summary($report);
    $counts = $ownership['groups'] ?? [];
    $data = [
        'allocation_bytes' => wpbb_ai_number($report['database_bytes'] ?? null),
        'autoload_bytes' => wpbb_ai_number($report['autoload_bytes'] ?? null),
        'expired_timeouts' => wpbb_ai_number($health['expired_transients']['timeout_records'] ?? null),
        'sampled_missing_parents' => wpbb_ai_number($health['postmeta_sample']['missing_parent'] ?? null),
        'unresolved_tables' => wpbb_ai_number($counts['unidentified'] ?? null),
        'possible_residual_tables' => wpbb_ai_number($counts['possible_residual'] ?? null),
        'ownership_sample_limited' => $ownership['limited'] ?? null,
    ];
    wpbb_ai_fact($assessment, 'database', $data, 'Database maintenance assessment', [
        sprintf('The scan found %s of autoloaded options. WordPress loads these settings early. Core and active plugins can legitimately depend on them.',
            $data['autoload_bytes'] === null ? 'an unknown amount' : size_format($data['autoload_bytes'], 1)),
        sprintf('Expired transient timeouts · %s. Metadata rows with missing parents in the sample · %s. These are review leads for temporary cache entries and incomplete relationships.',
            $data['expired_timeouts'] ?? 'Unavailable', $data['sampled_missing_parents'] ?? 'Unavailable'),
        sprintf('Tables with unresolved ownership · %s. Possible residual tables · %s. Protect both groups until ownership, usage and recovery are established.',
            $data['unresolved_tables'] ?? 'Unavailable', $data['possible_residual_tables'] ?? 'Unavailable'),
    ], [
        'autoload' => 'Review the largest autoloaded options with their owners. Measure request impact before proposing any setting change.',
        'maintenance' => 'Use the read-only preview for expired transient counts and check the context of missing parent records.',
        'ownership' => 'Compare known schema associations with installed integrations and their documented retention needs.',
    ]);
}

function wpbb_ai_error_facts(&$assessment, $report) {
    $labels = [
        'parse_error' => ['PHP could not parse a file', 'Check the affected file and recent deployment against the installed PHP version.'],
        'memory_limit' => ['A request exhausted PHP memory', 'Use the host log to identify the request and measure the work leading to the allocation failure.'],
        'execution_limit' => ['A request reached its execution time limit', 'Correlate the failure with request timing and downstream service waits.'],
        'uncaught_exception' => ['An unhandled exception stopped execution', 'Match the occurrence time to the host stack trace and recent changes.'],
        'fatal_error' => ['A fatal PHP error stopped execution', 'Use the host stack trace to identify the failing component and reproduce the request safely.'],
    ];
    $coverage = wpbb_diagnostic_error_evidence($report);
    $counts = $coverage['counts'];
    $summary = [];
    $focus = [];
    foreach ($counts ?? [] as $key => $count) {
        if (!$count) continue;
        $summary[] = sprintf('%s · %d matching entries. An affected request may have ended before completing.', $labels[$key][0], $count);
        $focus[$key] = $labels[$key][1];
    }
    if (!$summary) $summary[] = $counts !== null ? 'The readable sample contained no matching fatal PHP categories.' : 'The scan could not read a site-scoped PHP log.';
    $summary[] = 'Component responsibility and a corrective action require occurrence-level evidence.';
    wpbb_ai_fact($assessment, 'php_errors', ['logs_readable' => $counts !== null, 'category_counts' => $counts,
        'recent' => $coverage['activity']['last_24_hours'] ?? null], 'PHP errors',
        $summary, $focus + ['investigate' => 'Use the hosting error log and occurrence times to check failures outside this bounded sample.']);
    $scheduler = $report['action_scheduler'] ?? null;
    $failed = is_array($scheduler) ? wpbb_ai_number(array_column($scheduler, 'count', 'status')['failed'] ?? 0) : null;
    $groups = $report['investigation']['failed_actions_by_hook'] ?? [];
    $owners = [];
    $names = wpbb_component_names($report);
    foreach (array_slice($groups, 0, 6) as $group) {
        $hook = $group['hook'] ?? '';
        $matches = $report['evidence']['source_literal_matches'][$hook] ?? [];
        if (count($matches) === 1) $owners[$matches[0]] = true;
    }
    $summary = [
        $failed === null ? 'Failed job totals were unavailable.' : sprintf('%d jobs have a failed status. Recurring failures can leave scheduled work incomplete.', $failed),
        'Review the affected hooks, their owning integrations and recurrence before retrying any job.',
    ];
    if ($owners) {
        $summary[] = 'Possible components for investigation · ' . implode(', ', array_map(static function ($file) use ($names) {
            return wpbb_component_label($names, $file);
        }, array_keys($owners))) . '. An exact hook name appeared in their source sample. Confirm which handler ran before assigning responsibility.';
    }
    $focus = ['investigate' => 'Confirm that retrying is safe and would run the operation only once.'];
    if ($owners) $focus['attribution'] = 'Use the job occurrence and the execution handler to verify ownership before deciding how to recover.';
    wpbb_ai_fact($assessment, 'jobs', ['failed' => $failed, 'sampled_hook_groups' => count($groups), 'source_match_count' => count($owners)],
        'Background jobs', $summary, $focus);
}

/** One evidence projection supplies the local assessment and the versioned provider contract. */
function wpbb_ai_assessment($report, $job, $prepared) {
    $assessment = ['facts' => [], 'display' => [], 'fresh' => false, 'source' => null];
    if (!$report) return $assessment;
    $stamp = strtotime($report['generated_utc'] ?? '');
    $current = wpbb_lab_context();
    $context = wpbb_ai_scan_context($report, $current);
    $fresh = wpbb_ai_recent($stamp) && $context !== null;
    $assessment['fresh'] = $fresh;
    $assessment['source'] = [$stamp, $context, $current];
    if ($fresh && defined('WPBB_SCOPED_BROWSER_WORKER') && WPBB_SCOPED_BROWSER_WORKER === true) {
        $prepared = wpbb_intelligence_result() ?: $prepared;
    }
    $pages = [];
    $summary = [];
    foreach (['home', 'shop'] as $page) {
        $row = $report['performance'][$page] ?? null;
        if (!$row) continue;
        $ok = wpbb_ai_number($row['success_count'] ?? null);
        $failed = wpbb_ai_number($row['failed_count'] ?? null);
        $ms = wpbb_ai_number($row['median_ms'] ?? null);
        $pages[] = ['route' => $page, 'successful' => $ok, 'failed' => $failed, 'median_ms' => $ms];
        $summary[] = sprintf('%s · %s of 3 sampled requests succeeded. %s',
            wpbb_page_name($page), $ok ?? 'Unknown', $failed ? 'Investigate request failures first.'
            : ($ms !== null && $ms >= 1000 ? 'The server response took about a second or longer. Review backend work before tuning browser assets.' : 'Review Performance for response and component evidence.'));
    }
    wpbb_ai_fact($assessment, 'availability', ['routes' => $pages], 'Website condition',
        $summary ?: ['The scan has no supported public page samples.'],
        ['investigate' => 'Review failed responses and server timings before considering a correction.']);
    $names = wpbb_component_names($report);
    wpbb_ai_corrections($assessment, $report, $job, $context, $current, $prepared, $names, $fresh);
    wpbb_ai_plugin_facts($assessment, $report, $names);
    wpbb_ai_database_fact($assessment, $report);
    wpbb_ai_error_facts($assessment, $report);
    return $assessment;
}
