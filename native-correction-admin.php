<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/native-policy.php';
require_once __DIR__ . '/native-verification.php';

function wpbb_native_verified_trial($id = null) {
    $key = wpbb_native_worker_key();
    if (!$key) return null;
    $key_id = hash('sha256', $key);
    $receipts = wpbb_native_verifier_receipts(get_option(WPBB_NATIVE_VERIFICATION, []));
    foreach (wpbb_native_current_trials() as $trial) {
        if ($id !== null && $trial['id'] !== $id) continue;
        $receipt = $receipts[$trial['id']] ?? [];
        if (($receipt['state'] ?? '') === 'passed' && wpbb_native_verifier_matches($trial, $receipt, $key_id)) return $trial;
    }
    return null;
}

function wpbb_native_rule_state($rule) {
    $state = $rule['state'] ?? '';
    if (!in_array($state, ['active', 'pending'], true)) return $state;
    if (($rule['scope']['expires'] ?? 0) <= time()) return 'expired';
    if ($state === 'pending' && (($rule['pending_until'] ?? 0) <= time()
        || !wpbb_native_scope_current($rule['scope']))) return 'overdue';
    if ($state === 'active' && ($rule['monitor_until'] <= time() || !wpbb_native_scope_current($rule['scope']))) return 'suspended';
    return $state;
}

function wpbb_native_approval_available($trial, $rule) {
    return $trial && wpbb_revalidation_supported()
        && !in_array(wpbb_native_rule_state($rule), ['active', 'pending'], true)
        && ($rule['id'] ?? null) !== $trial['id'];
}

function wpbb_native_admin_post() {
    if (!wpbb_dashboard_post_allowed('wpbb_native_correction')) wp_die('Forbidden', '', ['response' => 403]);
    check_admin_referer('wpbb_native_correction');
    $operation = isset($_POST['operation']) && is_string($_POST['operation']) ? wp_unslash($_POST['operation']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    if (isset($_POST['trial']) && !is_string($_POST['trial'])) wp_die('Forbidden', '', ['response' => 403]); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action.
    $raw_trial = isset($_POST['trial']) ? wp_unslash($_POST['trial']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $selected = sanitize_text_field($raw_trial);
    if ($selected !== $raw_trial || ($selected !== '' && !preg_match('/^[a-f0-9]{32}\.[0-5]$/D', $selected))) {
        wp_die('Forbidden', '', ['response' => 403]);
    }
    $updated = false;
    if ($operation === 'connect' && wpbb_native_corrections_supported() && wpbb_native_verifier_transport()) {
        $key = isset($_POST['worker_key']) && is_string($_POST['worker_key']) ? wp_unslash($_POST['worker_key']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        if (preg_match('/^[a-fA-F0-9]{64}$/D', $key)) {
            $key = strtolower($key);
            $updated = get_option(WPBB_NATIVE_VERIFIER_KEY) === $key || update_option(WPBB_NATIVE_VERIFIER_KEY, $key, false);
        }
        if ($updated) delete_option('wpbb_native_probe_key');
    } elseif ($operation === 'disconnect') {
        $updated = delete_option(WPBB_NATIVE_VERIFIER_KEY);
        delete_option('wpbb_native_probe_key');
    } elseif ($operation === 'retry_verification') {
        $updated = wpbb_native_worker_retry($selected);
    } elseif ($operation === 'approve' || $operation === 'recover') {
        $updated = wpbb_native_admin_rule($operation, $selected);
    }
    if (!$updated) wp_die('This change could not be saved. Refresh the page and review the current status.', '', ['response' => 409, 'back_link' => true]);
    wp_safe_redirect(wpbb_dashboard_url('adaptive'));
    exit;
}
add_action('admin_post_wpbb_native_correction', 'wpbb_native_admin_post');

function wpbb_native_admin_rule($operation, $selected) {
    if (!preg_match('/^[a-f0-9]{32}\.[0-5]$/D', $selected)) return false;
    $raw = wpbb_admin_option_raw(WPBB_NATIVE_RULE);
    $rule = maybe_unserialize($raw);
    if ($operation === 'recover') {
        if (($rule['id'] ?? null) !== $selected || ($rule['state'] ?? null) === 'recovered') return false;
        $rule['state'] = 'recovered';
        $rule['reason'] = 'You restored normal loading for this page.';
        $rule['lease'] = 0;
        if (!wpbb_native_rule_replace($raw, $rule)) return false;
        wpbb_lifecycle_activity($selected, time(), 'recover', 'complete');
        wp_clear_scheduled_hook(WPBB_NATIVE_MONITOR, [$selected]);
        return true;
    }
    $trial = wpbb_native_verified_trial($selected);
    if (($trial['id'] ?? null) !== $selected || !wpbb_native_approval_available($trial, $rule)) return false;
    $row = $trial['trial'];
    $next = [
        'id' => $trial['id'], 'scope' => $trial['scope'], 'state' => 'pending',
        'baseline' => array_intersect_key($row['samples']['baseline'][0], array_flip([
            'headings', 'product_markers', 'cart_markers', 'checkout_markers', 'storefront_markers', 'proof',
        ])),
        'baseline_ms' => $row['metrics']['baseline']['ms'], 'approved' => time(), 'lease' => 0,
        'pending_until' => time() + WPBB_NATIVE_FIRST_CHECK,
        'reason' => 'WordPress will check the page before activating this change.',
    ];
    if (!wpbb_native_rule_replace($raw, $next)) return false;
    if (wpbb_native_policy_schedule($selected)) return true;
    $next['state'] = 'suspended';
    $next['reason'] = 'WordPress could not schedule the first page check. Normal loading remains in use.';
    $expected = $next;
    $expected['state'] = 'pending';
    $expected['reason'] = 'WordPress will check the page before activating this change.';
    wpbb_native_rule_replace(maybe_serialize($expected), $next);
    return false;
}

function wpbb_native_form($operation, $label, $trial = '') {
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wpbb-native-correction-form">';
    wp_nonce_field('wpbb_native_correction');
    echo '<input type="hidden" name="action" value="wpbb_native_correction">'
        . '<input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
    if ($trial !== '') echo '<input type="hidden" name="trial" value="' . esc_attr($trial) . '">';
    if ($operation === 'connect') {
        echo '<label>Browser verifier key <input type="password" name="worker_key" autocomplete="new-password" required minlength="64" maxlength="64" pattern="[0-9a-fA-F]{64}"></label> ';
    }
    echo '<button type="submit" class="button ' . ($operation === 'approve' ? 'button-primary' : 'button-secondary') . '">'
        . esc_html($label) . '</button></form>';
}

function wpbb_native_view($management_only = false) {
    $supported = wpbb_native_corrections_supported();
    $trial = $supported ? wpbb_native_latest_trial() : null;
    $verified = $trial ? wpbb_native_verified_trial($trial['id']) : null;
    $receipt = $trial ? (wpbb_native_verifier_receipts(get_option(WPBB_NATIVE_VERIFICATION, []))[$trial['id']] ?? []) : [];
    $rule = get_option(WPBB_NATIVE_RULE, []);
    $state = wpbb_native_rule_state($rule);
    if (!$management_only) {
    echo '<section class="wpbb-panel" id="wpbb-adaptive-recommendations"><h2>Recommended changes</h2>';
    if ($trial) {
        $row = $trial['trial'];
        $asset_trial = ($trial['scope']['entry']['strategy'] ?? null) === 'wpforms_assets';
        $description = $asset_trial
            ? sprintf('Use WPForms’ conditional loading for signed-out visitors who open %s.', $trial['scope']['path'])
            : sprintf('Skip this optional callback for signed-out visitors opening %s. In repeated tests, the server responded %s ms faster (%s%%).',
                $trial['scope']['path'], $row['gain_ms'], $row['gain_percent']);
        echo '<article class="wpbb-card"><h3>' . esc_html($row['name']) . '</h3><p>' . esc_html($description) . '</p>';
        $rows = wpbb_lifecycle_rows($trial['id']);
        if (!$verified && in_array(wpbb_native_verifier_state($receipt), ['queued', 'retrying'], true)) {
            $rows = wpbb_activity_with_status($rows, ['state' => 'waiting', 'text' => __('Awaiting browser verification.', 'gtg-adminlogic')]);
        }
        if ($rows) wpbb_activity_box($rows, 'data-wpbb-native-activity');
        if ($verified) {
            if ($asset_trial) {
                $transfer = $receipt['transfer'];
                echo '<p>' . esc_html(sprintf('The tested page transferred %s less WPForms JavaScript and CSS on desktop and %s less on mobile.',
                    size_format($transfer['desktop_baseline'], 1), size_format($transfer['mobile_baseline'], 1))) . '</p>';
            }
            echo '<p>Desktop and mobile browser checks passed for page content, navigation, JavaScript and page resources. WordPress checks the page before applying this change and monitors it after activation.</p>';
            if (wpbb_native_approval_available($verified, $rule)) wpbb_native_form('approve', 'Approve tested change', $trial['id']);
            elseif (!wpbb_revalidation_supported()) echo '<p>Approval needs working WordPress scheduled checks. Ask your host whether WP-Cron is available.</p>';
        } else {
            wpbb_native_browser_status_view($trial, $receipt);
        }
        echo '<details><summary>Verification scope</summary><p>This test covers a public page and its menu. Forms, private sessions, checkout and other interactive integrations require their own safety checks.</p></details></article>';
    } else {
        echo $supported ? '<p>No current verified changes. Run a site check to look for integrations that mark optional page work.</p>'
            : '<p>Standard corrective trials require single-site WordPress without a full-page cache or an active emergency stop.</p>';
    }
    echo '</section>';
    }
    if ($rule) {
        echo '<section class="wpbb-panel" id="wpbb-adaptive-recovery"><h2>Approved change</h2><p data-wpbb-native-policy-state="' . esc_attr($state) . '">'
            . esc_html(ucfirst($state) . ' · ' . $rule['scope']['path']) . '</p>';
        if ($state === 'overdue') {
            echo '<p>The first page check did not finish in time or its evidence changed. Normal loading is in use. Restore normal loading to clear this approval.</p>';
        } elseif (in_array($state, ['suspended', 'expired'], true) && $state !== $rule['state']) {
            echo '<p>Normal loading is in use while the evidence or monitor check is out of date.</p>';
        } else {
            echo '<p>' . esc_html(wpbb_customer_brand($rule['reason'])) . '</p>';
        }
        $rows = wpbb_lifecycle_rows($rule['id']);
        if ($state === 'pending' || ($state === 'active' && !empty($rule['awaiting_browser']))) {
            $rows = wpbb_activity_with_status($rows, wpbb_dashboard_activity([
                'state' => 'idle', 'type' => '', 'activity' => ['state' => 'idle', 'text' => ''],
            ]));
        }
        if ($rows) wpbb_activity_box($rows, 'data-wpbb-native-activity');
        if ($state !== 'recovered') wpbb_native_form('recover', 'Restore normal loading', $rule['id']);
        echo '</section>';
    }
    if ($supported && wpbb_native_verifier_transport()) {
        echo '<details class="wpbb-panel" id="wpbb-verifier-connection"><summary>Browser verifier connection</summary>';
        echo '<p>Connect an authorized browser verifier to test public pages in desktop and mobile views. It receives only the exact public page and short-lived test tokens.</p>';
        $key = wpbb_native_worker_key();
        if ($key) {
            $recent = (wpbb_native_worker_seen(hash('sha256', $key)) ?? 0) > time() - 90;
            echo '<p role="status" data-wpbb-verifier-connection="' . ($recent ? 'recent' : 'waiting') . '">'
                . esc_html($recent ? 'Your verifier contacted this site recently.'
                    : 'No recent connection. Ask your verifier operator to check that it is running and uses your current key.') . '</p>';
        }
        wpbb_native_form('connect', $key ? 'Replace verifier key' : 'Connect verifier');
        if ($key) wpbb_native_form('disconnect', 'Disconnect verifier');
        echo '</details>';
    } elseif ($supported) {
        echo '<p>Open the dashboard over HTTPS to connect a browser verifier.</p>';
    }
}

function wpbb_native_browser_status_view($trial, $receipt) {
    $key = wpbb_native_worker_key();
    $current = $key && wpbb_native_verifier_matches($trial, $receipt, hash('sha256', $key));
    $state = !$key ? 'disconnected' : ($current ? wpbb_native_verifier_state($receipt) : 'waiting');
    $messages = [
        'disconnected' => 'Connect an authorized browser verifier to test this change.',
        'waiting' => 'Waiting for your browser verifier to start.',
        'claimed' => 'The browser verifier is checking desktop and mobile views.',
        'retrying' => 'The browser verifier stopped. GTG AdminLogic will allow one automatic retry.',
        'queued' => 'A new browser test is queued.',
        'expired' => 'The browser verifier did not finish either attempt. Approval is still unavailable.',
        'failed' => 'A browser check failed. Review the site before requesting another test.',
    ];
    echo '<p role="status" data-wpbb-verifier-state="' . esc_attr($state) . '">'
        . esc_html($messages[$state] ?? $messages['waiting']) . '</p>';
    if (!$key && wpbb_native_verifier_transport()) {
        echo '<p><a href="#wpbb-verifier-connection">Open browser verifier setup</a></p>';
    }
    if ($current && wpbb_native_worker_retry_available($receipt)) {
        wpbb_native_form('retry_verification', 'Retry browser verification', $trial['id']);
    }
}
