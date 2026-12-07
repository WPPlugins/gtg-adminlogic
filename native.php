<?php
if (!defined('ABSPATH')) exit;
// Native API adapters, informed by perftools/php-profiler (MIT) and XHProf.
function wpbb_native_engine(){
 foreach (['xhprof','tideways_xhprof','uprofiler'] as $engine) {
  if(extension_loaded($engine)&&function_exists($engine.'_enable')&&function_exists($engine.'_disable')) return $engine;
 }
 return null;
}
function wpbb_native_summary($raw){
 if(!is_array($raw))return ['status'=>'invalid native result'];
 $nodes=[];$edges=[];
 foreach($raw as $key=>$v){
  if(!is_string($key)||!is_array($v)||!isset($v['wt']))continue;
  $parts=explode('==>',$key,2);$child=end($parts);$parent=count($parts)===2?$parts[0]:null;
  foreach(array_filter([$child,$parent]) as $n)if(!isset($nodes[$n]))$nodes[$n]=['function'=>$n,'calls'=>0,'inclusive_us'=>0,'child_us'=>0];
  $wt=(float)$v['wt'];$ct=(int)($v['ct']??0);
  $nodes[$child]['inclusive_us']+=$wt;$nodes[$child]['calls']+=$ct;
  if($parent!==null)$nodes[$parent]['child_us']+=$wt;
  $edges[]=['caller'=>$parent,'callee'=>$child,'calls'=>$ct,'wall_ms'=>round($wt/1000,3)];
 }
 foreach($nodes as &$n){$n['self_ms']=round(($n['inclusive_us']-$n['child_us'])/1000,3);$n['inclusive_ms']=round($n['inclusive_us']/1000,3);unset($n['inclusive_us'],$n['child_us']);}unset($n);
 usort($nodes,static fn($a,$b)=>$b['self_ms']<=>$a['self_ms']);usort($edges,static fn($a,$b)=>$b['wall_ms']<=>$a['wall_ms']);
 return ['status'=>'captured','edge_count'=>count($edges),'function_count'=>count($nodes),'root_wall_ms'=>isset($raw['main()']['wt'])?$raw['main()']['wt']/1000:null,'top_self_functions'=>array_slice($nodes,0,100),'top_call_edges'=>array_slice($edges,0,100),'note'=>'Native wall time includes waits and profiling overhead. Recursive symbols may appear separately. Inclusive times overlap.'];
}
