<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/adaptive-dependencies.php';
require_once __DIR__ . '/scoped-browser.php';

/** Restrict automated correction trials to the existing isolated runtime. */
function wpbb_optimization_ready() {
    return wpbb_lab_policy_allowed() && wpbb_agent_ready() && defined('AUTH_KEY') && !wpbb_lab_page_cache_configured();
}

function wpbb_optimization_path($url) {
    $home = wp_parse_url(home_url('/'));
    $route = wp_parse_url($url);
    if (!$route || isset($route['query']) || isset($route['fragment'])
        || isset($route['user']) || isset($route['pass'])) return null;
    foreach (['host', 'scheme', 'port'] as $key) {
        if (($route[$key] ?? null) !== ($home[$key] ?? null)) return null;
    }
    return $route['path'] ?? '/';
}

function wpbb_optimization_discover($report, $routes) {
    $active = get_option('active_plugins', []);
    $graph = wpbb_adaptive_dependency_graph(wpbb_lab_plugin_requirements($active));
    $usage = wpbb_adaptive_usage_matrix($report);
    // These families have a bounded storefront review path. All other components require manual review.
    $reviewed = ['the-events-calendar', 'all-in-one-wp-migration', 'duplicate-page', 'code-profiler', 'noticecommander-lite'];
    $rows = [];
    foreach ($routes as $page => $url) {
        $path = wpbb_optimization_path($url);
        $probe = $report['deep_profile'][$page] ?? [];
        if ($path === null || ($probe['http_status'] ?? 0) !== 200 || empty($probe['profile'])) continue;
        $profile = $probe['profile'];
        $callbacks = $profile['callback_profile'] ?? [];
        $published_owners = [];
        $external_dependencies = [];
        $calendar_assets = ['tribe-events-v2-single-skeleton', 'tribe-events-v2-single-skeleton-full',
            'tec-events-elementor-widgets-base-styles', 'tec-user-agent'];
        $calendar_content = false;
        $ordinary_samples = $report['performance'][$page]['samples'] ?? [];
        foreach ($ordinary_samples as $sample) {
            if (($sample['storefront_markers']['events'] ?? true) !== false
                || ($sample['html_bytes_sampled'] ?? 0) >= 1048576) $calendar_content = true;
        }
        $calendar_content = $calendar_content || count($ordinary_samples) !== 3
            || ($report['performance'][$page]['success_count'] ?? 0) !== 3;
        foreach ($profile['asset_inventory'] ?? [] as $assets) {
            foreach ($assets as $asset) {
                if (empty($asset['printed'])) continue;
                $owner = $asset['component'] ?? '';
                if ($owner !== '') $published_owners[$owner][] = $asset['handle'];
                foreach ($asset['dependencies'] ?? [] as $dependency) $external_dependencies[$dependency][$owner] = true;
            }
        }
        foreach ($report['plugins'] ?? [] as $plugin) {
            $file = $plugin['file'] ?? '';
            if (!in_array($file, $active, true)) continue;
            $slug = preg_replace('/\.php$/D', '', explode('/', $file, 2)[0]);
            $component = 'plugin/' . $slug;
            $load = $profile['plugin_load_intervals_ms'][$file] ?? null;
            if (!is_numeric($load)) continue;
            $self = (float) ($callbacks['component_self_ms'][$component] ?? $callbacks['owner_self_ms'][$slug] ?? 0);
            $plan = wpbb_lab_plan(['path' => $path, 'plugins' => [$file]]);
            $reason = '';
            $dependency = wpbb_adaptive_dependency_issue($graph, [$file]);
            if ($dependency !== '') {
                $reason = $dependency;
            } elseif (!$plan || !in_array($slug, $reviewed, true)) {
                $reason = 'Observed frontend processing. Review the component’s responsibilities before an exclusion trial.';
            } elseif (!empty($usage[$file][$page]['signals'])) {
                $reason = 'Page content refers to functionality supplied by this component.';
            } elseif ($slug === 'the-events-calendar' && preg_grep('~^(?:events-calendar-pro|event-tickets|tribe-ext|the-events-calendar-category-colors)~i', array_diff($active, [$file]))) {
                $reason = 'An active calendar companion needs review.';
            } elseif ($slug === 'the-events-calendar' && $calendar_content) {
                $reason = 'The sampled page has calendar markers or incomplete storefront evidence.';
            } elseif (!empty($published_owners[$component])) {
                $handles = $published_owners[$component];
                if ($slug !== 'the-events-calendar' || array_diff($handles, $calendar_assets)) {
                    $reason = 'The page printed an asset associated with this component.';
                }
                foreach ($handles as $handle) {
                    if (array_diff_key($external_dependencies[$handle] ?? [], [$component => true])) {
                        $reason = 'A printed resource from a different component declares an asset dependency.';
                    }
                }
            }
            if (!$reason && max($self, $load) < 10) {
                $reason = 'The observed cost was below the trial threshold.';
            }
            $rows[] = [
                'page' => $page, 'name' => $plugin['name'], 'kind' => 'plugin', 'target' => $file,
                'plan' => $plan, 'observation' => ['load_ms' => $load, 'self_ms' => $self], 'score' => max($self, $load),
                'status' => $reason ? 'review' : 'eligible', 'dependency_protected' => $dependency !== '',
                'usage' => $usage[$file][$page] ?? [],
                'reason' => $reason ?: 'The sampled route passed the conservative dependency and content gates. Dynamic usage still needs browser review.',
            ];
        }
        foreach (array_slice($callbacks['top_callbacks'] ?? [], 0, 18) as $callback) {
            if (!in_array($callback['hook'] ?? '', ['wp_head', 'wp_footer'], true)) continue;
            $rule = ['hook' => $callback['hook'], 'name' => $callback['registered_name'] ?? '', 'priority' => $callback['priority'] ?? null];
            $rows[] = [
                'page' => $page, 'name' => $callback['owner'], 'kind' => 'callback', 'target' => $callback['callback'],
                'plan' => wpbb_lab_plan(['path' => $path, 'callbacks' => [$rule]]),
                'observation' => ['self_ms' => $callback['self_ms']], 'score' => $callback['self_ms'], 'status' => 'review',
                'reason' => 'Confirm the callback purpose and relevant browser interactions before suppression.',
            ];
        }
        foreach (['scripts', 'styles'] as $kind) {
            $listed = 0;
            foreach ($profile['asset_inventory'][$kind] ?? [] as $asset) {
                if (empty($asset['printed']) || empty($asset['owner']) || ++$listed > 25) continue;
                $protected = !empty($asset['has_inline']) || !empty($asset['has_module_dependencies'])
                    || !empty($asset['required_by_printed_asset']) || !empty($asset['missing_dependencies']);
                $rows[] = [
                    'page' => $page, 'name' => $asset['owner'], 'kind' => $kind, 'target' => $asset['handle'],
                    'plan' => $protected ? null : wpbb_lab_plan(['path' => $path, $kind => [$asset['handle']]]),
                    'observation' => [], 'score' => 0, 'status' => 'review',
                    'reason' => $protected ? 'Registered dependency or attached code protects this resource.'
                        : 'Browser usage and transfer verification are required before unloading.',
                ];
            }
        }
    }
    foreach (wpbb_scoped_browser_candidates($report) as $candidate) {
        $rows = array_filter($rows, static function ($row) use ($candidate) {
            return $row['kind'] !== $candidate['kind'] || $row['plan'] !== $candidate['plan'];
        });
        $rows[] = $candidate;
    }
    usort($rows, static function ($a, $b) {
        return ($b['score'] <=> $a['score']) ?: strcmp($a['page'] . $a['kind'] . $a['target'], $b['page'] . $b['kind'] . $b['target']);
    });
    return $rows;
}

function wpbb_adaptive_candidate_id($row) {
    return hash('sha256', wp_json_encode([$row['page'], $row['kind'], $row['target'], $row['plan']]));
}

/** Choose two measured, still-eligible plugin trials from the same current scan and route. */
function wpbb_optimization_pair($archive, $scan, $eligible) {
    if (empty($scan['source_scan_id'])) return null;
    $measured = [];
    foreach ($archive as $batch) {
        if (($batch['source_scan_id'] ?? null) !== $scan['source_scan_id']
            || ($batch['context'] ?? null) !== $scan['context']) continue;
        foreach ($batch['results'] ?? [] as $trial) {
            if (($trial['kind'] ?? '') !== 'plugin' || isset($trial['scoped_fixture'])
                || !in_array($trial['status'] ?? '', ['awaiting_browser', 'recommended'], true)
                || !isset($trial['target_entries'], $trial['plan'])) continue;
            if ($trial['target_entries'] !== wpbb_adaptive_target_entries($trial['plan'])) continue;
            $measured[wpbb_adaptive_candidate_id($trial)] = true;
        }
    }
    $used = [];
    $graph = wpbb_adaptive_dependency_graph(wpbb_lab_plugin_requirements(get_option('active_plugins', [])));
    foreach ($eligible as $entry) {
        if (!isset($measured[wpbb_adaptive_candidate_id($entry)]) || ($entry['kind'] ?? '') !== 'plugin') continue;
        $page = $entry['page'];
        foreach ($used[$page] ?? [] as $first) {
            $pair = wpbb_lab_combination(['a' => $first['plan'], 'b' => $entry['plan']]);
            if (!$pair || wpbb_adaptive_dependency_issue($graph, $pair['combined']['plugins']) !== '') continue;
            $targets = wpbb_adaptive_target_entries($pair['combined']);
            if ($targets === null) continue;
            return [
                'page' => $page, 'kind' => 'combination', 'target' => $first['target'] . ' + ' . $entry['target'],
                'plan' => $pair['combined'], 'target_entries' => $targets,
                'standalone' => ['a' => $pair['a'], 'b' => $pair['b']],
            ];
        }
        $used[$page][] = $entry;
    }
    return null;
}

function wpbb_optimization_evaluate_pair($samples) {
    $result = wpbb_optimization_evaluate($samples);
    if ($result['status'] === 'rejected') return $result;
    foreach (['a', 'b'] as $standalone) {
        $comparison = wpbb_optimization_evaluate([
            'baseline' => $samples[$standalone] ?? [],
            'exclude' => $samples['exclude'], 'recovery' => $samples['recovery'],
        ]);
        $result['standalone_metrics'][$standalone] = $comparison['metrics']['baseline'] ?? [];
        if ($comparison['status'] === 'rejected' || ($result['status'] === 'awaiting_browser'
            && $comparison['status'] !== 'awaiting_browser')) {
            $result['status'] = $comparison['status'];
            $result['reason'] = 'The combination did not establish a repeatable improvement over both individual trials with intact page evidence.';
        }
    }
    if ($result['status'] === 'awaiting_browser') {
        $result['reason'] = 'The combined trial improved on baseline and both individual trials. Verify storefront interactions before approval.';
    }
    return $result;
}

function wpbb_optimization_evaluate($samples, $browser_asset = false) {
    $required = ['baseline' => 3, 'exclude' => 3, 'recovery' => 1];
    foreach ($required as $arm => $count) {
        if (count($samples[$arm] ?? []) !== $count) return ['status' => 'inconclusive', 'reason' => 'The sample set is incomplete.'];
        foreach ($samples[$arm] as $sample) {
            if (empty($sample['valid'])) {
                return ['status' => 'rejected', 'reason' => 'A signed request failed its HTTP, PHP or correction proof.'];
            }
        }
    }
    $reference = $samples['baseline'][0];
    foreach ($samples as $arm) {
        foreach ($arm as $sample) {
            foreach (['headings', 'product_markers', 'cart_markers', 'checkout_markers', 'storefront_markers'] as $field) {
                if ($reference[$field] !== $sample[$field]) return ['status' => 'rejected', 'reason' => 'A page heading or storefront marker changed between requests.'];
            }
            $sample_size = $sample['comparison_bytes'] ?? $sample['bytes'];
            $reference_size = $reference['comparison_bytes'] ?? $reference['bytes'];
            if (abs($sample_size - $reference_size) > max(1000, $reference_size * .10)) {
                return ['status' => 'rejected', 'reason' => 'The sampled page size changed beyond the integrity tolerance.'];
            }
        }
    }
    $metrics = [];
    foreach (['baseline', 'exclude'] as $arm) {
        $metrics[$arm]['ms'] = wpbb_median(array_column($samples[$arm], 'ms'));
        foreach (['request_php_ms', 'peak_memory_bytes', 'db_queries'] as $key) {
            $metrics[$arm][$key] = wpbb_median(array_column(array_column($samples[$arm], 'proof'), $key));
        }
    }
    $baseline = $metrics['baseline'];
    $exclude = $metrics['exclude'];
    $gain = round($baseline['ms'] - $exclude['ms'], 1);
    $threshold = wpbb_optimization_gain_threshold($baseline['ms']);
    $wins = wpbb_optimization_pair_gains($samples);
    $regression = wpbb_optimization_regression($baseline, $exclude);
    $faster = $gain >= $threshold && wpbb_median($wins) >= $threshold && min($wins) > 0;
    $passed = !$regression && ($faster || ($browser_asset && $gain >= -$threshold));
    return [
        'status' => $passed ? 'awaiting_browser' : 'inconclusive',
        'reason' => $passed ? ($browser_asset && !$faster
            ? 'Signed exclusion, page integrity and recovery passed. The browser must establish a transfer benefit and verify interactions.'
            : 'Signed inclusion, exclusion, HTML checks and recovery passed. Verify storefront interactions before approval.')
            : 'The paired requests did not establish a repeatable gain within the server regression limits.',
        'metrics' => $metrics, 'gain_ms' => $gain, 'gain_percent' => round(100 * $gain / max(1, $baseline['ms']), 1),
    ];
}

function wpbb_optimization_gain_threshold($baseline_ms) {
    return max(10, $baseline_ms * .05);
}

function wpbb_optimization_pair_gains($samples) {
    if (count($samples['baseline'] ?? []) !== 3 || count($samples['exclude'] ?? []) !== 3) return [];
    $wins = [];
    foreach ($samples['baseline'] as $i => $sample) {
        $comparison = $samples['exclude'][$i] ?? [];
        if (!is_numeric($sample['ms'] ?? null) || !is_numeric($comparison['ms'] ?? null)) return [];
        $wins[] = $sample['ms'] - $comparison['ms'];
    }
    return $wins;
}

function wpbb_optimization_regression($baseline, $exclude) {
    foreach (['request_php_ms' => 10, 'peak_memory_bytes' => 2097152, 'db_queries' => 2] as $key => $floor) {
        if (isset($exclude[$key], $baseline[$key]) && $exclude[$key] - $baseline[$key] > max($floor, $baseline[$key] * .10)) return true;
    }
    return false;
}
