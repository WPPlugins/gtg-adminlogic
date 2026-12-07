<?php
if (!defined('ABSPATH')) exit;

/** Use current branding when displaying explanatory text saved by earlier releases. */
function wpbb_customer_brand($text) {
    return str_replace('WPBlackBox', 'GTG AdminLogic', $text);
}

/** Convert the legacy display name only for this plugin's registered files. */
function wpbb_plugin_display_name($file, $name) {
    return in_array($file, ['wpblackbox/wpblackbox.php', 'gtg-blackbox/wpblackbox.php', 'gtg-blackbox-lite/wpblackbox.php'], true)
        ? wpbb_customer_brand($name) : $name;
}

function wpbb_component_names($report) {
    $names = [];
    foreach ($report['plugins'] ?? [] as $plugin) {
        $slug = preg_replace('/\.php$/D', '', explode('/', $plugin['file'], 2)[0]);
        $name = wpbb_plugin_display_name($plugin['file'], $plugin['name']);
        foreach ([$plugin['file'], 'plugin/' . $slug, $slug] as $key) $names[$key] = $name;
    }
    if (!empty($report['theme'])) $names['theme'] = $report['theme'];
    return $names;
}

function wpbb_component_label($names, $key) {
    if (isset($names[$key])) return $names[$key];
    if (strpos($key, 'theme/') === 0) return ($names['theme'] ?? 'Theme') . ' / ' . substr($key, 6);
    return ucwords(str_replace(['-', '_'], ' ', $key));
}

function wpbb_page_name($page, $report = []) {
    if (isset($report['scan_route_labels'][$page])) return $report['scan_route_labels'][$page];
    return ['home' => 'Homepage', 'shop' => 'Shop', 'database' => 'Database', 'scheduler' => 'Scheduled tasks',
        'dealer_locator' => 'Dealer locator', 'event_archive' => 'Event archive',
        'blog_archive' => 'Blog archive', 'product_category' => 'Product category'][$page] ?? ucfirst($page);
}

function wpbb_evidence_time($value) {
    echo wp_kses(wpbb_local_time($value), ['time' => ['datetime' => true]]);
}

function wpbb_metric($value, $suffix = '') {
    return is_numeric($value) ? number_format_i18n((float) $value, $suffix === ' ms' ? 1 : 0) . $suffix : 'Unavailable';
}

function wpbb_meter($label, $value, $max) {
    echo '<div class="wpbb-chart"><span>' . esc_html($label) . '</span><meter min="0" max="' . esc_attr(max(1, $max))
        . '" value="' . esc_attr($value) . '" aria-label="' . esc_attr($label . ' in milliseconds') . '"></meter><strong>'
        . esc_html(wpbb_metric($value, ' ms')) . '</strong></div>';
}

function wpbb_owner_overview($report, $job, $tab) {
    $status = wpbb_adaptive_status();
    $evidence = wpbb_diagnostic_error_evidence($report);
    $routes = $report['performance'] ?? [];
    $responses = array_sum(array_column($routes, 'success_count'));
    $failed = array_sum(array_column($routes, 'failed_count'));
    $recent_fatals = $evidence['activity']['last_24_hours']['fatal'] ?? null;
    $attention = $failed || $recent_fatals;
    if (!$responses) {
        $availability = 'Availability could not be confirmed';
    } else {
        $availability = $attention ? 'Some checks need attention' : 'The sampled pages responded';
    }
    echo '<section class="wpbb-panel wpbb-owner-scan"><h2>' . esc_html($availability) . '</h2><p>Last checked ';
    wpbb_evidence_time($report['generated_utc'] ?? '');
    echo '.</p>';
    if ($routes) echo '<p>' . esc_html(sprintf('%d successful server responses across %d sampled pages.', $responses, count($routes))) . '</p>';
    if ($failed) wpbb_action('Review page response failures', sprintf('%d requests did not complete successfully.', $failed), 'performance');
    if ($recent_fatals) wpbb_action('Review recent PHP errors', sprintf('%d fatal entries in the sampled log during the preceding 24 hours.', $recent_fatals), 'errors');
    if ($evidence['state'] === 'unavailable') echo '<p>Host PHP log evidence was unavailable for this check.</p>';
    if (wpbb_job_progress($job)['state'] === 'running') echo '<p>The current investigation is shown under Investigation progress.</p>';
    wpbb_scan_form();
    echo '</section><div class="wpbb-grid wpbb-owner-cards">';
    $priorities = $tab === 'overview' ? '#wpbb-ai-assessment' : wpbb_dashboard_url('overview') . '#wpbb-ai-assessment';
    echo '<section class="wpbb-card"><h2>GTG Intelligence</h2><p>See what needs attention and where to start.</p>'
        . '<p><a class="button" href="' . esc_url($priorities) . '">See site priorities</a></p></section>';
    echo '<section class="wpbb-card"><h2>GTG Adaptive Loading</h2>';
    $trials = wpbb_investigation_dashboard_batches($job, wpbb_intelligence_result());
    $completed = array_sum(array_map(static function ($batch) { return count($batch['results'] ?? []); }, $trials));
    echo '<dl class="wpbb-current-status">';
    wpbb_status_item('Completed investigations in History', $completed);
    wpbb_status_item('Verified improvements', count($status['proofs']));
    wpbb_status_item('Awaiting your approval', count($status['prepared'] ? $status['approvals'] : $status['routes']));
    wpbb_status_item('Active corrections', $status['counts']['active'] ?? 0);
    echo '</dl>';
    if (!$status['prepared'] && !$status['native']) {
        echo '<p>Diagnostic checks are available. This site’s current settings pause automated corrections.</p>';
    }
    echo '<div class="wpbb-owner-actions"><a class="button" href="'
        . esc_url(wpbb_dashboard_url('adaptive') . '#wpbb-adaptive-recommendations') . '">Review recommendations</a>';
    $adjustable = array_intersect_key($status['counts'], array_flip(['active', 'pending', 'overdue', 'suspended', 'expired']));
    if ($adjustable) {
        echo '<a href="' . esc_url(wpbb_dashboard_url('adaptive') . '#wpbb-adaptive-recovery') . '">Manage or undo changes</a>';
    }
    echo '</div></section></div>';
}

function wpbb_overview_view($report, $job) {
    $names = wpbb_component_names($report);
    $stamp = strtotime($report['generated_utc'] ?? '');
    $valid = 0;
    $failed = 0;
    $pages = [];
    foreach ($report['performance'] ?? [] as $page => $result) {
        $valid += (int) ($result['success_count'] ?? 0);
        $failed += (int) ($result['failed_count'] ?? 0);
        $pages[] = [wpbb_page_name($page, $report), wpbb_metric($result['median_ms'] ?? null, ' ms'), $result['success_count'] ?? 0];
    }
    $jobs = is_array($report['action_scheduler'] ?? null) ? 0 : 'Unavailable';
    foreach ($report['action_scheduler'] ?? [] as $row) {
        if ($row['status'] === 'failed') $jobs = (int) $row['count'];
    }
    $error_evidence = wpbb_diagnostic_error_evidence($report);
    $prepared = wpbb_intelligence_result();
    $trials = wpbb_investigation_dashboard_batches($job, $prepared)[0]['results'] ?? [];
    $completed = count($trials);
    $outcomes = array_count_values(array_filter(array_column($trials, 'status'), 'is_string'));

    echo '<section class="wpbb-panel"><h2>Diagnostic and experiment evidence</h2><p>';
    echo esc_html($valid ? ($failed ? 'Some public page requests succeeded. Review the failures before applying any correction.'
        : 'The sampled public pages responded successfully.') : 'The scan could not confirm availability. Check the site and loopback access, then run a new scan.');
    echo '</p><p>Evidence collected ';
    wpbb_evidence_time($report['generated_utc'] ?? '');
    if ($stamp) echo ' · ' . esc_html(human_time_diff($stamp) . ' ago');
    echo '.</p>';
    wpbb_rows(['Page', 'Median server response', 'Successful requests'], $pages);
    $high = [];
    foreach ($report['deep_profile'] ?? [] as $page => $probe) {
        $callback = $probe['profile']['callback_profile'] ?? [];
        $cost = $callback['component_self_ms'] ?? $callback['owner_self_ms'] ?? [];
        arsort($cost);
        if ($cost) $high[] = [wpbb_page_name($page), wpbb_component_label($names, key($cost)), wpbb_metric(reset($cost), ' ms')];
    }
    if ($high) {
        echo '<h3>Highest measured callback cost on each page</h3>';
        wpbb_rows(['Page', 'Component', 'Measured callback self time'], $high);
        echo '<p>These callbacks ran during the sampled requests. Experiments are needed to establish what changes would improve response times.</p>';
    } else {
        echo '<p>Detailed component timing was unavailable. Review the profiling agent and the Performance tab.</p>';
    }
    echo '<div class="wpbb-grid">';
    wpbb_card('Completed trials in latest batch', $completed);
    wpbb_card('Trials awaiting browser checks', $outcomes['awaiting_browser'] ?? 0);
    if (!empty($outcomes['scoped_verified'])) wpbb_card('Current scoped browser verifications', $outcomes['scoped_verified']);
    if (!empty($outcomes['scoped_historical'])) wpbb_card('Historical scoped browser verifications', $outcomes['scoped_historical']);
    wpbb_card('Saved lab recommendations', count(array_filter($prepared['candidates'] ?? [], static function ($row) {
        return ($row['status'] ?? '') === 'recommended';
    })));
    wpbb_card('Failed background jobs', $jobs);
    wpbb_card('PHP log entries in the sample', $error_evidence['counts'] === null ? 'Unavailable' : array_sum($error_evidence['counts']));
    wpbb_card('Autoloaded option data', size_format($report['autoload_bytes'] ?? 0));
    $ownership = wpbb_database_ownership_summary($report);
    wpbb_card('Unresolved table ownership', $ownership['groups']['unidentified'] ?? 'Unavailable');
    echo '</div>';
    $gains = [];
    foreach ($prepared['candidates'] ?? [] as $row) {
        if (($row['status'] ?? '') === 'recommended') {
            $gains[] = [wpbb_component_label($names, $row['target']), wpbb_page_name($row['page']), $row['gain']];
        }
    }
    if ($gains) {
        echo '<h3>Measured local improvements from saved trials</h3>';
        wpbb_rows(['Component', 'Page', 'Measured benefit'], $gains);
    }
    wpbb_action('Review performance', 'See response ranges, execution phases and evidence of expensive components.', 'performance');
    wpbb_action('Review database and background findings', 'Check stored data and ownership before considering maintenance.', 'database');
    if (wpbb_optimization_ready()) wpbb_dashboard_job_form('optimize', 'Investigate optimization opportunities', true);
    else wpbb_action('Review optimization opportunities', 'See the current evidence and the requirements for experiments.', 'corrective');
    echo '</section>';
}

function wpbb_performance_view($report) {
    $names = wpbb_component_names($report);
    echo '<section class="wpbb-panel"><h2>Public page response times</h2><p>These requests measure the server response as seen by this WordPress installation. Browser painting, asset downloads and customer network latency need separate measurements.</p>';
    $rows = [];
    $samples = [];
    $references = [];
    $max = 1;
    foreach ($report['performance'] ?? [] as $page => $v) {
        $rows[] = [wpbb_page_name($page, $report), $v['success_count'] ?? 0, $v['failed_count'] ?? 0,
            wpbb_metric($v['min_ms'] ?? null, ' ms'), wpbb_metric($v['median_ms'] ?? null, ' ms'), wpbb_metric($v['max_ms'] ?? null, ' ms')];
        $max = max($max, $v['median_ms'] ?? 0);
        foreach ($v['samples'] ?? [] as $sample) {
            $samples[] = [wpbb_page_name($page, $report), $sample['http_status'] ?? 'Request failed', wpbb_metric($sample['elapsed_ms'], ' ms'), $sample['cache_headers']['cf_cache_status'] ?? 'Unreported'];
            if (isset($report['scan_route_labels'][$page]) && ($sample['http_status'] ?? 0) === 200) {
                foreach (array_keys($sample['asset_references_by_owner'] ?? []) as $owner) {
                    $references[$page][$owner] = ($references[$page][$owner] ?? 0) + 1;
                }
            }
        }
    }
    foreach ($report['performance'] ?? [] as $page => $v) {
        if (isset($v['median_ms'])) wpbb_meter(wpbb_page_name($page, $report), $v['median_ms'], $max);
    }
    wpbb_rows(['Page', 'Successful', 'Failed', 'Minimum', 'Median', 'Maximum'], $rows);
    wpbb_advanced_rows('Request samples', ['Page', 'HTTP status', 'Elapsed', 'Reported edge cache'], $samples);
    $route_types = [
        'home' => 'Homepage', 'shop' => 'Shop', 'search' => 'Search', 'simple_product' => 'Simple product',
        'variable_product' => 'Variable product', 'product_category' => 'Product category', 'event' => 'Event',
        'event_archive' => 'Events archive', 'public_page' => 'Public page', 'post' => 'Blog post',
        'contact' => 'Contact page', 'dealer_locator' => 'Store locator',
    ];
    $coverage = [];
    foreach ($report['scan_route_classes'] ?? [] as $page => $class) {
        $coverage[] = [wpbb_page_name($page, $report), $route_types[$class] ?? 'Public content',
            in_array($class, ['contact', 'dealer_locator'], true) ? 'Page visits only. Interaction requires a controlled test.' : 'Anonymous page visits'];
    }
    foreach ($report['scan_protected_routes'] ?? [] as $class) {
        $label = ['cart' => 'Cart', 'checkout' => 'Checkout', 'myaccount' => 'My account',
            'commerce_sensitive' => 'Pages with checkout, cart or account content'][$class] ?? '';
        if ($label !== '') $coverage[] = [$label, 'Protected store route', 'Requires a controlled customer journey'];
    }
    wpbb_advanced_rows('Discovery coverage', ['Page', 'Purpose', 'Scan scope'], $coverage);
    $asset_rows = [];
    foreach ($references as $page => $owners) {
        arsort($owners);
        foreach (array_slice($owners, 0, 20, true) as $owner => $seen) {
            $asset_rows[] = [wpbb_page_name($page, $report), wpbb_component_label($names, $owner), $seen];
        }
    }
    wpbb_advanced_rows('Public page asset references', ['Page', 'Referenced component', 'Responses with references'], $asset_rows);
    $cache = $report['investigation']['cache'] ?? [];
    if ($cache) {
        echo '<h3>Cache configuration observed during the scan</h3>';
        wpbb_rows(['Layer', 'Status'], [
            ['Persistent object cache', !empty($cache['external_object_cache']) ? 'Reported active' : 'Inactive'],
            ['WordPress page cache drop-in', !empty($cache['advanced_cache_dropin']) ? 'Present' : 'Absent'],
            ['WordPress page cache flag', !empty($cache['wp_cache_enabled']) ? 'Enabled' : 'Disabled'],
        ]);
    }
    if (($report['evidence']['environment'] ?? '') === 'local') {
        echo '<p>Local cache observations describe this test environment. The Pop Step clone intentionally runs without its source cache layers.</p>';
    }
    echo '</section>';
    wpbb_browser_observation_view($report);
    wpbb_content_profile_view($report, $names);

    $phases = [
        'plugins_loaded' => 'Finish loading active plugins', 'setup_theme' => 'Prepare the theme',
        'after_setup_theme' => 'Finish setting up the theme', 'init' => 'Initialize WordPress and integrations',
        'wp_loaded' => 'Complete the core startup sequence', 'template_redirect' => 'Choose how to serve the requested page',
        'wp_head' => 'Prepare the document head', 'wp_footer' => 'Finish the page footer',
    ];
    $has_profile = false;
    foreach ($report['deep_profile'] ?? [] as $page => $probe) {
        if (!is_array($probe)) continue;
        if (empty($probe['profile'])) {
            if (!empty($probe['note'])) echo '<p>' . esc_html(wpbb_page_name($page) . ' · ' . $probe['note']) . '</p>';
            continue;
        }
        $has_profile = true;
        $p = $probe['profile'];
        $callback = $p['callback_profile'] ?? [];
        $owners = $callback['component_self_ms'] ?? $callback['owner_self_ms'] ?? [];
        arsort($owners);
        echo '<section class="wpbb-panel"><h2>' . esc_html(wpbb_page_name($page)) . ' profile</h2><div class="wpbb-grid">';
        wpbb_card('Profiled PHP time', wpbb_metric($p['php_ms'] ?? null, ' ms'));
        wpbb_card('Peak PHP allocation', isset($p['peak_memory_bytes']) ? size_format($p['peak_memory_bytes']) : 'Unavailable');
        wpbb_card('Captured queries', !empty($p['query_capture_enabled']) ? ($p['execution_accounting']['captured_queries'] ?? 'Unavailable') : 'Unavailable');
        wpbb_card('Instrumented minus light PHP time', wpbb_metric($probe['instrumentation_comparison_ms'] ?? null, ' ms'));
        echo '</div><p>The light and instrumented profiles ran in separate requests. Their difference includes request variation and instrumentation work. Callback self time excludes nested measured callbacks and covers part of PHP execution. It cannot be added to overlapping SQL, HTTP or lifecycle timings.</p>';
        if ($owners) {
            echo '<h3>Largest measured callback costs</h3>';
            $max = reset($owners);
            foreach (array_slice($owners, 0, 8, true) as $owner => $ms) wpbb_meter(wpbb_component_label($names, $owner), $ms, $max);
        }
        $last = 0;
        $rows = [];
        foreach ($p['milestones_ms'] ?? [] as $name => $end) {
            $rows[] = [$phases[$name] ?? $name, $name, wpbb_metric(max(0, $end - $last), ' ms')];
            $last = $end;
        }
        wpbb_advanced_rows('WordPress lifecycle intervals', ['What happened', 'WordPress hook', 'Interval'], $rows);
        $rows = [];
        foreach (array_slice($callback['top_callbacks'] ?? [], 0, 24) as $c) {
            $rows[] = [wpbb_component_label($names, $c['component'] ?? $c['owner']), $c['hook'], $c['callback'], $c['calls'], wpbb_metric($c['self_ms'], ' ms'), wpbb_metric($c['inclusive_ms'], ' ms')];
        }
        wpbb_advanced_rows('Advanced details · individual measured callbacks', ['Component', 'Hook', 'Callback', 'Calls', 'Self time', 'Inclusive time'], $rows);
        $rows = [];
        foreach ($p['asset_inventory'] ?? [] as $kind => $assets) {
            foreach (array_slice($assets, 0, 35) as $asset) $rows[] = [
                $asset['handle'], $kind, wpbb_component_label($names, $asset['component'] ?? $asset['owner'] ?? 'Unknown owner'),
                !empty($asset['printed']) ? 'Printed' : 'Queued', implode(', ', $asset['dependencies'] ?? []),
            ];
        }
        wpbb_advanced_rows('Observed JavaScript and stylesheet registrations', ['Handle', 'Type', 'Associated component', 'State', 'Registry dependencies'], $rows);
        $rows = [];
        foreach ($p['plugin_load_intervals_ms'] ?? [] as $name => $ms) {
            if (is_numeric($ms)) $rows[] = [wpbb_component_label($names, $name), wpbb_metric($ms, ' ms')];
        }
        wpbb_advanced_rows('Advanced details · initial plugin load intervals', ['Plugin', 'Elapsed interval'], $rows);
        $rows = [];
        foreach (['native_probe' => 'Native profiler', 'tick_probe' => 'Lab tick profiler'] as $key => $label) {
            $v = $probe[$key] ?? [];
            if (!$v) continue;
            $field = str_replace('_probe', '_profile', $key);
            $rows[] = [$label, $v['profile'][$field]['status'] ?? $v['status'] ?? 'Profile unavailable',
                wpbb_metric($v['profile']['php_ms'] ?? null, ' ms')];
        }
        wpbb_advanced_rows('Advanced details · optional profilers', ['Mode', 'Status', 'PHP time'], $rows);
        echo '<p><a class="button" href="' . esc_url(wpbb_dashboard_url('corrective', ['route' => $page])) . '">Investigate components on this page</a></p></section>';
    }
    if (!$has_profile) echo '<p>Detailed PHP timing needs the signed profiling agent and a successful loopback request.</p>';
}

function wpbb_content_profile_view($report, $names) {
    if (empty($report['content_profile'])) return;
    $source = wpbb_browser_observation_source($report);
    foreach ($report['content_profile'] as $page => $profile) {
        echo '<section class="wpbb-panel" data-wpbb-content-profile="' . esc_attr($page) . '"><h2>'
            . esc_html(wpbb_page_name($page, $report) . ' PHP profile') . '</h2>';
        if (!isset($source['routes'][$page])) {
            echo '<p>Run a fresh scan to profile the current page.</p></section>';
            continue;
        }
        if (($profile['state'] ?? '') !== 'measured') {
            echo '<p>' . esc_html(($profile['state'] ?? '') === 'interrupted'
                ? 'A PHP failure interrupted the profiling request.'
                : wpbb_profile_failure_message($profile)) . '</p></section>';
            continue;
        }
        echo '<p>One signed request sampled work after WordPress initialized plugins and the theme.</p><div class="wpbb-grid">';
        wpbb_card('Sampled PHP time', wpbb_metric($profile['php_ms'], ' ms'));
        wpbb_card('Peak PHP allocation', size_format($profile['peak_memory_bytes']));
        wpbb_card('Queries during the sample', $profile['db_queries']);
        if (isset($profile['query_ms'])) wpbb_card('Sampled database time', wpbb_metric($profile['query_ms'], ' ms'));
        echo '</div>';
        $query_rows = [];
        foreach ($profile['query_work'] ?? [] as $component => $work) {
            if (!isset($work['calls'], $work['ms'])) continue;
            $query_rows[] = [$component === 'core_or_other' ? 'WordPress or unidentified' : wpbb_component_label($names, $component), $work['calls'], wpbb_metric($work['ms'], ' ms')];
        }
        if ($query_rows) wpbb_advanced_rows('Observed database work (not additive with callback time)', ['Integration', 'Queries', 'Sampled time'], $query_rows);
        $component_rows = [];
        foreach ($profile['presentation_work'] ?? [] as $component => $work) {
            if (!isset($work['calls'], $work['ms'])) continue;
            $component_rows[] = [wpbb_component_label($names, $component), $work['calls'], wpbb_metric($work['ms'], ' ms')];
        }
        if ($component_rows) {
            echo '<p>These integrations ran during the sampled page render. The timings can include overlapping work. '
                . 'A separate trial is needed to verify a correction.</p>';
            wpbb_advanced_rows('Observed presentation work', ['Integration', 'Calls', 'Sampled time'], $component_rows);
        }
        $http_rows = [];
        foreach ($profile['http_work'] ?? [] as $component => $work) {
            if (!isset($work['calls'], $work['ms'], $work['failures'], $work['intercepted'])) continue;
            $label = $component === 'core_or_other' ? 'WordPress or unidentified' : wpbb_component_label($names, $component);
            $http_rows[] = [$label, $work['calls'], wpbb_metric($work['ms'], ' ms'), $work['failures'], $work['intercepted']];
        }
        if ($http_rows) {
            wpbb_advanced_rows('Observed HTTP requests', ['Integration', 'Calls', 'Sampled time', 'Failed', 'Handled locally'], $http_rows);
        }
        $dependency_rows = [];
        foreach ($profile['assets'] ?? [] as $type => $assets) {
            foreach ($assets as $asset) {
                if (empty($asset['printed']) || empty($asset['dependencies'])) continue;
                $dependency_rows[] = [$type, $asset['handle'], implode(', ', $asset['dependencies'])];
            }
        }
        wpbb_advanced_rows('Registered asset dependencies', ['Type', 'Asset', 'Requires'], $dependency_rows);
        echo '</section>';
    }
}

function wpbb_advanced_rows($label, $headers, $rows) {
    if (!$rows) return;
    echo '<details><summary>' . esc_html($label) . '</summary>';
    wpbb_rows($headers, $rows);
    echo '</details>';
}

function wpbb_investigation_dashboard_batches($job, $current = null) {
    $saved = wpbb_lab_allowed() ? get_option('wpbb_lab_intelligence', []) : [];
    $batches = wpbb_investigation_view_batches($job, $current ?? wpbb_intelligence_result(), $saved);
    $batches = wpbb_native_verification_batches($batches);
    return wpbb_scoped_browser_display_batches($batches, wpbb_scoped_browser_jobs());
}

function wpbb_trial_status_label($status) {
    return ['awaiting_browser' => 'Awaiting browser verification', 'recommended' => 'Browser verification recorded',
        'historical_verified' => 'Historical browser verification recorded', 'rejected' => 'Rejected',
        'scoped_verified' => 'Scoped browser verification recorded', 'scoped_historical' => 'Historical scoped browser verification recorded',
        'inconclusive' => 'Inconclusive'][$status] ?? 'Outcome unavailable';
}

function wpbb_investigation_trial_anchor($id, $index) {
    return 'wpbb-trial-' . $id . '-' . rawurlencode((string) $index);
}

function wpbb_investigation_url($id, $index = null) {
    return wpbb_dashboard_url('corrective', ['view' => 'progress', 'batch' => $id])
        . '#' . ($index === null ? 'wpbb-investigation-' . $id : wpbb_investigation_trial_anchor($id, $index));
}

function wpbb_investigation_date($value) {
    $stamp = wpbb_investigation_stamp($value);
    if ($stamp) wpbb_evidence_time(gmdate('c', $stamp));
    else echo 'Date unavailable';
}

function wpbb_trial_view($row, $names, $id = null, $index = null, $retest = null, $link_batch = false) {
    $status = $row['status'] ?? '';
    $path = wpbb_lab_plan($row['plan'] ?? null)['path'] ?? null;
    echo '<article class="wpbb-card" data-wpbb-trial-status="' . esc_attr($status) . '"'
        . ($id ? ' id="' . esc_attr(wpbb_investigation_trial_anchor($id, $index)) . '" tabindex="-1"' : '')
        . '><h3>' . esc_html(wpbb_component_label($names, $row['target'] ?? 'Unknown target') . ' · ' . wpbb_page_name($row['page'] ?? 'Unknown page')) . '</h3>'
        . '<p class="wpbb-status">' . esc_html(wpbb_trial_status_label($status)) . '</p><p>Recorded ';
    wpbb_investigation_date($row['utc'] ?? null);
    echo '</p><p>' . ($path ? 'Signed local trial on <code>' . esc_html($path) . '</code>.' : 'Exact route unavailable in this saved trial.') . '</p>'
        . '<p>' . esc_html(wpbb_customer_brand($row['reason'] ?? 'No reason was recorded.')) . '</p>';
    if ($status === 'historical_verified') {
        echo '<p>Saved browser evidence is available for review. Approval requires current eligible evidence.'
            . (empty($row['browser_identified']) ? ' The browser receipt has no batch ID.' : '') . '</p>';
    }
    if (!empty($row['browser_utc'])) {
        echo '<p>Browser verification recorded ';
        wpbb_investigation_date($row['browser_utc']);
        echo '</p>';
    }
    if (isset($row['metrics'])) {
        $metrics = $row['metrics'];
        $baseline = $metrics['baseline'] ?? [];
        $trial = $metrics['exclude'] ?? [];
        $columns = isset($row['standalone'])
            ? [$baseline, $row['standalone_metrics']['a'] ?? [], $row['standalone_metrics']['b'] ?? [], $trial]
            : [$baseline, $trial];
        $rows = [];
        foreach (['ms' => ['HTTP median', ' ms'], 'request_php_ms' => ['PHP median', ' ms'], 'peak_memory_bytes' => ['Peak PHP allocation', ''], 'db_queries' => ['Database queries', '']] as $key => [$label, $unit]) {
            $values = array_map(static function ($arm) use ($key, $unit) {
                $value = $arm[$key] ?? null;
                return $key === 'peak_memory_bytes' && is_numeric($value) ? size_format($value) : wpbb_metric($value, $unit);
            }, $columns);
            $rows[] = array_merge([$label], $values);
        }
        $headers = isset($row['standalone']) ? ['Measurement', 'Baseline', 'First only', 'Second only', 'Combined']
            : ['Measurement', 'Baseline', 'Trial'];
        wpbb_rows($headers, $rows);
        $browser_asset = isset($row['scoped_fixture']) && ($row['kind'] ?? '') === 'styles';
        if (!$browser_asset && in_array($status, ['awaiting_browser', 'recommended', 'historical_verified'], true)
            && is_numeric($row['gain_ms'] ?? null) && $row['gain_ms'] > 0 && is_numeric($row['gain_percent'] ?? null)) {
            echo '<p>Observed server response improvement ' . esc_html(wpbb_metric($row['gain_ms'], ' ms') . ' (' . $row['gain_percent'] . '%)') . '.</p>';
        }
    }
    if ($link_batch && $id) {
        echo '<p><a href="' . esc_url(wpbb_investigation_url($id, $index)) . '">Open this trial in its investigation batch</a></p>';
    }
    if ($status === 'recommended') wpbb_adaptive_approval_link();
    if ($retest) {
        $later = $retest['row'];
        echo '<div class="wpbb-retest"><h4>Later retest on the same route</h4><p>' . esc_html(wpbb_trial_status_label($later['status'])) . ' · ';
        wpbb_investigation_date($later['utc'] ?? null);
        echo '</p><p>' . esc_html(wpbb_customer_brand($later['reason'] ?? 'No reason was recorded.')) . '</p>';
        wpbb_rows(['Measurement', 'Baseline', 'Trial'], [['HTTP median',
            wpbb_metric($later['metrics']['baseline']['ms'] ?? null, ' ms'),
            wpbb_metric($later['metrics']['exclude']['ms'] ?? null, ' ms')]]);
        echo '<p><a data-wpbb-retest href="' . esc_url(wpbb_investigation_url($retest['id'], $retest['index']))
            . '">Open the later verified retest</a></p></div>';
    }
    $samples = [];
    foreach ($row['samples'] ?? [] as $arm => $items) {
        foreach ($items as $sample) $samples[] = [
            (isset($row['standalone']) ? ['a' => 'First only', 'b' => 'Second only', 'exclude' => 'Combined'][$arm] ?? ucfirst($arm)
                : ucfirst($arm)), $sample['status'] ?? 'Request failed', wpbb_metric($sample['ms'] ?? null, ' ms'),
            !empty($sample['proof']['plan_verified']) ? 'Passed' : 'Missing or failed',
            $sample['proof']['php_errors'] ?? 'Unavailable',
        ];
    }
    wpbb_advanced_rows('Advanced details · signed samples', ['Arm', 'HTTP status', 'Elapsed', 'Correction proof', 'PHP warnings or errors'], $samples);
    if ($id && (isset($row['scoped_fixture']) || ($row['kind'] ?? null) === 'combination')) wpbb_scoped_browser_card($id, $index);
    echo '</article>';
}

function wpbb_scoped_browser_card($id, $index) {
    $trial = wpbb_scoped_browser_trial($id, $index);
    $jobs = wpbb_scoped_browser_jobs();
    $busy = $pending = $passed = false;
    $labels = ['queued' => 'Waiting for the isolated browser worker', 'running' => 'Browser checks in progress',
        'passed' => 'Scoped browser verification recorded', 'failed' => 'Browser verification failed',
        'expired' => 'Browser verification timed out', 'stale' => 'The saved browser proof is stale'];
    echo '<section data-wpbb-scoped-browser><h4>Browser verification</h4>';
    foreach ($jobs as $job) {
        $state = wpbb_scoped_browser_state($job);
        $busy = $busy || in_array($state, ['queued', 'running'], true);
        if (($job['job'] ?? null) !== $id || ($job['index'] ?? null) !== $index) continue;
        $matches = $trial && array_intersect_key($job, $trial) === $trial;
        if (in_array($state, ['queued', 'running', 'passed'], true) && !$matches) $state = 'stale';
        $pending = $pending || in_array($state, ['queued', 'running'], true);
        $passed = $passed || $state === 'passed';
        if (!isset($labels[$state])) continue;
        echo '<div data-wpbb-browser-state="' . esc_attr($state) . '"><p role="status">' . esc_html($labels[$state]) . '</p><p>Queued ';
        wpbb_investigation_date($job['created'] ?? null);
        echo '</p>';
        if (isset($job['finished'])) {
            echo '<p>Finished ';
            wpbb_investigation_date($job['finished']);
            echo '</p>';
        }
        if ($state === 'failed') {
            echo ($job['outcome'] ?? '') === 'invalid_receipt'
                ? '<p>The worker receipt could not be verified. Check the isolated worker before retrying.</p>'
                : '<p>Review the signed trials and browser checks, then retry in the isolated lab.</p>';
        } elseif ($state === 'expired') {
            echo '<p>Check that the isolated worker is running, then queue a new verification.</p>';
        } elseif ($state === 'stale') {
            echo $matches && ($job['state'] ?? null) === 'passed'
                ? '<p>This saved proof lacks the stylesheet transfer check. Queue a new verification.</p>'
                : '<p>Run a fresh scan and signed trial before requesting browser verification again.</p>';
        } elseif (in_array($state, ['queued', 'running'], true)) {
            echo '<p><a href="' . esc_url(wpbb_investigation_url($id, $index)) . '">Check browser verification progress</a></p>';
        }
        if (isset($job['receipt'])) {
            $receipt = $job['receipt'];
            $checks = [];
            foreach ($receipt['checks'] as $check => $verified) {
                $label = $check === 'transfer_omitted' ? 'Stylesheet transfer omitted during exclusion' : ucfirst(str_replace('_', ' ', $check));
                $checks[] = [$label, $verified ? 'Passed' : 'Failed'];
            }
            wpbb_rows(['Browser assertion', 'Recorded outcome'], $checks);
            $samples = [];
            foreach ($receipt['samples'] as $arm => $requests) {
                foreach ($requests as $sample) $samples[] = [ucfirst($arm), $sample['http_status'], $sample['php_errors'],
                    $sample['plan_verified'] ? 'Passed' : 'Failed'];
            }
            wpbb_advanced_rows('Worker signed requests', ['Arm', 'HTTP status', 'PHP errors', 'Signed plan'], $samples);
            echo '<p>Outside this correction’s verified scope ' . esc_html(implode(', ', array_map(static function ($scope) {
                return wpbb_page_name($scope);
            }, $receipt['uncovered']))) . '.</p>';
            if (($job['kind'] ?? null) === 'combination') {
                if ($state === 'passed') wpbb_adaptive_approval_link();
            } else {
                echo '<p>This receipt records the disposable fixture verification. Approval remains unavailable for this fixture workflow.</p>';
            }
        }
        echo '</div>';
    }
    if ($trial && !$passed && !$busy && wpbb_lab_policy_admin_allowed() && PHP_SAPI === 'cli-server') {
        echo '<form class="wpbb-scoped-browser-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="wpbb_scoped_browser_queue">'
            . '<input type="hidden" name="job_id" value="' . esc_attr($id) . '">'
            . '<input type="hidden" name="trial_index" value="' . esc_attr($index) . '">';
        wp_nonce_field('wpbb_scoped_browser_queue_' . $id . '_' . $index);
        submit_button('Queue isolated browser verification', 'secondary', 'submit', false);
        echo '</form>';
    } elseif (!$trial) {
        echo '<p>Browser verification requires a current signed trial and the isolated worker.</p>';
    } elseif (!$passed && $busy && !$pending) {
        echo '<p>Another browser verification is pending. Reopen this trial after it finishes.</p>';
    }
    echo '</section>';
}

function wpbb_investigation_batch_summary($batch) {
    $states = ['running' => 'In progress', 'complete' => 'Completed', 'interrupted' => 'Interrupted',
        'expired' => 'Expired', 'cancelled' => 'Cancelled'];
    $state = $batch['state'] ?? '';
    if ($state === 'running' && isset($batch['expires']) && $batch['expires'] <= time()) $state = 'expired';
    $id = wpbb_investigation_id($batch['id'] ?? null);
    echo '<p class="wpbb-status">' . esc_html($states[$state] ?? 'Batch status unavailable') . '</p>';
    if ($id) echo '<p>Batch ID <code>' . esc_html($id) . '</code></p>';
    echo '<p>Started ';
    wpbb_investigation_date($batch['created'] ?? null);
    if (!empty($batch['finished'])) {
        echo ' · Finished ';
        wpbb_investigation_date($batch['finished']);
    }
    echo '</p><p>Source scan ';
    wpbb_investigation_date($batch['source_scan'] ?? null);
    $source = wpbb_investigation_id($batch['source_scan_id'] ?? null);
    if ($source) echo ' · <code>' . esc_html($source) . '</code>';
    echo '</p>';
    $counts = array_count_values(array_filter(array_column($batch['results'], 'status'), 'is_string'));
    echo '<p>' . esc_html(sprintf('%d recorded trials · %d rejected · %d inconclusive · %d awaiting browser checks · %d with recorded browser verification',
        count($batch['results']), $counts['rejected'] ?? 0, $counts['inconclusive'] ?? 0,
        $counts['awaiting_browser'] ?? 0, ($counts['recommended'] ?? 0) + ($counts['historical_verified'] ?? 0))) . '</p>';
    if (!empty($counts['scoped_verified']) || !empty($counts['scoped_historical'])) {
        echo '<p>' . esc_html(sprintf('%d current scoped browser verifications · %d historical scoped browser verifications',
            $counts['scoped_verified'] ?? 0, $counts['scoped_historical'] ?? 0)) . '</p>';
    }
    if (!empty($batch['message'])) echo '<p>' . esc_html(wpbb_customer_brand($batch['message'])) . '</p>';
}

function wpbb_investigation_index($batches, $job, $names) {
    foreach ($batches as $batch) {
        $id = wpbb_investigation_id($batch['id'] ?? null);
        $current = $id && ($job['type'] ?? '') === 'optimize' && $id === ($job['id'] ?? null);
        echo '<article class="wpbb-card"' . ($id ? ' data-wpbb-investigation="' . esc_attr($id) . '"' : '')
            . '><h3>' . esc_html($current ? 'Current investigation batch' : 'Archived investigation batch') . '</h3>';
        wpbb_investigation_batch_summary($batch);
        if ($id) {
            $rows = [];
            foreach ($batch['results'] as $row) {
                $stamp = wpbb_investigation_stamp($row['utc'] ?? null);
                $rows[] = [$stamp ? gmdate('c', $stamp) : 'Date unavailable',
                    wpbb_component_label($names, $row['target'] ?? 'Unknown target'), wpbb_page_name($row['page'] ?? 'Unknown page'),
                    wpbb_trial_status_label($row['status'] ?? ''), wpbb_metric($row['metrics']['baseline']['ms'] ?? null, ' ms'),
                    wpbb_metric($row['metrics']['exclude']['ms'] ?? null, ' ms')];
            }
            wpbb_advanced_rows('Trial outcomes', ['Recorded', 'Component', 'Page', 'Outcome', 'Baseline median', 'Trial median'], $rows);
            echo '<p><a href="' . esc_url(wpbb_investigation_url($id)) . '">Open '
                . esc_html($current ? 'current' : 'archived') . ' investigation batch <span class="screen-reader-text">'
                . esc_html($id) . '</span></a></p>';
        } else {
            echo '<p>This older saved batch has no linkable ID.</p>';
            foreach ($batch['results'] as $row) wpbb_trial_view($row, $names);
        }
        echo '</article>';
    }
}

function wpbb_corrective_investigations($job, $names, $failures_only, $requested) {
    $batches = wpbb_investigation_dashboard_batches($job);
    $retests = wpbb_investigation_retests($batches);
    $unavailable = $requested !== null;
    $selected = null;
    if ($unavailable && ($id = wpbb_investigation_id($requested))) {
        foreach ($batches as $batch) {
            if (($batch['id'] ?? '') !== $id) continue;
            $selected = $batch;
            $unavailable = false;
            break;
        }
    }
    echo '<p><a href="' . esc_url(wpbb_dashboard_url('history') . '#wpbb-investigation-history') . '">Browse investigation history</a></p>';
    if (get_option('wpbb_lab_experiment', [])) {
        echo '<p><a href="' . esc_url(wpbb_dashboard_url('history') . '#wpbb-legacy-investigation') . '">Review the dated Beta 1 Events Calendar trial</a></p>';
    }
    if ($unavailable) {
        echo '<p role="status">That investigation batch is unavailable. The dashboard keeps the current batch and up to five archived batches.</p>';
        $failures_only = false;
    }
    if (!$batches) {
        echo '<p>No investigation batches have been saved.</p>';
        return;
    }

    if ($failures_only) {
        $counts = ['rejected' => 0, 'inconclusive' => 0];
        foreach ($batches as $batch) {
            foreach ($batch['results'] as $row) {
                if (isset($counts[$row['status'] ?? ''])) $counts[$row['status']]++;
            }
        }
        echo '<h3>Rejected and inconclusive trials</h3><p>' . esc_html(sprintf('%d rejected · %d inconclusive in retained batches',
            $counts['rejected'], $counts['inconclusive'])) . '</p>';
    } else {
        $batch = $selected ?? $batches[0];
        $id = wpbb_investigation_id($batch['id'] ?? null);
        echo '<section class="wpbb-investigation"' . ($id ? ' id="wpbb-investigation-' . esc_attr($id)
            . '" tabindex="-1" data-wpbb-investigation="' . esc_attr($id) . '"' : '') . '><h3>'
            . esc_html($selected ? 'Selected investigation batch' : 'Latest investigation batch') . '</h3>';
        wpbb_investigation_batch_summary($batch);
        if (!$batch['results']) echo '<p>No trial results were recorded for this batch.</p>';
        $batches = [$batch];
    }

    foreach ($batches as $batch) {
        $id = wpbb_investigation_id($batch['id'] ?? null);
        foreach ($batch['results'] as $index => $row) {
            $failed = in_array($row['status'] ?? '', ['rejected', 'inconclusive'], true);
            if ($failures_only && !$failed) continue;
            $retest = $failed ? ($retests[wpbb_investigation_trial_key($row)] ?? null) : null;
            $stamp = wpbb_investigation_stamp($row['utc'] ?? null);
            if (!$stamp || ($retest && $retest['stamp'] <= $stamp)) $retest = null;
            wpbb_trial_view($row, $names, $id, $index, $retest, $failures_only);
        }
    }
    if (!$failures_only) echo '</section>';
}

function wpbb_corrective_view($report, $job) {
    $names = wpbb_component_names($report ?? []);
    $views = [
        'opportunities' => 'Discovered opportunities', 'progress' => 'Investigations', 'verified' => 'Verified recommendations',
        'rejected' => 'Rejected experiments', 'applied' => 'Applied corrections', 'suspended' => 'Suspended corrections',
        'rolled_back' => 'Rolled-back corrections',
    ];
    $selected = isset($_GET['view']) && is_string($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only administrator view selection; no state mutation.
    if (!isset($views[$selected])) $selected = wpbb_investigation_batches($job) ? 'progress' : 'opportunities';
    $route = isset($_GET['route']) && is_string($_GET['route']) ? sanitize_key(wp_unslash($_GET['route'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only administrator view selection; no state mutation.
    $groups = ['plugin' => 'Conditional plugin processing', 'callback' => 'Expensive callbacks', 'scripts' => 'JavaScript optimization',
        'styles' => 'Stylesheet optimization', 'database' => 'Database maintenance', 'scheduler' => 'Scheduled task maintenance',
        'configuration' => 'Configuration improvements'];
    $group = isset($_GET['group']) && is_string($_GET['group']) ? sanitize_key(wp_unslash($_GET['group'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only administrator view selection; no state mutation.
    echo '<section class="wpbb-panel"><h2>Website optimization plan</h2>';
    if ($report && wpbb_optimization_ready()) {
        wpbb_dashboard_job_form('optimize', 'Investigate optimization opportunities', true);
        if ($selected === 'progress') wpbb_dashboard_job_form('combine', 'Compare two eligible corrections');
    } elseif (!$report) echo '<p>Analysis results appear here after the website has been checked.</p>';
    else echo '<p>Signed experiments require the isolated single-site runtime, enabled profiling agent and verified cache configuration.</p>';
    echo '<p>AdminLogic prioritizes a bounded group of trials. Temporary exclusions end with the signed request. Persistent corrections require separate storefront verification and explicit approval.</p>';
    echo '<nav class="wpbb-nav" aria-label="Investigation history views">';
    foreach ($views as $key => $label) {
        echo '<a href="' . esc_url(wpbb_dashboard_url('corrective', ['view' => $key])) . '"'
            . ($key === $selected ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
    }
    echo '</nav>';
    if ($selected === 'opportunities') {
        $items = $report ? wpbb_optimization_discover($report, wpbb_scan_routes()) : [];
        foreach (($report['corrective_plan']['candidates'] ?? []) as $item) {
            if ($item['page'] === 'database' || $item['page'] === 'scheduler') {
                $items[] = ['kind' => $item['page'], 'page' => $item['page'], 'name' => $item['target'], 'target' => $item['target'],
                    'status' => 'review', 'reason' => $item['proposed_test']];
            }
        }
        if (isset($report['investigation']['cache'])) $items[] = [
            'kind' => 'configuration', 'page' => 'home', 'name' => 'Cache configuration', 'target' => 'Cache configuration',
            'status' => 'review', 'reason' => 'Check the cache layers in Performance. The Pop Step clone uses an intentionally uncached test configuration.',
        ];
        echo '<p>';
        foreach (['' => 'All groups'] + $groups as $key => $label) {
            echo '<a class="button" href="' . esc_url(wpbb_dashboard_url('corrective', ['view' => $selected, 'group' => $key, 'route' => $route])) . '">'
                . esc_html($label) . '</a> ';
        }
        echo '</p>';
        if ($route) echo '<p>Filtered to ' . esc_html(wpbb_page_name($route)) . '. <a href="' . esc_url(wpbb_dashboard_url('corrective', ['view' => $selected])) . '">Show all pages</a></p>';
        foreach ($items as $item) {
            if (!isset($item['scoped_fixture']) || ($group && $group !== $item['kind']) || ($route && $route !== $item['page'])) continue;
            echo '<div class="wpbb-card"><h3>' . esc_html($item['target'] . ' · ' . wpbb_page_name($item['page'])) . '</h3>'
                . '<p>' . esc_html(wpbb_customer_brand($item['reason'])) . '</p>';
            wpbb_dashboard_job_form('optimize', 'Start signed trial for this fixture', false, '', wpbb_adaptive_candidate_id($item));
            echo '</div>';
        }
        foreach ($groups as $key => $label) {
            if ($group && $group !== $key) continue;
            $rows = [];
            foreach ($items as $item) {
                if ($item['kind'] !== $key || ($route && $item['page'] !== $route)) continue;
                $name = $key === 'plugin' ? wpbb_plugin_display_name($item['target'], $item['name']) : wpbb_component_label($names, $item['name']);
                $rows[] = [$name, wpbb_page_name($item['page']), $item['status'] === 'eligible' ? 'Eligible for trial' : 'Review needed',
                    $item['reason'], isset($item['observation']['self_ms']) ? wpbb_metric($item['observation']['self_ms'], ' ms') : '—',
                    in_array($key, ['callback', 'scripts', 'styles'], true) ? $item['target'] : '—'];
            }
            if (!$rows) continue;
            echo '<h3>' . esc_html($label) . '</h3>';
            wpbb_rows(['Component', 'Page', 'Status', 'Evidence and next action', 'Observed callback self time', 'Callback or asset'], $rows);
        }
    } elseif (in_array($selected, ['progress', 'rejected'], true)) {
        $batch = isset($_GET['batch']) ? (is_string($_GET['batch']) ? wp_unslash($_GET['batch']) : '') : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only administrator view selection; no state mutation; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        wpbb_corrective_investigations($job, $names, $selected === 'rejected', $selected === 'progress' ? $batch : null);
    } elseif ($selected === 'verified') {
        wpbb_intelligence_panel($names);
        if (!wpbb_lab_allowed()) echo '<p>Verified recommendations are available after signed experiments and browser checks in the isolated runtime.</p>';
    } else {
        wpbb_lab_policy_panel($selected);
        if (!wpbb_lab_policy_allowed()) echo '<p>Persistent policies are currently supported in the prepared isolated runtime.</p>';
    }
    echo '</section>';
}

function wpbb_plugins_view($report) {
    $names = wpbb_component_names($report);
    $declared = array_column($report['dependencies'] ?? [], 'declared_dependencies', 'plugin');
    echo '<section class="wpbb-panel"><h2>Plugin inventory and observed activity</h2>'
        . '<p>WordPress’s declared requirements and observed callbacks and assets are different kinds of evidence. Dynamic PHP and shared database usage can leave dependencies unresolved.</p>';
    foreach ($report['plugins'] ?? [] as $plugin) {
        $file = $plugin['file'];
        $slug = preg_replace('/\.php$/D', '', explode('/', $file, 2)[0]);
        $component = 'plugin/' . $slug;
        $profile_rows = [];
        $callbacks = [];
        $assets = [];
        foreach ($report['deep_profile'] ?? [] as $page => $probe) {
            if (!is_array($probe) || empty($probe['profile'])) continue;
            $profile = $probe['profile'];
            $callback = $profile['callback_profile'] ?? [];
            $ms = $callback['component_self_ms'][$component] ?? $callback['owner_self_ms'][$slug] ?? null;
            $load = $profile['plugin_load_intervals_ms'][$file] ?? null;
            if ($ms !== null || $load !== null) $profile_rows[] = [wpbb_page_name($page), wpbb_metric($ms, ' ms'), wpbb_metric($load, ' ms')];
            foreach ($callback['top_callbacks'] ?? [] as $row) {
                if (($row['component'] ?? 'plugin/' . $row['owner']) === $component && count($callbacks) < 20) {
                    $callbacks[] = [wpbb_page_name($page), $row['hook'], $row['callback'], wpbb_metric($row['self_ms'], ' ms')];
                }
            }
            foreach ($profile['asset_inventory'] ?? [] as $kind => $items) {
                foreach ($items as $asset) {
                    if (($asset['component'] ?? null) === $component && count($assets) < 30) {
                        $assets[] = [wpbb_page_name($page), $kind, $asset['handle'], $asset['printed'] ? 'Printed' : 'Queued', implode(', ', $asset['dependencies'])];
                    }
                }
            }
        }
        echo '<details class="wpbb-card"><summary>' . esc_html(wpbb_component_label($names, $file) . ' · ' . ($plugin['active'] ? 'Active' : 'Inactive') . ' · ' . $plugin['version']) . '</summary>';
        $dep = array_map(static function ($slug) use ($names) { return wpbb_component_label($names, $slug); }, $declared[$file] ?? []);
        echo '<p><strong>Declared requirements</strong> · ' . esc_html($dep ? implode(', ', $dep) : 'No plugin requirements declared in its header') . '</p>';
        if ($profile_rows) wpbb_rows(['Observed page', 'Callback self time', 'Initial loading interval'], $profile_rows);
        else echo '<p>The scan recorded no component-specific timing for this plugin.</p>';
        wpbb_advanced_rows('Advanced details · observed callbacks', ['Page', 'Hook', 'Callback', 'Self time'], $callbacks);
        wpbb_advanced_rows('Advanced details · observed assets and dependencies', ['Page', 'Type', 'Handle', 'State', 'Dependencies'], $assets);
        $associated = [];
        foreach ($report['database_ownership']['tables'] ?? [] as $table) {
            if ($table[1] === $plugin['name']) $associated[] = [$table[0], $table[2], $table[3]];
        }
        wpbb_advanced_rows('Advanced details · associated tables', ['Table suffix', 'Ownership evidence', 'Basis'], $associated);
        if ($plugin['active']) wpbb_action('Review corrective investigations', 'Review current opportunities and experiments under Website Improvements.', 'corrective');
        echo '</details>';
    }
    echo '<h3>Related functions</h3>';
    wpbb_rows(['Category', 'Components', 'Interpretation'], array_map(static function ($row) use ($names) {
        $label = $row['category'];
        $message = 'Review enabled features and runtime evidence before changing a component.';
        if ($label === 'Performance' && in_array('flying-scripts', $row['plugins'], true) && in_array('host-webfonts-local', $row['plugins'], true)) {
            $message = 'Flying Scripts delays selected JavaScript. OMGF manages font delivery. They address different work.';
        } elseif ($label === 'Redirects') {
            $message = 'Check the enabled Rank Math module and active rule counts before considering consolidation.';
        }
        return [$label, implode(', ', array_map(static function ($slug) use ($names) { return wpbb_component_label($names, $slug); }, $row['plugins'])), $message];
    }, $report['investigation']['possible_overlap'] ?? []));
    if (!empty($report['investigation']['redirect_activity'])) {
        $rows = [];
        foreach ($report['investigation']['redirect_activity'] as $slug => $activity) {
            $rows[] = [wpbb_component_label($names, $slug), $activity['module'], $activity['active_rules']];
        }
        wpbb_rows(['Redirect component', 'Module status', 'Stored active rules'], $rows);
    }
    echo '</section>';
}

function wpbb_database_view($report) {
    $health = $report['database_health'] ?? [];
    $ownership = $report['database_ownership'] ?? [];
    $ownership_summary = wpbb_database_ownership_summary($report);
    echo '<section class="wpbb-panel"><h2>Database observations</h2><p>Storage and row estimates describe this site at scan time. Storage recovery and request performance need separate verification.</p><div class="wpbb-grid">';
    wpbb_card('Estimated table allocation', size_format($report['database_bytes'] ?? 0));
    wpbb_card('Autoloaded option values', size_format($report['autoload_bytes'] ?? 0));
    wpbb_card('Expired transient timeouts', $health['expired_transients']['timeout_records'] ?? 'Unavailable');
    wpbb_card('Saved content revisions', $health['revisions']['records'] ?? 'Unavailable');
    wpbb_card('Sampled metadata rows missing a post parent', $health['postmeta_sample']['missing_parent'] ?? 'Unavailable');
    echo '</div>';
    $autoload_options = [];
    foreach ($report['largest_autoload_options'] ?? [] as $row) {
        $autoload_options[] = [$row['option_name'], size_format($row['bytes'], 1)];
    }
    wpbb_advanced_rows('Largest autoloaded options', ['Option name', 'Stored value size'], $autoload_options);
    if ($ownership_summary) {
        echo '<h3>Table ownership evidence</h3><p>Schema associations indicate a likely origin. Active integrations and unidentified tables need protection until current ownership and usage can be verified.</p>';
        $rows = [];
        foreach ($ownership_summary['groups'] as $group => $count) $rows[] = [$ownership_summary['labels'][$group], $count];
        if ($ownership_summary['scope'] === 'earlier_namespace_sample') {
            echo '<p>Run a fresh check for the more detailed ownership review.</p>';
        }
        echo '<div id="wpbb-database-ownership">';
        wpbb_rows(['Evidence group', 'Tables'], $rows);
        echo '</div>';
        if ($ownership_summary['limited']) echo '<p>The ownership sample was limited to 500 tables.</p>';
        $groups = [];
        foreach ($ownership['tables'] ?? [] as $row) {
            $group = $row[2];
            $row[5] = size_format($row[5], 1);
            $groups[$group][] = [$row[0], $row[1], $row[3], $row[4], $row[5]];
        }
        foreach ($groups as $group => $rows) {
            wpbb_advanced_rows($group, ['Table suffix', 'Associated owner', 'Basis', 'Estimated rows', 'Allocation'], $rows);
        }
        $options = [];
        foreach ($ownership['known_options'] ?? [] as [$name, $owner, $bytes]) {
            $options[] = [$name, $owner, size_format($bytes, 1)];
        }
        wpbb_advanced_rows('Recognized Wordfence and WP Rocket options', ['Option name', 'Associated plugin', 'Stored value size'], $options);
    }
    echo '</section><section class="wpbb-panel"><h2>Maintenance preview</h2>';
    echo '<p>Review expired timeout rows and their matching values. This inventory includes records that must stay protected.</p>';
    echo '<p><a class="button" href="' . esc_url(wpbb_dashboard_url('database', ['preview' => wp_create_nonce('wpbb_database_preview')])) . '">Preview expired transient records</a></p>';
    if (isset($_GET['preview']) && is_string($_GET['preview'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['preview'])), 'wpbb_database_preview')) {
        $preview = wpbb_database_transient_preview(25);
        if ($preview === null) {
            echo '<p role="status">The preview could not read this site’s options table. Review database availability and retry.</p>';
        } else {
            echo '<p role="status">' . esc_html(sprintf('Inspected %d rows containing %s of stored values. %d rows qualify for removal.',
                $preview['inspected_records'], size_format($preview['stored_value_bytes_estimate'], 1), $preview['deletion_eligible_records'])) . '</p>';
            $rows = [];
            foreach ($preview['records'] as $row) {
                $rows[] = [$row['timeout_id'], $row['value_id'] ?? 'No matching value', gmdate('c', $row['expiry_timestamp']),
                    size_format($row['value_bytes'], 1), $row['ownership'] === 'unresolved' ? 'Unresolved' : 'Protected integration'];
            }
            wpbb_rows(['Timeout option ID', 'Value option ID', 'Expired', 'Stored values', 'Ownership'], $rows);
            if ($preview['more_records_exist']) echo '<p>This preview displays up to 25 expired timeouts.</p>';
        }
    }
    echo '</section>';
    $maintenance = isset($_GET['maintenance']) && is_string($_GET['maintenance'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['maintenance'])), 'wpbb_database_maintenance_preview');
    wpbb_database_maintenance_view($maintenance);
}

function wpbb_errors_view($report) {
    $labels = [
        'parse_error' => 'PHP could not parse a file', 'memory_limit' => 'PHP ran out of memory',
        'execution_limit' => 'A request reached its PHP time limit', 'uncaught_exception' => 'An unhandled exception stopped execution',
        'fatal_error' => 'A fatal PHP error stopped execution',
    ];
    echo '<section class="wpbb-panel"><h2>PHP errors in the diagnostic sample</h2>';
    $rows = [];
    foreach ($report['accessible_error_logs'] ?? [] as $log) {
        foreach ($log['matching_lines_by_category'] ?? [] as $category => $count) {
            if ($count) $rows[] = [$labels[$category] ?? $category, 'High', $count, $log['source'], 'Component and resolution unverified'];
        }
    }
    $coverage = wpbb_diagnostic_error_evidence($report);
    if ($coverage['freshness'] === 'historical') {
        echo '<p role="status">These log counts are from an earlier scan. Run a new diagnostic scan for recent evidence.</p>';
    } elseif ($coverage['freshness'] === 'timestamp_unavailable') {
        echo '<p role="status">The date of this log sample is unavailable.</p>';
    }
    if ($coverage['activity'] !== null) {
        $activity = $coverage['activity'];
        $windows = [];
        foreach (['last_24_hours' => '24 hours before the scan', 'older' => 'Earlier', 'undated' => 'Time unavailable'] as $key => $label) {
            $windows[] = array_merge([$label], array_values($activity[$key]));
        }
        wpbb_rows(['Log sample period', 'Fatal errors', 'Warnings', 'Notices', 'Deprecations'], $windows);
        if ($activity['repeated_entries']) {
            $repeats = $activity['repeated_entries'];
            $message = $repeats === 1 ? '1 log entry repeated a message within the same sample.'
                : number_format_i18n($repeats) . ' log entries repeated messages within the same sample.';
            echo '<p>' . esc_html($message) . '</p>';
        }
    }
    if ($rows) wpbb_rows(['Description', 'Severity', 'Sampled entries', 'Context', 'Investigation status'], $rows);
    else echo '<p>' . ($coverage['state'] === 'unavailable'
        ? 'No site-scoped PHP log was readable during the scan.' : 'No fatal categories appeared in the sampled portion of the log.') . '</p>';
    echo '<p>Counts describe a bounded log sample. Use your host’s PHP log to establish the component and occurrence window when an error repeats.</p></section>';
    if (!empty($report['content_profile'])) {
        echo '<section class="wpbb-panel"><h2>PHP errors during sampled page visits</h2>';
        $current = wpbb_browser_observation_source($report);
        $rows = [];
        foreach ($report['content_profile'] as $page => $profile) {
            $sample = isset($current['routes'][$page]) ? $profile['php_error_observation'] ?? [] : [];
            $counts = [];
            foreach (['warnings', 'notices', 'deprecations'] as $key) {
                $value = $sample[$key] ?? null;
                $counts[] = $value === 1000 ? '1,000 or more' : ($value ?? 'Unavailable');
            }
            $rows[] = array_merge([wpbb_page_name($page, $report),
                isset($sample['fatal']) ? ($sample['fatal'] ? 'Observed' : 'None observed') : 'Unavailable'], $counts);
        }
        wpbb_rows(['Page', 'Fatal error', 'Warnings', 'Notices', 'Deprecations'], $rows);
        echo '<p>Each available row covers one signed visit after WordPress initialized plugins and the theme. '
            . 'Host logs can cover earlier errors, background jobs and other visits. Recoverable error counts can be unavailable when the site uses its own PHP error handler.</p></section>';
    }
    echo '<section class="wpbb-panel"><h2>Background jobs</h2>';
    $rows = [];
    foreach ($report['action_scheduler'] ?? [] as $row) $rows[] = [ucfirst($row['status']), $row['count']];
    wpbb_rows(['Job status', 'Recorded count'], $rows);
    $rows = [];
    foreach ($report['investigation']['failed_actions_by_hook'] ?? [] as $row) $rows[] = [
        $row['hook'], $row['count'], !empty($row['latest_scheduled_utc']) ? gmdate('c', strtotime($row['latest_scheduled_utc'] . ' UTC')) : 'Unavailable',
    ];
    wpbb_advanced_rows('Failed job groups', ['Hook', 'Count', 'Latest scheduled time'], $rows);
    $rows = [];
    foreach ($report['cron_hooks'] ?? [] as $hook => $row) $rows[] = [
        $hook, $row['count'], $row['overdue'],
        !empty($report['extended']['cron_callbacks_in_admin_context'][$hook]) ? 'Observed' : 'Unobserved here',
    ];
    $handler_context = ($report['extended']['cron_callback_context'] ?? '') === 'wordpress_cron'
        ? 'Handler during WordPress cron' : 'Handler in admin context';
    wpbb_advanced_rows('Advanced details · scheduled hooks', ['Hook', 'Scheduled', 'Overdue', $handler_context], $rows);
    echo '<p>Handlers can register only during cron or another request. Review recurring failures and confirm job safety before retrying.</p></section>';
}

function wpbb_history_view($history, $job) {
    echo '<section class="wpbb-panel"><h2>Diagnostic scans</h2>';
    $rows = [];
    foreach ($history as $scan) $rows[] = [
        $scan['generated_utc'], wpbb_metric($scan['performance']['home']['median_ms'] ?? null, ' ms'),
        wpbb_metric($scan['performance']['shop']['median_ms'] ?? null, ' ms'),
    ];
    if (!$rows) echo '<p>No diagnostic scans have been saved.</p>';
    wpbb_rows(['Evidence collected', 'Homepage median', 'Shop median'], $rows);
    echo '</section><section class="wpbb-panel" id="wpbb-investigation-history"><h2>Corrective experiments</h2>';
    $names = wpbb_component_names($history[0] ?? []);
    $batches = wpbb_investigation_dashboard_batches($job);
    if ($batches) wpbb_investigation_index($batches, $job, $names);
    else echo '<p>No investigation batches have been saved.</p>';
    echo '</section>';
    if ($legacy = get_option('wpbb_lab_experiment', [])) {
        echo '<section class="wpbb-panel" id="wpbb-legacy-investigation"><h2>Historical Events Calendar trial</h2><p>Beta 1 local lab evidence collected ';
        wpbb_investigation_date($legacy['utc'] ?? null);
        echo '.</p><p>Each page used three requests per arm. The results record server observations. Browser verification was outstanding.</p>';
        wpbb_lab_panel_results($legacy);
        echo '</section>';
    }
    wpbb_lab_policy_panel('', null, false);
    echo '<section class="wpbb-panel"><h2>Recorded site changes</h2>';
    $rows = [];
    foreach (get_option('wpbb_changes', []) as $entry) {
        $rows[] = [$entry['utc'], $entry['event'], wpbb_component_label($names, $entry['subject']), $entry['user_id']];
    }
    if (!$rows) echo '<p>No plugin, theme or update changes were recorded.</p>';
    wpbb_rows(['Recorded', 'Event', 'Component', 'WordPress user ID'], $rows);
    echo '</section>';
}

function wpbb_settings_view($auto, $ai_status) {
    echo '<section class="wpbb-panel"><h2>' . esc_html__('Edition and version', 'gtg-adminlogic') . '</h2><p>'
        . esc_html(sprintf(
            /* translators: %s: installed plugin version. */
            __('GTG AdminLogic Lite %s', 'gtg-adminlogic'), WPBB_VERSION
        )) . '</p></section>';
    echo '<section class="wpbb-panel"><h2>Startup preference</h2>';
    if (isset($_GET['saved']) && $_GET['saved'] === '1') echo '<p role="status">Your preference was saved.</p>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only administrator view selection; no state mutation.
    wpbb_startup_form($auto);
    echo '</section><section class="wpbb-panel"><h2>Diagnostics and resource limits</h2>';
    wpbb_rows(['Control', 'Current setting'], [
        ['Signed profiling agent', wpbb_agent_ready() ? 'Enabled' : 'Unavailable'],
        ['Diagnostic public requests', 'Three ordinary samples per supported page'],
        ['Investigation batch', 'Up to six trials, one sample at a time'],
        ['Investigation expiry', '30 minutes, or up to 90 for a larger scheduled scan'],
        ['Adaptive Loading environment', wpbb_lab_policy_allowed() ? 'Prepared isolated lab' :
            (wpbb_native_corrections_supported() ? 'Standard WordPress' : 'Assessment only in this configuration')],
    ]);
    echo '<p>WordPress can continue supported scans after you close this page. If background processing is unavailable, '
        . 'resume your saved investigation from any GTG AdminLogic tab before it expires.</p></section>';
    wpbb_ai_settings($ai_status);
    wpbb_uninstall_retention_form();
}
