<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/adaptive-request.php';

/** Metadata-only observation for instrumented, signed requests. */
function wpbb_adaptive_usage_probe() {
    $request = wpbb_adaptive_resolved_request();
    $post = get_queried_object();
    $content = $post instanceof WP_Post ? $post->post_content : '';
    $limited = strlen($content) > 262144;
    $content = substr($content, 0, 262144);
    $shortcodes = [];
    foreach (array_slice($GLOBALS['shortcode_tags'] ?? [], 0, 250, true) as $tag => $callback) {
        if (strpos($content, '[' . $tag) === false || !has_shortcode($content, $tag)) continue;
        $component = wpbb_adaptive_callable_component($callback);
        if ($component !== null) $shortcodes[$component] = ($shortcodes[$component] ?? 0) + 1;
    }
    preg_match_all('~<!--\s+wp:([a-z0-9_-]+/[a-z0-9_-]+)(?=[\s/])~i', $content, $blocks);
    $block_counts = [];
    foreach (array_slice($blocks[1], 0, 250) as $name) {
        $block = WP_Block_Type_Registry::get_instance()->get_registered($name);
        $owner = wpbb_adaptive_callable_component($block->render_callback ?? null);
        if ($owner !== null) $block_counts[$owner] = ($block_counts[$owner] ?? 0) + 1;
    }
    return ['schema' => 1, 'request' => $request,
        'content_signals' => ['shortcode' => $shortcodes, 'dynamic_block' => $block_counts],
        'limited' => $limited || count($blocks[1]) > 250 || count($GLOBALS['shortcode_tags'] ?? []) > 250];
}

function wpbb_adaptive_callable_component($callable) {
    try {
        if ($callable instanceof Closure || (is_string($callable) && strpos($callable, '::') === false)) {
            $reflect = new ReflectionFunction($callable);
        } elseif ((is_array($callable) && array_keys($callable) === [0, 1]) || is_string($callable)) {
            $parts = is_string($callable) ? explode('::', $callable, 2) : $callable;
            $reflect = new ReflectionMethod($parts[0], $parts[1]);
        } elseif (is_object($callable)) {
            $reflect = new ReflectionMethod($callable, '__invoke');
        } else {
            return null;
        }
        $path = wp_normalize_path($reflect->getFileName() ?: '');
        $root = trailingslashit(wp_normalize_path(WP_PLUGIN_DIR));
        if (strpos($path, $root) !== 0) return null;
        return 'plugin/' . wpbb_adaptive_plugin_slug(substr($path, strlen($root)));
    } catch (Throwable $error) {
        return null;
    }
}

function wpbb_adaptive_plugin_slug($file) {
    return preg_replace('/\.php$/iD', '', explode('/', strtolower($file), 2)[0]);
}

/** Project signed and ordinary observations into a bounded component matrix for local administrators. */
function wpbb_adaptive_usage_matrix($report) {
    $matrix = [];
    $stamp = strtotime($report['generated_utc'] ?? '');
    $fresh = $stamp && $stamp <= time() + 60 && $stamp >= time() - 86400;
    foreach (array_slice($report['plugins'] ?? [], 0, 250) as $plugin) {
        $slug = wpbb_adaptive_plugin_slug($plugin['file']);
        foreach (array_slice($report['deep_profile'] ?? [], 0, 16, true) as $page => $sample) {
            if (($sample['http_status'] ?? null) !== 200 || empty($sample['profile'])) continue;
            $profile = $sample['profile'];
            $usage = $profile['adaptive_usage'] ?? [];
            $component = 'plugin/' . $slug;
            $count = 0;
            $signals = [];
            foreach ($profile['asset_inventory'] ?? [] as $assets) {
                foreach ($assets as $asset) {
                    if (($asset['component'] ?? null) === $component && !empty($asset['printed'])) $count++;
                }
            }
            foreach ($usage['content_signals'] ?? [] as $source => $owners) {
                if (!empty($owners[$component])) $signals[$source] = $owners[$component];
            }
            $load = $profile['plugin_load_intervals_ms'][$plugin['file']] ?? null;
            $self = $profile['callback_profile']['component_self_ms'][$component] ?? null;
            $matrix[$plugin['file']][$page] = [
                'class' => $usage['request']['class'] ?? 'unknown', 'audience' => $usage['request']['audience'] ?? 'unknown',
                'state' => $signals ? 'potential_usage' : ($load !== null || $self !== null || $count ? 'observed_execution' : 'no_usage_observed'),
                'source' => 'signed_frontend', 'scope' => 'single_sample', 'fresh' => (bool) $fresh,
                'observed_at' => $stamp ?: null, 'confidence' => $signals || $load !== null || $self !== null || $count ? 'observed' : 'limited',
                'load_interval_ms' => $load, 'callback_self_ms' => $self, 'printed_assets' => $count, 'signals' => $signals,
            ];
        }
    }
    return $matrix;
}
