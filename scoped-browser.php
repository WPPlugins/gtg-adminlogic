<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/investigation-history.php';

const WPBB_SCOPED_BROWSER_OPTION = 'wpbb_scoped_browser_jobs';
const WPBB_SCOPED_BROWSER_LIFETIME = 300;
const WPBB_SCOPED_BROWSER_LIMIT = 8;

function wpbb_scoped_browser_enabled() {
    if (!defined('WPBB_SCOPED_BROWSER_WORKER') || WPBB_SCOPED_BROWSER_WORKER !== true
        || !defined('WPBB_SCOPED_BROWSER_FIXTURES') || !is_array(WPBB_SCOPED_BROWSER_FIXTURES)
        || !WPBB_SCOPED_BROWSER_FIXTURES || count(WPBB_SCOPED_BROWSER_FIXTURES) > 2) return false;
    $kinds = array_column(WPBB_SCOPED_BROWSER_FIXTURES, 'kind');
    return count($kinds) === count(WPBB_SCOPED_BROWSER_FIXTURES) && count(array_filter($kinds, static function ($kind) {
        return in_array($kind, ['callback', 'styles', 'scripts'], true);
    })) === count($kinds)
        && (count($kinds) === 1 || count(array_keys($kinds, 'callback', true)) === 1);
}

function wpbb_scoped_browser_ready() {
    return wpbb_scoped_browser_enabled() && wpbb_optimization_ready() && !wpbb_lab_policy_emergency_stop();
}

function wpbb_scoped_browser_fixture_plan($fixture) {
    $path = $fixture['path'] ?? null;
    $kind = $fixture['kind'] ?? null;
    $target = $fixture['target'] ?? null;
    $owner = $fixture['owner'] ?? null;
    if (($fixture['page'] ?? null) !== 'home' || $path !== '/') return null;
    if ($kind === 'callback' && $target === 'synthetic_single_file_callback' && $owner === 'wpbb-single-file.php'
        && ($fixture['hook'] ?? null) === 'wp_head' && ($fixture['priority'] ?? null) === 10) return wpbb_lab_plan(['path' => $path, 'callbacks' => [[
        'hook' => $fixture['hook'] ?? null, 'name' => $target, 'priority' => $fixture['priority'] ?? null,
    ]]]);
    if ($kind === 'styles' && $target === 'wpbb-fixture-free' && $owner === 'wpbb-asset-fixture/wpbb-asset-fixture.php') {
        return wpbb_lab_plan(['path' => $path, $kind => [$target]]);
    }
    return null;
}

function wpbb_scoped_browser_plan_reserved($input) {
    if (!wpbb_scoped_browser_enabled()) return false;
    $plan = wpbb_lab_plan($input);
    if (!$plan) return false;
    foreach (WPBB_SCOPED_BROWSER_FIXTURES as $fixture) {
        if ($plan === wpbb_scoped_browser_fixture_plan($fixture)) return true;
    }
    return false;
}

function wpbb_scoped_browser_fixture($row, $report) {
    if (!wpbb_scoped_browser_ready() || ($row['page'] ?? null) !== 'home') return null;
    $plan = wpbb_lab_plan($row['plan'] ?? null);
    $kind = $row['kind'] ?? '';
    $target = $row['target'] ?? '';
    if (!$plan || $plan['path'] !== '/' || !in_array($kind, ['callback', 'scripts', 'styles'], true)) return null;
    $scan = $report['deep_profile']['home'] ?? [];
    $profile = $scan['profile'] ?? [];
    $usage = $profile['adaptive_usage'] ?? [];
    if (($scan['http_status'] ?? null) !== 200 || ($usage['schema'] ?? null) !== 1
        || ($usage['request']['class'] ?? null) !== 'home' || ($usage['request']['audience'] ?? null) !== 'anonymous'
        || ($usage['limited'] ?? null) !== false || wpbb_optimization_path(wpbb_scan_routes()['home'] ?? '') !== '/') return null;

    foreach (WPBB_SCOPED_BROWSER_FIXTURES as $fixture) {
        if (!is_array($fixture) || ($fixture['page'] ?? null) !== 'home' || ($fixture['path'] ?? null) !== '/'
            || ($fixture['kind'] ?? null) !== $kind || ($fixture['target'] ?? null) !== $target) continue;
        $owner = $fixture['owner'] ?? null;
        $sha256 = $fixture['sha256'] ?? null;
        if (!is_string($owner) || !preg_match('~^wpbb-[a-z0-9_-]+(?:/[a-z0-9_-]+)?\.php$~D', $owner)
            || !is_string($sha256) || !preg_match('/^[a-f0-9]{64}$/D', $sha256)
            || !in_array($owner, get_option('active_plugins', []), true)) return null;
        $remaining = 2 * 1024 * 1024;
        $entry = WP_PLUGIN_DIR . '/' . $owner;
        $plugin_dir = realpath(WP_PLUGIN_DIR);
        $plugin_dir = $plugin_dir ? wp_normalize_path($plugin_dir) : false;
        if (!$plugin_dir || wp_normalize_path(realpath($entry) ?: '') !== $plugin_dir . '/' . $owner
            || wpbb_lab_entry_digest($entry, $remaining) !== $sha256 || $plan !== wpbb_scoped_browser_fixture_plan($fixture)) return null;
        $component = 'plugin/' . wpbb_adaptive_plugin_slug($owner);
        foreach ($usage['content_signals'] ?? [] as $owners) {
            if (!empty($owners[$component])) return null;
        }
        if ($kind === 'callback') {
            $hook = $fixture['hook'] ?? null;
            $priority = $fixture['priority'] ?? null;
            if (!in_array($hook, ['wp_head', 'wp_footer'], true) || !is_int($priority)
                || !is_string($target) || !preg_match('/^[a-z_][a-z0-9_]{0,159}$/Di', $target)
                || !function_exists($target)
                || wp_normalize_path(realpath((new ReflectionFunction($target))->getFileName() ?: '') ?: '') !== $plugin_dir . '/' . $owner) {
                return null;
            }
            foreach ($profile['callback_profile']['presentation_callbacks'] ?? [] as $callback) {
                if (($callback['component'] ?? null) === $component && ($callback['registered_name'] ?? null) === $target
                    && ($callback['hook'] ?? null) === $hook && ($callback['priority'] ?? null) === $priority
                    && ($callback['calls'] ?? 0) > 0) return compact('owner', 'sha256');
            }
            return null;
        }
        $asset_sha256 = $fixture['asset_sha256'] ?? null;
        if (!is_string($asset_sha256) || !preg_match('/^[a-f0-9]{64}$/D', $asset_sha256) || dirname($owner) === '.') return null;
        $prefix = rtrim((string) wp_parse_url(plugins_url(), PHP_URL_PATH), '/') . '/';
        foreach ($profile['asset_inventory'][$kind] ?? [] as $asset) {
            if (($asset['handle'] ?? null) !== $target) continue;
            $path = $asset['path'] ?? '';
            if (($asset['component'] ?? null) !== $component || ($asset['printed'] ?? null) !== true || ($asset['dependencies'] ?? null) !== []
                || ($asset['required_by_printed_asset'] ?? null) !== false || ($asset['has_inline'] ?? null) !== false
                || ($asset['has_module_dependencies'] ?? null) !== false || ($asset['missing_dependencies'] ?? null) !== []
                || !is_string($path) || strpos($path, $prefix . dirname($owner) . '/') !== 0) return null;
            $asset = substr($path, strlen($prefix));
            if ($asset !== 'wpbb-asset-fixture/safe.css'
                || wp_normalize_path(realpath(WP_PLUGIN_DIR . '/' . $asset) ?: '') !== $plugin_dir . '/' . $asset
                || wpbb_lab_entry_digest(WP_PLUGIN_DIR . '/' . $asset, $remaining) !== $asset_sha256) return null;
            return compact('owner', 'sha256', 'asset', 'asset_sha256');
        }
        return null;
    }
    return null;
}

function wpbb_scoped_browser_candidates($report) {
    if (!wpbb_scoped_browser_ready()) return [];
    $rows = [];
    foreach (WPBB_SCOPED_BROWSER_FIXTURES as $fixture) {
        $plan = wpbb_scoped_browser_fixture_plan($fixture);
        if (!$plan) continue;
        $row = ['page' => $fixture['page'], 'kind' => $fixture['kind'], 'target' => $fixture['target'],
            'plan' => $plan, 'name' => $fixture['target'], 'score' => 0, 'observation' => []];
        $scope = wpbb_scoped_browser_fixture($row, $report);
        if ($scope) $rows[] = $row + ['scoped_fixture' => $scope, 'status' => 'eligible',
            'reason' => 'This exact target and Home route match a reviewed disposable fixture. Signed trials and local browser proof are required.'];
    }
    return $rows;
}

function wpbb_scoped_browser_sample_counts($kind = '') {
    $counts = ['baseline' => 3, 'exclude' => 3, 'recovery' => 1];
    return $kind === 'combination' ? $counts + ['a' => 3, 'b' => 3] : $counts;
}

function wpbb_scoped_browser_signed_trial($row) {
    $samples = $row['samples'] ?? [];
    if (($row['status'] ?? null) !== 'awaiting_browser' || empty($row['metrics']) || !is_array($samples)) return false;
    foreach (wpbb_scoped_browser_sample_counts($row['kind'] ?? '') as $arm => $count) {
        if (!is_array($samples[$arm] ?? null) || count($samples[$arm]) !== $count) return false;
        foreach ($samples[$arm] as $sample) {
            $proof = $sample['proof'] ?? [];
            if (($sample['valid'] ?? null) !== true || ($sample['status'] ?? null) !== 200
                || ($proof['mode'] ?? null) !== (in_array($arm, ['a', 'b', 'exclude'], true) ? 'exclude' : 'baseline')
                || ($proof['plan_verified'] ?? null) !== true || ($proof['php_errors'] ?? null) !== 0
                || ($proof['fatal'] ?? null) !== false || !empty($proof['protected_assets'])
                || (in_array($arm, ['a', 'b'], true) && ($proof['retention_verified'] ?? null) !== true)) return false;
        }
    }
    return true;
}

function wpbb_scoped_browser_trial_fingerprint($batch, $row) {
    if (($row['kind'] ?? null) === 'combination') {
        return hash('sha256', serialize([wpbb_investigation_trial_fingerprint($batch, $row),
            $batch['source_scan_id'] ?? null, $batch['route_fingerprints'] ?? null,
            $row['target_entries'] ?? null, $row['standalone'] ?? null, $row['samples'] ?? null]));
    }
    return hash('sha256', serialize([wpbb_investigation_trial_fingerprint($batch, $row), $row['scoped_fixture'], $row['samples']]));
}

function wpbb_combined_browser_scope($batch, $row, $report) {
    $scan = wpbb_investigation_id($report['dashboard_job'] ?? null);
    $page = $row['page'] ?? '';
    $routes = wpbb_scan_routes();
    $route_fingerprints = wpbb_scan_route_fingerprints($routes);
    $parts = wpbb_lab_combination($row['standalone'] ?? null);
    $plan = $parts['combined'] ?? null;
    if (!$scan || ($batch['source_scan_id'] ?? null) !== $scan
        || ($batch['route_fingerprints'] ?? null) !== $route_fingerprints
        || array_intersect_key($report['scan_route_fingerprints'] ?? [], $routes) !== $route_fingerprints
        || !isset($routes[$page]) || !$plan || $plan !== ($row['plan'] ?? null)
        || wpbb_optimization_path($routes[$page]) !== $plan['path']
        || $plan['callbacks'] || $plan['scripts'] || $plan['styles']
        || count($parts['a']['plugins']) !== 1 || count($parts['b']['plugins']) !== 1
        || empty($row['target_entries']) || wpbb_adaptive_target_entries($plan) !== $row['target_entries']) return null;

    $eligible = [];
    foreach (wpbb_optimization_discover($report, [$page => $routes[$page]]) as $candidate) {
        if ($candidate['kind'] === 'plugin' && $candidate['status'] === 'eligible') {
            $eligible[$candidate['target']] = $candidate['plan'];
        }
    }
    foreach (['a', 'b'] as $arm) {
        if (($eligible[$parts[$arm]['plugins'][0]] ?? null) !== $parts[$arm]) return null;
    }
    $graph = wpbb_adaptive_dependency_graph(wpbb_lab_plugin_requirements(get_option('active_plugins', [])));
    if (wpbb_adaptive_dependency_issue($graph, $plan['plugins']) !== '') return null;
    return ['scan' => $scan, 'route' => $route_fingerprints[$page], 'target_entries' => $row['target_entries'],
        'standalone' => $row['standalone']];
}

function wpbb_scoped_browser_trial($id, $index) {
    if (!wpbb_investigation_id($id) || !is_int($index) || $index < 0 || $index >= WPBB_JOB_TRIALS
        || !defined('WPBB_SCOPED_BROWSER_WORKER') || WPBB_SCOPED_BROWSER_WORKER !== true
        || !wpbb_optimization_ready() || wpbb_lab_policy_emergency_stop()) return null;
    $context = wpbb_lab_context();
    $report = get_option('wpbb_history', [])[0] ?? [];
    $scan_stamp = wpbb_investigation_receipt_stamp($report['generated_utc'] ?? null);
    if (!$context || !$scan_stamp || $scan_stamp < time() - DAY_IN_SECONDS || ($report['scan_context'] ?? null) !== $context
        || ($report['environment_fingerprint'] ?? null) !== wpbb_lab_fingerprint()) return null;
    foreach (wpbb_investigation_batches(wpbb_job_read()) as $batch) {
        if (($batch['id'] ?? null) !== $id || ($batch['state'] ?? null) !== 'complete'
            || ($batch['context'] ?? null) !== $context) continue;
        $row = $batch['results'][$index] ?? [];
        $stamp = wpbb_investigation_receipt_stamp($row['utc'] ?? null);
        if (!$stamp || $stamp < time() - DAY_IN_SECONDS || !wpbb_scoped_browser_signed_trial($row)) return null;
        if (($row['kind'] ?? null) === 'combination') {
            $scope = wpbb_combined_browser_scope($batch, $row, $report);
            if (!$scope) return null;
        } else {
            $scope = wpbb_scoped_browser_fixture($row, $report);
            if (!$scope || $scope !== ($row['scoped_fixture'] ?? null)) return null;
        }
        return [
            'job' => $id, 'index' => $index, 'context' => $context,
            'trial' => wpbb_scoped_browser_trial_fingerprint($batch, $row),
            'plan' => $row['plan'], 'page' => $row['page'], 'path' => $row['plan']['path'],
            'kind' => $row['kind'], 'target' => $row['target'],
        ] + $scope;
    }
    return null;
}

function wpbb_scoped_browser_jobs() {
    $jobs = get_option(WPBB_SCOPED_BROWSER_OPTION, []);
    return is_array($jobs) ? $jobs : [];
}

function wpbb_scoped_browser_state($job) {
    $state = $job['state'] ?? '';
    if ($state === 'passed' && ($job['kind'] ?? null) === 'styles'
        && ($job['receipt']['checks']['transfer_omitted'] ?? null) !== true) return 'stale';
    return in_array($state, ['queued', 'running'], true) && ($job['expires'] ?? 0) <= time() ? 'expired' : $state;
}

function wpbb_scoped_browser_current($job) {
    $trial = wpbb_scoped_browser_trial($job['job'] ?? null, $job['index'] ?? null);
    return $trial && array_intersect_key($job, $trial) === $trial;
}

function wpbb_combined_browser_recommendation($proof) {
    if (($proof['kind'] ?? null) !== 'combination' || wpbb_scoped_browser_state($proof) !== 'passed'
        || ($proof['outcome'] ?? null) !== 'recorded' || ($proof['receipt']['status'] ?? null) !== 'passed'
        || !wpbb_scoped_browser_current($proof)) return null;
    foreach (wpbb_scoped_browser_checks('combination') as $check) {
        if (($proof['receipt']['checks'][$check] ?? null) !== true) return null;
    }
    foreach (wpbb_investigation_batches(wpbb_job_read()) as $batch) {
        if (($batch['id'] ?? null) !== $proof['job']) continue;
        $trial = $batch['results'][$proof['index']] ?? [];
        if (!$trial || $proof['trial'] !== wpbb_scoped_browser_trial_fingerprint($batch, $trial)
            || ($trial['gain_ms'] ?? 0) <= 0) return null;
        return [
            'status' => 'recommended', 'plan' => $trial['plan'], 'page' => $trial['page'],
            'target' => $trial['target'], 'metrics' => $trial['metrics'],
            'gain' => sprintf('Page response was %.1f ms faster in the isolated comparison.', $trial['gain_ms']),
            'reason' => 'Testing both corrections together improved on either alone. Storefront browser checks and recovery passed.',
            'browser' => ['schema' => 1, 'kind' => 'combined_chrome', 'status' => 'passed', 'id' => $proof['id'],
                'job' => $proof['job'], 'utc' => $proof['receipt']['utc']],
        ];
    }
    return null;
}

/** Display scoped receipts without promoting them to policy recommendations. */
function wpbb_scoped_browser_display_batches($batches, $jobs) {
    $passed = [];
    foreach ($jobs as $job) {
        if (!wpbb_investigation_id($job['job'] ?? null) || !is_int($job['index'] ?? null)
            || wpbb_scoped_browser_state($job) !== 'passed' || ($job['outcome'] ?? null) !== 'recorded'
            || ($job['receipt']['status'] ?? null) !== 'passed') continue;
        $passed[$job['job']][$job['index']][] = $job;
    }
    if (!$passed) return $batches;

    foreach ($batches as &$batch) {
        foreach ($batch['results'] as $index => &$row) {
            $receipts = $passed[$batch['id'] ?? ''][$index] ?? [];
            $combined = ($row['kind'] ?? null) === 'combination';
            if (!$receipts || (!$combined && !isset($row['scoped_fixture'])) || !wpbb_scoped_browser_signed_trial($row)) continue;
            $fingerprint = wpbb_scoped_browser_trial_fingerprint($batch, $row);
            foreach ($receipts as $receipt) {
                if (($receipt['trial'] ?? null) !== $fingerprint) continue;
                $row['status'] = wpbb_scoped_browser_current($receipt)
                    ? ($combined ? 'recommended' : 'scoped_verified') : 'scoped_historical';
                break;
            }
        }
        unset($row);
    }
    unset($batch);
    return $batches;
}

function wpbb_scoped_browser_queue($id, $index) {
    if (!wpbb_lab_policy_admin_allowed() || PHP_SAPI !== 'cli-server') return false;
    $trial = wpbb_scoped_browser_trial($id, $index);
    if (!$trial) return false;
    $raw = wpbb_admin_option_raw(WPBB_SCOPED_BROWSER_OPTION);
    $jobs = $raw === null ? [] : maybe_unserialize($raw);
    if (!is_array($jobs)) return false;
    foreach ($jobs as $job) {
        $state = wpbb_scoped_browser_state($job);
        if (in_array($state, ['queued', 'running'], true)
            || ($state === 'passed' && ($job['trial'] ?? null) === $trial['trial'])) return false;
    }
    $created = time();
    $id = bin2hex(random_bytes(16));
    $job = $trial + ['id' => $id, 'state' => 'queued', 'created' => $created, 'expires' => $created + WPBB_SCOPED_BROWSER_LIFETIME];
    return wpbb_admin_option_replace(WPBB_SCOPED_BROWSER_OPTION, $raw, array_slice([$id => $job] + $jobs, 0, WPBB_SCOPED_BROWSER_LIMIT, true));
}

function wpbb_scoped_browser_claim($id) {
    if (!defined('WP_CLI') || WP_CLI !== true || !wpbb_investigation_id($id)) return null;
    $raw = wpbb_admin_option_raw(WPBB_SCOPED_BROWSER_OPTION);
    $jobs = maybe_unserialize($raw);
    $job = $jobs[$id] ?? [];
    if (wpbb_scoped_browser_state($job) !== 'queued') return null;
    if (!wpbb_scoped_browser_current($job)) {
        $jobs[$id]['state'] = 'stale';
        $jobs[$id]['outcome'] = 'runtime_changed';
        $jobs[$id]['finished'] = time();
        wpbb_admin_option_replace(WPBB_SCOPED_BROWSER_OPTION, $raw, $jobs);
        return null;
    }
    $token = bin2hex(random_bytes(32));
    $jobs[$id]['state'] = 'running';
    $jobs[$id]['claimed'] = time();
    $jobs[$id]['token_hash'] = hash('sha256', $token);
    return wpbb_admin_option_replace(WPBB_SCOPED_BROWSER_OPTION, $raw, $jobs) ? $job + ['token' => $token] : null;
}

function wpbb_scoped_browser_checks($kind) {
    $checks = ['suppression', 'baseline_recovery', 'required_resources', 'interaction'];
    if ($kind === 'callback') $checks[] = 'parent_plugin_loaded';
    if ($kind === 'styles') $checks[] = 'transfer_omitted';
    if ($kind === 'combination') $checks[] = 'incremental_gain';
    return $checks;
}

function wpbb_scoped_browser_receipt($job, $receipt) {
    if (!is_array($receipt) || ($receipt['schema'] ?? null) !== 1
        || !in_array($receipt['status'] ?? null, ['passed', 'failed'], true)) return null;
    foreach (['id', 'job', 'trial', 'context'] as $key) {
        if (($receipt[$key] ?? null) !== $job[$key]) return null;
    }
    $utc = wpbb_investigation_receipt_stamp($receipt['utc'] ?? null);
    if (!$utc || $utc < $job['claimed'] || $utc > $job['expires'] || wpbb_lab_plan($receipt['plan'] ?? null) !== $job['plan']) return null;

    $passed = $receipt['status'] === 'passed';
    $checks = $samples = [];
    foreach (wpbb_scoped_browser_checks($job['kind']) as $check) {
        $value = $receipt['checks'][$check] ?? null;
        if ($passed && $value !== true) return null;
        if (is_bool($value)) $checks[$check] = $value;
    }
    foreach (wpbb_scoped_browser_sample_counts($job['kind']) as $arm => $count) {
        $rows = $receipt['samples'][$arm] ?? [];
        if (!is_array($rows) || count($rows) > $count || ($passed && count($rows) !== $count)) return null;
        foreach ($rows as $row) {
            $status = $row['http_status'] ?? null;
            $errors = $row['php_errors'] ?? null;
            $verified = $row['plan_verified'] ?? null;
            if (!is_int($status) || $status < 0 || $status > 599 || !is_int($errors) || $errors < 0
                || !is_bool($verified) || ($passed && ($status !== 200 || $errors !== 0 || !$verified))) return null;
            $samples[$arm][] = ['http_status' => $status, 'php_errors' => $errors, 'plan_verified' => $verified];
        }
    }
    $uncovered = $receipt['uncovered'] ?? [];
    if (!is_array($uncovered) || count($uncovered) > 12) return null;
    foreach ($uncovered as $scope) {
        if (!is_string($scope) || !preg_match('/^[a-z][a-z_]{0,24}$/D', $scope)) return null;
    }
    $minimum_uncovered = $job['kind'] === 'combination'
        ? ['account', 'forms', 'locator', 'overlays', 'live_payments', 'production']
        : ['product', 'cart', 'checkout', 'account', 'forms', 'overlays'];
    $uncovered = array_values(array_unique(array_merge($uncovered, $minimum_uncovered)));
    return ['schema' => 1, 'utc' => gmdate('c', $utc), 'status' => $receipt['status']] + compact('checks', 'samples', 'uncovered');
}

function wpbb_scoped_browser_finish($id, $token, $receipt) {
    if (!defined('WP_CLI') || WP_CLI !== true || !wpbb_investigation_id($id) || !is_string($token)
        || !preg_match('/^[a-f0-9]{64}$/D', $token)) return false;
    $raw = wpbb_admin_option_raw(WPBB_SCOPED_BROWSER_OPTION);
    $jobs = maybe_unserialize($raw);
    $job = $jobs[$id] ?? [];
    if (wpbb_scoped_browser_state($job) !== 'running' || !is_string($job['token_hash'] ?? null)
        || !hash_equals($job['token_hash'], hash('sha256', $token))) return false;
    $checked = wpbb_scoped_browser_receipt($job, $receipt);
    $current = wpbb_scoped_browser_current($job);
    $job['state'] = $current ? ($checked['status'] ?? 'failed') : 'stale';
    $job['outcome'] = !$current ? 'runtime_changed' : (!$checked ? 'invalid_receipt' : 'recorded');
    if ($checked && $current) $job['receipt'] = $checked;
    $job['finished'] = time();
    unset($job['token_hash']);
    $jobs[$id] = $job;
    $saved = wpbb_admin_option_replace(WPBB_SCOPED_BROWSER_OPTION, $raw, $jobs);
    return $saved && $current && $checked !== null;
}
