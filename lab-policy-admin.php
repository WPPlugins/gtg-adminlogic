<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/lab-policy.php';

function wpbb_lab_policy_admin_allowed() {
    return defined('WPBB_LAB_ADMIN_CONTROLS') && WPBB_LAB_ADMIN_CONTROLS === true
        && wpbb_lab_policy_allowed() && current_user_can('manage_options');
}

function wpbb_lab_policy_candidate_key($row, $result) {
    if (!defined('AUTH_KEY') || !is_string($result['context'] ?? null)
        || ($row['status'] ?? '') !== 'recommended' || empty($row['gain'])
        || !wpbb_lab_plan($row['plan'] ?? null)) return null;
    $combined = ($row['browser']['kind'] ?? null) === 'combined_chrome';
    $recorded = strtotime(($combined ? $row['browser']['utc'] : $result['utc']) ?? '');
    if (!$recorded || $recorded < time() - DAY_IN_SECONDS || $recorded > time() + MINUTE_IN_SECONDS) return null;
    if ($combined) return hash_hmac('sha256', wp_json_encode([$result['context'], $row['browser']['id'], $recorded, $row['plan']]), AUTH_KEY);
    return hash_hmac('sha256', wp_json_encode([$result['context'], $result['utc'], $row['plan']]), AUTH_KEY);
}

function wpbb_lab_policy_legacy_key_allowed($key, $result) {
    // A published plan can appear in more than one recommendation with the same key.
    foreach ($result['candidates'] ?? [] as $row) {
        if (!is_array($row)) continue;
        $browser = $row['browser'] ?? null;
        $dashboard = array_key_exists('metrics', $row) || (is_array($browser)
            && (array_key_exists('job', $browser) || ($browser['kind'] ?? null) === 'isolated_chrome'));
        if (!$dashboard && !wpbb_scoped_browser_plan_reserved($row['plan'] ?? null)) continue;
        $candidate = wpbb_lab_policy_candidate_key($row, $result);
        if ($candidate && hash_equals($candidate, $key)) return false;
    }
    return true;
}

function wpbb_lab_policy_approval_available($row, $result, $stored, $adaptive = false) {
    if (!wpbb_lab_policy_admin_allowed() || PHP_SAPI !== 'cli-server'
        || !wpbb_lab_policy_can_begin(wpbb_lab_plan($row['plan']), $result['context'])) return false;
    if ($adaptive) {
        return wpbb_adaptive_policy_can_stage($stored, $row['plan']['path']);
    }
    return ($stored['schema'] ?? null) !== 2
        && !in_array(wpbb_lab_policy_state($stored, WPBB_VERSION), ['active', 'pending'], true);
}

function wpbb_adaptive_approval_link() {
    echo '<p><a href="' . esc_url(wpbb_dashboard_url('adaptive') . '#wpbb-adaptive-recommendations')
        . '">Check current approval eligibility in Adaptive Loading</a></p>';
}

function wpbb_lab_policy_candidate_form($row, $result) {
    $key = wpbb_lab_policy_candidate_key($row, $result);
    if (!$key) return;
    if (!wpbb_lab_policy_legacy_key_allowed($key, $result)) {
        wpbb_adaptive_approval_link();
        return;
    }
    if (wpbb_lab_policy_approval_available($row, $result, get_option(WPBB_LAB_POLICY_OPTION, null))) {
        wpbb_lab_policy_approval_form($key);
    }
}

function wpbb_lab_policy_approval_form($key, $adaptive = false) {
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wpbb-policy-activate">'
        . '<input type="hidden" name="action" value="wpbb_policy_activate">'
        . '<input type="hidden" name="recommendation" value="' . esc_attr($key) . '">';
    if ($adaptive) echo '<input type="hidden" name="surface" value="adaptive">';
    wp_nonce_field(($adaptive ? 'wpbb_adaptive_activate_' : 'wpbb_policy_activate_') . $key);
    echo '<label>Apply for <input name="minutes" type="number" min="1" max="1440" value="60" required> minutes</label> ';
    submit_button('Apply tested change', 'secondary', 'submit', false);
    echo '</form>';
}

function wpbb_lab_policy_panel($filter = '', $effective_state = null, $confirm_pending = true) {
    if (!wpbb_lab_policy_allowed()) return;
    $policy = get_option(WPBB_LAB_POLICY_OPTION, null);
    if (($policy['schema'] ?? null) === 2) {
        echo '<p><a href="' . esc_url(wpbb_dashboard_url('adaptive')) . '">Manage GTG Adaptive Loading rules</a></p>';
        return;
    }
    $stored_state = wpbb_lab_policy_state($policy, WPBB_VERSION);
    $state = $effective_state ?? $stored_state;
    $event = get_option(WPBB_LAB_POLICY_EVENT, null);
    $states = ['applied' => ['active', 'pending'], 'suspended' => ['stale', 'expired'], 'rolled_back' => []];
    $current = !isset($states[$filter]) || in_array($state, $states[$filter], true);
    $notices = [
        'staged' => 'Checking the correction on the anonymous lab route.',
        'checked' => 'See the current policy status below.',
        'disabled' => 'The route has returned to baseline.',
        'rejected' => 'The policy changed or the recommendation no longer qualifies.',
    ];
    $result = is_string($_GET['policy'] ?? null) ? sanitize_key(wp_unslash($_GET['policy'])) : '';
    $notice = $notices[$result] ?? '';
    echo '<section class="wpbb-panel" id="wpbb-lab-policy" data-state="' . esc_attr($state) . '"><h2>Lab policy</h2>'
        . '<p>Policy status <strong>' . esc_html(ucfirst($state)) . '</strong></p>';
    if (wpbb_lab_page_cache_configured()) {
        echo '<p>Persistent corrections are unavailable while a full-page cache drop-in is configured.</p>';
    }
    if ($current && $state === 'stale') {
        echo '<p>Run a fresh lab experiment and review its results before applying this correction again.</p>';
    } elseif ($current && $state === 'suspended') {
        echo '<p>Review the current Adaptive Loading status and trial evidence before applying this correction again.</p>';
    }
    if ($notice) echo '<p role="status">' . esc_html($notice) . '</p>';
    if ($current && in_array($stored_state, ['active', 'pending', 'expired', 'stale'], true)) {
        echo '<p>Route <code>' . esc_html($policy['plan']['path']) . '</code> · Expires '
            . wp_kses(wpbb_local_time(gmdate('c', $policy['expires'])), ['time' => ['class' => true, 'datetime' => true]]) . '</p>';
        echo '<details><summary>Policy rules</summary><pre>'
            . esc_html(wp_json_encode($policy['plan'], JSON_PRETTY_PRINT)) . '</pre></details>';
        if (wpbb_lab_policy_admin_allowed()) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wpbb-policy-disable">'
                . '<input type="hidden" name="action" value="wpbb_policy_disable">'
                . '<input type="hidden" name="policy_id" value="' . esc_attr($policy['id']) . '">';
            wp_nonce_field('wpbb_policy_disable_' . $policy['id']);
            submit_button('Disable policy', 'secondary', 'submit', false);
            echo '</form>';
        }
    }
    if (is_array($event) && ($filter === '' || $filter === 'rolled_back')) {
        echo '<p class="wpbb-policy-event">Last reversal · ' . esc_html($event['path'] ?? '') . ' · '
            . esc_html(str_replace('_', ' ', $event['reason'] ?? '')) . '</p>';
    }
    $history = get_option(WPBB_LAB_POLICY_HISTORY, []);
    if (is_array($history) && $history) {
        $rows = [];
        foreach (array_slice($history, 0, 32) as $entry) {
            if (!is_array($entry)) continue;
            $events = ['applied' => ['staged', 'activated'], 'suspended' => ['suspended'], 'rolled_back' => ['disabled', 'reversed']];
            if (isset($events[$filter]) && !in_array($entry['event'] ?? '', $events[$filter], true)) continue;
            $rows[] = [ucfirst($entry['event'] ?? ''), $entry['path'] ?? '', $entry['utc'] ?? '',
                       substr($entry['id'] ?? '', 0, 8), str_replace('_', ' ', $entry['reason'] ?? '')];
        }
        if ($rows) {
            echo '<details class="wpbb-policy-history"><summary>Policy history</summary>';
            wpbb_rows(['Event', 'Route', 'Recorded', 'Revision', 'Reason'], $rows);
            echo '</details>';
        }
    }
    if ($confirm_pending && $state === 'pending' && $result === 'staged' && wpbb_lab_policy_admin_allowed()
        && is_string($_GET['_wpnonce'] ?? null)
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'wpbb_policy_confirm_' . $policy['id'])) {
        $path = wp_json_encode($policy['plan']['path'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (is_string($path)) {
            wp_add_inline_script('wpbb-dashboard',
                'fetch(' . $path . ',{credentials:"omit",cache:"no-store"})'
                . '.then(function(){var url=new URL(location.href);url.searchParams.set("policy","checked");'
                . 'url.searchParams.delete("_wpnonce");location.replace(url);}).catch(function(){});', 'after');
        }
    }
    echo '</section>';
}

function wpbb_lab_policy_admin_redirect($result, $adaptive = false, $id = null) {
    if ($adaptive) {
        $query = ['policy' => $result];
        if ($id !== null && wpbb_investigation_id($id)) $query['rule'] = $id;
        wp_safe_redirect(wpbb_dashboard_url('adaptive', $query));
        exit;
    }
    $query = ['view' => $result === 'disabled' ? 'rolled_back' : 'applied', 'policy' => $result];
    if ($result === 'staged' && wpbb_investigation_id($id)) {
        $query['_wpnonce'] = wp_create_nonce('wpbb_policy_confirm_' . $id);
    }
    wp_safe_redirect(wpbb_dashboard_url('corrective', $query));
    exit;
}

add_action('admin_post_wpbb_policy_activate', static function () {
    if (!wpbb_lab_policy_admin_allowed() || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'POST') wp_die('Forbidden', '', ['response' => 403]);
    $surface = $_POST['surface'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $surface = is_string($surface) ? wp_unslash($surface) : null;
    if (!in_array($surface, ['', 'adaptive'], true)) wp_die('Invalid policy surface.', '', ['response' => 400]);
    $adaptive = $surface === 'adaptive';
    $key = is_string($_POST['recommendation'] ?? null) ? wp_unslash($_POST['recommendation']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) wpbb_lab_policy_admin_redirect('rejected', $adaptive);
    if (!wpbb_dashboard_post_allowed(($adaptive ? 'wpbb_adaptive_activate_' : 'wpbb_policy_activate_') . $key)) {
        wp_die('Forbidden', '', ['response' => 403]);
    }
    $minutes = is_string($_POST['minutes'] ?? null) ? wp_unslash($_POST['minutes']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    if (!preg_match('/^[1-9][0-9]{0,3}$/D', $minutes) || (int) $minutes > 1440) {
        wpbb_lab_policy_admin_redirect('rejected', $adaptive);
    }
    $result = wpbb_intelligence_result();
    if (!$adaptive && !wpbb_lab_policy_legacy_key_allowed($key, $result)) wpbb_lab_policy_admin_redirect('rejected', true);
    foreach ($result['candidates'] ?? [] as $row) {
        $candidate = wpbb_lab_policy_candidate_key($row, $result);
        if (!$candidate || !hash_equals($candidate, $key)) continue;
        $scope = $adaptive ? wpbb_adaptive_policy_evidence($row, $result) : [];
        if ($scope === null) continue;
        $policy = wpbb_lab_policy_begin(wpbb_lab_plan($row['plan']), $result['context'], (int) $minutes, true, $scope);
        wpbb_lab_policy_admin_redirect($policy ? 'staged' : 'rejected', $adaptive, $policy['id'] ?? null);
    }
    wpbb_lab_policy_admin_redirect('rejected', $adaptive);
});

add_action('admin_post_wpbb_policy_disable', static function () {
    if (!wpbb_lab_policy_admin_allowed() || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'POST') wp_die('Forbidden', '', ['response' => 403]);
    $id = is_string($_POST['policy_id'] ?? null) ? wp_unslash($_POST['policy_id']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) wpbb_lab_policy_admin_redirect('rejected');
    if (!wpbb_dashboard_post_allowed('wpbb_policy_disable_' . $id)) wp_die('Forbidden', '', ['response' => 403]);
    $policy = get_option(WPBB_LAB_POLICY_OPTION, null);
    $adaptive = ($policy['schema'] ?? null) === 2;
    $set = $adaptive ? wpbb_adaptive_policy_set($policy) : null;
    foreach (($set['rules'] ?? []) as $record) {
        if ($record['id'] === $id) {
            wpbb_lab_policy_admin_redirect(wpbb_lab_policy_rollback($record, 'administrator_disabled') ? 'disabled' : 'rejected', true, $id);
        }
    }
    $cleared = ($policy['id'] ?? null) === $id && wpbb_lab_policy_rollback($policy, 'administrator_disabled');
    wpbb_lab_policy_admin_redirect($cleared ? 'disabled' : 'rejected', $adaptive);
});
