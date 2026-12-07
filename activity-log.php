<?php
if (!defined('ABSPATH')) exit;

const WPBB_ACTIVITY_LIMIT = 96;

/** Keep one event per attempted check, with the most recent check first. */
function wpbb_activity_record(&$rows, $row) {
    $rows = is_array($rows) ? $rows : [];
    unset($rows[$row['id']]);
    $rows = array_slice([$row['id'] => $row] + $rows, 0, WPBB_ACTIVITY_LIMIT, true);
}

function wpbb_activity_row($id, $state, $text) {
    return compact('id', 'state', 'text') + ['at' => microtime(true)];
}

function wpbb_job_activity_mode($mode) {
    if (in_array($mode, ['ordinary', 'inventory', 'publish', 'recovery'], true)) return $mode;
    return in_array($mode, ['baseline', 'exclude', 'a', 'b'], true) ? 'trial' : 'content';
}

/** Fixed vocabulary: never expose raw HTTP errors, URLs or exception messages. */
function wpbb_request_outcome($sample) {
    $status = (int) ($sample['http_status'] ?? 0);
    if (!empty($sample['error_page_indicators']['wordpress_critical_error'])) return 'WordPress critical error detected';
    if ($status === 200) return ($sample['elapsed_ms'] ?? 0) > 2000 ? 'HTTP 200; slow response (threshold 2000 ms)' : 'HTTP 200';
    if ($status > 0) return 'HTTP ' . $status;
    return ['timeout' => 'Request timed out', 'off_origin' => 'Destination outside website origin',
        'redirect_limit' => 'Redirect limit reached', 'transport' => 'HTTP transport failed'][$sample['failure_reason'] ?? ''] ?? 'No HTTP response recorded';
}

function wpbb_scan_activity_detail($job, $position, $state) {
    [$page, $mode] = $job['tasks'][$position] ?? [null, 'publish'];
    if ($mode === 'ordinary') {
        $attempt = 0; $total = 0;
        foreach ($job['tasks'] as $i => $task) {
            if ($task === [$page, 'ordinary']) { $total++; if ($i <= $position) $attempt++; }
        }
        $sample = $job['ordinary'][$page]['samples'][$attempt - 1] ?? null;
        return 'Attempt ' . $attempt . ' of ' . $total . ($sample ? ' — ' . wpbb_request_outcome($sample)
            . ', ' . round((float) ($sample['elapsed_ms'] ?? 0), 1) . ' ms' : ' — No result recorded');
    }
    if ($mode === 'content_profile') {
        $profile = $job['content_profile'][$page] ?? [];
        return ($profile['state'] ?? '') === 'measured' ? 'Signed PHP evidence received' : wpbb_profile_failure_message($profile);
    }
    if (in_array($mode, ['light','instrumented','native','tick'], true)) {
        $probe = $job['deep'][$page][$mode] ?? [];
        return ucfirst($mode) . ' probe — ' . (!empty($probe['profile']) ? 'Profile received' : (isset($probe['http_status']) && $probe['http_status'] ? 'HTTP ' . (int) $probe['http_status'] . '; no profile received' : 'No profiling evidence recorded; probe unavailable or transport failed'));
    }
    return $state === 'complete' ? '' : 'Check did not complete; no verified result recorded';
}

function wpbb_job_step_activity($job, $position, $state) {
    [$page, $mode] = $job['tasks'][$position] ?? [null, 'publish'];
    $mode = wpbb_job_activity_mode($mode);
    $scan = $job['type'] === 'scan';
    $key = $scan ? $page : ($job['selected'][$page]['page'] ?? '');
    $label = $job['route_labels'][$key] ?? ($key === 'home' ? __('Homepage', 'gtg-adminlogic')
        : ($key === 'shop' ? __('Shop', 'gtg-adminlogic') : __('Public page', 'gtg-adminlogic')));
    $labels = [
        'publish' => [__('Saving website analysis results', 'gtg-adminlogic'), __('Website analysis results saved.', 'gtg-adminlogic')],
        'inventory' => [__('Checking active plugins and database health', 'gtg-adminlogic'),
            __('Active plugins and database health checked.', 'gtg-adminlogic')],
        /* translators: %s: public page label. */
        'ordinary' => [__('Measuring response time on %s', 'gtg-adminlogic'), __('Response time measured on %s.', 'gtg-adminlogic')],
        /* translators: %s: public page label. */
        'content' => [__('Checking what loads on %s', 'gtg-adminlogic'), __('Page loading checked on %s.', 'gtg-adminlogic')],
        /* translators: %s: public page label. */
        'recovery' => [__('Checking normal loading on %s', 'gtg-adminlogic'), __('Normal loading checked on %s.', 'gtg-adminlogic')],
        /* translators: %s: public page label. */
        'trial' => [__('Testing an improvement on %s', 'gtg-adminlogic'), __('Improvement tested on %s.', 'gtg-adminlogic')],
    ];
    if ($key === 'home') {
        $labels['ordinary'] = [__('Measuring homepage response time', 'gtg-adminlogic'),
            __('Homepage response time measured.', 'gtg-adminlogic')];
    } elseif ($key === 'shop') {
        $labels['ordinary'] = [__('Measuring shop page response time', 'gtg-adminlogic'),
            __('Shop page response time measured.', 'gtg-adminlogic')];
    }
    [$working, $finished] = $labels[$mode];
    $row = wpbb_activity_row($job['id'] . ':check:' . $position, $state,
        sprintf($state === 'complete' ? $finished : $working, $label));
    if ($state !== 'working') {
        $detail = $scan ? wpbb_scan_activity_detail($job, $position, $state) : ($state === 'complete' ? '' : 'No verified trial result recorded');
        if ($state !== 'complete') $row['text'] = ($mode === 'ordinary' ? 'Response check on ' . $label : ($mode === 'content' ? 'Loading profile on ' . $label : ucfirst($mode) . ' check')) . ' — ' . ($state === 'failed' ? 'Failed' : 'Warning');
        if ($detail !== '') $row['detail'] = $detail;
        if ($detail !== '') $row['text'] = rtrim($row['text'], '.') . ' (' . $detail . ')';
    }
    if (!$scan && isset($job['selected'][$page])) {
        $row['opportunity'] = wpbb_activity_opportunity($job['selected'][$page]);
    }
    return $row;
}

function wpbb_activity_opportunity($row) {
    return hash('sha256', serialize([$row['page'] ?? '', $row['plan'] ?? [], $row['kind'] ?? '']));
}

function wpbb_job_activity_rows($job, $state, $summary) {
    $rows = $job['activity_rows'] ?? [];
    // Older jobs saved several check outcomes in one row. Keep recorded outcomes on upgrade.
    $legacy = [];
    $individual = [];
    $prefix = ($job['id'] ?? '') . ':';
    foreach ($rows as $id => $row) {
        if (strpos($id, $prefix) !== 0) continue;
        if (isset($row['outcomes']) && is_int($row['position'] ?? null)) {
            $legacy += $row['outcomes'];
            unset($rows[$id]);
        } else {
            $individual[$id] = $row;
        }
    }
    krsort($legacy, SORT_NUMERIC);
    foreach ($legacy as $position => $outcome) {
        if (!isset($job['tasks'][$position])) continue;
        $row = wpbb_job_step_activity($job, $position, $outcome);
        $individual[$row['id']] = $individual[$row['id']] ?? $row;
    }
    $rows = $individual + $rows;
    if ($state === 'running' && $summary['state'] === 'working') {
        $position = ($job['state'] ?? '') === 'publishing' ? 'publish' : $job['position'];
        $inventory = ($job['tasks'][$position][1] ?? '') === 'inventory' ? wpbb_inventory_activity_rows($job) : [];
        if (($job['tasks'][$position][1] ?? '') === 'inventory') {
            foreach (array_reverse($inventory) as $row) wpbb_activity_record($rows, $row);
        } else {
            wpbb_activity_record($rows, wpbb_job_step_activity($job, $position, 'working'));
        }
    }
    foreach ($rows as &$row) {
        unset($row['outcomes'], $row['required'], $row['position'], $row['positions'], $row['finished']);
    }
    unset($row);
    return array_values(array_slice($rows, 0, WPBB_ACTIVITY_LIMIT));
}

function wpbb_inventory_activity_rows($job) {
    $rows = get_transient('wpbb_inventory_' . $job['lease_id']);
    return is_array($rows) ? $rows : [];
}

function wpbb_inventory_activity(&$job, $phase) {
    $key = 'wpbb_inventory_' . $job['lease_id'];
    $rows = wpbb_inventory_activity_rows($job);
    if ($phase !== 'plugins') {
        wpbb_activity_record($job['activity_rows'], wpbb_activity_row($job['id'] . ':plugins', 'complete',
            __('Active plugins checked.', 'gtg-adminlogic')));
        wpbb_activity_record($rows, $job['activity_rows'][$job['id'] . ':plugins']);
    }
    if ($phase === 'done') {
        wpbb_activity_record($job['activity_rows'], wpbb_activity_row($job['id'] . ':database', 'complete',
            __('Database health assessed.', 'gtg-adminlogic')));
        wpbb_activity_record($rows, $job['activity_rows'][$job['id'] . ':database']);
        set_transient($key, $rows, WPBB_JOB_LEASE);
        return;
    }
    $text = $phase === 'plugins' ? __('Checking active plugins', 'gtg-adminlogic')
        : __('Assessing database health', 'gtg-adminlogic');
    wpbb_activity_record($rows, wpbb_activity_row($job['id'] . ':' . $phase, 'working', $text));
    set_transient($key, $rows, WPBB_JOB_LEASE);
}

function wpbb_visible_activity_rows($rows) {
    $completed = [];
    $current = null;
    foreach ($rows as $row) {
        if ($row['state'] === 'working' && $current === null) $current = $row;
        if (in_array($row['state'], ['complete', 'warning', 'failed'], true)) $completed[] = $row;
    }
    if ($current !== null) array_unshift($completed, $current);
    return $completed;
}

function wpbb_activity_labels() {
    return [
        'working' => __('In progress', 'gtg-adminlogic'), 'complete' => __('Completed', 'gtg-adminlogic'),
        'warning' => __('Deferred or skipped', 'gtg-adminlogic'), 'failed' => __('Failed', 'gtg-adminlogic'),
        'waiting' => __('Waiting', 'gtg-adminlogic'),
        'workingSuffix' => __('…', 'gtg-adminlogic'),
    ];
}

function wpbb_activity_box($rows, $attribute = 'data-wpbb-local-activity') {
    $labels = wpbb_activity_labels();
    echo '<div class="wpbb-activity-box" ' . esc_attr($attribute) . ' tabindex="0" role="region" aria-label="'
        . esc_attr__('Check activity, newest first', 'gtg-adminlogic') . '" data-activity-labels="'
        . esc_attr(wp_json_encode($labels)) . '"><ol class="wpbb-activity-list" role="list">';
    foreach (wpbb_visible_activity_rows($rows) as $row) {
        $state = $row['state'];
        echo '<li class="wpbb-activity-entry" data-activity-id="' . esc_attr($row['id'])
            . '" data-activity-state="' . esc_attr($state) . '"><span class="wpbb-activity-icon" aria-hidden="true"></span>'
            . '<span class="screen-reader-text">' . esc_html(($labels[$state] ?? '') . ': ') . '</span><span>'
            . esc_html($row['text'] . ($state === 'working' ? $labels['workingSuffix'] : '')) . '</span></li>';
    }
    echo '</ol></div>';
}

const WPBB_LIFECYCLE_ACTIVITY = 'wpbb_lifecycle_activity';

function wpbb_lifecycle_label($phase, $state = 'complete') {
    $labels = [
        'trial_browser' => [__('Verifying the trial in a browser', 'gtg-adminlogic'), __('Trial verified in a browser.', 'gtg-adminlogic')],
        'implement' => [__('Implementing the approved improvement', 'gtg-adminlogic'), __('Approved improvement implemented.', 'gtg-adminlogic')],
        'measure' => [__('Measuring performance with the improvement active', 'gtg-adminlogic'), __('Performance measured with the improvement active.', 'gtg-adminlogic')],
        'revalidate' => [__('Rechecking the approved improvement', 'gtg-adminlogic'), __('Approved improvement rechecked.', 'gtg-adminlogic')],
        'implemented_browser' => [__('Verifying desktop and mobile functionality', 'gtg-adminlogic'), __('Desktop and mobile functionality verified.', 'gtg-adminlogic')],
        'implemented_desktop' => [__('Verifying desktop functionality', 'gtg-adminlogic'), __('Desktop functionality verified.', 'gtg-adminlogic')],
        'implemented_mobile' => [__('Verifying mobile functionality', 'gtg-adminlogic'), __('Mobile functionality verified.', 'gtg-adminlogic')],
        'confirm' => [__('Checking the improvement can stay active', 'gtg-adminlogic'), __('Checked that the improvement can stay active.', 'gtg-adminlogic')],
        'recover' => [__('Restoring normal loading', 'gtg-adminlogic'), __('Normal loading restored.', 'gtg-adminlogic')],
    ];
    return $labels[$phase][$state === 'complete' ? 1 : 0] ?? null;
}

/** Observe committed lifecycle transitions without changing their outcomes or leases. */
function wpbb_lifecycle_activity($scope, $attempt, $phase, $state, $until = 0) {
    $text = wpbb_lifecycle_label($phase, $state);
    if (!$text || !is_string($scope) || !preg_match('/^[a-f0-9]{32}(?:\.[0-9]{1,2})?$/D', $scope)) return;
    $id = hash('sha256', $scope . ':' . $attempt . ':' . $phase);
    $row = wpbb_activity_row($id, $state, $text) + ['until' => $until];
    for ($retry = 0; $retry < 3; $retry++) {
        $raw = wpbb_admin_option_raw(WPBB_LIFECYCLE_ACTIVITY);
        $groups = maybe_unserialize($raw);
        $groups = is_array($groups) ? $groups : [];
        $rows = $groups[$scope] ?? [];
        if (($rows[$id]['state'] ?? null) === $state && ($rows[$id]['until'] ?? null) === $until) return;
        wpbb_activity_record($rows, $row);
        unset($groups[$scope]);
        $next = array_slice([$scope => array_slice($rows, 0, 24, true)] + $groups, 0, 12, true);
        if (wpbb_admin_option_replace(WPBB_LIFECYCLE_ACTIVITY, $raw, $next, false)) return;
    }
}

function wpbb_lifecycle_rows($scope) {
    if (!$scope) return [];
    $rows = get_option(WPBB_LIFECYCLE_ACTIVITY, [])[$scope] ?? [];
    $now = time();
    return array_values(array_map(static function ($row) use ($now) {
        if ($row['state'] === 'working' && $row['until'] <= $now) $row['state'] = 'warning';
        unset($row['until']);
        return $row;
    }, $rows));
}

function wpbb_activity_with_status($rows, $activity) {
    if (!$activity || ($rows && $activity['state'] === 'working')) return $rows;
    if ($activity['state'] === 'idle') return $rows;
    if ($rows && $rows[0]['state'] === 'working') return $rows;
    array_unshift($rows, wpbb_activity_row('status', $activity['state'], $activity['text']));
    return $rows;
}

/** The existing recovery journal confirms that normal loading was restored. */
function wpbb_activity_recovered($rows) {
    $restored = false;
    foreach ($rows as &$row) {
        if ($row['state'] === 'complete' && $row['text'] === wpbb_lifecycle_label('recover')) $restored = true;
        if ($row['state'] === 'working') $row['state'] = 'warning';
    }
    unset($row);
    if ($restored) return $rows;
    array_unshift($rows, wpbb_activity_row('recovered', 'complete', wpbb_lifecycle_label('recover')));
    return $rows;
}
