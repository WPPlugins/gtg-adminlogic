<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/investigation-history.php';
require_once __DIR__ . '/route-discovery.php';

const WPBB_BROWSER_OBSERVATIONS = 'wpbb_browser_observations';
const WPBB_BROWSER_WINDOW = 180;

function wpbb_browser_observation_ready() {
    return !is_multisite() && !(defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB === true);
}

function wpbb_browser_observation_source($report) {
    if (!wpbb_browser_observation_ready() || !wpbb_investigation_id($report['dashboard_job'] ?? null)
        || !is_string($report['ai_context'] ?? null)) return null;
    $origin = wpbb_public_scan_origin(home_url('/'));
    if ($origin === null || wpbb_public_scan_origin(admin_url()) !== $origin) return null;
    $performance = $report['performance'] ?? [];
    if ($report['ai_context'] !== wpbb_lab_context()) {
        return ['scan' => $report['dashboard_job'], 'context' => $report['ai_context'],
            'routes' => [], 'fingerprints' => [], 'stale' => array_keys($performance)];
    }
    $routes = array_intersect_key(wpbb_diagnostic_catalog()['urls'], $performance);
    $fingerprints = wpbb_scan_route_fingerprints($routes);
    $stale = array_keys(array_diff_key($performance, $routes));
    foreach ($routes as $page => $url) {
        if (wpbb_public_scan_origin($url) !== $origin
            || ($report['scan_route_fingerprints'][$page] ?? null) !== $fingerprints[$page]) {
            $stale[] = $page;
            unset($routes[$page]);
        }
    }
    return ['scan' => $report['dashboard_job'], 'context' => $report['ai_context'],
        'routes' => $routes, 'fingerprints' => $fingerprints, 'stale' => $stale];
}

function wpbb_browser_observation_state($raw, $source) {
    $state = maybe_unserialize($raw);
    if (!is_array($state) || ($state['scan'] ?? null) !== $source['scan'] || ($state['context'] ?? null) !== $source['context']) {
        return ['scan' => $source['scan'], 'context' => $source['context'], 'jobs' => []];
    }
    return $state;
}

function wpbb_browser_observation_ticket() {
    $id = isset($_GET['wpbb_render']) && is_string($_GET['wpbb_render']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only ticket lookup; ticket ownership and administrator authorization checked before observation.
        ? wpbb_investigation_id(sanitize_text_field(wp_unslash($_GET['wpbb_render']))) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only ticket lookup; ticket ownership and administrator authorization checked before observation.
    if (!$id || !wpbb_browser_observation_ready() || !current_user_can('manage_options') || !is_user_logged_in()
        || wp_doing_ajax() || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'GET') return;
    $history = get_option('wpbb_history', []);
    $source = wpbb_browser_observation_source($history[0] ?? []);
    if (!$source) return;
    $state = wpbb_browser_observation_state(get_option(WPBB_BROWSER_OBSERVATIONS, []), $source);
    foreach ($state['jobs'] as $page => $job) {
        if ($id !== ($job['id'] ?? null) || $job['owner'] !== get_current_user_id()
            || $job['expires'] <= time() || isset($job['observation']) || !isset($source['routes'][$page])
            || ($job['route'] ?? null) !== $source['fingerprints'][$page]) continue;
        if (!is_string($_SERVER['REQUEST_URI'] ?? null)) return;
        $request = wp_unslash($_SERVER['REQUEST_URI']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        $target = wp_parse_url($source['routes'][$page]);
        $actual = wp_parse_url(remove_query_arg('wpbb_render', $request));
        if (($actual['path'] ?? null) !== ($target['path'] ?? '/')
            || ($actual['query'] ?? '') !== ($target['query'] ?? '')) return;

        nocache_headers();
        header('Referrer-Policy: no-referrer');
        add_action('wp_enqueue_scripts', static function () use ($id, $page) {
            wp_enqueue_script('wpbb-render-observation', plugins_url('dashboard.js', __FILE__), [], WPBB_VERSION, false);
            wp_localize_script('wpbb-render-observation', 'wpbbRenderObservation', [
                'endpoint' => admin_url('admin-post.php'),
                'nonce' => wp_create_nonce('wpbb_browser_record_' . $id),
                'ticket' => $id,
                'page' => $page,
                'returnTo' => admin_url('admin.php?page=wpblackbox&tab=performance'),
            ]);
        });
        return;
    }
}

function wpbb_browser_observation_view($report) {
    if (!wpbb_browser_observation_ready()) return;
    echo '<section class="wpbb-panel"><h2>Browser rendering</h2>';
    $source = wpbb_browser_observation_source($report);
    if (!$source || (!$source['routes'] && !$source['stale'])) {
        echo '<p>Run a fresh diagnostic scan on the same website as this dashboard to start a browser check.</p></section>';
        return;
    }
    echo '<p>This check opens the page in your signed-in browser and records document loading, page structure and '
        . 'JavaScript errors observed after the check script loads. Anonymous visits, forms, locator searches and '
        . 'corrective trials need separate verification.</p>';
    $state = wpbb_browser_observation_state(wpbb_admin_option_raw(WPBB_BROWSER_OBSERVATIONS), $source);
    foreach (array_keys($source['routes']) as $page) {
        echo '<h3>' . esc_html(wpbb_page_name($page, $report)) . '</h3>';
        $job = $state['jobs'][$page] ?? [];
        if (($job['route'] ?? null) !== $source['fingerprints'][$page]) $job = [];
        echo '<form method="post" data-wpbb-browser-check action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="wpbb_browser_start">'
            . '<input type="hidden" name="route" value="' . esc_attr($page) . '">';
        wp_nonce_field('wpbb_browser_start_' . $page);
        submit_button('Check browser rendering', 'secondary', 'submit', false);
        echo '</form><div data-wpbb-browser-result="' . esc_attr($page) . '">';
        $result = $job['observation'] ?? null;
        if (is_array($result)) {
            $passed = $result['status'] >= 200 && $result['status'] < 400
                && $result['main'] && $result['title'] && !$result['errors'];
            wpbb_activity_box([wpbb_activity_row($job['id'], $passed ? 'complete' : 'failed',
                $passed ? __('Page rendering verified in your browser.', 'gtg-adminlogic')
                    : __('The browser check found a problem.', 'gtg-adminlogic'))], 'data-wpbb-browser-activity');
            echo '<p data-wpbb-browser-outcome>' . ($passed
                ? 'The page opened and the browser found its main content and title.'
                : 'The page check found a problem. Review the technical details before changing the website.') . '</p>';
            $status = $result['status'] > 0 ? 'HTTP ' . $result['status'] : 'HTTP status unavailable';
            $load = $result['load_ms'] > 0 ? $result['load_ms'] . ' ms to load' : 'Load time unavailable';
            $structure = $result['main'] && $result['title'] ? 'Main content landmark and title present'
                : 'Main content landmark or title missing';
            echo '<details><summary>Browser check details</summary><p data-wpbb-render-result="' . esc_attr($page) . '">' . esc_html(sprintf(
                '%s · %s · %s · %d JavaScript errors observed during this check.',
                $status, $load, $structure, $result['errors']
            ));
            if (!empty($result['utc'])) echo ' ' . wp_kses(wpbb_local_time($result['utc']), ['time' => ['datetime' => true]]);
            echo '</p></details>';
        } elseif ($job) {
            $waiting = $job['expires'] > time();
            wpbb_activity_box([wpbb_activity_row($job['id'], $waiting ? 'waiting' : 'warning',
                $waiting ? __('Waiting for the browser to send a result.', 'gtg-adminlogic')
                    : __('Browser evidence was unavailable. Run another check.', 'gtg-adminlogic'))], 'data-wpbb-browser-activity');
        } else {
            wpbb_activity_box([], 'data-wpbb-browser-activity');
        }
        echo '</div>';
    }
    foreach ($source['stale'] as $page) {
        echo '<h3>' . esc_html(wpbb_page_name($page, $report)) . '</h3><p data-wpbb-render-unavailable="' . esc_attr($page)
            . '">Browser evidence is unavailable for the current page. Run a fresh diagnostic scan to check it.</p>';
    }
    echo '</section>';
}

function wpbb_browser_observation_post($operation) {
    $route = is_string($_POST['route'] ?? null) ? sanitize_text_field(wp_unslash($_POST['route'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action.
    if (!preg_match('/^[a-z0-9_-]{1,80}$/D', $route)) wp_die('Forbidden', '', ['response' => 403]);
    $id = isset($_POST['ticket']) && is_string($_POST['ticket']) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action.
        ? wpbb_investigation_id(sanitize_text_field(wp_unslash($_POST['ticket']))) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action.
    $nonce = $operation === 'start' ? 'wpbb_browser_start_' . $route : 'wpbb_browser_record_' . $id;
    if (!wpbb_dashboard_post_allowed($nonce)) wp_die('Forbidden', '', ['response' => 403]);
    $source = wpbb_browser_observation_source(get_option('wpbb_history', [])[0] ?? []);
    if (!$source || !isset($source['routes'][$route])) {
        wp_die('Run a fresh diagnostic scan before checking this page.', 'GTG AdminLogic', ['response' => 409, 'back_link' => true]);
    }
    $raw = wpbb_admin_option_raw(WPBB_BROWSER_OBSERVATIONS);
    $state = wpbb_browser_observation_state($raw, $source);
    $route_fingerprint = $source['fingerprints'][$route];
    if ($operation === 'start') {
        $id = bin2hex(random_bytes(16));
        $state['jobs'][$route] = [
            'id' => $id, 'route' => $route_fingerprint, 'owner' => get_current_user_id(), 'expires' => time() + WPBB_BROWSER_WINDOW,
        ];
    } else {
        $job = $state['jobs'][$route] ?? [];
        if (!$id || $id !== ($job['id'] ?? null) || $route_fingerprint !== ($job['route'] ?? null)
            || get_current_user_id() !== $job['owner']
            || $job['expires'] <= time() || isset($job['observation'])) {
            wp_send_json_error(['message' => 'This browser check expired or was replaced.'], 409);
        }
        $result = [];
        foreach (['load_ms' => 180000, 'status' => 599, 'main' => 1, 'title' => 1, 'errors' => 100] as $key => $limit) {
            $value = is_string($_POST[$key] ?? null) ? sanitize_text_field(wp_unslash($_POST[$key])) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action.
            if (!is_string($value) || !preg_match('/^[0-9]{1,6}$/D', $value) || (int) $value > $limit) {
                wp_send_json_error(['message' => 'The browser sent an invalid measurement.'], 400);
            }
            $result[$key] = (int) $value;
        }
        if ($result['status'] > 0 && $result['status'] < 100) wp_send_json_error(null, 400);
        $result['utc'] = gmdate('c');
        $state['jobs'][$route]['observation'] = $result;
    }
    if (!wpbb_admin_option_replace(WPBB_BROWSER_OBSERVATIONS, $raw, $state)) {
        wp_die('The browser check changed. Reopen Performance and try again.', 'GTG AdminLogic', ['response' => 409, 'back_link' => true]);
    }
    if ($operation === 'record') wp_send_json_success();
    $destination = add_query_arg('wpbb_render', rawurlencode($id), $source['routes'][$route]);
    wp_safe_redirect(esc_url_raw($destination), 303);
    exit;
}
