<?php
// Experimental instrumentation, loaded only inside an authenticated diagnostic probe.
if (!defined('ABSPATH')) exit;
if (!defined('WPBB_AGENT_ENABLED') || WPBB_AGENT_ENABLED !== true) return;
require_once __DIR__ . '/lab-attribution.php';
// The results reader shares these explicitly named counters with the probe callbacks.
global $wpbb_callback_stats, $wpbb_skipped, $wpbb_wrap_counts;
$wpbb_callback_stats=[];$wpbb_callback_stack=[];$wpbb_wrapped=[];$wpbb_skipped=0;$wpbb_wrap_counts=[];
add_action('all',static function($hook) use (&$wpbb_callback_stats,&$wpbb_callback_stack,&$wpbb_wrapped,&$wpbb_skipped,&$wpbb_wrap_counts){
    global $wp_filter;
    if (in_array($hook,['all','shutdown','log_query_custom_data'],true)) return;
    if (!isset($wp_filter[$hook]) || !($wp_filter[$hook] instanceof WP_Hook)) return;
    $bucket=in_array($hook,['wp_head','wp_footer'],true)?$hook:'general';
    $limit=$bucket==='general'?1500:300;
    if(($wpbb_wrap_counts[$bucket]??0)>=$limit)return;
    foreach($wp_filter[$hook]->callbacks as $priority=>$entries) foreach($entries as $id=>$entry){
        $fn=$entry['function'];$key=$hook.'|'.$priority.'|'.$id;
        if(isset($wpbb_wrapped[$key]) && $fn===$wpbb_wrapped[$key]) continue;
        if(($wpbb_wrap_counts[$bucket]??0)>=$limit) return;
        try {
            $ref=wpbb_callback_reflection($fn);
            if(!$ref) {$wpbb_skipped++;continue;}
            $file = wp_normalize_path((string) $ref->getFileName());
            $site = wpbb_lab_attribution_site([['file' => $file]]);
            if ($site['file'] === null) continue;
            $component = $site['component'];
            $owner = explode('/', $component, 2)[1];
            $name=($ref instanceof ReflectionMethod?$ref->getDeclaringClass()->getName().'::':'').$ref->getName();
            if($name==='{closure}')$name.= '@'.basename($file).':'.$ref->getStartLine();
        } catch(Throwable $e){$wpbb_skipped++;continue;}
        $stat=$component.'|'.$key;
        $registered_name=wpbb_lab_callback_name($fn);
        $wrapper=static function(...$args) use ($fn,$stat,$owner,$component,$hook,$name,$registered_name,$priority,&$wpbb_callback_stats,&$wpbb_callback_stack){
            $phase=did_action('wp_footer')?'footer':(did_action('wp_head')?'render':(did_action('template_redirect')?'template':(did_action('init')?'init':'bootstrap')));$start=hrtime(true);$wpbb_callback_stack[]=0;
            try {return $fn(...$args);} finally {
                $elapsed=(hrtime(true)-$start)/1e6;$child=array_pop($wpbb_callback_stack);$parent=count($wpbb_callback_stack)-1;
                if($parent>=0)$wpbb_callback_stack[$parent]+=$elapsed;
                if(!isset($wpbb_callback_stats[$stat]))$wpbb_callback_stats[$stat]=['owner'=>$owner,'component'=>$component,'hook'=>$hook,'callback'=>$name,'registered_name'=>$registered_name,'priority'=>$priority,'calls'=>0,'inclusive_ms'=>0,'self_ms'=>0,'phase_self_ms'=>[]];
                $wpbb_callback_stats[$stat]['phase_self_ms'][$phase]=($wpbb_callback_stats[$stat]['phase_self_ms'][$phase]??0)+max(0,$elapsed-$child);$wpbb_callback_stats[$stat]['calls']++;$wpbb_callback_stats[$stat]['inclusive_ms']+=$elapsed;$wpbb_callback_stats[$stat]['self_ms']+=max(0,$elapsed-$child);
            }
        };
        $wpbb_wrap_counts[$bucket]=($wpbb_wrap_counts[$bucket]??0)+1;$wpbb_wrapped[$key]=$wrapper;$wp_filter[$hook]->callbacks[$priority][$id]['function']=$wrapper;
    }
},PHP_INT_MIN,1);
function wpbb_callback_results(){global $wpbb_callback_stats,$wpbb_skipped,$wpbb_wrap_counts; $rows=array_values($wpbb_callback_stats??[]);$owners=[];$components=[];foreach($rows as &$r){$o=$r['owner'];$owners[$o]=($owners[$o]??0)+$r['self_ms'];$component=$r['component'];$components[$component]=($components[$component]??0)+$r['self_ms'];$r['self_ms']=round($r['self_ms'],2);$r['inclusive_ms']=round($r['inclusive_ms'],2);}unset($r);usort($rows,static function($a,$b){return $b['self_ms']<=>$a['self_ms'];});arsort($owners);$render=$rows;usort($render,static function($a,$b){return ($b['phase_self_ms']['render']??0)<=>($a['phase_self_ms']['render']??0);});return ['coverage'=>'Discovered component hooks, 1500 general wrappers plus 300 reserved for each late presentation hook; self time excludes nested measured callbacks, not unmeasured work. Experimental instrumentation overhead included.','wrapper_counts'=>$wpbb_wrap_counts,'skipped_reference_or_unreflectable_encounters'=>$wpbb_skipped,'owner_self_ms'=>array_map(static function($v){return round($v,2);},$owners),'component_self_ms'=>array_map(static function($v){return round($v,2);},$components),'presentation_callbacks'=>array_values(array_filter($rows,static function($c){return in_array($c['hook'],['wp_head','wp_footer'],true)&&strpos($c['callback'],'{closure}')===false&&preg_match('/^[a-zA-Z0-9_-]+$/D',$c['owner']);})), 'render_callbacks'=>array_slice(array_values(array_filter($render,static function($c){return !empty($c['phase_self_ms']['render']);})),0,100),'top_callbacks'=>array_slice($rows,0,60)];}
