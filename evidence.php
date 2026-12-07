<?php
if(!defined('ABSPATH'))exit;
// Original GTG read-only collectors. No option values or source excerpts exported.
function wpbb_evidence($plugins,$options,$cron){global $wpdb;
 $start=microtime(true);$names=array_values(array_unique(array_merge(array_column($options,'option_name'),array_keys($cron))));$names=array_slice($names,0,100);$matches=[];$files=0;$bytes=0;$limited=false;$coverage=[];$seen=[];
 foreach($plugins as $p){$dir=dirname(WP_PLUGIN_DIR.'/'.$p['file']);if($dir===WP_PLUGIN_DIR||isset($seen[$dir]))continue;$seen[$dir]=true;$local=0;if(microtime(true)-$start>4||$files>=6000||$bytes>=48000000){$limited=true;break;}try{$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS));foreach($it as $f){if(microtime(true)-$start>4||$files>=6000||$bytes>=48000000){$limited=true;break 2;}if($local>=120){$limited=true;break;}if(!$f->isFile()||$f->isLink()||$f->getExtension()!=='php'||$f->getSize()>262144)continue;$files++;$local++;$coverage[$p['file']]=$local;$bytes+=$f->getSize();$s=@file_get_contents($f->getPathname());if(!is_string($s))continue;foreach($names as $n){if(strlen($n)<5||(strpos($s,"'".$n."'")===false&&strpos($s,'"'.$n.'"')===false))continue;if(count($matches[$n]??[])<8)$matches[$n][$p['file']]=true;}}}catch(Throwable $e){$limited=true;}}
 foreach($matches as &$v)$v=array_keys($v);unset($v);
 $autoload=$wpdb->get_results($wpdb->prepare("SELECT autoload, COUNT(*) AS records, SUM(LENGTH(option_value)) AS bytes FROM %i GROUP BY autoload", $wpdb->options), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
 return ['source_literal_matches'=>$matches,'source_scan'=>['files'=>$files,'per_plugin_files'=>$coverage,'bytes'=>$bytes,'limited'=>$limited,'note'=>'Exact quoted strings only; incomplete coverage, not proof of ownership or absence.'],'autoload_distribution'=>$autoload,'mu_plugins'=>array_keys(get_mu_plugins()),'dropins'=>array_keys(get_dropins()),'environment'=>wp_get_environment_type(),'php_extensions'=>get_loaded_extensions(),'opcache_enabled'=>ini_get('opcache.enable'),'diagnostic_only'=>true];}
/** Match registered URLs against WordPress's configured local asset directories. */
function wpbb_asset_component($source, $registry, $roots) {
    if (!is_string($source) || $source === '') return null;
    if ($source[0] === '/' && substr($source, 0, 2) !== '//') {
        $source = $registry->base_url . $source;
    }
    $url = wp_parse_url($source);
    $path = $url['path'] ?? '';
    if (empty($url['host']) || isset($url['user']) || isset($url['pass'])
        || preg_match('~(?:^|/)\.\.?/|%2[ef]|%5c|\\\\~i', $path)) return null;

    $owner = null;
    foreach ($roots as [$kind, $root]) {
        if (empty($root['host']) || empty($root['scheme']) || empty($root['path'])) continue;
        $scheme = $url['scheme'] ?? $root['scheme'];
        if (!in_array($scheme, ['http', 'https'], true) || $scheme !== $root['scheme']
            || strcasecmp($url['host'], $root['host']) !== 0) continue;
        $default_port = $scheme === 'https' ? 443 : 80;
        $base = rtrim($root['path'], '/') . '/';
        if (($url['port'] ?? $default_port) !== ($root['port'] ?? $default_port)
            || strpos($path, $base) !== 0
            || !preg_match('~^([a-zA-Z0-9_-]+)/.+$~D', substr($path, strlen($base)), $match)) continue;
        $component = $kind . '/' . $match[1];
        if ($owner !== null && $owner !== $component) return null;
        $owner = $component;
    }
    return $owner;
}

function wpbb_asset_evidence() {
    $out = [];
    $roots = [
        ['plugin', wp_parse_url(plugins_url())],
        ['theme', wp_parse_url(get_theme_root_uri(get_stylesheet()))],
        ['theme', wp_parse_url(get_theme_root_uri(get_template()))],
    ];
    foreach (['scripts' => wp_scripts(), 'styles' => wp_styles()] as $type => $registry) {
        $printed = array_fill_keys($registry->done, true);
        $required = wpbb_lab_asset_dependencies($registry, $registry->done);
        $rows = [];
        foreach (array_unique(array_merge($registry->queue, $registry->done)) as $handle) {
            if (count($rows) >= 250) break;
            $asset = $registry->registered[$handle] ?? null;
            if (!$asset) continue;
            $strategy = $registry->get_data($handle, 'strategy');
            $component = wpbb_asset_component($asset->src, $registry, $roots);
            $rows[] = [
                'handle' => $handle,
                'path' => wp_parse_url((string) $asset->src, PHP_URL_PATH),
                'owner' => $component === null ? null : explode('/', $component, 2)[1],
                'component' => $component,
                'dependencies' => $asset->deps,
                'missing_dependencies' => array_values(array_diff($asset->deps, array_keys($registry->registered))),
                'printed' => isset($printed[$handle]),
                'required_by_printed_asset' => isset($required[$handle]),
                'has_inline' => wpbb_lab_asset_has_inline($registry, $handle),
                'has_module_dependencies' => (bool) $registry->get_data($handle, 'module_dependencies'),
                'footer_group' => $type === 'scripts' && !empty($registry->groups[$handle]),
                'requested_strategy' => in_array($strategy, ['async', 'defer'], true) ? $strategy : null,
            ];
        }
        $out[$type] = $rows;
    }
    return $out;
}

/** Compare enabled rules without reading their source URLs or destinations. */
function wpbb_redirect_activity($active) {
    global $wpdb;
    $known = [
        'redirection' => ['redirection_items', 'enabled', 'Plugin active'],
        'seo-by-rank-math' => ['rank_math_redirections', 'active', 'Module state unavailable'],
    ];
    $out = [];
    foreach ($known as $slug => [$suffix, $status, $module]) {
        if (!in_array($slug, array_map('dirname', $active), true)) continue;
        $name = $wpdb->prefix . $suffix;
        if ($slug === 'seo-by-rank-math' && is_callable(['RankMath\Helper', 'is_module_active'])) {
            $module = \RankMath\Helper::is_module_active('redirections') ? 'Module enabled' : 'Module disabled';
        }
        $count = null;
        if ($wpdb->has_cap('identifier_placeholders')
            && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name))) === $name) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
            $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE status = %s', $name, $status));
        }
        $out[$slug] = ['module' => $module, 'active_rules' => $count === null ? 'Unavailable' : (int) $count];
    }
    return $out;
}
