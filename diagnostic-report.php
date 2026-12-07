<?php
if (!defined('ABSPATH')) exit;

function wpbb_report($collected = null, $activity = null){
 require_once __DIR__ . '/diagnostic-privacy.php';
 require_once __DIR__ . '/database-health.php';
 require_once __DIR__ . '/planner.php';
 require_once __DIR__ . '/evidence.php';
 require_once __DIR__ . '/lab-rules.php';
 require_once __DIR__ . '/intelligence.php';
 global $wpdb;
 require_once ABSPATH.'wp-admin/includes/plugin.php';
 if ($activity) $activity('plugins');
 $plugins=[]; foreach(get_plugins() as $file=>$p){ $plugins[]=['name'=>$p['Name'],'version'=>$p['Version'],'active'=>is_plugin_active($file),'file'=>$file]; }
 if ($activity) $activity('database');
 $tables=$wpdb->get_results($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($wpdb->prefix) . '%'), ARRAY_A); $sizes=[]; foreach((array)$tables as $t){if(strpos($t['Name'],$wpdb->prefix)!==0)continue;$sizes[]=['table'=>$t['Name'],'bytes'=>(int)$t['Data_length']+(int)$t['Index_length'],'estimated_rows'=>(int)$t['Rows']];} usort($sizes,function($a,$b){return $b['bytes']<=>$a['bytes'];}); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
 $autoload=$wpdb->get_results($wpdb->prepare("SELECT option_name, LENGTH(option_value) AS bytes FROM %i WHERE autoload IN ('yes','on','auto-on','auto') ORDER BY bytes DESC LIMIT 25", $wpdb->options), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
 $total=$wpdb->get_var($wpdb->prepare("SELECT SUM(LENGTH(option_value)) FROM %i WHERE autoload IN ('yes','on','auto-on','auto')", $wpdb->options)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
 $cron=[]; foreach((array)_get_cron_array() as $ts=>$hooks){foreach($hooks as $hook=>$jobs){if(!isset($cron[$hook]))$cron[$hook]=['count'=>0,'overdue'=>0];$cron[$hook]['count']+=count($jobs);if($ts<time())$cron[$hook]['overdue']+=count($jobs);}}
 $as=$wpdb->prefix.'actionscheduler_actions';
 $actions=null;
 $actions_table=wpbb_database_table_name($as);
 if ($actions_table !== null && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($as))) === $as) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
     $actions=$wpdb->get_results($wpdb->prepare("SELECT status, COUNT(*) AS count FROM %i GROUP BY status", $actions_table), ARRAY_A);
 }
 $logs=wpbb_site_error_logs();
 $theme=wp_get_theme();
 $ownership=wpbb_database_ownership($plugins);
 $report=['generated_utc'=>gmdate('c'),'wordpress'=>get_bloginfo('version'),'php'=>PHP_VERSION,'theme'=>$theme->get('Name'),'theme_version'=>$theme->get('Version'),'memory_limit'=>ini_get('memory_limit'),'wp_memory_limit'=>WP_MEMORY_LIMIT,'peak_memory_bytes'=>memory_get_peak_usage(true),'max_execution_time'=>ini_get('max_execution_time'),'object_cache'=>(bool)wp_using_ext_object_cache(),'debug'=>WP_DEBUG,'plugins'=>$plugins,'database_bytes'=>array_sum(array_column($sizes,'bytes')),'largest_tables'=>array_slice($sizes,0,25),'autoload_bytes'=>(int)$total,'largest_autoload_options'=>$autoload,'cron_hooks'=>$cron,'action_scheduler'=>$actions,'accessible_error_logs'=>$logs,'performance'=>$collected === null ? wpbb_performance() : $collected['performance'], 'extended'=>wpbb_extended($cron,$as), 'investigation'=>wpbb_investigate($plugins,$ownership,$autoload,$cron,$as), 'notes'=>['Public page probes are uninstrumented. Admin timing is partial. No automatic repairs.','Review diagnostic evidence before sharing.','Table sizes and row counts are estimates.']]; $report['database_ownership']=$ownership;$report['database_health']=wpbb_database_health($report['database_ownership']);$report['environment_fingerprint']=wpbb_lab_fingerprint();$report['evidence']=wpbb_evidence($plugins,$autoload,$cron);$report['deep_profile']=$collected === null ? wpbb_deep_scan() : $collected['deep_profile'];$report['change_history']=get_option('wpbb_changes',[]);$report['recommendations']=wpbb_recommendations($report);$report['dependencies']=wpbb_dependencies($plugins);$report['corrective_plan']=wpbb_plan($report);
 if ($activity) $activity('done');
 return $report;
}
function wpbb_report_download_filename($generated, $detailed, $now) {
    $date = false;
    if (is_string($generated) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $generated)) {
        $date = date_create_immutable($generated);
        $errors = date_get_last_errors();
        if ($errors && ($errors['warning_count'] || $errors['error_count'])) $date = false;
    }
    $timestamp = ($date ? '' : 'exported-') . wp_date('Y-m-d_g-i-s-A-T', $date ? $date->getTimestamp() : $now);
    $timestamp = preg_replace('/[^a-zA-Z0-9_+.-]/', '-', $timestamp);
    $prefix = $detailed ? 'gtg-adminlogic-detailed-report-' : 'gtg-adminlogic-report-';
    return $prefix . $timestamp . '.json';
}

/** A stopped scan can yield diagnostic evidence without publishing an assessment. */
function wpbb_stopped_scan_export($job) {
    $id = wpbb_investigation_id($job['id'] ?? null);
    $state = wpbb_job_progress($job)['state'];
    if (!$id || ($job['type'] ?? '') !== 'scan' || !in_array($state, ['interrupted', 'expired', 'cancelled', 'save_failed'], true)) return null;

    $report = is_array($job['pending_report'] ?? null) ? $job['pending_report'] : [
        'generated_utc' => gmdate('c', (int) ($job['finished'] ?? $job['expires'] ?? time())),
        'performance' => wpbb_performance($job['ordinary'] ?? []),
        'content_profile' => $job['content_profile'] ?? [],
    ];
    $export = is_array($job['stopped_report'] ?? null) ? $job['stopped_report'] : wpbb_diagnostic_export($report, [], true);
    $export['scope'] = 'stopped_scan_diagnostic_details';
    $export['scan_activity'] = wpbb_export_scan_activity($job['activity_rows'] ?? []);
    $export['scan_started_utc'] = gmdate('c', (int) ($job['created'] ?? time()));
    $export['scan_outcome'] = $state;
    $export['scan_id'] = $id;
    $export['checks_processed'] = (int) ($job['position'] ?? 0);
    $export['checks_total'] = count($job['tasks'] ?? []);
    $export['scan_plan'] = wpbb_scan_plan_summary($job);
    $export['reason'] = ($job['interruption'] ?? '') === 'context_changed'
        ? 'site_context_changed' : ($state === 'expired' ? 'deadline_reached' : ($state === 'save_failed' ? 'save_failed' : ($state === 'cancelled' ? 'cancelled' : 'scan_interrupted')));
    $areas = ['website address or environment', 'WordPress, PHP or plugin version', 'active theme',
        'active plugins or versions', 'cache or runtime configuration', 'content or storefront settings',
        'correction integration files', 'sampled pages or their URLs'];
    $export['changed_areas'] = array_values(array_intersect($areas, (array) ($job['changed_areas'] ?? [])));
    $export['configuration_changes'] = $job['change_evidence'] ?? (function_exists('wpbb_scan_change_evidence') ? wpbb_scan_change_evidence($job) : ['coverage' => 'unavailable']);
    $export['configuration_changes']['outcome'] = $state;
    $export['configuration_changes']['changed_areas'] = $export['changed_areas'];
    $export['verified_corrections'] = false;
    return $export;
}

function wpbb_stopped_filename($export) {
    return str_replace('gtg-adminlogic-report-', 'gtg-adminlogic-stopped-scan-',
        wpbb_report_download_filename($export['scan_started_utc'] ?? null, false, time()));
}

add_action('admin_post_wpbb_export_stopped_scan', static function () {
    if (!current_user_can('manage_options') || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'GET'
        || !is_string($_GET['job_id'] ?? null) || !is_string($_GET['_wpnonce'] ?? null)) {
        wp_die('Forbidden', '', ['response' => 403]);
    }
    $id = wpbb_investigation_id(sanitize_text_field(wp_unslash($_GET['job_id'])));
    if (!$id || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'wpbb_export_stopped_' . $id)) {
        wp_die('Forbidden', '', ['response' => 403]);
    }
    $job = maybe_unserialize(wpbb_job_raw());
    $job = is_array($job) ? $job : [];
    $export = ($job['id'] ?? '') === $id ? wpbb_stopped_scan_export($job) : ($job['stopped_scans'][$id] ?? null);
    if (!$export) wp_die('This stopped scan is no longer available.', '', ['response' => 409]);
    $filename = wpbb_stopped_filename($export);
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo wp_json_encode($export, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
});

add_action('admin_post_wpbb_export', static function () {
    if (!current_user_can('manage_options') || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'GET'
        || !is_string($_GET['_wpnonce'] ?? null)) wp_die('Forbidden', '', ['response' => 403]);
    $format = $_GET['format'] ?? 'summary'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $format = is_string($format) ? wp_unslash($format) : null;
    if (!in_array($format, ['summary', 'details'], true)) wp_die('Choose a report format.', '', ['response' => 400]);
    $detailed = $format === 'details';
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), $detailed ? 'wpbb_export_details' : 'wpbb_export')) {
        wp_die('Forbidden', '', ['response' => 403]);
    }
    $job = maybe_unserialize(wpbb_job_raw());
    $job = is_array($job) ? $job : [];
    if (($job['type'] ?? '') === 'scan' && in_array(wpbb_job_progress($job)['state'], ['running','save_failed'], true)) wp_die('Wait until the current assessment is saved.', '', ['response' => 409]);
    $historical = isset($_GET['saved']) && $_GET['saved'] === '1';
    if (!$historical && wpbb_scan_needs_restart($job)) {
        $export = wpbb_stopped_scan_export($job);
        if (!$export) wp_die('The current scan stopped without exportable evidence.', '', ['response' => 409]);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . wpbb_stopped_filename($export) . '"');
        echo wp_json_encode($export, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if (!$historical && ($job['type'] ?? '') === 'scan' && wpbb_job_progress($job)['state'] !== 'complete')
        wp_die('The current analysis is not complete. Choose the last saved assessment explicitly to export older results.', '', ['response' => 409]);
    $history = maybe_unserialize(wpbb_admin_option_raw('wpbb_history'));
    $report = wpbb_redact_diagnostic_logs($history[0] ?? null);
    if (!$report) wp_die('Run a scan first.');
    if (!$historical && ((($job['type'] ?? '') === 'scan' && ($report['dashboard_job'] ?? '') !== ($job['id'] ?? ''))
        || (($job['type'] ?? '') === 'optimize' && !empty($job['source_scan_id']) && ($report['dashboard_job'] ?? '') !== $job['source_scan_id'])))
        wp_die('The current assessment was not saved. No older report was substituted.', '', ['response' => 409]);
    // Unbound live intelligence must not be attached to an unrelated saved scan.
    $intelligence = [];
    foreach ($historical ? [] : wpbb_native_verification_batches(wpbb_investigation_batches($job)) as $batch) {
        if (($batch['source_scan_id'] ?? '') !== ($report['dashboard_job'] ?? null)) continue;
        foreach ($batch['results'] as $trial) {
            if (isset($trial['native_entry']) && in_array($trial['status'], ['recommended', 'rejected'], true)) {
                $intelligence['candidates'][] = $trial;
            }
        }
    }
    $export = wpbb_diagnostic_export($report, $intelligence, $detailed);
    $export['assessment_status'] = $historical ? 'last_saved_assessment' : 'saved_assessment';
    if ($historical) {
        $export['correction_evidence_status'] = 'not_included_in_historical_export';
        $export['corrective_results'] = null;
    }
    $export['scan_id'] = wpbb_investigation_id($report['dashboard_job'] ?? null);
    $export['exported_utc'] = gmdate('c');
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    $filename = wpbb_report_download_filename($report['generated_utc'] ?? null, $detailed, time());
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo wp_json_encode($export, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
});

function wpbb_investigate($plugins,$ownership,$autoload,$cron,$as){
 global $wpdb;
 $active=array_column(array_filter($plugins,function($p){return $p['active'];}),'file');
 $installed=array_column($plugins,'file');
 $families=['Backup'=>['all-in-one-wp-migration','updraftplus'],'Payments'=>['woocommerce-payments','woo-stripe-payment'],'Mailchimp'=>['mailchimp-for-woocommerce','mailchimp-for-wp'],'Performance'=>['flying-scripts','jetpack-boost','host-webfonts-local','wp-super-cache'],'Custom code'=>['insert-headers-and-footers','custom-css-js','theme-editor'],'Redirects'=>['redirection','seo-by-rank-math']];
 $overlap=[];foreach($families as $label=>$slugs){$hits=array_values(array_intersect($slugs,array_map('dirname',$active)));if(count($hits)>1)$overlap[]=['category'=>$label,'plugins'=>$hits,'note'=>'Related functions, not proof of redundancy'];}
 $rules=['wordfence'=>['wf','wordfence_'],'wordpress-seo'=>['wpseo_','wpseo-'],'wp-rocket'=>['wpr_','rocket_'],'sg-cachepress'=>['siteground_optimizer_'],'sg-security'=>['siteground_security_'],'shopengine'=>['shopengine_'],'elementskit-lite'=>['elementskit-lite_'],'getgenie'=>['getgenie_']];
 $suspects=[];
 foreach ($ownership['residual_tables'] ?? [] as $slug => $tables) {
     $suspects[$slug]['tables'] = $tables;
 }
 $installed_slugs = array_map('dirname', $installed);
 $scheduled_hooks = array_keys($cron);
 foreach ($rules as $slug => $prefixes) {
     if (in_array($slug, $installed_slugs, true)) continue;
     foreach ($prefixes as $prefix) {
         foreach ($autoload as $option) {
             if (strpos($option['option_name'], $prefix) === 0) $suspects[$slug]['options'][] = $option;
         }
         foreach ($scheduled_hooks as $hook) {
             if (strpos($hook, $prefix) === 0) $suspects[$slug]['hooks'][] = $hook;
         }
     }
 }
 $failed=[];
 $actions_table=wpbb_database_table_name($as);
 if ($actions_table !== null && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($as))) === $as) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
     $failed=$wpdb->get_results($wpdb->prepare(
         "SELECT hook, COUNT(*) AS count, MAX(scheduled_date_gmt) AS latest_scheduled_utc
          FROM %i WHERE status=%s GROUP BY hook ORDER BY count DESC LIMIT 30", $actions_table, 'failed'
     ), ARRAY_A);
 }
 $redirect_activity = wpbb_redirect_activity($active);
 return ['possible_overlap'=>$overlap,'redirect_activity'=>$redirect_activity,'suspected_orphaned_data'=>$suspects,'failed_actions_by_hook'=>$failed,'cache'=>['external_object_cache'=>(bool)wp_using_ext_object_cache(),'object_cache_dropin'=>is_file(WP_CONTENT_DIR.'/object-cache.php'),'advanced_cache_dropin'=>is_file(WP_CONTENT_DIR.'/advanced-cache.php'),'wp_cache_enabled'=>defined('WP_CACHE')&&WP_CACHE]];
}

function wpbb_extended($cron,$as){global $wpdb;$callbacks=[];foreach($cron as $hook=>$v)$callbacks[$hook]=has_action($hook)!==false;
 $logs=$wpdb->prefix.'actionscheduler_logs';
 $failed=null;
 $actions_table=wpbb_database_table_name($as);
 $logs_table=wpbb_database_table_name($logs);
 if ($actions_table !== null && $logs_table !== null
     && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($as)))===$as // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
     && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($logs)))===$logs) {
  $failed=$wpdb->get_row($wpdb->prepare(
    "SELECT COUNT(*) AS sampled_records, MAX(latest_logs.log_date_gmt) AS latest_log_utc
    FROM (SELECT l.log_date_gmt FROM
    (SELECT action_id FROM %i WHERE status=%s ORDER BY scheduled_date_gmt DESC LIMIT 30) a
    JOIN %i l ON l.action_id=a.action_id ORDER BY l.log_date_gmt DESC LIMIT 100) latest_logs", $actions_table, 'failed', $logs_table
  ), ARRAY_A);
 }
 $gateways=[];if(function_exists('WC') && WC() && method_exists(WC(),'payment_gateways')){foreach(WC()->payment_gateways()->payment_gateways() as $id=>$gateway)$gateways[]=['id'=>$id,'enabled'=>isset($gateway->enabled)&&$gateway->enabled==='yes'];}
 return ['cron_callbacks_in_admin_context'=>$callbacks,'cron_callback_context'=>wp_doing_cron()||doing_action('wpbb_continue_diagnostic')?'wordpress_cron':'administrator_request','failed_action_log_summary'=>$failed,'payment_gateways'=>$gateways,'admin_profile'=>wpbb_admin_profile(),'note'=>'Callback visibility depends on the request context. Failed action log results are aggregated.'];}
function wpbb_summary($r){echo '<h2>Investigation findings</h2><ul>';foreach($r['performance'] as $label=>$v){echo '<li>'.esc_html($label.': '.($v['http_status']??$v['error']??'unknown').' — '.$v['elapsed_ms'].' ms').'</li>';}foreach($r['investigation']['possible_overlap'] as $v)echo '<li>'.esc_html('Review '.$v['category'].': '.implode(', ',$v['plugins'])).'</li>';foreach($r['investigation']['suspected_orphaned_data'] as $slug=>$v)echo '<li>'.esc_html('Possible leftover data: '.$slug).'</li>';echo '</ul><p>Findings are investigative leads, not deletion recommendations.</p>';}
function wpbb_admin_scan_requested() {
    return (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') === 'POST' && isset($_POST['wpbb_scan']) // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Early timing eligibility only; administrator nonce checked before diagnostic collection; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
        && ($_GET['page'] ?? '') === 'wpblackbox'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Early timing eligibility only; administrator nonce checked before diagnostic collection; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
}

// Initialize early timing checkpoints only on the diagnostic form's own screen.
if (is_admin() && wpbb_admin_scan_requested()) {
    $GLOBALS['wpbb_admin_start']=microtime(true);
    $GLOBALS['wpbb_bootstrap'] = [];
    foreach (['plugins_loaded', 'setup_theme', 'after_setup_theme', 'init', 'wp_loaded', 'admin_init'] as $wpbb_phase) {
        add_action($wpbb_phase, static function () use ($wpbb_phase) {
            $now = microtime(true);
            $start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
            if ((!is_int($start) && !is_float($start)) || !is_finite($start) || $start <= 0 || $start > $now) {
                $start = $GLOBALS['wpbb_admin_start'];
            }
            $GLOBALS['wpbb_bootstrap'][$wpbb_phase] = round(($now - $start) * 1000, 1);
        }, PHP_INT_MAX);
    }
    unset($wpbb_phase);
    add_action('admin_init', static function () {
        if (!wpbb_admin_scan_requested() || !wpbb_dashboard_post_allowed('wpbb_scan')) return;
        global $wpdb;
        $GLOBALS['wpbb_admin_query_enabled'] = defined('SAVEQUERIES') && SAVEQUERIES;
        add_filter('log_query_custom_data', static function ($data, $sql, $time) {
            $owner = wpbb_owner(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 35)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
            if (!isset($GLOBALS['wpbb_query_owners'][$owner])) $GLOBALS['wpbb_query_owners'][$owner] = ['count' => 0, 'ms' => 0];
            $GLOBALS['wpbb_query_owners'][$owner]['count']++;
            $GLOBALS['wpbb_query_owners'][$owner]['ms'] += round($time * 1000, 3);
            return $data;
        }, 10, 3);
        require_once __DIR__ . '/lab-attribution.php';
        $GLOBALS['wpbb_admin_http_collector'] = wpbb_http_attribution_start();
    });
}
function wpbb_admin_profile(){global $wpdb;$collector=$GLOBALS['wpbb_admin_http_collector']??null;$http=$collector?$collector():[];$groups=[];$count=0;$ms=0;if(!empty($GLOBALS['wpbb_admin_query_enabled']))foreach((array)$wpdb->queries as $q){$count++;$ms+=(float)$q[1]*1000;$caller=(string)($q[2]??'');$key=substr(preg_replace('/[^a-zA-Z0-9_\\\\:>, .-]/','',$caller),-180);if(!isset($groups[$key]))$groups[$key]=['count'=>0,'ms'=>0];$groups[$key]['count']++;$groups[$key]['ms']+=round((float)$q[1]*1000,2);}uasort($groups,function($a,$b){return $b['ms']<=>$a['ms'];});return ['elapsed_since_plugin_load_ms'=>isset($GLOBALS['wpbb_admin_start'])?round((microtime(true)-$GLOBALS['wpbb_admin_start'])*1000,1):null,'bootstrap_milestones_ms'=>$GLOBALS['wpbb_bootstrap']??[],'query_count'=>$count,'query_ms'=>round($ms,2),'query_callers'=>array_slice($groups,0,20,true),'query_capture_enabled'=>!empty($GLOBALS['wpbb_admin_query_enabled']),'query_owners'=>$GLOBALS['wpbb_query_owners']??[],'http_requests'=>$http['requests']??[],'http_unfinished_count'=>$http['unfinished']??0,'http_observation_skipped'=>$http['skipped']??0,'coverage'=>'Admin scan only, after authorization; includes diagnostic overhead and excludes earlier bootstrap.'];}

function wpbb_dependencies($plugins){$out=[];foreach($plugins as $p){$path=WP_PLUGIN_DIR.'/'.$p['file'];$headers=get_file_data($path,['requires'=>'Requires Plugins']);$out[]=['plugin'=>$p['file'],'active'=>$p['active'],'declared_dependencies'=>array_values(array_filter(array_map('trim',explode(',',$headers['requires'])))),'usage_evidence'=>'Activation and declared dependencies only; no proof of unused status.'];}return $out;}
function wpbb_recommendations($r){$out=[];foreach($r['performance'] as $label=>$v){if($v['success_count']<3)$out[]=['priority'=>'High','title'=>'Investigate unsuccessful requests: '.$label,'evidence'=>$v['success_count'].' of 3 requests returned HTTP 200.'];if(($v['max_ms']??0)>2000)$out[]=['priority'=>'High','title'=>'Investigate slow '.$label,'evidence'=>'Maximum '.$v['max_ms'].' ms; median '.$v['median_ms'].' ms. Cache and PHP attribution not established.'];}if(!$r['object_cache'])$out[]=['priority'=>'Medium','title'=>'Evaluate persistent object caching','evidence'=>'WordPress reports no external object cache. Check hosting support before changing.'];foreach($r['investigation']['suspected_orphaned_data'] as $slug=>$v)$out[]=['priority'=>'Review','title'=>'Possible leftover data: '.$slug,'evidence'=>'Plugin absent from ordinary inventory; verify ownership and runtime callbacks before cleanup.'];return $out;}
