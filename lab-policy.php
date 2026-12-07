<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/lab-rules.php';
require_once __DIR__ . '/intelligence.php';
require_once __DIR__ . '/adaptive-policy.php';

const WPBB_LAB_POLICY_OPTION = 'wpbb_lab_policy';
const WPBB_LAB_POLICY_EVENT = 'wpbb_lab_policy_last_rollback';
const WPBB_LAB_POLICY_HISTORY = 'wpbb_lab_policy_history';

function wpbb_lab_policy_allowed() {
    return defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB === true && wpbb_lab_allowed()
        && defined('DISABLE_WP_CRON') && DISABLE_WP_CRON === true
        && defined('WP_HTTP_BLOCK_EXTERNAL') && WP_HTTP_BLOCK_EXTERNAL === true
        && wp_parse_url(home_url('/'), PHP_URL_HOST) === '127.0.0.1';
}

function wpbb_lab_policy_state($record, $version) {
    if ($record === null) return 'disabled';
    if (!is_array($record) || ($record['schema'] ?? null) !== 1
        || !is_string($record['id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $record['id'])
        || !is_int($record['expires'] ?? null) || !wpbb_lab_plan($record['plan'] ?? null)
        || !is_string($record['context'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $record['context'])) return 'invalid';
    if (array_key_exists('pending_until', $record) && !is_int($record['pending_until'])) return 'invalid';
    if (array_key_exists('suspended', $record) && $record['suspended'] !== true) return 'invalid';
    if (min($record['expires'], $record['pending_until'] ?? PHP_INT_MAX) <= time()) return 'expired';
    if (!empty($record['suspended']) || ($version !== null && (wpbb_lab_context($version) !== $record['context']
        || (isset($record['route_class']) && wpbb_adaptive_target_entries($record['plan']) !== ($record['target_entries'] ?? null))))) return 'stale';
    return isset($record['pending_until']) ? 'pending' : 'active';
}

function wpbb_lab_policy_request() {
    if ((defined('WPBB_ADAPTIVE_LOADING_DISABLED') && WPBB_ADAPTIVE_LOADING_DISABLED)
        || !wpbb_lab_policy_allowed() || PHP_SAPI !== 'cli-server' || !get_option('wpbb_agent_enabled')
        || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'GET'
        || !empty($_COOKIE) || !empty($_GET) || !empty($_SERVER['HTTP_AUTHORIZATION']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce.
        || !empty($_SERVER['HTTP_X_WPBB_PROBE'])) return;
    $origin = wp_parse_url(home_url('/'));
    $host = $origin['host'] . (isset($origin['port']) ? ':' . $origin['port'] : '');
    if (($_SERVER['HTTP_HOST'] ?? '') !== $host) return; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $flags = wpbb_adaptive_early_flags();
    $request = wpbb_adaptive_early_request($_SERVER, $_GET, $_COOKIE, [], $flags); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce.
    $path = $request['path'];
    if ($path === null) return;
    $stored = get_option(WPBB_LAB_POLICY_OPTION, null);
    $record = $stored;
    if (($stored['schema'] ?? null) === 2) {
        $set = wpbb_adaptive_policy_set($stored);
        if (!$set || !$set['enabled']) return;
        $record = $set['rules'][$path] ?? null;
        if (!$record || !wpbb_adaptive_early_request($_SERVER, $_GET, $_COOKIE, [$path => $record['route_class']], $flags)['eligible']) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce.
    }
    if (!is_array($record) || $path !== ($record['plan']['path'] ?? null)) return;

    $header = get_file_data(__DIR__ . '/wpblackbox.php', ['version' => 'Version']);
    $state = wpbb_lab_policy_state($record, $header['version']);
    if (wpbb_lab_page_cache_configured()) {
        if (in_array($state, ['active', 'pending', 'stale'], true)) {
            wpbb_lab_policy_rollback($record, 'full_page_cache_configured');
        }
        return;
    }
    if ($state === 'stale' && empty($record['suspended'])) {
        $suspended = $record + ['suspended' => true];
        if (wpbb_lab_policy_rule_replace($record, $suspended)) {
            wpbb_lab_policy_log('suspended', $suspended, 'runtime_context_changed');
        }
    }
    if (!in_array($state, ['active', 'pending'], true)) return;
    $observed = [];
    $plan = wpbb_lab_plan($record['plan']);
    wpbb_lab_plan_hooks($plan, true, $observed);
    wpbb_lab_policy_watch($record, $plan, $observed);
    add_action('send_headers', static function () use ($record) {
        nocache_headers();
        header('X-WPBB-Policy: ' . $record['id']);
    }, PHP_INT_MAX);
}

function wpbb_lab_policy_rule_replace($record, $next) {
    return isset($record['route_class']) ? wpbb_adaptive_policy_replace_rule($record, $next)
        : wpbb_lab_policy_replace($record, $next);
}

function wpbb_lab_policy_insert($record) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic policy revision and history updates prevent stale writers; invalidate option caches after success.
    $saved = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options}
        (option_name, option_value, autoload) VALUES (%s, %s, 'no')", WPBB_LAB_POLICY_OPTION, maybe_serialize($record)));
    if ($saved !== 1) return false;
    foreach ([WPBB_LAB_POLICY_OPTION, 'alloptions', 'notoptions'] as $key) wp_cache_delete($key, 'options');
    return true;
}

/** A stale request may reverse only the revision under which it began. */
function wpbb_lab_policy_replace($previous, $next) {
    global $wpdb;
    $value = maybe_serialize($previous);
    $updated = $next === null
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic policy revision and history updates prevent stale writers; invalidate option caches after success.
        ? $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options}
            WHERE option_name = %s AND BINARY option_value = BINARY %s", WPBB_LAB_POLICY_OPTION, $value))
        : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s
            WHERE option_name = %s AND BINARY option_value = BINARY %s",
            maybe_serialize($next), WPBB_LAB_POLICY_OPTION, $value));
    if ($updated !== 1) return false;
    foreach ([WPBB_LAB_POLICY_OPTION, 'alloptions', 'notoptions'] as $key) wp_cache_delete($key, 'options');
    return true;
}

/** Append an event without losing writes from another completed request. */
function wpbb_lab_policy_log($event, $record, $reason = '') {
    global $wpdb;
    if (!in_array($event, ['staged', 'activated', 'disabled', 'reversed', 'suspended'], true)
        || !is_string($record['id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $record['id'])
        || !wpbb_lab_plan($record['plan'] ?? null) || !preg_match('/^[a-z_]{0,40}$/D', $reason)) return false;
    $entry = [
        'event' => $event, 'id' => $record['id'], 'path' => $record['plan']['path'],
        'utc' => gmdate('c'), 'reason' => $reason,
    ];
    $option = WPBB_LAB_POLICY_HISTORY;
    for ($attempt = 0; $attempt < 4; $attempt++) {
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
        if ($wpdb->last_error) return false;
        if ($raw === null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic policy revision and history updates prevent stale writers; invalidate option caches after success.
            $updated = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options}
                (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $option, maybe_serialize([$entry])));
        } else {
            $history = maybe_unserialize($raw);
            $next = array_slice(array_merge([$entry], is_array($history) ? $history : []), 0, 32);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic policy revision and history updates prevent stale writers; invalidate option caches after success.
            $updated = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s
                WHERE option_name = %s AND BINARY option_value = BINARY %s", maybe_serialize($next), $option, $raw));
        }
        if ($updated === false) return false;
        if ($updated === 1) {
            foreach ([$option, 'alloptions', 'notoptions'] as $key) wp_cache_delete($key, 'options');
            return true;
        }
    }
    return false;
}

function wpbb_lab_policy_emergency_stop() {
    return defined('WPBB_ADAPTIVE_LOADING_DISABLED') && WPBB_ADAPTIVE_LOADING_DISABLED;
}

function wpbb_lab_policy_can_begin($plan, $context) {
    if (!wpbb_lab_policy_allowed() || wpbb_lab_page_cache_configured() || !wpbb_agent_ready()
        || wpbb_lab_policy_emergency_stop() || !$plan || !is_string($context)
        || wpbb_lab_context() !== $context) return false;
    $active = get_option('active_plugins', []);
    if (array_diff($plan['plugins'], $active)) return false;
    if ($plan['plugins']) {
        require_once __DIR__ . '/adaptive-dependencies.php';
        if (wpbb_adaptive_dependency_issue(wpbb_adaptive_dependency_graph(wpbb_lab_plugin_requirements($active)), $plan['plugins']) !== '') return false;
    }
    return true;
}

function wpbb_lab_policy_begin($plan, $context, $minutes, $confirm_on_request = false, $adaptive = []) {
    if (!is_int($minutes) || $minutes < 1 || $minutes > 1440 || !wpbb_lab_policy_can_begin($plan, $context)) return null;
    $current = get_option(WPBB_LAB_POLICY_OPTION, null);
    if (!$adaptive && (($current['schema'] ?? null) === 2
        || in_array(wpbb_lab_policy_state($current, WPBB_VERSION), ['active', 'pending'], true))) return null;
    $now = time();
    $next = [
        'schema' => 1, 'id' => bin2hex(random_bytes(16)), 'context' => $context,
        'created' => $now, 'expires' => $now + $minutes * 60, 'pending_until' => $now + 30, 'plan' => $plan,
    ];
    if ($confirm_on_request) $next['confirm_on_request'] = true;
    if ($adaptive) {
        $entries = wpbb_adaptive_target_entries($plan);
        if ($entries === null || $entries !== ($adaptive['target_entries'] ?? null)) return null;
        $next += $adaptive + ['target_entries' => $entries];
        $saved = wpbb_adaptive_policy_stage($next);
    } else {
        $saved = $current === null ? wpbb_lab_policy_insert($next) : wpbb_lab_policy_replace($current, $next);
    }
    if ($saved) wpbb_lab_policy_log('staged', $next);
    return $saved ? $next : null;
}

function wpbb_lab_policy_confirm($record) {
    $confirmed = $record;
    unset($confirmed['pending_until'], $confirmed['confirm_on_request']);
    $confirmed['activated'] = time();
    if (!wpbb_lab_policy_rule_replace($record, $confirmed)) return null;
    wpbb_lab_policy_log('activated', $confirmed);
    return $confirmed;
}

function wpbb_lab_policy_rollback($record, $reason) {
    if (!wpbb_lab_policy_rule_replace($record, null)) return false;
    update_option(WPBB_LAB_POLICY_EVENT, [
        'id' => $record['id'], 'path' => $record['plan']['path'], 'reason' => $reason, 'utc' => gmdate('c'),
    ], false);
    wpbb_lab_policy_log($reason === 'administrator_disabled' ? 'disabled' : 'reversed', $record, $reason);
    return true;
}

function wpbb_lab_policy_watch($record, $plan, &$observed) {
    $class_matches = !isset($record['route_class']);
    if (!$class_matches) {
        add_action('wp', static function () use ($record, &$class_matches) {
            $request = wpbb_adaptive_resolved_request();
            $class_matches = $request['class'] === $record['route_class'] && $request['audience'] === 'anonymous';
        }, PHP_INT_MAX);
    }
    $unexpected_errors = 0;
    $previous = set_error_handler(static function ($level, ...$arguments) use (&$unexpected_errors, &$previous) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
        $unexpected_errors++;
        return $previous ? $previous($level, ...$arguments) : false;
    }, E_WARNING | E_USER_WARNING | E_USER_ERROR | E_RECOVERABLE_ERROR);
    // Leave enough memory for a small emergency option update after a PHP memory-limit error.
    $reserve = str_repeat(' ', 65536);
    register_shutdown_function(static function () use ($record, $plan, &$observed, &$unexpected_errors, &$reserve, &$class_matches) {
        $reserve = null;
        $fatal = in_array(error_get_last()['type'] ?? 0, [
            E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR,
        ], true);
        $status = http_response_code();
        if ($fatal) {
            $reason = 'fatal_php_error';
        } elseif ($unexpected_errors) {
            $reason = 'php_warning';
        } elseif (!in_array($status, [200, 302, 303, 307], true)) {
            $reason = 'http_status';
        } elseif (!$class_matches) {
            $reason = 'request_class_changed';
        } elseif (!wpbb_lab_plan_proof($plan, true, $observed)) {
            $reason = 'correction_proof';
        } else {
            if (!empty($record['confirm_on_request']) && ($record['pending_until'] ?? 0) > time()) {
                wpbb_lab_policy_confirm($record);
            }
            return;
        }
        wpbb_lab_policy_rollback($record, $reason);
    });
}
