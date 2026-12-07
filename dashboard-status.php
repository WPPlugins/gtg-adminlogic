<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/activity-log.php';

/** Wordmark, heartbeat and geometry restored from the Alpha 7 header. */
function wpbb_brand_header() {
    ?>
    <header class="wpbb-brand">
        <strong class="wpbb-brand-wordmark"><svg width="28" height="28" viewBox="0 0 28 28" fill="none" stroke="#2563EB" stroke-width="2.6" aria-hidden="true" focusable="false"><rect x="3" y="3" width="22" height="22" rx="4"/><path d="M4 15h5l4 4 5-10 6 5" stroke-linejoin="round"/></svg><span>GTG <span class="wpbb-brand-product">AdminLogic</span></span></strong>
        <div class="wpbb-brand-tagline"><?php esc_html_e('Your Virtual WordPress Administrator', 'gtg-adminlogic'); ?></div>
        <div class="wpbb-brand-technologies"><?php esc_html_e('Powered by GTG Intelligence and GTG Adaptive Loading', 'gtg-adminlogic'); ?></div>
        <div class="wpbb-brand-divider" aria-hidden="true"></div>
        <div class="wpbb-brand-slogan"><?php esc_html_e('MONITOR. DIAGNOSE. REPAIR. OPTIMIZE.', 'gtg-adminlogic'); ?></div>
        <div class="wpbb-brand-footer">
            <div class="wpbb-brand-publisher"><?php esc_html_e('Developed by Gorrie Technology Group, Inc.', 'gtg-adminlogic'); ?></div>
            <small class="wpbb-brand-version"><?php
                /* translators: %s: installed plugin version. */
                echo esc_html(sprintf(__('Version %s', 'gtg-adminlogic'), WPBB_VERSION));
            ?></small>
        </div>
    </header>
    <?php
}

/** Report only an operation that owns the existing server-side lease. */
function wpbb_job_activity($job, $state, $now = null) {
    $now = $now ?? time();
    $type = $job['type'] ?? '';
    if ($state === 'running') {
        if (($job['lease'] ?? 0) <= $now) {
            $scheduled = !empty($job['background']) && wp_next_scheduled(WPBB_JOB_CRON, [$job['id']]);
            return ['state' => 'waiting', 'text' => $scheduled
                ? __('Awaiting the next scheduled website check.', 'gtg-adminlogic')
                : __('Waiting for the next website check to start.', 'gtg-adminlogic')];
        }
        if (($job['state'] ?? '') === 'publishing') {
            return ['state' => 'working', 'text' => __('Saving website analysis results… Please wait.', 'gtg-adminlogic')];
        }
        $task = $job['tasks'][$job['position'] ?? 0] ?? [];
        [$page, $mode] = $task + [null, null];
        if ($type === 'scan' && $mode === 'inventory') {
            $text = __('Checking active plugins and assessing database health… Please wait.', 'gtg-adminlogic');
        } elseif ($page !== null) {
            $key = $type === 'scan' ? $page : ($job['selected'][$page]['page'] ?? '');
            $label = function_exists('wpbb_page_name') ? wpbb_page_name($key, ['scan_route_labels' => $job['route_labels'] ?? []])
                : ($job['route_labels'][$key] ?? __('a public page', 'gtg-adminlogic'));
            if ($type === 'scan') {
                /* translators: %s: public page label. */
                $text = sprintf(__('Measuring response time on %s… Please wait.', 'gtg-adminlogic'), $label);
                if ($mode !== 'ordinary') {
                    /* translators: %s: public page label. */
                    $text = sprintf(__('Checking what loads on %s… Please wait.', 'gtg-adminlogic'), $label);
                }
            } elseif ($mode === 'recovery') {
                /* translators: %s: public page label. */
                $text = sprintf(__('Checking normal loading on %s… Please wait.', 'gtg-adminlogic'), $label);
            } else {
                /* translators: %s: public page label. */
                $text = sprintf(__('Measuring a potential improvement on %s… Please wait.', 'gtg-adminlogic'), $label);
            }
        } else {
            $text = __('Checking your website… Please wait.', 'gtg-adminlogic');
        }
        return ['state' => 'working', 'text' => $text];
    }
    if ($state === 'complete') {
        return ['state' => 'complete', 'text' => $type === 'optimize'
            ? __('Investigation complete.', 'gtg-adminlogic') : __('Analysis complete.', 'gtg-adminlogic')];
    }
    if (in_array($state, ['interrupted', 'expired', 'save_failed', 'cancelled'], true)) {
        return ['state' => 'warning', 'text' => $state === 'cancelled'
            ? __('The check was cancelled.', 'gtg-adminlogic') : __('The last check stopped before it could finish.', 'gtg-adminlogic')];
    }
    return ['state' => 'idle', 'text' => __('Idle. No pending investigations.', 'gtg-adminlogic')];
}

function wpbb_activity_line($activity, $attribute) {
    echo '<div class="wpbb-activity-line" ' . esc_attr($attribute) . ' data-activity-state="'
        . esc_attr($activity['state']) . '" role="status"><span aria-hidden="true" class="wpbb-activity-indicator"></span><span>'
        . esc_html($activity['text']) . '</span></div>';
}

function wpbb_dashboard_activity($progress) {
    if ($progress['state'] === 'running') return $progress['activity'];
    $native = get_option('wpbb_native_rule', []);
    $now = time();
    if (($native['state'] ?? '') === 'pending' && ($native['pending_until'] ?? 0) > $now) {
        $working = ($native['lease'] ?? 0) > $now && !empty($native['probe']);
        return ['state' => $working ? 'working' : 'waiting', 'text' => $working
            ? __('Implementing the approved improvement… Please wait.', 'gtg-adminlogic')
            : __('Approved improvement awaiting its scheduled check.', 'gtg-adminlogic')];
    }
    if (($native['state'] ?? '') === 'active' && ($native['monitor_until'] ?? 0) > $now
        && ($native['scope']['expires'] ?? 0) > $now) {
        $working = ($native['lease'] ?? 0) > $now && !empty($native['probe']);
        return ['state' => $working ? 'working' : 'idle', 'text' => $working
            ? __('Rechecking the approved improvement… Please wait.', 'gtg-adminlogic')
            : __('Monitoring the approved improvement.', 'gtg-adminlogic')];
    }
    $browser = get_option('wpbb_native_verification', [])['current'] ?? [];
    if (in_array($browser['state'] ?? '', ['queued', 'retrying', 'claimed'], true)
        && function_exists('wpbb_native_verifier_state')
        && in_array(wpbb_native_verifier_state($browser), ['queued', 'retrying', 'claimed'], true)) {
        return ['state' => 'waiting', 'text' => __('Awaiting browser verification.', 'gtg-adminlogic')];
    }
    if ($progress['state'] === 'complete' && $progress['type'] === 'scan') {
        return ['state' => 'complete', 'text' => __('Analysis complete. No pending investigations.', 'gtg-adminlogic')];
    }
    return $progress['activity'];
}

function wpbb_header_activity($activity) {
    echo '<section class="wpbb-activity" data-wpbb-activity data-wpbb-requesting="'
        . esc_attr__('Waiting for the check to start.', 'gtg-adminlogic') . '" data-wpbb-unavailable="'
        . esc_attr__('Current activity is temporarily unavailable.', 'gtg-adminlogic') . '" aria-label="'
        . esc_attr__('AdminLogic Activity', 'gtg-adminlogic') . '"><strong>' . esc_html__('AdminLogic Activity', 'gtg-adminlogic') . '</strong>';
    wpbb_activity_line($activity, 'data-wpbb-global-activity');
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" hidden>'
        . '<input type="hidden" name="action" value="wpbb_dashboard_job">';
    wp_nonce_field('wpbb_dashboard_job', '_wpnonce', false);
    echo '</form></section>';
}
