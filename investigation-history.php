<?php
if (!defined('ABSPATH')) exit;

function wpbb_investigation_id($value) {
    return is_string($value) && preg_match('/^[a-f0-9]{32}$/D', $value) ? $value : null;
}

function wpbb_investigation_batches($job) {
    $archive = is_array($job['archive'] ?? null) ? $job['archive'] : [];
    $stored = ($job['type'] ?? '') === 'optimize' ? array_merge([$job], $archive) : $archive;
    $batches = $seen = [];
    foreach ($stored as $batch) {
        if (!is_array($batch) || !$batch) continue;
        $id = wpbb_investigation_id($batch['id'] ?? null);
        if ($id && isset($seen[$id])) continue;
        if ($id) $seen[$id] = true;
        $batch['results'] = array_filter((array) ($batch['results'] ?? []), 'is_array');
        $batches[] = $batch;
    }
    return $batches;
}

function wpbb_investigation_stamp($value) {
    if (is_int($value)) return max(0, $value);
    return is_string($value) ? (strtotime($value) ?: 0) : 0;
}

function wpbb_investigation_receipt_stamp($value) {
    if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value)) return 0;
    $date = date_create_immutable($value);
    $errors = date_get_last_errors();
    if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count']))) return 0;
    $stamp = $date->getTimestamp();
    return $stamp > 0 && (float) $date->format('U.u') <= microtime(true) ? $stamp : 0;
}

function wpbb_investigation_trial_fingerprint($batch, $trial) {
    return hash('sha256', serialize([$batch['id'] ?? null, $batch['context'] ?? null,
        $trial['target'] ?? null, $trial['page'] ?? null, $trial['plan'] ?? null,
        $trial['metrics'] ?? null, $trial['utc'] ?? null]));
}

/** Reconcile observations for display without changing a signed job result or a policy. */
function wpbb_investigation_receipts($batches, $evidence) {
    $receipts = [];
    $context = $evidence['context'] ?? null;
    if (!is_string($context) || $context === '') return $receipts;
    foreach ((array) ($evidence['candidates'] ?? []) as $candidate) {
        if (($candidate['status'] ?? null) !== 'recommended' || !is_array($candidate['metrics'] ?? null)
            || !$candidate['metrics']) continue;
        $plan = wpbb_lab_plan($candidate['plan'] ?? null);
        if (!$plan) continue;
        $browser = $candidate['browser'] ?? [];
        if (!is_array($browser)) continue;
        $has_identity = array_key_exists('job', $browser);
        $id = wpbb_investigation_id($browser['job'] ?? null);
        if ($has_identity && !$id) continue;
        $stamp = wpbb_investigation_receipt_stamp($browser['utc'] ?? null);
        if ($browser && (!$stamp || ($browser['schema'] ?? null) !== 1
            || ($browser['status'] ?? null) !== 'passed' || ($browser['kind'] ?? null) !== 'isolated_chrome')) continue;

        $matches = [];
        foreach ($batches as $batch_key => $batch) {
            if (($batch['context'] ?? null) !== $context || ($id && ($batch['id'] ?? null) !== $id)) continue;
            foreach ((array) ($batch['results'] ?? []) as $trial_key => $trial) {
                if (isset($trial['scoped_fixture']) || ($trial['kind'] ?? null) === 'combination'
                    || ($trial['status'] ?? null) !== 'awaiting_browser' || !is_array($trial['metrics'] ?? null)
                    || !$trial['metrics']
                    || ($trial['page'] ?? null) !== ($candidate['page'] ?? '')
                    || ($trial['target'] ?? null) !== ($candidate['target'] ?? '')
                    || wpbb_lab_plan($trial['plan'] ?? null) !== $plan || $trial['metrics'] != $candidate['metrics']) continue;
                if ($browser) {
                    $trial_stamp = wpbb_investigation_receipt_stamp($trial['utc'] ?? null);
                    if (!$trial_stamp || $trial_stamp > $stamp) continue;
                }
                $matches[] = [$batch_key, $trial_key];
            }
        }
        if (count($matches) !== 1) continue;
        [[$batch_key, $trial_key]] = $matches;
        if (!$id && isset($receipts[$batch_key][$trial_key])) continue;
        $receipts[$batch_key][$trial_key] = ['identified' => $id !== null, 'utc' => $browser['utc'] ?? '',
            'reason' => $candidate['reason'] ?? 'Browser verification was recorded.',
            'trial' => wpbb_investigation_trial_fingerprint($batches[$batch_key], $batches[$batch_key]['results'][$trial_key])];
    }
    return $receipts;
}

function wpbb_investigation_view_batches($job, $current, $saved) {
    $batches = wpbb_investigation_batches($job);
    $current_receipts = wpbb_investigation_receipts($batches, $current);
    $saved_receipts = $saved === $current ? $current_receipts : wpbb_investigation_receipts($batches, $saved);
    $cutoff = time() - DAY_IN_SECONDS;
    $latest = time() + MINUTE_IN_SECONDS;
    $published = wpbb_investigation_stamp($current['utc'] ?? null);

    foreach ($batches as $batch_key => &$batch) {
        foreach ($batch['results'] as $trial_key => &$trial) {
            if (($trial['status'] ?? null) === 'recommended') {
                $trial['status'] = 'historical_verified';
                continue;
            }
            if (($trial['status'] ?? null) !== 'awaiting_browser') continue;
            $fresh = $current_receipts[$batch_key][$trial_key] ?? null;
            $proof = $fresh ?? $saved_receipts[$batch_key][$trial_key] ?? $batch['browser_history'][$trial_key] ?? null;
            if (!is_array($proof) || ($proof['trial'] ?? null) !== wpbb_investigation_trial_fingerprint($batch, $trial)) continue;
            $stamp = wpbb_investigation_receipt_stamp($proof['utc'] ?? null);
            $trial_stamp = wpbb_investigation_receipt_stamp($trial['utc'] ?? null);
            $trial['status'] = !empty($fresh['identified']) && $published >= $cutoff && $published <= $latest
                && $stamp >= $cutoff && $stamp <= $latest && $trial_stamp >= $cutoff ? 'recommended' : 'historical_verified';
            $trial['browser_utc'] = $stamp;
            $trial['browser_identified'] = !empty($proof['identified']);
            $trial['reason'] = $proof['reason'] ?? 'Browser verification was recorded.';
        }
        unset($trial);
    }
    unset($batch);
    return $batches;
}

function wpbb_investigation_trial_key($row) {
    $plan = wpbb_lab_plan($row['plan'] ?? null);
    $target = $row['target'] ?? null;
    return $plan && is_string($target) && $target !== '' ? serialize([$target, $plan]) : null;
}

function wpbb_investigation_retests($batches) {
    $retained = [];
    foreach ($batches as $batch) {
        $id = wpbb_investigation_id($batch['id'] ?? null);
        if (!$id) continue;
        foreach ($batch['results'] ?? [] as $index => $row) {
            $key = wpbb_investigation_trial_key($row);
            $stamp = wpbb_investigation_stamp($row['utc'] ?? null);
            if (!$key || !$stamp || !in_array($row['status'] ?? '', ['recommended', 'historical_verified'], true)) continue;
            if ($stamp <= ($retained[$key]['stamp'] ?? 0)) continue;
            $retained[$key] = compact('id', 'index', 'stamp', 'row');
        }
    }
    return $retained;
}
