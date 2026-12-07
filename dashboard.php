<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/dashboard-status.php';
require_once __DIR__ . '/experience.php';

function wpbb_dashboard_assets($screen) {
    if ($screen !== 'toplevel_page_wpblackbox') return;
    wp_enqueue_style('wpbb-dashboard', plugins_url('dashboard.css', __FILE__), [], WPBB_VERSION . '-' . WPBB_BUILD);
    wp_enqueue_script('wpbb-dashboard', plugins_url('dashboard.js', __FILE__), [], WPBB_VERSION . '-' . WPBB_BUILD, true);
}
add_action('admin_enqueue_scripts', 'wpbb_dashboard_assets');

add_action('load-toplevel_page_wpblackbox', static function () {
    if (!current_user_can('manage_options')) return;
    $screen = get_current_screen();
    if ($screen) {
        $path = esc_url(wpbb_dashboard_url('adaptive') . '#wpbb-adaptive-recovery');
        $screen->add_help_tab([
            'id' => 'wpbb-start', 'title' => 'Run an investigation',
            'content' => '<p>Open Home and choose Analyze My Website. Progress and results stay below the button. Choose Resume if the check needs your help.</p>'
                . '<p>Website Improvements shows any changes that are ready for your approval. Review the affected pages, measured benefit and what the browser verified before approving a change.</p>',
        ]);
        $screen->add_help_tab([
            'id' => 'wpbb-recovery', 'title' => 'Restore normal loading',
            'content' => '<p>Open <a href="' . $path . '">Website Improvements</a>, expand the management section, and choose Restore normal loading or Undo for the change. An old result stays in History if the website changes and GTG AdminLogic needs fresh tests.</p>'
                . '<p>Use Export report to download a sanitized summary for your support contact. Keep report files private.</p>',
        ]);
    }

});

function wpbb_dashboard_url($tab, $query = []) {
    $arguments = array_intersect_key($query, array_fill_keys(
        ['view', 'route', 'batch', 'group', 'preview', 'maintenance', 'policy', 'rule', '_wpnonce', 'retention', 'saved'], true));
    $arguments = array_filter($arguments, 'is_string');
    return add_query_arg(array_map('rawurlencode', ['page' => 'wpblackbox', 'tab' => $tab] + $arguments), admin_url('admin.php'));
}

function wpbb_dashboard_tab($tabs, $auto) {
    $requested = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only administrator view selection; no state mutation.
    return $requested === '' ? ($auto ? 'overview' : 'home') : (isset($tabs[$requested]) ? $requested : 'home');
}

function wpbb_dashboard_exports() {
    $job = wpbb_job_read();
    $blocked = !get_option('wpbb_history', []) || ($job['type'] ?? '') === 'scan' && wpbb_job_progress($job)['state'] !== 'complete';
    echo '<button type="button" class="button" data-wpbb-export-disabled disabled' . ($blocked ? '' : ' hidden') . '>Export report</button>';
    $endpoint = admin_url('admin-post.php?action=wpbb_export');
    echo '<details class="wpbb-export" data-wpbb-export-enabled' . ($blocked ? ' hidden' : '') . '><summary class="button">Export report</summary>'
        . '<div class="wpbb-export-options"><p>Exports use the current scan. If it stopped, partial evidence is downloaded instead. Older assessments are available separately.</p><a href="'
        . esc_url(wp_nonce_url($endpoint, 'wpbb_export')) . '">Download summary JSON</a><a href="'
        . esc_url(wp_nonce_url(add_query_arg('format', 'details', $endpoint), 'wpbb_export_details'))
        . '">Download detailed sanitized JSON</a><a href="'
        . esc_url(wp_nonce_url(add_query_arg(['format' => 'details', 'saved' => '1'], $endpoint), 'wpbb_export_details'))
        . '">Download last saved assessment (may be older)</a></div></details>';
}

function wpbb_page() {
    if (!current_user_can('manage_options')) return;
    $tabs = [
        'home' => 'Home', 'overview' => 'Home', 'performance' => 'Performance', 'corrective' => 'Website Improvements',
        'adaptive' => 'Website Improvements', 'plugins' => 'Plugins', 'database' => 'Database', 'errors' => 'Errors', 'history' => 'History', 'settings' => 'Settings',
    ];
    $auto = (bool) get_user_meta(get_current_user_id(), 'wpbb_auto_previous', true);
    $tab = wpbb_dashboard_tab($tabs, $auto);
    $history = get_option('wpbb_history', []);
    if (wpbb_admin_scan_requested()) {
        if (!wpbb_dashboard_post_allowed('wpbb_scan')) wp_die('Invalid administrator request.', '', ['response' => 403]);
        $raw = wpbb_job_raw();
        $previous = maybe_unserialize($raw);
        $previous = is_array($previous) ? $previous : [];
        $next = wpbb_job_start('scan', $previous);
        if (!is_wp_error($next)) { $next['scan_origin'] = 'manual'; wpbb_job_save_start($raw, $previous, $next); }
        $tab = 'overview';
    }
    $r = wpbb_redact_diagnostic_logs($history[0] ?? null);
    $job = wpbb_job_read();
    echo '<div class="wrap wpbb-wrap">';
    wpbb_brand_header();
    $progress = wpbb_job_progress($job);
    wpbb_header_activity(wpbb_dashboard_activity($progress));
    if ($r || in_array($tab, ['home', 'overview'], true)) {
        echo '<div class="wpbb-dashboard-tools" data-wpbb-scan-export>';
        wpbb_dashboard_exports();
        echo '</div>';
    }
    echo '<nav class="wpbb-nav" aria-label="GTG AdminLogic Lite sections">';
    foreach (array_diff_key($tabs, ['overview' => true, 'corrective' => true]) as $key => $label) {
        echo '<a href="' . esc_url(wpbb_dashboard_url($key)) . '"';
        if ($tab === $key || ($key === 'home' && $tab === 'overview') || ($key === 'adaptive' && $tab === 'corrective')) echo ' aria-current="page"';
        echo '>' . esc_html($label) . '</a>';
    }
    echo '</nav><h1>' . esc_html($tabs[$tab]) . '</h1>';
    $primary = in_array($tab, ['home', 'overview', 'corrective', 'adaptive'], true);
    if (in_array($tab, ['overview', 'corrective', 'plugins', 'database', 'errors', 'settings'], true)) {
        $ai_status = wpbb_ai_admin_status($r, $job);
    }
    switch ($tab) {
        case 'home':
        case 'overview':
            echo '<section class="wpbb-panel wpbb-owner-scan"><h2>' . ($r ? 'Website assessment' : 'Welcome to GTG AdminLogic') . '</h2>';
            if (wpbb_lab_policy_allowed()) echo '<p>Isolated test website</p>';
            if (!$r) echo '<p data-wpbb-welcome>Analyze your website to find priorities and review improvements you can safely approve.</p>';
            wpbb_scan_form();
            wpbb_experience_summary($r, $job);
            echo '</section>';
            if ($r) {
                echo '<details class="wpbb-panel"><summary>Technical details from the analysis</summary>';
                wpbb_overview_view($r, $job);
                if ($tab === 'overview') wpbb_ai_panel($r, $tab, $ai_status);
                echo '</details>';
            }
            break;
        case 'performance':
            if ($r) wpbb_experience_topic($r, $job, 'performance', 'Page response and browser checks', 'wpbb_performance_view');
            break;
        case 'corrective':
        case 'adaptive':
            echo '<section class="wpbb-panel"><h2>Find website improvements</h2>';
            wpbb_scan_form();
            echo '</section>';
            wpbb_experience_improvements($r, $job);
            echo '<details class="wpbb-panel"><summary>Investigation history and technical details</summary>';
            wpbb_corrective_view($r, $job);
            echo '</details>';
            break;
        case 'plugins':
            if ($r) {
                $findings = array_filter(wpbb_experience_findings($r), static function ($finding) {
                    return $finding['details'] === 'plugins';
                });
                if ($findings && !wpbb_experience_context($r, $job)['outdated']) {
                    wpbb_experience_findings_view($findings, false);
                }
                wpbb_adaptive_plugin_view($r);
                echo '<details class="wpbb-panel"><summary>Advanced Details · plugin inventory</summary>';
                wpbb_plugins_view($r);
                echo '</details>';
            }
            break;
        case 'database':
            if ($r) wpbb_experience_topic($r, $job, 'database', 'Stored data and background work', 'wpbb_database_view');
            break;
        case 'errors':
            if ($r) wpbb_experience_topic($r, $job, 'errors', 'Website errors', 'wpbb_errors_view');
            break;
        case 'history':
            wpbb_history_view($history, $job);
            break;
        case 'settings':
            wpbb_settings_view($auto, $ai_status);
            break;
    }
    if (!$primary && in_array($tab, ['plugins', 'database', 'errors'], true)) {
        echo '<details class="wpbb-panel"><summary>Supporting assessment details</summary>';
        wpbb_ai_panel($r, $tab, $ai_status);
        echo '</details>';
    }
    if (!$r && in_array($tab, ['performance', 'plugins', 'database', 'errors'], true)) wpbb_scan_form();
    echo '</div>';
}

function wpbb_experience_topic($report, $job, $topic, $title, $render) {
    $context = wpbb_experience_context($report, $job);
    echo '<section class="wpbb-panel"><h2>' . esc_html($title) . '</h2>';
    if ($context['outdated']) {
        echo '<p>These findings are from an earlier analysis. Start a new analysis on Home for current results.</p>';
    } else {
        $findings = array_filter(wpbb_experience_findings($report), static function ($finding) use ($topic) {
            return $finding['details'] === $topic;
        });
        if ($findings) wpbb_experience_findings_view($findings, false);
        else echo '<p>No priority findings in this part of the latest analysis.</p>';
    }
    echo '<details><summary>Technical details and tools</summary>';
    $render($report);
    echo '</details></section>';
}

function wpbb_status_item($label, $value) {
    echo '<div><dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd></div>';
}

function wpbb_card($label, $value) {
    echo '<div class="wpbb-card">' . esc_html($label) . '<strong>' . esc_html($value) . '</strong></div>';
}

function wpbb_action($title, $desc, $tab) {
    echo '<p><strong><a href="' . esc_url(wpbb_dashboard_url($tab)) . '">' . esc_html($title)
        . '</a></strong><br>' . esc_html($desc) . '</p>';
}

function wpbb_rows($headers, $rows) {
    if (!$rows) return;
    echo '<div class="wpbb-stacked"><table class="widefat striped"><thead><tr>';
    foreach ($headers as $header) echo '<th scope="col">' . esc_html($header) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach (array_values($row) as $i => $value) {
            echo '<td data-label="' . esc_attr($headers[$i] ?? '') . '">';
            if (is_string($value) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
                echo wp_kses(wpbb_local_time($value), ['time' => ['datetime' => true]]);
            } else {
                echo esc_html($value ?? 'Unavailable');
            }
            echo '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

function wpbb_local_time($value) {
    $stamp = strtotime($value);
    if (!$stamp) return 'Unavailable';
    return '<time datetime="' . esc_attr(gmdate('c', $stamp)) . '">' . esc_html(wp_date('M j, Y H:i T', $stamp)) . '</time>';
}

function wpbb_dashboard_job_form($command, $label, $primary = false, $id = '', $candidate = '', $choose_limit = false) {
    $starter = !in_array($command, ['step', 'cancel'], true);
    if ($starter) echo '<div class="wpbb-operation" data-wpbb-operation>';
    echo '<form method="post" data-wpbb-command="' . esc_attr($command) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
        . '<input type="hidden" name="action" value="wpbb_dashboard_job">'
        . '<input type="hidden" name="command" value="' . esc_attr($command) . '">';
    if (in_array($command, ['step', 'cancel'], true)) echo '<input type="hidden" name="job_id" value="' . esc_attr($id) . '">';
    if ($candidate !== '') echo '<input type="hidden" name="candidate" value="' . esc_attr($candidate) . '">';
    if ($command === 'scan') echo '<input type="hidden" name="wpbb_assisted" value="1">';
    if (in_array($command, ['scan', 'scan_then_investigate'], true) && !is_multisite()) {
        echo '<details class="wpbb-analysis-options"><summary>Analysis options</summary><label>Maximum pages <select name="route_limit">';
        foreach (WPBB_ROUTE_BUDGETS as $limit) {
            echo '<option value="' . esc_attr($limit) . '"' . selected($limit, WPBB_ROUTE_BUDGET, false) . '>' . esc_html($limit) . '</option>';
        }
        echo '</select></label></details>';
    }
    if ($choose_limit) {
        echo '<label>Maximum trials <select name="trial_limit">';
        foreach ([1, 2, 4, WPBB_JOB_TRIALS] as $limit) {
            echo '<option value="' . esc_attr($limit) . '"' . selected($limit, WPBB_JOB_TRIALS, false) . '>' . esc_html($limit) . '</option>';
        }
        echo '</select></label> ';
    }
    wp_nonce_field('wpbb_dashboard_job');
    submit_button($label, $primary ? 'primary' : 'secondary', 'submit', false);
    echo '</form>';
    if ($starter) {
        wpbb_progress_panel($command === 'scan' ? wpbb_job_read() : []);
        echo '</div>';
    }
}

function wpbb_scan_form() {
    wpbb_dashboard_job_form('scan', 'Analyze My Website', true);
}

function wpbb_progress_panel($job) {
    $progress = wpbb_job_progress($job);
    $running = $progress['state'] === 'running';
    $save_failed = $progress['state'] === 'save_failed';
    $messages = [
        'running' => 'An existing check is recorded. Choose Resume to continue it manually, or Cancel to stop it.',
        'save_failed' => 'The results could not be saved. Retry saving to recover this analysis.',
        'expired' => 'This analysis stopped before it finished. Start a new analysis when you’re ready.',
        'interrupted' => 'This check stopped. Normal loading continues.',
        'cancelled' => 'The check was cancelled.',
    ];
    $message = $messages[$progress['state']] ?? '';
    if ($progress['state'] === 'interrupted' && $progress['message'] !== '') {
        $message = $progress['message'];
    }
    echo '<div class="wpbb-progress-panel" data-wpbb-job data-state="' . esc_attr($progress['state']) . '" data-kind="'
        . esc_attr($progress['type']) . '" data-job-id="' . esc_attr($progress['id']) . '"' . ($message === '' && $progress['state'] !== 'complete' ? ' hidden' : '') . '>'
        . '<p data-wpbb-progress-message role="status" aria-live="polite"' . ($message === '' ? ' hidden' : '') . '>'
        . esc_html($message) . '</p>'
        . '<progress aria-label="Website check progress" max="' . esc_attr(max(1, $progress['total'])) . '" value="'
        . esc_attr($progress['done']) . '"' . ($running ? '' : ' hidden') . '></progress>'
        . '<p data-wpbb-progress-counts>' . ($progress['total'] > 0
            /* translators: 1: checks completed, 2: total checks. */
            ? esc_html(sprintf(__('%1$d of %2$d checks complete', 'gtg-adminlogic'), $progress['done'], $progress['total']))
            : '') . '</p>';
    echo '<p data-wpbb-scan-plan>' . esc_html($progress['planText'] ?? '') . '</p>';
    $download = $progress['stoppedScanUrl'];
    echo '<p data-wpbb-stopped-download' . ($download === '' ? ' hidden' : '') . '><a class="button" href="'
        . esc_url($download) . '">Download this stopped scan (JSON)</a></p>';
    if (!empty($job['stopped_scans'])) echo '<details><summary>Previous reports</summary>';
    foreach (array_slice((array) ($job['stopped_scans'] ?? []), 0, 5, true) as $id => $snapshot) {
        if (!wpbb_investigation_id($id)) continue;
        $url = wp_nonce_url(add_query_arg('job_id', $id, admin_url('admin-post.php?action=wpbb_export_stopped_scan')), 'wpbb_export_stopped_' . $id);
        echo '<p><a href="' . esc_url($url) . '">Download retained stopped scan — ' . esc_html(wpbb_stopped_filename($snapshot)) . '</a></p>';
    }
    if (!empty($job['stopped_scans'])) echo '</details>';
    wpbb_activity_box($progress['activityRows']);
    echo '<div class="wpbb-actions wpbb-job-actions"' . ($running || $save_failed ? '' : ' hidden') . '>';
    echo '<div data-wpbb-resume' . ($running || $save_failed ? '' : ' hidden') . '>';
    wpbb_dashboard_job_form('step', $save_failed ? 'Retry saving' : 'Resume', true, $progress['id']);
    echo '</div><div data-wpbb-cancel' . ($running || $save_failed ? '' : ' hidden') . '>';
    wpbb_dashboard_job_form('cancel', $save_failed ? 'Discard pending results' : 'Cancel', false, $progress['id']);
    echo '</div></div><noscript>';
    if ($running) wpbb_dashboard_job_form('step', 'Resume', true, $progress['id']);
    echo '</noscript><div data-wpbb-inline-result></div></div>';
}

function wpbb_startup_form($auto) {
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="wpbb_startup">';
    wp_nonce_field('wpbb_startup');
    echo '<p><label><input type="checkbox" name="auto" value="1" ' . checked($auto, true, false)
        . '> Open the latest assessment when I enter GTG AdminLogic</label></p>';
    submit_button('Save preference', 'secondary', 'submit', false);
    echo '</form>';
}

function wpbb_uninstall_retention_form() {
    if (is_multisite()) return;
    $erase = get_option('wpbb_uninstall_erase_diagnostics') === 'yes';
    echo '<section class="wpbb-panel"><h2>Data after removal</h2>';
    if (isset($_GET['retention']) && $_GET['retention'] === 'saved') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only administrator view selection; no state mutation.
        echo '<p role="status">Your removal preference was saved.</p>';
    }
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php'))
        . '"><input type="hidden" name="action" value="wpbb_uninstall_retention">';
    wp_nonce_field('wpbb_uninstall_retention');
    echo '<p><label><input type="checkbox" name="erase_diagnostics" value="yes" '
        . checked($erase, true, false) . '> Delete saved scans when I remove GTG AdminLogic in Plugins</label></p>'
        . '<p>Removal clears the saved browser verification connection. '
        . 'Restore any database cleanup records before removal if you need them back. '
        . 'You can disconnect a browser verifier from Website Improvements.</p>';
    submit_button('Save removal preference', 'secondary', 'submit', false);
    echo '</form></section>';
}

add_action('admin_post_wpbb_uninstall_retention', static function () {
    if (is_multisite() || !wpbb_dashboard_post_allowed('wpbb_uninstall_retention')) {
        wp_die('Invalid administrator request.', '', ['response' => 403]);
    }
    $erase = $_POST['erase_diagnostics'] ?? 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $erase = is_string($erase) ? wp_unslash($erase) : null;
    if (!in_array($erase, ['yes', 'no'], true)) wp_die('Invalid removal preference.', '', ['response' => 400]);
    update_option('wpbb_uninstall_erase_diagnostics', $erase, false);
    wp_safe_redirect(wpbb_dashboard_url('settings', ['retention' => 'saved']));
    exit;
});

add_action('admin_post_wpbb_startup', static function () {
    if (!wpbb_dashboard_post_allowed('wpbb_startup')) wp_die('Invalid administrator request.', '', ['response' => 403]);
    $auto = $_POST['auto'] ?? '0'; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $auto = is_string($auto) ? wp_unslash($auto) : null;
    if (!in_array($auto, ['0', '1'], true)) wp_die('Invalid startup preference.', '', ['response' => 400]);
    update_user_meta(get_current_user_id(), 'wpbb_auto_previous', (int) $auto);
    wp_safe_redirect(wpbb_dashboard_url('settings', ['saved' => '1']));
    exit;
});
