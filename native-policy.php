<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/native-correction.php';

const WPBB_NATIVE_MONITOR_HEADER = 'X-WPBB-Native-Monitor';
const WPBB_NATIVE_FIRST_CHECK = 120;

function wpbb_native_rule_replace($previous, $rule) {
    $public_lookup = in_array($rule['state'] ?? null, ['pending', 'active'], true);
    return wpbb_admin_option_replace(WPBB_NATIVE_RULE, $previous, $rule, $public_lookup);
}

function wpbb_native_policy_guest($path) {
    $site = wp_parse_url(home_url('/'));
    $host = strtolower($site['host'] . (isset($site['port']) ? ':' . $site['port'] : ''));
    return strtolower($_SERVER['HTTP_HOST'] ?? '') === $host // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        && ($_SERVER['REQUEST_URI'] ?? '') === $path && wpbb_adaptive_early_request( // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        $_SERVER, $_GET, $_COOKIE, [$path => 'page'], wpbb_adaptive_early_flags() // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce.
    )['eligible'];
}

function wpbb_native_policy_install($rule, $monitor = false) {
    $scope = $rule['scope'];
    if (!wpbb_native_policy_guest($scope['path']) || !wpbb_native_scope_current($scope)) return false;
    if (!$monitor) {
        add_action('send_headers', 'nocache_headers', PHP_INT_MAX);
        add_action('wp', static function () use ($scope) {
            if (wpbb_native_route_class() === $scope['entry']['class']) {
                $observation = ['calls' => 0, 'ms' => 0.0];
                wpbb_native_bind_correction($scope['entry'], true, $observation);
            }
        }, PHP_INT_MAX);
        return true;
    }
    require_once __DIR__ . '/route-profile.php';
    wpbb_content_profile_capture($rule['probe'], $rule['lease_id'], $scope['route'], $scope['entry'], true);
    return true;
}

function wpbb_native_policy_receive($rule, $header) {
    if (!in_array($rule['state'] ?? '', ['pending', 'active'], true)
        || $rule['lease'] <= time() || !is_string($header)
        || !preg_match('/^([0-9]{10})\.([a-f0-9]{32})\.([a-f0-9]{64})$/D', $header, $parts)
        || !hash_equals($rule['probe'], $parts[2]) || abs(time() - (int) $parts[1]) > 30) return;
    $scope = $rule['scope'];
    $claim = $parts[1] . '.' . $parts[2] . ':' . $rule['lease_id'] . ':' . $scope['path'];
    if (!wpbb_native_policy_guest($scope['path'])
        || !hash_equals(hash_hmac('sha256', $claim, wp_salt('auth')), $parts[3])
        || !wpbb_lab_claim_probe($parts[2], $parts[1])) return;
    wpbb_native_policy_install($rule, true);
}

function wpbb_native_policy_schedule($id, $delay = 1) {
    if (!wp_next_scheduled(WPBB_NATIVE_MONITOR, [$id])) {
        return wp_schedule_single_event(time() + $delay, WPBB_NATIVE_MONITOR, [$id]);
    }
    return true;
}

function wpbb_native_policy_monitor($id = null) {
    require_once __DIR__ . '/admin-jobs.php';
    $raw = wpbb_admin_option_raw(WPBB_NATIVE_RULE);
    $rule = maybe_unserialize($raw);
    if (!$id || ($rule['id'] ?? null) !== $id || !in_array($rule['state'] ?? '', ['pending', 'active'], true)) return;
    if ($rule['lease'] > time()) {
        wpbb_native_policy_schedule($id, $rule['lease'] - time() + 1);
        return;
    }
    $scope = $rule['scope'];
    $time = time();
    $overdue = $rule['state'] === 'pending' && ($rule['pending_until'] ?? 0) <= $time;
    if ($overdue || !wpbb_native_scope_current($scope)) {
        $rule['state'] = 'suspended';
        $rule['reason'] = $overdue ? 'The first check expired. Normal loading remains in use.'
            : 'The page, site configuration or evidence changed.';
        if (wpbb_native_rule_replace($raw, $rule)) {
            wpbb_lifecycle_activity($id, $time, 'recover', 'complete');
        }
        return;
    }
    $rule['lease'] = $time + 30;
    $rule['lease_id'] = bin2hex(random_bytes(8));
    $rule['probe'] = bin2hex(random_bytes(16));
    if (!wpbb_native_rule_replace($raw, $rule)) return;
    $leased = maybe_serialize($rule);
    $activity_phase = $rule['state'] === 'pending' ? 'implement' : 'revalidate';
    $activity_attempt = $rule['lease_id'];
    wpbb_lifecycle_activity($id, $activity_attempt, $activity_phase, 'working', $rule['lease']);
    // A terminated worker leaves one bounded retry. Visitor execution independently checks the monitor deadline.
    wpbb_native_policy_schedule($id, 31);
    $claim = $time . '.' . $rule['probe'];
    $signature = hash_hmac('sha256', $claim . ':' . $rule['lease_id'] . ':' . $scope['path'], wp_salt('auth'));
    $url = wpbb_native_scope_url($scope['page']) ?? '';
    $start = microtime(true);
    $response = wpbb_public_scan_get($url, [
        'timeout' => 8, 'redirection' => 0, 'limit_response_size' => 1048576,
        'headers' => [WPBB_NATIVE_MONITOR_HEADER => $claim . '.' . $signature, 'Cache-Control' => 'no-cache'],
    ]);
    $elapsed = round((microtime(true) - $start) * 1000, 2);
    $metrics = get_transient(WPBB_CONTENT_PROFILE_OPTION . $rule['probe']);
    if ($metrics !== false) delete_transient(WPBB_CONTENT_PROFILE_OPTION . $rule['probe']);
    $sample = wpbb_native_trial_sample($response, $metrics ?: [], $elapsed);
    $valid = !empty($sample['valid']) && ($metrics['lease'] ?? null) === $rule['lease_id']
        && ($metrics['route'] ?? null) === $scope['route'] && wpbb_native_scope_current($scope)
        && ($rule['state'] !== 'pending' || $rule['pending_until'] > time())
        && !wpbb_optimization_regression($rule['baseline']['proof'], $sample['proof'])
        && $elapsed <= $rule['baseline_ms'] + max(50, $rule['baseline_ms'] * .25);
    foreach (['headings', 'product_markers', 'cart_markers', 'checkout_markers', 'storefront_markers'] as $field) {
        $valid = $valid && $sample[$field] === $rule['baseline'][$field];
    }
    if ($valid) {
        $rule['state'] = 'active';
        $rule['reason'] = 'The latest anonymous page check passed.';
        $rule['monitor_until'] = min($scope['expires'], time() + 2 * HOUR_IN_SECONDS);
    } else {
        $rule['state'] = 'suspended';
        $rule['reason'] = 'The latest anonymous page check stopped or showed a regression. Normal loading was restored.';
    }
    $rule['checked'] = time();
    $rule['lease'] = 0;
    unset($rule['probe'], $rule['lease_id'], $rule['pending_until']);
    if (!wpbb_native_rule_replace($leased, $rule)) return;
    wpbb_lifecycle_activity($id, $activity_attempt, $activity_phase, $valid ? 'complete' : 'failed');
    if (!$valid) wpbb_lifecycle_activity($id, $activity_attempt, 'recover', 'complete');
    wp_clear_scheduled_hook(WPBB_NATIVE_MONITOR, [$id]);
    if ($valid) wpbb_native_policy_schedule($id, HOUR_IN_SECONDS);
}
