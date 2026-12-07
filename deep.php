<?php
if(!defined('ABSPATH'))exit;
function wpbb_agent_path(){return WPMU_PLUGIN_DIR.'/wpblackbox-loader.php';}
function wpbb_agent_ready(){return is_file(wpbb_agent_path())&&get_option('wpbb_agent_enabled',false);}
function wpbb_deep_probe($url, $mode) {
    $id = bin2hex(random_bytes(16));
    $stamp = time() . '.' . $id;
    $headers = ['X-WPBB-Probe' => $stamp . '.' . hash_hmac('sha256', $stamp, AUTH_KEY), 'Cache-Control' => 'no-cache'];
    if ($mode !== 'instrumented') {
        $headers['X-WPBB-' . ucfirst($mode)] = hash_hmac('sha256', $mode . ':' . $stamp, AUTH_KEY);
    }
    $start = microtime(true);
    $response = wp_safe_remote_get(add_query_arg('wpbb_probe', $id, $url), [
        'timeout' => 8, 'redirection' => 0, 'limit_response_size' => 1048576, 'headers' => $headers,
    ]);
    $elapsed = round((microtime(true) - $start) * 1000, 1);
    $profile = get_transient('wpbb_probe_' . $id);
    delete_transient('wpbb_probe_' . $id);
    return [
        'elapsed_ms' => $elapsed, 'http_status' => is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response),
        'cache_status' => is_wp_error($response) ? null : wpbb_diagnostic_cache_status(wp_remote_retrieve_header($response, 'cf-cache-status')),
        'profile' => $profile ?: null,
        'note' => $profile ? 'The profiling agent ran. Upstream cache bypass has not been independently verified.' : 'No profile was returned. Check loopback access, cache configuration and the profiling agent.',
    ];
}

function wpbb_deep_result($light, $instrumented) {
    $instrumented['light_probe'] = $light;
    $a = $instrumented['profile'] ?? null;
    $b = $light['profile'] ?? null;
    $instrumented['instrumentation_comparison_ms'] = $a && $b && $instrumented['http_status'] === 200 && $light['http_status'] === 200
        ? round($a['php_ms'] - $b['php_ms'], 2) : null;
    return $instrumented;
}

function wpbb_deep_scan() {
    if (!wpbb_agent_ready() || !defined('AUTH_KEY')) return ['status' => 'Agent not enabled'];
    $out = [];
    foreach (wpbb_scan_routes() as $label => $url) {
        $light = wpbb_deep_probe($url, 'light');
        $out[$label] = wpbb_deep_result($light, wpbb_deep_probe($url, 'instrumented'));
        $out[$label]['native_probe'] = !empty($light['profile']['native_profile']['available_engine'])
            ? wpbb_deep_probe($url, 'native') : ['status' => 'No supported native profiler detected'];
        $out[$label]['tick_probe'] = wpbb_lab_tick_module() !== null
            ? wpbb_deep_probe($url, 'tick') : ['status' => 'Prepared lab profiler and explicit tick opt-in required'];
    }
    return $out;
}
function wpbb_record($type,$subject){$h=get_option('wpbb_changes',[]);array_unshift($h,['utc'=>gmdate('c'),'event'=>$type,'subject'=>$subject,'user_id'=>get_current_user_id()]);update_option('wpbb_changes',array_slice($h,0,100),false);}
add_action('activated_plugin',function($p){wpbb_record('Plugin activated',$p);});add_action('deactivated_plugin',function($p){wpbb_record('Plugin deactivated',$p);});add_action('switch_theme',function($name){wpbb_record('Theme switched',$name);});add_action('upgrader_process_complete',function($up,$opts){if(($opts['action']??'')==='update')wpbb_record('Update completed',implode(', ',(array)($opts['plugins']??$opts['themes']??$opts['type']??'unknown')));},10,2);
function wpbb_table($data){if(!is_array($data)){echo esc_html(is_bool($data)?($data?'Yes':'No'):($data??'Unavailable'));return;}if(!$data){echo '<em>No entries</em>';return;}echo '<table class="widefat striped" style="margin:8px 0;table-layout:fixed;overflow-wrap:anywhere"><tbody>';foreach($data as $k=>$v){echo '<tr><th style="width:28%;vertical-align:top">'.esc_html(is_numeric($k)?(int)$k+1:ucfirst(str_replace('_',' ',$k))).'</th><td>';if(is_array($v)){echo '<details><summary>'.esc_html(count($v).' entries — expand').'</summary>';wpbb_table($v);echo '</details>';}else if(is_string($v)&&in_array($k,['utc','generated_utc','log_date_gmt','latest_scheduled_gmt'],true)){ $stamp=strtotime($v.' UTC');echo $stamp?wp_kses(wpbb_local_time(gmdate('c',$stamp)), ['time' => ['class' => true, 'datetime' => true]]):esc_html($v); }else wpbb_table($v);echo '</td></tr>';}echo '</tbody></table>';}
function wpbb_readable($r){$sections=['extended'=>'Database, HTTP and background processes','deep_profile'=>'Frontend deep investigation','investigation'=>'Plugin and cache investigation','plugins'=>'Plugin inventory','dependencies'=>'Declared dependencies','largest_tables'=>'Database tables','largest_autoload_options'=>'Autoloaded options','accessible_error_logs'=>'PHP errors','cron_hooks'=>'Scheduled tasks','action_scheduler'=>'Action Scheduler','change_history'=>'Recorded changes'];foreach($sections as $key=>$label){echo '<details style="background:white;padding:14px;margin:10px 0"><summary style="font-weight:600;font-size:15px">'.esc_html($label).'</summary>';wpbb_table($r[$key]??[]);echo '</details>';}}
