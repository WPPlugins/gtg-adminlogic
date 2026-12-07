<?php
if (!defined('ABSPATH')) exit;

/** Classify early signals conservatively. Route labels come only from exact, previously sampled paths. */
function wpbb_adaptive_early_request($server, $query, $cookies, $routes = [], $flags = []) {
    $result = ['class' => 'unknown', 'audience' => 'unknown', 'path' => null, 'eligible' => false];
    $uri = $server['REQUEST_URI'] ?? '';
    if (!is_string($uri) || strlen($uri) > 1024) return $result;
    $path = explode('?', $uri, 2)[0];
    $route = $query['rest_route'] ?? '';
    if (!is_string($route)) $route = '';
    $signals = [
        'cli' => !empty($flags['cli']),
        'cron' => !empty($flags['cron']) || preg_match('~/wp-cron\.php$~iD', $path),
        'xmlrpc' => !empty($flags['xmlrpc']) || preg_match('~/xmlrpc\.php$~iD', $path),
        'authentication' => preg_match('~/wp-(?:login|signup|activate)\.php$~iD', $path),
        'store_api' => preg_match('~/(?:wp-json/)?wc/store(?:/|$)~i', $route ?: $path),
        'webhook' => isset($query['wc-api']) || preg_match('~/wc-api(?:/|$)~i', $path),
        'action_scheduler' => ($query['action'] ?? null) === 'as_async_request_queue_runner',
        'ajax' => !empty($flags['ajax']) || isset($query['wc-ajax'])
            || preg_match('~/wp-admin/admin-ajax\.php$~iD', $path),
        'rest' => !empty($flags['rest']) || array_key_exists('rest_route', $query)
            || preg_match('~/wp-json(?:/|$)~i', $path),
        'elementor_editor' => isset($query['elementor-preview']) || ($query['action'] ?? null) === 'elementor',
        'preview' => isset($query['preview']) || isset($query['preview_id']) || isset($query['preview_nonce']),
        'plugin_admin' => preg_match('~/wp-admin/(?:plugins\.php$|admin\.php$)~iD', $path),
        'admin' => !empty($flags['admin']) || preg_match('~/wp-admin(?:/|$)~i', $path),
    ];
    foreach ($signals as $class => $present) {
        if ($present) {
            $result['class'] = $class;
            return $result;
        }
    }
    foreach ($cookies as $name => $value) {
        if (is_string($name) && (strpos($name, 'wordpress_logged_in_') === 0 || strpos($name, 'wp_woocommerce_session_') === 0)) {
            $result['audience'] = 'possible_customer';
        }
    }
    // The same path with different spelling or inputs is a different, unsampled request.
    if (($server['REQUEST_METHOD'] ?? '') !== 'GET' || $query || $cookies || $uri !== $path
        || !empty($server['HTTP_COOKIE']) || !empty($server['HTTP_AUTHORIZATION'])
        || !empty($server['HTTP_X_WP_NONCE']) || isset($server['HTTP_CART_TOKEN'])
        || !preg_match('~^/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]*$~D', $path)) return $result;
    $class = $routes[$path] ?? 'unknown';
    $result['path'] = $path;
    $result['audience'] = 'anonymous';
    $result['class'] = $class;
    $result['eligible'] = in_array($class, ['home', 'shop', 'page', 'post', 'blog_archive', 'product',
        'product_category', 'events', 'event_archive', 'dealer_locator'], true);
    return $result;
}

function wpbb_adaptive_early_flags() {
    return [
        'cli' => defined('WP_CLI') && WP_CLI, 'cron' => defined('DOING_CRON') && DOING_CRON,
        'xmlrpc' => defined('XMLRPC_REQUEST') && XMLRPC_REQUEST, 'ajax' => defined('DOING_AJAX') && DOING_AJAX,
        'rest' => defined('REST_REQUEST') && REST_REQUEST, 'admin' => defined('WP_ADMIN') && WP_ADMIN,
    ];
}

/** Called on the WordPress wp hook, after the main query has resolved. */
function wpbb_adaptive_resolved_request() {
    $class = 'unknown';
    foreach ([
        'cart' => 'is_cart', 'checkout' => 'is_checkout', 'account' => 'is_account_page',
        'preview' => 'is_preview', 'home' => 'is_front_page', 'shop' => 'is_shop',
        'product' => 'is_product', 'product_category' => 'is_product_category',
        'events' => 'tribe_is_event', 'event_archive' => 'tribe_is_event_query',
    ] as $label => $predicate) {
        // The Events Calendar's custom archive can also be a virtual page.
        if (function_exists($predicate) && $predicate()) {
            $class = $label;
            break;
        }
    }
    if ($class === 'unknown' && !is_404() && !is_feed()) {
        if (is_singular('tribe_events')) $class = 'events';
        elseif (is_post_type_archive('tribe_events') || is_tax('tribe_events_cat')) $class = 'event_archive';
        elseif (is_search()) {
            $type = get_query_var('post_type');
            $class = ($type === 'product' || $type === ['product']) ? 'product_search' : 'search';
        } elseif (is_page()) {
            $post = get_queried_object();
            $class = $post instanceof WP_Post && has_shortcode($post->post_content, 'wpsl') ? 'dealer_locator' : 'page';
        } elseif (is_singular('post')) $class = 'post';
        elseif (is_home() || is_category() || is_tag() || is_date() || is_author()) $class = 'blog_archive';
    }
    return ['class' => $class, 'audience' => is_user_logged_in() ? 'logged_in' : 'anonymous', 'stage' => 'main_query'];
}
