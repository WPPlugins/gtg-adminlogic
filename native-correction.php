<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/adaptive-request.php';
require_once __DIR__ . '/route-discovery.php';
require_once __DIR__ . '/lab-rules.php';
require_once __DIR__ . '/intelligence.php';

const WPBB_NATIVE_RULE = 'wpbb_native_rule';
const WPBB_NATIVE_WPFORMS_ASSETS = 'wpforms_global_assets';

function wpbb_native_scope_url($page) {
    if ($page === 'home') return home_url('/');
    if (!preg_match('/^(public_page|post)_([1-9][0-9]*)$/D', $page, $matches)) return null;
    $post = get_post((int) $matches[2]);
    if (!$post instanceof WP_Post || $post->post_status !== 'publish' || $post->post_password !== ''
        || $post->post_type !== ($matches[1] === 'public_page' ? 'page' : 'post')
        || wpbb_discovery_page_class($post) !== 'public_page') return null;
    return get_permalink($post);
}

function wpbb_native_scope_current($scope) {
    if (!wpbb_native_corrections_supported() || ($scope['expires'] ?? 0) < time()) return false;
    $entry = $scope['entry'];
    $page = $scope['page'];
    $url = wpbb_native_scope_url($page);
    if (!$url || wpbb_public_scan_origin($url) !== wpbb_public_scan_origin(home_url('/'))
        || wp_parse_url($url, PHP_URL_PATH) !== $scope['path'] || wp_parse_url($url, PHP_URL_QUERY)
        || (wpbb_scan_route_fingerprints([$page => $url])[$page] ?? null) !== $scope['route']) return false;
    $catalog = wpbb_native_callback_catalog();
    return ($catalog[$entry['name']] ?? null) === $entry
        && wpbb_lab_context(null, false, $sections, $catalog) === $scope['context'];
}

function wpbb_native_correction_blockers() {
    $reasons = [];
    if (is_multisite()) $reasons[] = 'multisite';
    if (defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB) $reasons[] = 'prepared_lab';
    if (defined('WPBB_ADAPTIVE_LOADING_DISABLED') && WPBB_ADAPTIVE_LOADING_DISABLED) $reasons[] = 'adaptive_loading_disabled';
    if (defined('WP_CACHE') && WP_CACHE) $reasons[] = 'wp_cache_enabled';
    if (is_file(WP_CONTENT_DIR . '/advanced-cache.php')) $reasons[] = 'advanced_cache_dropin';
    return $reasons;
}

function wpbb_native_corrections_supported() {
    return !wpbb_native_correction_blockers();
}

/**
 * Trusted integrations declare optional presentation callbacks. A declaration
 * alone provides no authorization to modify a request.
 */
function wpbb_native_callback_catalog() {
    static $catalog = null;
    if ($catalog !== null) return $catalog;
    $catalog = [];
    $registered = apply_filters('wpbb_optional_presentation_callbacks', []);
    if (!is_array($registered)) return [];
    $directory = realpath(WP_PLUGIN_DIR);
    if ($directory === false) return [];
    $directory = wp_normalize_path($directory);
    $remaining = 2 * 1024 * 1024;
    foreach (array_slice($registered, 0, 12, true) as $name => $entry) {
        if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{2,79}$/D', $name) || strpos($name, 'wpbb_') === 0
            || !is_array($entry) || !in_array($entry['hook'] ?? null, ['wp_head', 'wp_footer'], true)
            || !is_int($entry['priority'] ?? null) || abs($entry['priority']) > 9999
            || !in_array($entry['class'] ?? null, ['home', 'page', 'post'], true)
            || !is_string($entry['label'] ?? null) || !function_exists($name)) continue;
        $file = realpath((new ReflectionFunction($name))->getFileName() ?: '');
        if (!$file) continue;
        $file = wp_normalize_path($file);
        if (strpos($file, $directory . '/') !== 0) continue;
        $digest = wpbb_lab_entry_digest($file, $remaining);
        if (!is_string($digest)) continue;
        $source = substr($file, strlen($directory) + 1);
        $dependencies = wpbb_native_callback_dependencies($directory, $source, $entry['dependencies'] ?? [], $remaining);
        if ($dependencies === null) continue;
        $catalog[$name] = [
            'name' => $name, 'label' => sanitize_text_field(substr($entry['label'], 0, 100)),
            'hook' => $entry['hook'], 'priority' => $entry['priority'], 'class' => $entry['class'],
            'source' => $source, 'digest' => $digest,
        ];
        if ($dependencies) $catalog[$name]['dependencies'] = $dependencies;
    }
    $wpforms = wpbb_native_wpforms_asset_entry($directory, $remaining);
    if ($wpforms) $catalog[WPBB_NATIVE_WPFORMS_ASSETS] = $wpforms;
    return $catalog;
}

/** Use WPForms' own conditional asset setting for the source revision under review. */
function wpbb_native_wpforms_asset_entry($directory, &$remaining) {
    if (!defined('WPFORMS_VERSION') || WPFORMS_VERSION !== '2.0.5.2'
        || !function_exists('wpforms_setting') || !wpforms_setting('global-assets')
        || !method_exists('WPForms\\Frontend\\Frontend', 'assets_global')) return null;
    $source = 'wpforms/src/Frontend/Frontend.php';
    $file = realpath((new ReflectionMethod('WPForms\\Frontend\\Frontend', 'assets_global'))->getFileName() ?: '');
    if (!$file || wp_normalize_path($file) !== $directory . '/' . $source) return null;
    $digest = wpbb_lab_entry_digest($file, $remaining);
    if ($digest !== '8cb1f816c0e8bc0ff5112fbeba9e8f9e5a75b2c9fb741d8465703f1fed5b2682') return null;
    $dependencies = wpbb_native_callback_dependencies($directory, $source,
        ['src/ErrorHandler.php', 'includes/functions/forms.php'], $remaining);
    if (($dependencies['src/ErrorHandler.php'] ?? null) !== '5f3e6b4b16f0409d228535e20bfc849a096ca87e23f8f25bbf7f25d66923f639') return null;
    return [
        'name' => WPBB_NATIVE_WPFORMS_ASSETS, 'label' => 'Load WPForms assets only where needed',
        'hook' => WPBB_NATIVE_WPFORMS_ASSETS, 'priority' => PHP_INT_MAX, 'class' => 'home',
        'source' => $source, 'digest' => $digest, 'strategy' => 'wpforms_assets', 'dependencies' => $dependencies,
    ];
}

function wpbb_native_bind_correction($entry, $exclude, &$observation) {
    if (($entry['strategy'] ?? null) !== 'wpforms_assets') {
        return wpbb_native_wrap_callback($entry, $exclude, $observation);
    }
    add_filter(WPBB_NATIVE_WPFORMS_ASSETS, static function ($value) use ($exclude, &$observation) {
        if ($value) $observation['calls']++;
        return $exclude ? false : $value;
    }, PHP_INT_MAX);
    return true;
}

function wpbb_native_wpforms_asset_count($assets) {
    $count = 0;
    foreach ($assets as $rows) {
        foreach ($rows as $row) {
            if (($row['component'] ?? '') === 'plugin/wpforms' && $row['printed']) $count++;
        }
    }
    return $count;
}

/** Exclude only WPForms' own resource tags from the asset trial's markup-size comparison. */
function wpbb_native_wpforms_content_size($body) {
    $vendor = trailingslashit(plugins_url('wpforms'));
    $origin = wpbb_public_scan_origin($vendor);
    $directory = wp_parse_url($vendor, PHP_URL_PATH);
    if ($origin === null || !$directory) return strlen($body);
    $content = preg_replace_callback('~<(script|style)\b([^>]*)>(.*?)</\1\s*>|<(link)\b([^>]*)>~is',
        static function ($tag) use ($origin, $directory) {
            $kind = strtolower($tag[1] ?: $tag[4]);
            $attributes = $tag[2] ?: ($tag[5] ?? '');
            if (preg_match('~\s(?:src|href)=(["\'])(.*?)\1~is', $attributes, $source)) {
                $url = html_entity_decode($source[2], ENT_QUOTES, 'UTF-8');
                $local = strpos($url, '/') === 0 && strpos($url, '//') !== 0;
                $path = wp_parse_url($url, PHP_URL_PATH);
                $owned = ($local || wpbb_public_scan_origin($url) === $origin) && is_string($path)
                    && strpos($path, $directory) === 0 && strpos($path, '..') === false && strpos($path, '%') === false;
                return $owned ? '' : $tag[0];
            }
            if ($kind !== 'link' && preg_match(
                '~\sid=(["\'])wpforms(?:[-_][a-z0-9_]+)*(?:-js-(?:extra|before|after)|-inline-css)\1~i',
                $attributes)) return '';
            if ($kind === 'script' && preg_match(
                '~^\s*/\* <\!\[CDATA\[ \*/\s*var wpforms_settings = (\{[^\r\n]*\})\s*/\* \]\]> \*/\s*$~D',
                $tag[3], $settings) && is_array(json_decode($settings[1], true, 32))) return '';
            return $tag[0];
        }, $body);
    return $content === null ? strlen($body) : strlen($content);
}

/** The reviewed WPForms handler registers the full default PHP error mask. */
function wpbb_native_wpforms_full_error_handler($callback) {
    if (!is_array($callback) || count($callback) !== 2 || ($callback[1] ?? '') !== 'error_handler'
        || !is_object($callback[0] ?? null) || get_class($callback[0]) !== 'WPForms\\ErrorHandler') return false;
    $method = new ReflectionMethod($callback[0], 'error_handler');
    $root = realpath(WP_PLUGIN_DIR);
    $file = realpath($method->getFileName() ?: '');
    if (!$root || !$file || wp_normalize_path($file) !== wp_normalize_path($root) . '/wpforms/src/ErrorHandler.php') return false;
    $budget = 256 * 1024;
    return wpbb_lab_entry_digest($file, $budget) === '5f3e6b4b16f0409d228535e20bfc849a096ca87e23f8f25bbf7f25d66923f639';
}

/** Limit dependency fingerprints to named files inside the declaring plugin. */
function wpbb_native_callback_dependencies($directory, $source, $paths, &$remaining) {
    if (!is_array($paths) || array_values($paths) !== $paths || count($paths) > 8) return null;
    if (!$paths) return [];
    $plugin = strstr(wp_normalize_path($source), '/', true);
    if ($plugin === false) return null;
    $root = wp_normalize_path($directory) . '/' . $plugin . '/';
    $fingerprints = [];
    foreach ($paths as $path) {
        if (!is_string($path) || strlen($path) > 160 || strpos($path, '..') !== false
            || !preg_match('~^(?:[a-zA-Z0-9_-][a-zA-Z0-9_.-]*/)*[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$~D', $path)) return null;
        $target = realpath($root . $path);
        if (!$target || strpos(wp_normalize_path($target), $root) !== 0 || !is_file($target)) return null;
        $digest = wpbb_lab_entry_digest($target, $remaining);
        if (!is_string($digest)) return null;
        $fingerprints[$path] = $digest;
    }
    ksort($fingerprints);
    return $fingerprints;
}

function wpbb_native_route_class() {
    $request = wpbb_adaptive_resolved_request();
    if ($request['audience'] !== 'anonymous' || !in_array($request['class'], ['home', 'page', 'post'], true)
        || is_404() || is_feed() || is_preview() || (function_exists('is_embed') && is_embed())) return null;
    $post = is_singular() ? get_queried_object() : null;
    if (is_singular() && (!$post instanceof WP_Post || $post->post_status !== 'publish'
        || $post->post_password !== '' || !in_array($post->post_type, ['page', 'post'], true)
        || strlen($post->post_content) > 65536 || wpbb_discovery_page_class($post) !== 'public_page')) return null;
    return $request['class'];
}

/** Keep the hook priority, callback key and position identical in each arm. */
function wpbb_native_wrap_callback($entry, $exclude, &$observation) {
    global $wp_filter;
    $hook = $wp_filter[$entry['hook']] ?? null;
    $priority = $entry['priority'];
    $name = $entry['name'];
    if (!$hook instanceof WP_Hook || ($hook->callbacks[$priority][$name]['function'] ?? null) !== $name) return false;
    $hook->callbacks[$priority][$name]['function'] = static function (...$args) use ($name, $exclude, &$observation) {
        $observation['calls']++;
        if ($exclude) return null;
        $start = microtime(true);
        try {
            return $name(...$args);
        } finally {
            $observation['ms'] += (microtime(true) - $start) * 1000;
        }
    };
    return true;
}

function wpbb_native_observe_callbacks($catalog, &$observations) {
    if (!wpbb_native_corrections_supported() || !($class = wpbb_native_route_class())) return;
    foreach ($catalog as $name => $entry) {
        if ($class !== $entry['class']) continue;
        $observations[$name] = ['entry' => $entry, 'calls' => 0, 'ms' => 0.0];
        if (!wpbb_native_bind_correction($entry, false, $observations[$name])) unset($observations[$name]);
    }
}

function wpbb_native_candidates($report, $routes) {
    if (!wpbb_native_corrections_supported()) return [];
    $catalog = wpbb_native_callback_catalog();
    $candidates = [];
    foreach ($routes as $page => $url) {
        $path = wpbb_optimization_path($url);
        if ($path === null || ($report['performance'][$page]['success_count'] ?? null) !== 3
            || in_array($report['scan_route_classes'][$page] ?? '', ['contact', 'dealer_locator'], true)) continue;
        foreach ($report['content_profile'][$page]['native_callbacks'] ?? [] as $name => $observed) {
            $entry = $catalog[$name] ?? null;
            if (!$entry || $entry !== ($observed['entry'] ?? null)) continue;
            $assets = ($entry['strategy'] ?? null) === 'wpforms_assets';
            if ($assets && (($observed['calls'] ?? 0) < 1 || empty($observed['asset_count']))) continue;
            if (!$assets && (($observed['calls'] ?? null) !== 1 || ($observed['ms'] ?? 0) < 10)) continue;
            $plan = wpbb_lab_plan($assets ? ['path' => $path, 'scripts' => ['wpforms']] : ['path' => $path, 'callbacks' => [
                ['hook' => $entry['hook'], 'name' => $name, 'priority' => $entry['priority']],
            ]]);
            if (!$plan) continue;
            $candidates[] = [
                'page' => $page, 'name' => $entry['label'] ?: $name, 'kind' => $assets ? 'scripts' : 'callback',
                'target' => $name, 'plan' => $plan, 'native_entry' => $entry, 'status' => 'eligible',
                'score' => $assets ? min(10, $observed['asset_count']) : $observed['ms'],
                'observation' => $assets ? ['printed_assets' => $observed['asset_count']] : ['self_ms' => $observed['ms']],
                'reason' => $assets
                    ? 'WPForms loaded its global web resources during a signed page sample. Test its own conditional loading first.'
                    : 'A site integration declared this optional, and it ran during the signed page sample.',
            ];
        }
    }
    usort($candidates, static function ($a, $b) { return $b['score'] <=> $a['score']; });
    return $candidates;
}

function wpbb_native_trial_sample($response, $metrics, $ms) {
    $body = wp_remote_retrieve_body($response);
    $status = (int) wp_remote_retrieve_response_code($response);
    $errors = $metrics['php_error_observation'] ?? [];
    $valid = $status === 200 && strlen($body) > 0 && strlen($body) < 1048576
        && stripos($body, 'critical error') === false && ($metrics['native_proof'] ?? false)
        && $errors === ['fatal' => false, 'warnings' => 0, 'notices' => 0, 'deprecations' => 0];
    preg_match_all('~<h[1-3]\b[^>]*>(.*?)</h[1-3]>~is', $body, $matches);
    $headings = array_map(static function ($text) { return trim(wp_strip_all_tags($text)); }, $matches[1]);
    return [
        'valid' => $valid, 'status' => $status, 'ms' => $ms, 'bytes' => strlen($body),
        'comparison_bytes' => ($metrics['native_asset_strategy'] ?? null) === 'wpforms_assets'
            ? wpbb_native_wpforms_content_size($body) : strlen($body),
        'headings' => hash_hmac('sha256', wp_json_encode($headings, JSON_INVALID_UTF8_SUBSTITUTE), wp_salt('auth')),
        'product_markers' => preg_match_all('~\b(?:add_to_cart_button|single_add_to_cart_button|wp-block-woocommerce-add-to-cart-form)\b~', $body),
        'cart_markers' => preg_match_all('~\b(?:woocommerce-cart-form|cart-empty|wp-block-woocommerce-cart)\b~', $body),
        'checkout_markers' => preg_match_all('~\b(?:woocommerce-checkout|checkout-empty)\b~', $body),
        'storefront_markers' => wpbb_storefront_markers($body),
        'proof' => ['plan_verified' => $metrics['native_proof'] ?? false, 'php_errors' => $valid ? 0 : null,
            'request_php_ms' => $metrics['php_ms'] ?? null, 'peak_memory_bytes' => $metrics['peak_memory_bytes'] ?? null,
            'db_queries' => $metrics['db_queries'] ?? null],
    ];
}

function wpbb_native_trial_from_batch($batch, $index) {
    if (($batch['state'] ?? null) !== 'complete') return null;
    $row = $batch['results'][$index] ?? [];
    if (($row['status'] ?? null) !== 'awaiting_browser' || empty($row['native_entry'])) return null;
    $scope = [
        'page' => $row['page'], 'path' => $row['plan']['path'], 'entry' => $row['native_entry'],
        'context' => $batch['context'], 'route' => $batch['route_fingerprints'][$row['page']],
        'expires' => strtotime($row['utc']) + DAY_IN_SECONDS,
    ];
    return ['id' => $batch['id'] . '.' . $index, 'scope' => $scope, 'trial' => $row];
}

function wpbb_native_trial($id, $index) {
    $job = wpbb_job_read();
    foreach (array_merge([$job], $job['archive'] ?? []) as $batch) {
        if (($batch['id'] ?? null) === $id) return wpbb_native_trial_from_batch($batch, $index);
    }
    return null;
}

/** Each current signed opportunity can obtain and retain its own browser result. */
function wpbb_native_current_trials() {
    static $trials = null;
    if ($trials !== null) return $trials;
    $trials = [];
    $job = wpbb_job_read();
    $report = get_option('wpbb_history', [])[0] ?? [];
    $scan = $report['generated_utc'] ?? null;
    foreach (array_merge([$job], $job['archive'] ?? []) as $batch) {
        if (!$scan || ($batch['source_scan'] ?? null) !== $scan
            || (!empty($batch['source_scan_id']) && $batch['source_scan_id'] !== ($report['dashboard_job'] ?? null))) continue;
        foreach (array_keys($batch['results'] ?? []) as $index) {
            $trial = wpbb_native_trial_from_batch($batch, $index);
            if ($trial && wpbb_native_scope_current($trial['scope'])) $trials[$trial['id']] = $trial;
        }
    }
    return $trials;
}

function wpbb_native_latest_trial() {
    foreach (wpbb_native_current_trials() as $trial) return $trial;
    return null;
}
