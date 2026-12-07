<?php
if (!defined('ABSPATH')) exit;
const WPBB_NATIVE_MONITOR = 'wpbb_native_monitor_correction';
require_once __DIR__.'/deep.php';
if (defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB) {
    require_once __DIR__ . '/evidence.php';
    require_once __DIR__ . '/lab-rules.php';
    require_once __DIR__ . '/intelligence.php';
}
if (!is_multisite()) {
    require_once __DIR__ . '/adaptive-monitor.php';
    add_action('rest_api_init', static function () {
        require_once __DIR__ . '/native-verification.php';
        wpbb_native_verification_register();
    });
    if (wp_doing_cron()) {
        require_once __DIR__ . '/lab-policy.php';
        require_once __DIR__ . '/native-policy.php';
        add_action(WPBB_NATIVE_MONITOR, 'wpbb_native_policy_monitor');
    } elseif (!is_admin() && isset($_SERVER['HTTP_X_WPBB_NATIVE_VERIFY'])) {
        require_once __DIR__ . '/native-verification.php';
        add_action('wp_loaded', 'wpbb_native_browser_probe', PHP_INT_MIN);
    } elseif (!is_admin() && (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') === 'GET' && !$_GET && !$_COOKIE // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        && isset(wp_load_alloptions()['wpbb_native_rule'])) {
        add_action('wp_loaded', static function () {
            $rule = get_option('wpbb_native_rule', []);
            if (($rule['scope']['path'] ?? null) !== ($_SERVER['REQUEST_URI'] ?? '')) return; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
            $monitor = null;
            if (isset($_SERVER['HTTP_X_WPBB_NATIVE_MONITOR'])) {
                if (!is_string($_SERVER['HTTP_X_WPBB_NATIVE_MONITOR'])) return;
                $raw_monitor = wp_unslash($_SERVER['HTTP_X_WPBB_NATIVE_MONITOR']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
                $monitor = sanitize_text_field($raw_monitor);
                if ($monitor !== $raw_monitor) return;
            }
            if ($monitor === null && (($rule['state'] ?? null) !== 'active' || $rule['monitor_until'] <= time())) return;
            require_once __DIR__ . '/native-policy.php';
            if ($monitor === null) wpbb_native_policy_install($rule);
            else wpbb_native_policy_receive($rule, $monitor);
        }, PHP_INT_MIN);
    }
}
if (is_admin()) {
    require_once __DIR__ . '/native-correction-admin.php';
    require_once __DIR__ . '/database-maintenance.php';
    require_once __DIR__ . '/dashboard.php';
    require_once __DIR__ . '/dashboard-views.php';
    require_once __DIR__ . '/lab-policy-admin.php';
    require_once __DIR__ . '/adaptive-admin.php';
    require_once __DIR__ . '/ai-admin.php';
    require_once __DIR__ . '/native-browser.php';
    add_action('admin_post_wpbb_browser_start', static function () {
        wpbb_browser_observation_post('start');
    });
    add_action('admin_post_wpbb_browser_record', static function () {
        wpbb_browser_observation_post('record');
    });
} elseif (isset($_GET['wpbb_render']) && is_string($_GET['wpbb_render']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce.
    && preg_match('/^[a-f0-9]{32}$/D', sanitize_text_field(wp_unslash($_GET['wpbb_render'])))) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce.
    require_once __DIR__ . '/native-browser.php';
    add_action('wp_loaded', static function () {
        if (!wpbb_browser_observation_ready() || !current_user_can('manage_options')) return;
        require_once __DIR__ . '/native-correction.php';
        wpbb_native_callback_catalog();
    }, PHP_INT_MIN);
    add_action('template_redirect', 'wpbb_browser_observation_ticket', 0);
}
if (is_admin() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
    require_once __DIR__ . '/diagnostic-privacy.php';
    require_once __DIR__ . '/database-health.php';
    require_once __DIR__ . '/planner.php';
    require_once __DIR__ . '/evidence.php';
    require_once __DIR__ . '/admin-jobs.php';
    require_once __DIR__ . '/diagnostic-report.php';
}
if (isset($_SERVER['HTTP_X_WPBB_CONTENT_PROFILE']) && !is_admin() && !wp_doing_cron()) {
    require_once __DIR__ . '/route-profile.php';
    add_action('wp_loaded', 'wpbb_content_profile_receive', PHP_INT_MIN);
}
if (defined('WP_CLI') && WP_CLI && defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB === true
    && is_file(__DIR__ . '/lab-cli.php')) {
    require_once __DIR__ . '/lab-cli.php';
}

/** Invalidate every previously approved native scope before this plugin is reloaded or replaced. */
function wpbb_suspend_native_policy_for_lifecycle($reason) {
    if (!function_exists('wpbb_admin_option_raw')) require_once __DIR__ . '/admin-jobs.php';
    $raw = wpbb_admin_option_raw('wpbb_native_rule');
    $rule = maybe_unserialize($raw);
    if (in_array($rule['state'] ?? null, ['active', 'pending'], true)) {
        if (function_exists('wpbb_adaptive_changed')) wpbb_adaptive_changed('software', 'wpblackbox');
        $rule['state'] = 'suspended';
        $rule['reason'] = $reason;
        $rule['lease'] = 0;
        unset($rule['probe'], $rule['lease_id'], $rule['pending_until']);
    }
    if (is_array($rule) && $raw !== null) wpbb_admin_option_replace('wpbb_native_rule', $raw, $rule, false);
    wp_unschedule_hook(WPBB_NATIVE_MONITOR);
}

if (function_exists('wpbb_admin_option_raw')) {
    add_filter('upgrader_source_selection', static function ($source, $_remote_source, $upgrader, $operation) {
        if (!is_string($source) || ($operation['type'] ?? null) !== 'plugin') return $source;
        $file = plugin_basename(__DIR__ . '/wpblackbox.php');
        $core_update = ($operation['action'] ?? null) === 'update' && ($operation['plugin'] ?? null) === $file;
        $confirmed_upload = basename(untrailingslashit($source)) === dirname($file)
            && in_array($upgrader->skin->overwrite ?? null, ['update-plugin', 'downgrade-plugin'], true);
        if ($core_update || $confirmed_upload) {
            wpbb_suspend_native_policy_for_lifecycle('GTG AdminLogic files were being replaced. Normal loading is in use.');
        }
        return $source;
    }, 20, 4);
}

register_activation_hook(__DIR__ . '/wpblackbox.php', static function () {
    wpbb_suspend_native_policy_for_lifecycle('GTG AdminLogic was reactivated. Verify the current site before applying a correction.');
});

register_deactivation_hook(__DIR__ . '/wpblackbox.php', static function () {
    if (get_option('wpbb_agent_enabled')) update_option('wpbb_agent_enabled', false, false);
    wpbb_suspend_native_policy_for_lifecycle('GTG AdminLogic was deactivated.');
    if (defined('WPBB_JOB_CRON') && !is_multisite()) wp_unschedule_hook(WPBB_JOB_CRON);
    if (defined('WPBB_REVALIDATION_CRON')) wp_unschedule_hook(WPBB_REVALIDATION_CRON);
});
add_action('admin_menu', function(){ add_menu_page('GTG AdminLogic Lite', __('GTG AdminLogic', 'gtg-adminlogic'),'manage_options','wpblackbox','wpbb_page','dashicons-performance',80); });
function wpbb_public_scan_origin($url) {
    $parts = wp_parse_url($url);
    if (!isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || !in_array($parts['scheme'], ['http', 'https'], true)) return null;
    return [$parts['scheme'], strtolower($parts['host']), $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80)];
}

function wpbb_public_scan_get($url, $args) {
    $origin = wpbb_public_scan_origin(home_url('/'));
    $started = microtime(true);
    for ($hop = 0; $hop <= $args['redirection']; $hop++) {
        $remaining = $args['timeout'] - (microtime(true) - $started);
        if ($origin === null || wpbb_public_scan_origin($url) !== $origin || $remaining <= 0) {
            return new WP_Error('wpbb_scan_destination', 'The request left the website origin or reached its time limit.');
        }
        $response = wp_safe_remote_get($url, ['redirection' => 0, 'timeout' => $remaining] + $args);
        if ($args['redirection'] === 0) return $response;
        $location = wp_remote_retrieve_header($response, 'location');
        if (!in_array(wp_remote_retrieve_response_code($response), [301, 302, 303, 307, 308], true)
            || !is_string($location) || $location === '') return $response;
        $url = WP_Http::make_absolute_url($location, $url);
    }
    return new WP_Error('wpbb_scan_redirect_limit', 'The request reached its redirect limit.');
}

// Ordinary public GETs: no custom profiling headers or output buffering.
function wpbb_single_performance($urls = null, $same_origin = false, $redirects = 3){
 require_once __DIR__ . '/diagnostic-privacy.php';
 require_once __DIR__ . '/lab-rules.php';
 $urls=$urls ?? wpbb_scan_routes();
 $out=[];foreach($urls as $label=>$url){$start=microtime(true);$r=wpbb_public_scan_get($url,['timeout'=>5,'redirection'=>$redirects,'limit_response_size'=>1048576]);$ms=round((microtime(true)-$start)*1000,1);if(is_wp_error($r)){$out[$label]=['elapsed_ms'=>$ms,'error'=>'http_request_failed'];continue;}
 $body=wp_remote_retrieve_body($r);$status=wp_remote_retrieve_response_code($r);$assets=[];if($status===200 && preg_match_all('~<(?:script|link)\b[^>]*(?:src|href)=["\']([^"\']+)["\'][^>]*>~i',$body,$m)){foreach($m[1] as $asset){$path=wp_parse_url(html_entity_decode($asset),PHP_URL_PATH);if($path && preg_match('~/(?:plugins|themes)/([^/]+)/~',$path,$owner))$assets[$owner[1]]=($assets[$owner[1]]??0)+1;}}arsort($assets);
 $out[$label]=['elapsed_ms'=>$ms,'http_status'=>$status,'html_bytes_sampled'=>strlen($body),'storefront_markers'=>wpbb_storefront_markers($body),'asset_references_by_owner'=>$assets,'cache_headers'=>['age'=>wpbb_diagnostic_cache_age(wp_remote_retrieve_header($r,'age')),'cf_cache_status'=>wpbb_diagnostic_cache_status(wp_remote_retrieve_header($r,'cf-cache-status'))],'error_page_indicators'=>['wordpress_critical_error'=>stripos($body,'critical error')!==false,'cloudflare_error_hint'=>$status>=400 && stripos($body,'cloudflare')!==false],'note'=>'Ordinary server-side GET; not browser rendering or uncached PHP timing.'];}
 return $out;
}
function wpbb_owner($trace){foreach($trace as $frame){$file=str_replace('\\','/',$frame['file']??'');if(preg_match('~/(?:plugins|mu-plugins|themes)/([^/]+)~',$file,$m)&&$m[1]!=='wpblackbox')return $m[1];}return 'core / diagnostic / unknown';}
function wpbb_scan_routes() {
    $urls = ['home' => home_url('/')];
    if (function_exists('wc_get_page_permalink') && ($shop = wc_get_page_permalink('shop'))) {
        if (!(defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB === true)) {
            $shop = get_post_type_archive_link('product') ?: $shop;
        }
        $urls['shop'] = $shop;
    }
    return $urls;
}

function wpbb_scan_route_fingerprints($routes) {
    $fingerprints = [];
    foreach ($routes as $page => $url) {
        $identity = 'route';
        $post_id = 0;
        if ($page === 'home') {
            $post_id = get_option('show_on_front') === 'page' ? (int) get_option('page_on_front') : 0;
            $identity = $post_id ? 'page:' . $post_id : 'posts';
        } elseif ($page === 'shop' && function_exists('wc_get_page_id')) {
            $post_id = (int) wc_get_page_id('shop');
            $identity = 'shop:' . $post_id;
        } elseif (preg_match('/^(?:public_page|simple_product|variable_product|event|post)_([0-9]+)$/D', $page, $match)) {
            $post_id = (int) $match[1];
            $identity = 'post:' . $post_id;
        } elseif (preg_match('/^product_category_([0-9]+)$/D', $page, $match)) {
            $term = get_term((int) $match[1], 'product_cat');
            if ($term instanceof WP_Term) $identity = serialize([$term->term_id, $term->name, $term->description, $term->parent]);
        }
        if ($post_id > 0 && ($post = get_post($post_id))) {
            $identity .= ':' . hash('sha256', serialize([
                $post->post_type, $post->post_status, $post->post_password, $post->post_parent,
                $post->post_title, $post->post_excerpt, $post->post_content, get_page_template_slug($post),
            ]));
        }
        $fingerprints[$page] = hash('sha256', $url . "\n" . $identity);
    }
    return $fingerprints;
}

function wpbb_median($values) {
    sort($values, SORT_NUMERIC);
    $count = count($values);
    return $count ? round(($values[(int) floor(($count - 1) / 2)] + $values[(int) floor($count / 2)]) / 2, 2) : null;
}

function wpbb_performance($out = null) {
    if ($out === null) {
        $out = [];
        for ($i = 0; $i < 3; $i++) {
            foreach (wpbb_single_performance() as $label => $sample) $out[$label]['samples'][] = $sample;
        }
    }
    foreach ($out as &$page) {
        $times = [];
        foreach ($page['samples'] as $sample) {
            if (($sample['http_status'] ?? 0) === 200 && empty($sample['error_page_indicators']['wordpress_critical_error'])) {
                $times[] = $sample['elapsed_ms'];
            }
        }
        $page['success_count'] = count($times);
        $page['failed_count'] = count($page['samples']) - count($times);
        $page['min_ms'] = $times ? min($times) : null;
        $page['max_ms'] = $times ? max($times) : null;
        $page['median_ms'] = $times ? round(wpbb_median($times), 1) : null;
        $page['elapsed_ms'] = $page['median_ms'] ?? 0;
        $page['http_status'] = $page['failed_count'] ? 0 : 200;
    }
    unset($page);
    return $out;
}
