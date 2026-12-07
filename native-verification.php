<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/route-profile.php';

const WPBB_NATIVE_VERIFIER_KEY = 'wpbb_native_verifier_key';
const WPBB_NATIVE_VERIFIER_LAST_SEEN = 'wpbb_native_verifier_last_seen';
const WPBB_NATIVE_VERIFICATION = 'wpbb_native_verification';
const WPBB_NATIVE_VERIFICATION_HEADER = 'X-WPBB-Native-Verify';
const WPBB_NATIVE_BROWSER_ARMS = ['desktop_baseline', 'desktop_exclude', 'mobile_baseline', 'mobile_exclude'];
const WPBB_NATIVE_BROWSER_MANUAL_RETRIES = 1;

function wpbb_native_verifier_state($current) {
    $state = $current['state'] ?? 'waiting';
    if ($state === 'claimed' && $current['deadline'] < time()) {
        return $current['attempt'] < 2 ? 'retrying' : 'expired';
    }
    return $state;
}

function wpbb_native_worker_key() {
    $key = get_option(WPBB_NATIVE_VERIFIER_KEY, '');
    return is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) ? hex2bin($key) : null;
}

/** A private, non-autoloaded signing key, separate from worker and WordPress auth keys. */
function wpbb_native_probe_key($worker, $create = false) {
    $state = get_option('wpbb_native_probe_key', []);
    if (is_array($state) && ($state['worker'] ?? null) === $worker
        && is_string($state['key'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $state['key'])) {
        return hex2bin($state['key']);
    }
    if (!$create) return null;
    $raw = wpbb_admin_option_raw('wpbb_native_probe_key');
    if ((maybe_unserialize($raw) ?: []) === $state) {
        wpbb_admin_option_replace('wpbb_native_probe_key', $raw,
            ['worker' => $worker, 'key' => bin2hex(random_bytes(32))], false);
    }
    return wpbb_native_probe_key($worker);
}

function wpbb_native_worker_seen($key_id) {
    $last = get_transient(WPBB_NATIVE_VERIFIER_LAST_SEEN);
    return is_array($last) && ($last['key_id'] ?? null) === $key_id
        && is_int($last['at'] ?? null) && $last['at'] <= time() ? $last['at'] : null;
}

function wpbb_native_verifier_transport() {
    if (is_ssl()) return true;
    return ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        && wp_parse_url(home_url('/'), PHP_URL_HOST) === '127.0.0.1';
}

function wpbb_native_worker_auth($request) {
    $key = wpbb_native_worker_key();
    $header = $request->get_header('x-wpbb-worker');
    $raw = $request->get_body();
    if (!wpbb_native_verifier_transport() || !$key || !is_string($header) || strlen($raw) > 1024
        || !preg_match('/^([0-9]{10})\.([a-f0-9]{32})\.([a-f0-9]{64})$/D', $header, $parts)
        || abs(time() - (int) $parts[1]) > 30
        || !hash_equals(hash_hmac('sha256', "worker:$parts[1].$parts[2]:" . $raw, $key), $parts[3])
        || !wpbb_lab_claim_probe($parts[2], $parts[1])) {
        return new WP_Error('worker_denied', 'The browser verifier could not be authenticated.', ['status' => 401]);
    }
    $request->set_attributes($request->get_attributes() + ['wpbb_worker_key_id' => hash('sha256', $key)]);
    return true;
}

function wpbb_native_worker_request($request) {
    require_once __DIR__ . '/admin-jobs.php';
    $body = $request->get_json_params();
    if (!is_array($body)) return new WP_Error('worker_input', 'Browser verifier request is invalid.', ['status' => 400]);
    if (!wpbb_native_corrections_supported()) return new WP_Error('worker_paused', 'Browser verification is unavailable.', ['status' => 409]);
    $key = wpbb_native_worker_key();
    $key_id = $key ? hash('sha256', $key) : null;
    if (!$key_id || $key_id !== ($request->get_attributes()['wpbb_worker_key_id'] ?? null)) {
        return new WP_Error('worker_denied', 'The browser verifier key changed.', ['status' => 401]);
    }
    $raw = wpbb_admin_option_raw(WPBB_NATIVE_VERIFICATION);
    $state = maybe_unserialize($raw);
    $operation = $body['operation'] ?? null;
    if ($operation === 'claim' && count($body) === 1) {
        if ((wpbb_native_worker_seen($key_id) ?? 0) < time() - 20) {
            set_transient(WPBB_NATIVE_VERIFIER_LAST_SEEN, ['key_id' => $key_id, 'at' => time()], 90);
        }
        return wpbb_native_worker_claim($raw, is_array($state) ? $state : [], $key_id);
    }
    if ($operation === 'finish' && !array_diff(array_keys($body), ['operation', 'claim', 'checks', 'transfer'])) {
        return wpbb_native_worker_finish($raw, is_array($state) ? $state : [], $body, $key_id);
    }
    return new WP_Error('worker_input', 'Browser verifier request is invalid.', ['status' => 400]);
}

function wpbb_native_verifier_receipts($state) {
    $receipts = array_reverse($state['history'] ?? []);
    if (!empty($state['current'])) $receipts[] = $state['current'];
    return array_column($receipts, null, 'id');
}

function wpbb_native_verifier_matches($trial, $receipt, $key_id) {
    return $trial && ($receipt['id'] ?? null) === $trial['id'] && ($receipt['worker'] ?? null) === $key_id
        && ($receipt['scope'] ?? null) === $trial['scope'];
}

function wpbb_native_verifier_archive($state, $previous) {
    if (!$previous) return $state;
    $snapshot = array_diff_key($previous, ['arms' => true, 'token' => true]);
    $history = array_filter($state['history'] ?? [], static function ($row) use ($snapshot) {
        return ($row['id'] ?? null) !== $snapshot['id'];
    });
    $state['history'] = array_slice(array_merge([$snapshot], $history), 0, 30);
    return $state;
}

function wpbb_native_worker_claim($raw, $state, $key_id) {
    $trials = wpbb_native_current_trials();
    if (!$trials) return ['state' => 'idle'];
    $signing_key = wpbb_native_probe_key($key_id, true);
    if ($signing_key === null) return ['state' => 'busy'];
    $generation = hash('sha256', $signing_key);
    $now = time();
    $prior = $state['current'] ?? [];
    $active = $trials[$prior['id'] ?? ''] ?? null;
    $same = wpbb_native_verifier_matches($active, $prior, $key_id);
    $previous = wpbb_native_verifier_state($prior);
    if ($previous === 'claimed' || $previous === 'retrying') {
        $same = $same && ($prior['signer'] ?? null) === $generation;
    }
    if ($same && $previous === 'claimed') return ['state' => 'claimed'];
    $trial = $same && in_array($previous, ['queued', 'retrying'], true) ? $active : null;
    if (!$trial) {
        $receipts = wpbb_native_verifier_receipts($state);
        foreach ($trials as $candidate) {
            $receipt = $receipts[$candidate['id']] ?? [];
            if (!wpbb_native_verifier_matches($candidate, $receipt, $key_id)
                || (($receipt['state'] ?? null) === 'claimed' && ($receipt['signer'] ?? null) !== $generation)) {
                $trial = $candidate;
                break;
            }
        }
    }
    if (!$trial) return ['state' => $same ? $previous : 'idle'];
    $same = $same && $trial['id'] === $prior['id'];
    $attempt = $same && $previous === 'retrying' ? (int) $prior['attempt'] + 1 : 1;
    if (!$same) $state = wpbb_native_verifier_archive($state, $prior);
    $claim = [
        'id' => $trial['id'], 'state' => 'claimed', 'scope' => $trial['scope'],
        'token' => bin2hex(random_bytes(16)), 'worker' => $key_id, 'signer' => $generation, 'created' => $now,
        'deadline' => min($now + 85, $trial['scope']['expires']), 'attempt' => $attempt, 'arms' => [],
        'manual_retries' => $same ? (int) ($prior['manual_retries'] ?? 0) : 0,
    ];
    $paths = [];
    foreach (WPBB_NATIVE_BROWSER_ARMS as $arm) {
        $probe = bin2hex(random_bytes(16));
        $path = $claim['scope']['path'] . '?wpbb_native_verify=' . $probe;
        $signature = hash_hmac('sha256', 'native-browser:' . $claim['token'] . ':' . $arm . ':' . $path, $signing_key);
        $paths[$arm] = ['request' => $path, 'header' => $claim['token'] . '.' . $arm . '.' . $signature];
        $claim['arms'][$arm] = $probe;
    }
    $state['current'] = $claim;
    if (!wpbb_admin_option_replace(WPBB_NATIVE_VERIFICATION, $raw, $state)) return ['state' => 'busy'];
    wpbb_lifecycle_activity($claim['id'], $claim['token'], 'trial_browser', 'working', $claim['deadline']);
    $response = ['state' => 'claimed', 'claim' => $claim['token'], 'expires' => $claim['deadline'], 'arms' => $paths];
    if (($claim['scope']['entry']['strategy'] ?? null) === 'wpforms_assets') $response['asset_scope'] = 'wpforms';
    return $response;
}

function wpbb_native_worker_retry_available($current) {
    return in_array(wpbb_native_verifier_state($current), ['failed', 'expired'], true)
        && ($current['manual_retries'] ?? 0) < WPBB_NATIVE_BROWSER_MANUAL_RETRIES;
}

function wpbb_native_worker_retry($id) {
    $key = wpbb_native_worker_key();
    $trial = wpbb_native_current_trials()[$id] ?? null;
    if (!$key || !$trial) return false;
    $raw = wpbb_admin_option_raw(WPBB_NATIVE_VERIFICATION);
    $saved = maybe_unserialize($raw);
    $state = is_array($saved) ? $saved : [];
    $prior = $state['current'] ?? [];
    $receipt = wpbb_native_verifier_receipts($state)[$id] ?? [];
    if (!wpbb_native_verifier_matches($trial, $receipt, hash('sha256', $key))
        || !wpbb_native_worker_retry_available($receipt)) return false;
    if (($prior['id'] ?? null) !== $id && in_array(wpbb_native_verifier_state($prior), ['claimed', 'queued', 'retrying'], true)
        && wpbb_native_verifier_matches(wpbb_native_current_trials()[$prior['id'] ?? ''] ?? null, $prior, hash('sha256', $key))) return false;
    $state = wpbb_native_verifier_archive($state, $prior);
    $state['current'] = [
        'id' => $id, 'worker' => $receipt['worker'], 'scope' => $receipt['scope'], 'state' => 'queued',
        'manual_retries' => ($receipt['manual_retries'] ?? 0) + 1,
    ];
    return wpbb_admin_option_replace(WPBB_NATIVE_VERIFICATION, $raw, $state);
}

function wpbb_native_worker_finish($raw, $state, $body, $key_id) {
    $claim = $state['current'] ?? [];
    $checks = $body['checks'] ?? null;
    $signing_key = wpbb_native_probe_key($key_id);
    if (($claim['state'] ?? null) !== 'claimed' || ($body['claim'] ?? null) !== $claim['token']
        || $claim['deadline'] < time() || $key_id !== $claim['worker']
        || $signing_key === null || ($claim['signer'] ?? null) !== hash('sha256', $signing_key)
        || !wpbb_native_scope_current($claim['scope'])) {
        return new WP_Error('worker_stale', 'This browser test is no longer current.', ['status' => 409]);
    }
    if (!is_array($checks) || count($checks) !== 4 || array_diff(array_keys($checks), WPBB_NATIVE_BROWSER_ARMS)) {
        return new WP_Error('worker_input', 'All four browser results are required.', ['status' => 400]);
    }
    $server_checks = [];
    foreach ($claim['arms'] as $arm => $probe) {
        if (!is_bool($checks[$arm])) return new WP_Error('worker_input', 'Browser results must be boolean.', ['status' => 400]);
        $server_checks[$arm] = get_transient('wpbb_native_browser_' . $probe) === $claim['token'];
    }
    $benefit = true;
    if (($claim['scope']['entry']['strategy'] ?? null) === 'wpforms_assets') {
        $transfer = $body['transfer'] ?? null;
        if (!is_array($transfer) || count($transfer) !== 4
            || array_diff(array_keys($transfer), WPBB_NATIVE_BROWSER_ARMS)) {
            return new WP_Error('worker_input', 'All four browser transfer counts are required.', ['status' => 400]);
        }
        foreach ($transfer as $bytes) {
            if (!is_int($bytes) || $bytes < 0 || $bytes > 2 * 1024 * 1024) {
                return new WP_Error('worker_input', 'Browser transfer counts exceeded their limits.', ['status' => 400]);
            }
        }
        $benefit = $transfer['desktop_exclude'] === 0 && $transfer['mobile_exclude'] === 0
            && min($transfer['desktop_baseline'], $transfer['mobile_baseline']) >= 8192;
        $claim['transfer'] = $transfer;
    } elseif (array_key_exists('transfer', $body)) {
        return new WP_Error('worker_input', 'This correction does not measure asset transfer.', ['status' => 400]);
    }
    $claim['state'] = !$benefit || in_array(false, $checks, true) || in_array(false, $server_checks, true) ? 'failed' : 'passed';
    $claim['checked'] = time();
    $claim['checks'] = $checks;
    $claim['wordpress_proof'] = $server_checks;
    $activity_attempt = $claim['token'];
    unset($claim['token'], $claim['arms']);
    $state['current'] = $claim;
    if (!wpbb_admin_option_replace(WPBB_NATIVE_VERIFICATION, $raw, $state)) {
        return new WP_Error('worker_stale', 'This browser test was superseded.', ['status' => 409]);
    }
    wpbb_lifecycle_activity($claim['id'], $activity_attempt, 'trial_browser', $claim['state'] === 'passed' ? 'complete' : 'failed');
    return ['state' => $claim['state']];
}

function wpbb_native_browser_probe() {
    $header = $_SERVER['HTTP_X_WPBB_NATIVE_VERIFY'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    if (!is_string($header) || !preg_match('/^([a-f0-9]{32})\.([a-z_]+)\.([a-f0-9]{64})$/D', $header, $parts)
        || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'GET' || count($_GET) !== 1 || !empty($_COOKIE) // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        || !empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_AUTHORIZATION'])
        || !empty($_SERVER['HTTP_X_WP_NONCE']) || isset($_SERVER['HTTP_CART_TOKEN'])) return;
    [, $token, $arm, $signature] = $parts;
    // WordPress adds slashes before wp_loaded. Authenticate the original request target.
    if (!is_string($_SERVER['REQUEST_URI'] ?? null)) return;
    $target = wp_unslash($_SERVER['REQUEST_URI']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $key = wpbb_native_worker_key();
    if (!$key || strlen($target) > 2048) return;
    $signing_key = wpbb_native_probe_key(hash('sha256', $key));
    if ($signing_key === null
        || !hash_equals(hash_hmac('sha256', 'native-browser:' . $token . ':' . $arm . ':' . $target, $signing_key), $signature)) return;
    $claim = get_option(WPBB_NATIVE_VERIFICATION, [])['current'] ?? [];
    $probe = $claim['arms'][$arm] ?? null;
    if (($claim['state'] ?? null) !== 'claimed' || $claim['token'] !== $token || $claim['deadline'] < time()
        || ($claim['signer'] ?? null) !== hash('sha256', $signing_key)
        || $claim['worker'] !== hash('sha256', $key) || !wpbb_native_verifier_transport()
        || !$probe || ($_GET['wpbb_native_verify'] ?? null) !== $probe // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        || $target !== $claim['scope']['path'] . '?wpbb_native_verify=' . $probe
        || !wpbb_native_scope_current($claim['scope']) || !wpbb_lab_claim_probe($probe, (string) $claim['created'])) return;
    wpbb_content_profile_capture($probe, $token, $claim['scope']['route'], $claim['scope']['entry'],
        substr($arm, -7) === 'exclude', static function ($metrics) use ($probe, $token) {
            if (http_response_code() === 200 && !empty($metrics['native_proof'])
                && $metrics['php_error_observation'] === ['fatal' => false, 'warnings' => 0, 'notices' => 0, 'deprecations' => 0]) {
                set_transient('wpbb_native_browser_' . $probe, $token, 125);
            }
        });
}

function wpbb_native_verification_register() {
    register_rest_route('wpbb/v1', '/browser-verifier', [
        'methods' => 'POST', 'callback' => 'wpbb_native_worker_request', 'permission_callback' => 'wpbb_native_worker_auth',
    ]);
}

/** Present recorded browser outcomes alongside the exact signed trial. */
function wpbb_native_verification_batches($batches) {
    if (!$batches) return $batches;
    $state = get_option(WPBB_NATIVE_VERIFICATION, []);
    $receipts = wpbb_native_verifier_receipts($state);
    if (!$receipts) return $batches;
    $key = wpbb_native_worker_key();
    $current = $key ? wpbb_native_current_trials() : [];
    $key_id = $key ? hash('sha256', $key) : null;
    foreach ($batches as &$batch) {
        foreach ($batch['results'] as $index => &$row) {
            if (!isset($row['native_entry']) || ($row['status'] ?? '') !== 'awaiting_browser') continue;
            $receipt = $receipts[$batch['id'] . '.' . $index] ?? null;
            if (!$receipt || ($receipt['scope']['context'] ?? null) !== $batch['context']) continue;
            if (($receipt['state'] ?? null) === 'passed') {
                $row['status'] = wpbb_native_verifier_matches($current[$receipt['id']] ?? null, $receipt, $key_id)
                    ? 'recommended' : 'historical_verified';
                $row['reason'] = 'Desktop and mobile browser checks passed for the signed correction.';
                $row['browser_utc'] = $receipt['checked'];
                $row['browser_identified'] = true;
                if (isset($receipt['transfer'])) $row['browser_asset_transfer'] = $receipt['transfer'];
            } elseif (($receipt['state'] ?? null) === 'failed') {
                $row['status'] = 'rejected';
                $row['reason'] = 'Desktop or mobile browser checks rejected the correction.';
            }
        }
        unset($row);
    }
    unset($batch);
    return $batches;
}
