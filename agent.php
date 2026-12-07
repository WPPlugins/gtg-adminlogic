<?php
// Loaded by an explicitly installed MU loader. Only signed, short-lived probes are profiled.
if (!defined('ABSPATH')) exit;
if (!defined('WPBB_AGENT_ENABLED') || WPBB_AGENT_ENABLED !== true) return;
// Keep probe bookkeeping in request-local scope when included by an MU loader.
(static function () {
    $token=$_SERVER['HTTP_X_WPBB_PROBE']??''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    if (!is_string($token)||!preg_match('/^(\d{10})\.([a-f0-9]{32})\.([a-f0-9]{64})$/D',$token,$m)||abs(time()-(int)$m[1])>90||!defined('AUTH_KEY')||!hash_equals(hash_hmac('sha256',$m[1].'.'.$m[2],AUTH_KEY),$m[3])) return;
    foreach(['PREFLIGHT','CALLBACK','UNIVERSAL','ISOLATION'] as $kind)if(!empty($_SERVER['HTTP_X_WPBB_'.$kind]))return;
    if ((isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'GET' || !empty($_SERVER['HTTP_AUTHORIZATION'])
        || ($_GET['wpbb_probe'] ?? '') !== $m[2]) return; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Request eligibility or signed probe input; cryptographic authorization and route checks govern profiling, not a browser form nonce; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $signed_modes = [];
    foreach (['LIGHT' => 'light', 'LAB_METRICS' => 'metrics', 'ATTRIBUTION' => 'attribution',
              'NATIVE' => 'native', 'TICK' => 'tick'] as $header => $purpose) {
        $header = 'HTTP_X_WPBB_' . $header;
        if (!array_key_exists($header, $_SERVER)) continue;
        $signature = $_SERVER[$header]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        if (!is_string($signature) || strlen($signature) !== 64
            || !hash_equals(hash_hmac('sha256', $purpose . ':' . $m[1] . '.' . $m[2], AUTH_KEY), $signature)) return;
        $signed_modes[$purpose] = true;
    }
    $light = isset($signed_modes['light']);
    $private_experiment = isset($signed_modes['metrics']);
    if (!empty($_COOKIE)) {
        // Only the prepared local runtime can opt into signed guest-cart measurements.
        $cookie_name = array_key_first($_COOKIE);
        $guest_cookie = $_COOKIE[$cookie_name] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        if (!$private_experiment || !defined('WPBB_PREPARED_LAB') || WPBB_PREPARED_LAB !== true
            || wp_get_environment_type() !== 'local' || count($_COOKIE) !== 1
            || !is_string($cookie_name) || !preg_match('/^wp_woocommerce_session_[a-f0-9]{32}$/D', $cookie_name)
            || !is_string($guest_cookie)
            || !preg_match('/^t_[a-zA-Z0-9]{16,64}[|][0-9]+[|][0-9]+[|][a-f0-9]{32,128}$/D', $guest_cookie)) return;
    }
    require_once __DIR__.'/lab-rules.php';
    if (defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB === true
        && wpbb_lab_allowed() && !wpbb_lab_claim_probe($m[2], $m[1])) return;
    wpbb_lab_probe($m[2], $m[1], $private_experiment);
    $attribution_requested = $private_experiment && !$light && empty($_COOKIE)
        && defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB === true && wpbb_lab_allowed()
        && isset($signed_modes['attribution']);
    if ($private_experiment && !$attribution_requested) {
        add_action('send_headers', 'nocache_headers', PHP_INT_MAX);
        return;
    }
    $isolation=null;$production_probe=true;
    require_once __DIR__.'/evidence.php';
    require_once __DIR__.'/trace.php';
    require_once __DIR__.'/native.php';
    $native_requested = isset($signed_modes['native']);
    $native_engine=$native_requested?wpbb_native_engine():null;
    $native_result=['status'=>$native_requested?'extension unavailable':'not requested','available_engine'=>wpbb_native_engine()];
    if($native_engine){try{($native_engine.'_enable')(0);$native_result=['status'=>'started','engine'=>$native_engine];}catch(Throwable $e){$native_engine=null;$native_result=['status'=>'start failed'];}}
    if($native_requested)$light=true;
    $tick_requested = isset($signed_modes['tick']);
    $tick_module = $tick_requested && !$native_requested ? wpbb_lab_tick_module() : null;
    if ($tick_module !== null) require_once $tick_module;
    $tick_running = $tick_module !== null && wpbb_tick_start();
    if($tick_requested)$light=true;
    $adaptive_usage = null;
    if (!$light) {
        require __DIR__ . '/callbacks.php';
        require_once __DIR__ . '/adaptive-usage.php';
        add_action('wp', static function () use (&$adaptive_usage) {
            $adaptive_usage = wpbb_adaptive_usage_probe();
        }, PHP_INT_MAX);
    }
    $attribution = null;
    require_once __DIR__ . '/lab-attribution.php';
    if ($attribution_requested) {
        $attribution = wpbb_lab_attribution_start();
    }
    $observe_http = wpbb_http_attribution_start();
    $start=microtime(true);$last=$start;$loads=[];$phases=[];$queries=[];$query_sites=[];
    $owner=static function(){foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,30) as $f){if(preg_match('~/(plugins|themes|mu-plugins)/([^/]+)~',str_replace('\\','/',$f['file']??''),$a)&&$a[2]!=='wpblackbox'&&$a[2]!=='wpblackbox-loader.php')return $a[2];}return 'core / unknown';}; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
    add_action('plugin_loaded',static function($file)use(&$last,&$loads){$now=microtime(true);$loads[plugin_basename($file)]=round(($now-$last)*1000,2);$last=$now;},PHP_INT_MIN);
    foreach(['plugins_loaded','setup_theme','after_setup_theme','init','wp_loaded','template_redirect','wp_head','wp_footer'] as $phase)add_action($phase,static function()use(&$phases,$phase,$start){if (!isset($phases[$phase])) $phases[$phase]=round((microtime(true)-$start)*1000,2);},PHP_INT_MAX);
    if (!$attribution_requested) add_filter('log_query_custom_data',static function($data,$sql,$seconds)use(&$queries,$owner,&$query_sites){$k=$owner();if(!isset($queries[$k]))$queries[$k]=['count'=>0,'ms'=>0];$queries[$k]['count']++;$queries[$k]['ms']+=round($seconds*1000,3);$key=hash('sha256',$sql);if(isset($query_sites[$key])||count($query_sites)<1500){if(!isset($query_sites[$key]))$query_sites[$key]=['fingerprint'=>substr($key,0,16),'owner'=>$k,'count'=>0,'ms'=>0,'trace'=>wpbb_trace_frames()];$query_sites[$key]['count']++;$query_sites[$key]['ms']+=$seconds*1000;}return $data;},10,3);
    add_action('send_headers',static function()use($production_probe){nocache_headers();if($production_probe)header('Cache-Control: private, no-store, no-cache, max-age=0',true);},PHP_INT_MAX);
    add_action('shutdown',static function()use($m,$start,$light,$attribution,$observe_http,$native_engine,$native_result,$tick_running,$tick_requested,&$isolation,&$loads,&$phases,&$queries,&$query_sites,&$adaptive_usage){global $wpdb;$tick_result=$tick_running?wpbb_tick_stop():['status'=>$tick_requested?'blocked or unavailable':'not requested'];if($native_engine){try{$native_result=wpbb_native_summary(($native_engine.'_disable')());$native_result['engine']=$native_engine;}catch(Throwable $e){$native_result=['status'=>'stop failed','engine'=>$native_engine];}}if(isset($isolation['trace']['seen']))unset($isolation['trace']['seen']);$elapsed=(microtime(true)-$start)*1000;$cb=function_exists('wpbb_callback_results')?wpbb_callback_results():null;$measured=array_sum($cb['owner_self_ms']??[]);$groups=[];$captured=count($wpdb->queries??[]);foreach($attribution?[]:($wpdb->queries??[]) as $q){$sql=(string)($q[0]??'');$key=hash('sha256',$sql);if(!isset($groups[$key])&&count($groups)>=2000)continue;if(!isset($groups[$key]))$groups[$key]=['fingerprint'=>substr($key,0,16),'operation'=>strtoupper(strtok(ltrim($sql)," \t\r\n")?:'UNKNOWN'),'count'=>0,'ms'=>0];$groups[$key]['count']++;$groups[$key]['ms']+=($q[1]??0)*1000;}usort($groups,static function($a,$b){return $b['ms']<=>$a['ms'];});$account=['elapsed_ms'=>round($elapsed,2),'measured_callback_self_ms'=>round($measured,2),'outside_measured_callbacks_ms'=>round(max(0,$elapsed-$measured),2),'captured_queries'=>$captured,'top_exact_query_groups'=>array_slice($groups,0,30),'note'=>'SQL and HTTP may overlap callback time; do not add them. Unmeasured time includes bootstrap, templates, core, instrumentation and direct calls. Repeated SQL is not proof of redundancy.'];usort($query_sites,static function($a,$b){return $b['ms']<=>$a['ms'];});$data=['tick_profile'=>$tick_result,'native_profile'=>$native_result,'query_call_sites'=>array_slice($query_sites,0,40),'query_site_limit'=>1500,'included_files_by_component'=>wpbb_file_groups(),'asset_inventory'=>wpbb_asset_evidence(),'included_file_count'=>count(get_included_files()),'probe_mode'=>$light?'light':'instrumented','execution_accounting'=>$account,'isolation'=>$isolation,'callback_profile'=>function_exists('wpbb_callback_results')?wpbb_callback_results():null,'php_ms'=>round((microtime(true)-$start)*1000,2),'peak_memory_bytes'=>memory_get_peak_usage(true),'plugin_load_intervals_ms'=>$loads,'milestones_ms'=>$phases,'query_owners'=>$queries,'query_capture_enabled'=>defined('SAVEQUERIES')&&SAVEQUERIES,'coverage'=>'MU loader onward; load intervals include intervening hooks, not exclusive plugin execution.'];if ($attribution) $data['lab_attribution'] = $attribution($phases, $elapsed);
    $observations = $observe_http();
    $data['adaptive_usage'] = $adaptive_usage;
    $data['http_requests'] = $observations['requests'];
    $data['unfinished_http_count'] = $observations['unfinished'];
    $data['http_observation_skipped'] = $observations['skipped'];

    set_transient('wpbb_probe_'.$m[2],$data,120);},PHP_INT_MAX);
})();
