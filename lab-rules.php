<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/lab-plan.php';
function wpbb_lab_allowed(){return wp_get_environment_type()==='local' && !is_multisite() && in_array(wp_parse_url(home_url('/'),PHP_URL_HOST),['localhost','127.0.0.1','::1','[::1]'],true);}
function wpbb_lab_target(){return 'the-events-calendar/the-events-calendar.php';}
function wpbb_lab_fingerprint(){return hash('sha256',home_url('/').'|'.ABSPATH.'|'.wp_get_environment_type());}

function wpbb_lab_page_cache_configured() {
    return defined('WP_CACHE') && WP_CACHE && is_file(WP_CONTENT_DIR . '/advanced-cache.php');
}

function wpbb_lab_tick_module() {
    if (!defined('WPBB_PREPARED_LAB') || WPBB_PREPARED_LAB !== true || !wpbb_lab_allowed()
        || !defined('WPBB_LAB_TICKS') || WPBB_LAB_TICKS !== true) return null;
    $module = WPMU_PLUGIN_DIR . '/wpbb-lab-profiler/tick.php';
    return is_file($module) ? $module : null;
}

/** Claim a verified prepared probe before installing its instrumentation or correction filters. */
function wpbb_lab_claim_probe($id, $stamp) {
    global $wpdb;
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)
        || !is_string($stamp) || !preg_match('/^[0-9]{10}$/D', $stamp)
        || abs(time() - (int) $stamp) > 90 || !preg_match('/^[a-zA-Z0-9_]+$/D', $wpdb->options)) return false;
    $prefix = '_wpbb_probe_claim_';
    $name = $prefix . sprintf('%010d', (int) $stamp + 91) . '_' . $id;
    $previous = $wpdb->suppress_errors(true);
    try {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic single-use probe claim and bounded expiry cleanup prevent replay.
        $claimed = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO `{$wpdb->options}`
            (option_name, option_value, autoload) VALUES (%s, '1', 'no')", $name));
        if ($claimed !== 1) return false;
        // Expiry is part of the indexed key. Ignore rows from any other namespace.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic single-use probe claim and bounded expiry cleanup prevent replay.
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->options}` WHERE option_name LIKE %s AND option_name < %s
            ORDER BY option_name LIMIT 200", $wpdb->esc_like($prefix) . '%', $prefix . sprintf('%010d', time())));
        return true;
    } finally {
        $wpdb->suppress_errors($previous);
    }
}

function wpbb_lab_theme_variant($slug) {
    if (!is_string($slug) || !preg_match('/^[a-z0-9_-]{1,80}$/D', $slug)) return null;
    // During MU loading other code may already have registered a custom root.
    $theme_roots = array_unique(array_filter(array_map('realpath', array_merge(
        [get_theme_root($slug)], (array) ($GLOBALS['wp_theme_directories'] ?? [])))));
    foreach ($theme_roots as $root) register_theme_directory($root);
    $theme = null;
    foreach ($theme_roots as $root) {
        $candidate = new WP_Theme($slug, $root);
        if ($candidate->exists() && !$candidate->errors()) {
            $theme = $candidate;
            break;
        }
    }
    if ($theme === null) return null;
    $stylesheet_path = realpath($theme->get_stylesheet_directory());
    $template_path = realpath($theme->get_template_directory());
    foreach ([$stylesheet_path, $template_path] as $directory) {
        if ($directory === false) return null;
        $contained = false;
        foreach ($theme_roots as $theme_root) {
            if (strpos(wp_normalize_path($directory), trailingslashit(wp_normalize_path($theme_root))) === 0) {
                $contained = true;
                break;
            }
        }
        if (!$contained) return null;
    }
    return [
        'stylesheet' => $theme->get_stylesheet(), 'template' => $theme->get_template(),
        'stylesheet_path' => $stylesheet_path, 'template_path' => $template_path,
    ];
}

// Called by the existing signed MU agent before ordinary plugins load.
function wpbb_lab_probe($id,$stamp,$private=false){
 if(!wpbb_lab_allowed())return;
 $mode=$_SERVER['HTTP_X_WPBB_EXPERIMENT']??''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
 if(!in_array($mode,['baseline','exclude'],true))return;
 $sig=$_SERVER['HTTP_X_WPBB_EXPERIMENT_SIG']??''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
 $encoded = $_SERVER['HTTP_X_WPBB_PLAN'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
 if (!is_string($encoded) || strlen($encoded) > 8192 || ($encoded !== '' && !$private)) return;
 $binding = $encoded === '' ? '' : ':' . $encoded;
 if(!is_string($sig)||!hash_equals(hash_hmac('sha256','experiment:'.$stamp.'.'.$id.':'.$mode.$binding,AUTH_KEY),$sig))return;
 $theme_slug = $_SERVER['HTTP_X_WPBB_THEME'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
 $theme_sig = $_SERVER['HTTP_X_WPBB_THEME_SIG'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
 $variant = null;
 if ($theme_slug !== '' || $theme_sig !== '') {
     if (!$private || !defined('WPBB_PREPARED_LAB') || WPBB_PREPARED_LAB !== true
         || PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
         || $encoded === '' || !is_string($theme_slug) || strlen($theme_slug) > 80 || !is_string($theme_sig)
         || !hash_equals(hash_hmac('sha256', 'theme:' . $stamp . '.' . $id . ':' . $mode . $binding . ':' . $theme_slug,
             AUTH_KEY), $theme_sig)) return;
     $variant = wpbb_lab_theme_variant($theme_slug);
     if ($variant === null) return;
 }
 $plan = null;
 $observed = [];
 $retained = [];
 $retain = null;
 $target = wpbb_lab_target();
 if ($encoded !== '') {
     $decoded = base64_decode($encoded, true);
     $input = $decoded === false ? null : json_decode($decoded, true);
     if (is_array($input) && array_key_exists('retain', $input)) {
         if ($mode !== 'exclude' || !defined('WPBB_PREPARED_LAB') || WPBB_PREPARED_LAB !== true) return;
         $retain = $input['retain'];
         unset($input['retain']);
         $parts = wpbb_lab_combination(['a' => $input, 'b' => $retain]);
         if (!$parts || array_diff($parts['b']['plugins'], get_option('active_plugins', []))) return;
         $retain = $parts['b'];
     }
     $plan = wpbb_lab_plan($input, $mode === 'baseline');
     if (!$plan || ($_SERVER['REQUEST_URI'] ?? '') !== $plan['path'] . '?wpbb_probe=' . $id // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
         || array_keys($_GET) !== ['wpbb_probe']) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce.
     $active = get_option('active_plugins', []);
     if (array_diff($plan['plugins'], $active)) return;
     if ($mode === 'exclude' && $plan['plugins']) {
         require_once __DIR__ . '/adaptive-dependencies.php';
         $graph = wpbb_adaptive_dependency_graph(wpbb_lab_plugin_requirements($active));
         if (wpbb_adaptive_dependency_issue($graph, $plan['plugins']) !== '') return;
     }
     if ($retain) wpbb_lab_plan_hooks($retain, false, $retained);
     wpbb_lab_plan_hooks($plan, $mode === 'exclude', $observed);
 } else {
     $active = get_option('active_plugins', []);
     if (!in_array($target, $active, true)) return;
     if ($mode === 'exclude') add_filter('option_active_plugins', static function ($plugins) use ($target) {
         return array_values(array_diff($plugins, [$target]));
     }, PHP_INT_MAX);
 }
 if ($variant !== null) {
     foreach (['template', 'stylesheet'] as $option) {
         add_filter('pre_option_' . $option, static function () use ($variant, $option) {
             return $variant[$option];
         }, PHP_INT_MAX);
     }
 }
 add_action('send_headers',static function()use($id,$mode){header('X-WPBB-Experiment: '.$id.':'.$mode);},PHP_INT_MAX);
 // Record numeric metrics before writing the proof transient.
 $php_errors = 0;
 if ($private) $previous_handler = set_error_handler(static function ($level, ...$arguments) use (&$php_errors, &$previous_handler) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
     $php_errors++;
     return $previous_handler ? $previous_handler($level, ...$arguments) : false;
 }, E_WARNING | E_USER_WARNING | E_USER_ERROR | E_RECOVERABLE_ERROR);
 add_action('shutdown', static function () use ($id, $mode, $target, $plan, $retain, $variant, &$observed, &$retained, &$php_errors) {
     global $wpdb;
     $target_path = realpath(WP_PLUGIN_DIR . '/' . $target);
     $plugin_root = realpath(WP_PLUGIN_DIR);
     $loaded = $target_path !== false && $plugin_root !== false
         && strpos(wp_normalize_path($target_path), trailingslashit(wp_normalize_path($plugin_root))) === 0
         && in_array(wp_normalize_path($target_path), array_map('wp_normalize_path', get_included_files()), true);
     $fatal = in_array(error_get_last()['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true);
     $retention_verified = $retain === null ? null : wpbb_lab_plan_proof($retain, false, $retained);
     $theme = null;
     if ($variant !== null) {
         $theme = [
             'stylesheet' => get_stylesheet(), 'template' => get_template(),
             'verified' => did_action('after_setup_theme') > 0
                 && get_stylesheet() === $variant['stylesheet'] && get_template() === $variant['template']
                 && realpath(get_stylesheet_directory()) === $variant['stylesheet_path']
                 && realpath(get_template_directory()) === $variant['template_path'],
         ];
     }
     $request_start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
     $now = microtime(true);
     if ((!is_float($request_start) && !is_int($request_start)) || !is_finite($request_start)
         || $request_start <= 0 || $request_start > $now) $request_start = $now;
     set_transient('wpbb_experiment_' . $id, [
         'mode' => $mode,
         'target_loaded' => $loaded,
         'plan_verified' => $plan === null ? null : $retention_verified !== false
             && wpbb_lab_plan_proof($plan, $mode === 'exclude', $observed),
         'protected_assets' => array_map('array_keys', $observed['protected_assets'] ?? []),
         'theme_variant' => $theme,
         'retention_verified' => $retention_verified,
         'fatal' => $fatal,
         'php_errors' => $php_errors,
         'request_php_ms' => round(($now - $request_start) * 1000, 2),
         'peak_memory_bytes' => memory_get_peak_usage(true),
         'db_queries' => (int) $wpdb->num_queries,
     ], 120);
 }, PHP_INT_MAX);
}
function wpbb_lab_request($mode, $private = false, $plan = null, $theme = null) {
    $id = bin2hex(random_bytes(16));
    $stamp = time() . '.' . $id;
    $headers = [
        'X-WPBB-Probe' => $stamp . '.' . hash_hmac('sha256', $stamp, AUTH_KEY),
        'X-WPBB-Light' => hash_hmac('sha256', 'light:' . $stamp, AUTH_KEY),
        'X-WPBB-Experiment' => $mode,
        'Cache-Control' => 'no-cache',
    ];
    $binding = '';
    if ($private) $headers['X-WPBB-Lab-Metrics'] = hash_hmac('sha256', 'metrics:' . $stamp, AUTH_KEY);
    if ($plan !== null) {
        $headers['X-WPBB-Plan'] = base64_encode(wp_json_encode($plan));
        $binding = ':' . $headers['X-WPBB-Plan'];
    }
    $headers['X-WPBB-Experiment-Sig'] = hash_hmac('sha256', 'experiment:' . $stamp . ':' . $mode . $binding, AUTH_KEY);
    if ($theme !== null) {
        $headers['X-WPBB-Theme'] = $theme;
        $headers['X-WPBB-Theme-Sig'] = hash_hmac('sha256', 'theme:' . $stamp . ':' . $mode . $binding . ':' . $theme, AUTH_KEY);
    }
    return [$id, $headers];
}

/** Read fixed feature markers in rendered HTML without keeping the page body. */
function wpbb_storefront_markers($body) {
    return [
        'events' => (bool) preg_match('~(?:tribe-events-(?:calendar|widget|view)|data-widget_type=["\'](?:tribe|tec)|data-view-rest-url=)~i', $body),
        'forms' => (bool) preg_match('~(?:wpforms-form|elementor-form-fields-wrapper)~i', $body),
        'locator' => (bool) preg_match('~(?:wpsl-wrap|wpsl-search|wpsl-result-list)~i', $body),
        'overlay' => stripos($body, 'launchoverlay') !== false,
    ];
}

function wpbb_lab_sample($url,$mode,$private=false,$empty_cart_url=null,$plan=null,$attribution=false,$theme=null){
 [$id, $headers] = wpbb_lab_request($mode, $private, $plan, $theme);
 if ($attribution) {
     unset($headers['X-WPBB-Light']);
     $stamp = substr($headers['X-WPBB-Probe'], 0, 43);
     $headers['X-WPBB-Attribution'] = hash_hmac('sha256', 'attribution:' . $stamp, AUTH_KEY);
 }
 $start=microtime(true);$r=wp_remote_get(add_query_arg('wpbb_probe',$id,$url),['timeout'=>12,'redirection'=>0,'headers'=>$headers,'limit_response_size'=>2097152]);$ms=round((microtime(true)-$start)*1000,1);$proof=get_transient('wpbb_experiment_'.$id);$profile=$private&&!$attribution?null:get_transient('wpbb_probe_'.$id);delete_transient('wpbb_experiment_'.$id);delete_transient('wpbb_probe_'.$id);
 if(is_wp_error($r))return ['valid'=>false,'error'=>$private?'http_request_failed':$r->get_error_code(),'ms'=>$ms];
 $body=wp_remote_retrieve_body($r);$status=wp_remote_retrieve_response_code($r);$empty_checkout_redirect = $private && $empty_cart_url !== null
     && in_array($status, [302, 303, 307], true)
     && wp_remote_retrieve_header($r, 'location') === $empty_cart_url;
 $valid=($status===200 || $empty_checkout_redirect) && wp_remote_retrieve_header($r,'x-wpbb-experiment')===$id.':'.$mode && is_array($proof) && $proof['mode']===$mode && ($plan === null ? $proof['target_loaded']===($mode==='baseline') : ($proof['plan_verified'] ?? false) === true) && !$proof['fatal'] && stripos($body,'critical error')===false && strlen($body)<2097152;
 if ($theme !== null) {
     $valid = $valid && ($proof['theme_variant']['verified'] ?? false) === true
         && ($proof['theme_variant']['stylesheet'] ?? '') === $theme;
 }
 preg_match_all('~<h[1-3]\b[^>]*>(.*?)</h[1-3]>~is',$body,$matches);$headings=array_map(static function($s){return trim(wp_strip_all_tags($s));},$matches[1]);
 $product_markers = preg_match_all('~\b(?:add_to_cart_button|single_add_to_cart_button)\b~', $body);
 if ($private) {
     $proof = is_array($proof) ? array_intersect_key($proof, array_flip([
         'mode', 'target_loaded', 'plan_verified', 'protected_assets', 'theme_variant', 'retention_verified', 'fatal',
         'php_errors', 'request_php_ms', 'peak_memory_bytes', 'db_queries',
     ])) : null;
     return ($attribution ? ['profile' => $profile] : []) + [
         'valid' => $valid && ($proof['php_errors'] ?? null) === 0 && ($empty_checkout_redirect || strlen($body) > 0),
         'ms' => $ms,
         'status' => $status,
         'proof' => $proof,
         'bytes' => strlen($body),
         'storefront_markers' => wpbb_storefront_markers($body),
         'headings' => hash_hmac('sha256', wp_json_encode($headings, JSON_INVALID_UTF8_SUBSTITUTE), AUTH_KEY),
         'product_markers' => $product_markers + preg_match_all('~\bwp-block-woocommerce-(?:add-to-cart-form|product-button)\b~', $body),
         'cart_markers' => preg_match_all('~\b(?:woocommerce-cart-form|cart-empty|wc-empty-cart-message|wp-block-woocommerce-cart)\b~', $body),
         'empty_checkout_redirect' => $empty_checkout_redirect,
         'checkout_markers' => preg_match_all('~\b(?:woocommerce-checkout|checkout-empty|wp-block-woocommerce-checkout)\b~', $body),
     ];
 }
 return ['valid'=>$valid,'ms'=>$ms,'php_ms'=>$profile['php_ms']??null,'status'=>$status,'proof'=>$proof,'bytes'=>strlen($body),'headings'=>$headings,'product_markers'=>$product_markers,'note'=>'HTML checks are not browser or checkout verification.'];
}
function wpbb_lab_panel_results($result) {
    if (!empty($result['error'])) {
        echo '<p>' . esc_html($result['error']) . '</p>';
        return;
    }
    $rows = [];
    $samples = [];
    foreach ($result['pages'] ?? [] as $page => $row) {
        $rows[] = [
            wpbb_page_name($page), $row['median_ms']['baseline'] ?? null,
            $row['median_ms']['exclude'] ?? null,
            !empty($row['basic_html_checks_pass']) ? ($row['saving_ms'] ?? null) : null,
            $row['status'] ?? 'Unavailable',
        ];
        foreach ($row['samples'] ?? [] as $arm => $items) {
            foreach ($items as $sample) {
                $samples[] = [wpbb_page_name($page), ucfirst($arm), $sample['status'] ?? null,
                    wpbb_metric($sample['ms'] ?? null, ' ms'), !empty($sample['valid']) ? 'Passed' : 'Failed'];
            }
        }
    }
    wpbb_rows(['Page', 'Baseline median (ms)', 'Exclusion median (ms)', 'Reduction (ms)', 'Verification'], $rows);
    wpbb_advanced_rows('Advanced details · historical request samples', ['Page', 'Arm', 'HTTP status', 'Elapsed', 'Signed check'], $samples);
}
