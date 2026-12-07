<?php
if (!defined('ABSPATH')) exit;

const WPBB_REVALIDATION_CRON = 'wpbb_check_diagnostic_context';
const WPBB_CHANGE_OPTION = 'wpbb_adaptive_generation';

function wpbb_revalidation_supported() {
    return !is_multisite() && !(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON)
        && !(defined('WPBB_PREPARED_LAB') && WPBB_PREPARED_LAB);
}

function wpbb_revalidation_schedule($delay = HOUR_IN_SECONDS) {
    if (!wpbb_revalidation_supported()) return;
    $next = wp_next_scheduled(WPBB_REVALIDATION_CRON);
    $when = time() + $delay;
    if ($next && $next <= $when + MINUTE_IN_SECONDS) return;
    if ($next && !wp_unschedule_event($next, WPBB_REVALIDATION_CRON)) return;
    wp_schedule_single_event($when, WPBB_REVALIDATION_CRON);
}

/** Bounded, scan-bound evidence. Never record option values, URLs or object IDs. */
function wpbb_change_event($reason, $setting, $classification = 'configuration_change') {
    global $wpdb;
    $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'wpbb_dashboard_job')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
    $job = maybe_unserialize($raw);
    if (!is_array($job) || ($job['type'] ?? '') !== 'scan' || ($job['state'] ?? '') !== 'running'
        || ($job['expires'] ?? 0) < time() || !preg_match('/^[a-f0-9]{32}$/D', $job['id'] ?? '')) return;
    $key = 'wpbb_scan_change_journal';
    // Only recognized static identifiers are exported; dynamic suffixes may contain private data.
    $safe = in_array($setting, ['elementor_atomic_cache_validity__popup-trigger-styles-related-posts', '_elementor_css', '_elementor_page_assets', '_elementor_element_cache', '_elementor_data', '_elementor_page_settings', 'woocommerce_admin_notices', 'woocommerce_admin_install_timestamp', 'woocommerce_queue_flush_rewrite_rules', 'woocommerce_admin_scheduler_last_processed_order_id', 'woocommerce_admin_scheduler_last_processed_order_modified_date', 'elementor_admin_notices', 'tribe_feature_support_check_lock', 'tribe_last_generate_rewrite_rules', 'rewrite_rules', 'permalink_structure', 'sidebars_widgets', 'page_on_front', 'page_for_posts', 'show_on_front', 'category_base', 'tag_base', 'post_meta', '_stock', '_stock_status', '_price', '_regular_price', '_sale_price'], true) ? $setting : '[redacted identifier]';
    $source = 'unknown';
    foreach (['woocommerce' => '/^_?(?:woocommerce_|stock|price|regular_price|sale_price|sku|manage_stock)/', 'elementor' => '/^_?elementor_/', 'the_events_calendar' => '/^tribe_/', 'store_locator' => '/^wpsl_/', 'wordpress' => '/^(?:widget_|theme_mods_|rewrite_rules|permalink_structure|sidebars_widgets|page_on_front|page_for_posts|show_on_front|category_base|tag_base|navigation|term_update)/'] as $name => $pattern) {
        if (preg_match($pattern, $setting)) { $source = $name; break; }
    }
    $hook = current_filter();
    $hook = in_array($hook, ['updated_option','added_option','deleted_option','added_post_meta','updated_post_meta','deleted_post_meta','activated_plugin','deactivated_plugin','switch_theme','upgrader_process_complete','post_updated','transition_post_status','before_delete_post','wp_update_nav_menu','edited_term','added_term_relationship','deleted_term_relationships'], true) ? $hook : 'internal';
    if ($source === 'unknown' && in_array($hook, ['switch_theme','activated_plugin','deactivated_plugin','upgrader_process_complete'], true)) $source = 'wordpress_lifecycle';
    $event = ['utc' => gmdate('c'), 'local' => wp_date('Y-m-d H:i:s T'), 'source' => $source,
        'trigger' => $safe, 'hook' => $hook, 'reason' => $reason, 'classification' => $classification,
        'check_index' => (int) ($job['position'] ?? 0) + 1, 'check_mode' => $job['tasks'][$job['position'] ?? 0][1] ?? 'unknown',
        'impact' => $classification === 'configuration_change' || $classification === 'unknown' ? 'corrective_authorization_requires_revalidation' : 'no_context_invalidation',
        'action' => $classification === 'configuration_change' || $classification === 'unknown' ? 'invalidate_context' : 'continue'];
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $old = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
        $journal = maybe_unserialize($old);
        if (!is_array($journal) || ($journal['scan_id'] ?? '') !== $job['id']) $journal = ['scan_id' => $job['id'], 'total' => 0, 'events' => []];
        $journal['total']++;
        $journal['events'][] = $event;
        $journal['events'] = array_slice($journal['events'], -100);
        $current = maybe_unserialize($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", 'wpbb_dashboard_job'))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
        if (($current['id'] ?? '') !== $job['id'] || ($current['state'] ?? '') !== 'running') return;
        $new = maybe_serialize($journal);
        $ok = $old === null ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", $key,$new)) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
            : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",$new,$key,$old));
        if ($ok === 1) return;
    }
}

function wpbb_scan_change_evidence($job) {
    global $wpdb;
    $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", 'wpbb_scan_change_journal')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
    $journal = maybe_unserialize($raw);
    if (!is_array($journal) || ($journal['scan_id'] ?? '') !== ($job['id'] ?? '')) return ['coverage' => 'no_events_recorded', 'total' => 0, 'events' => []];
    return ['coverage' => 'bounded_observed_hooks', 'total' => $journal['total'], 'omitted' => max(0, $journal['total'] - count($journal['events'])), 'events' => $journal['events']];
}

function wpbb_adaptive_changed($reason = 'settings', $setting = '') {
    wpbb_change_event($reason, $setting, $reason === 'settings' ? 'unknown' : 'configuration_change');
    update_option(WPBB_CHANGE_OPTION, ['id' => bin2hex(random_bytes(16)), 'reason' => $reason,
        'setting' => $setting], false);
    if (get_option('wpbb_history', [])) wpbb_revalidation_schedule(MINUTE_IN_SECONDS);
}

function wpbb_elementor_generated_style_validity($option, $after) {
    if (!in_array($option, ['elementor_atomic_cache_validity__global', 'elementor_atomic_cache_validity__local'], true)
        || !is_array($after) || (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '') !== 'GET' || is_admin() || is_user_logged_in()) return false;

    $namespace = 'Elementor\\Modules\\AtomicWidgets\\Styles\\';
    $writer = $namespace . 'CacheValidity\\Cache_Validity_Item';
    $renderers = [$namespace . 'Atomic_Styles_Manager' => 'before_render', $namespace . 'CSS_Files_Manager' => 'get'];
    $calls = [];
    $renderer = '';
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20) as $frame) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
        $class = $frame['class'] ?? '';
        $function = $frame['function'] ?? '';
        if ($class === $writer) $calls[] = $function;
        if (isset($renderers[$class]) && $renderers[$class] === $function) $renderer = $class;
    }
    if (($calls[0] ?? '') !== 'update_stored_data' || end($calls) !== 'validate' || $renderer === '') return false;

    // Reviewed Elementor 4.4.2 render paths write derived cache marks and generated CSS state.
    // Treat unfamiliar writers, invalidation, deletion and changed implementations as settings changes.
    static $reviewed = [];
    if (!isset($reviewed[$renderer])) {
        $base = WP_PLUGIN_DIR . '/elementor/modules/atomic-widgets/styles/';
        $implementations = [
            $namespace . 'Atomic_Styles_Manager' => ['atomic-styles-manager.php', '40ea013ca489454a66c629f2265a2796ed5d68e5a2eca221b5fee6e7e326f661'],
            $namespace . 'CSS_Files_Manager' => ['css-files-manager.php', 'b1611f69d04073e588445b4e9cb8055338b087e72f90ebd335e2a71d81b90235'],
            $writer => ['cache-validity/cache-validity-item.php', '4d8c7bc1d1c04dc9f5bdcd421468ae336f8352fd1ea39e9cf3cec637f16f14af'],
        ];
        $reviewed[$renderer] = true;
        foreach ([$writer, $renderer] as $component) {
            [$file, $digest] = $implementations[$component];
            $path = realpath($base . $file);
            if (!$path || (new ReflectionClass($component))->getFileName() !== $path || !is_readable($path)
                || hash_file('sha256', $path) !== $digest) {
                $reviewed[$renderer] = false;
                break;
            }
        }
    }
    return $reviewed[$renderer];
}

function wpbb_adaptive_changed_option($option, $before = null, $after = null) {
    if (in_array($option, ['woocommerce_admin_notices', 'woocommerce_admin_install_timestamp',
        'woocommerce_queue_flush_rewrite_rules', 'elementor_admin_notices',
        'tribe_feature_support_check_lock', 'tribe_last_generate_rewrite_rules'], true)) { wpbb_change_event('settings', $option, 'routine_operation'); return; }
    // WooCommerce Analytics uses these two values to continue its background order import.
    if (in_array($option, ['woocommerce_admin_scheduler_last_processed_order_id',
        'woocommerce_admin_scheduler_last_processed_order_modified_date'], true)) { wpbb_change_event('settings', $option, 'routine_operation'); return; }
    // Exact derived cache key observed during ordinary frontend rendering.
    if ($option === 'elementor_atomic_cache_validity__popup-trigger-styles-related-posts'
        && in_array(current_filter(), ['added_option', 'updated_option'], true)) {
        wpbb_change_event('settings', $option, 'cache_activity'); return;
    }
    if (wpbb_elementor_generated_style_validity($option, $after)) { wpbb_change_event('settings', $option, 'cache_activity'); return; }
    if (strpos($option, 'theme_mods_') === 0 && $after !== null) {
        $prior_mods = is_array($before) ? $before : [];
        $next_mods = is_array($after) ? $after : [];
        // Core caches a failed Custom CSS lookup on the first frontend visit.
        if (!array_key_exists('custom_css_post_id', $prior_mods) && ($next_mods['custom_css_post_id'] ?? null) === -1) {
            unset($next_mods['custom_css_post_id']);
        }
        if ($prior_mods === $next_mods) { wpbb_change_event('settings', $option, 'cache_activity'); return; }
    }
    // Review actual WordPress route changes even if an integration only refreshes its cache timestamp.
    if (preg_match('/^(?:woocommerce_|elementor_|tribe_|wpsl_|widget_|theme_mods_|wpforms_settings$|rewrite_rules$|permalink_structure$|sidebars_widgets$|page_on_front$|page_for_posts$|show_on_front$|category_base$|tag_base$)/D', $option)) {
        wpbb_adaptive_changed('settings', $option);
    }
}

function wpbb_adaptive_rendered_content($post) {
    if (!$post instanceof WP_Post) return false;
    if (is_post_type_viewable($post->post_type)) return true;
    if ($post->post_type === 'wp_global_styles') {
        $data = json_decode($post->post_content, true, 16);
        // Core can create an empty user-styles record while initializing a block theme.
        return !is_array($data) || !empty($data['styles']) || !empty($data['settings'])
            || (bool) array_diff(array_keys($data), ['version', 'isGlobalStylesUserThemeJSON', 'styles', 'settings']);
    }
    return in_array($post->post_type, ['custom_css', 'wp_navigation', 'wp_template', 'wp_template_part'], true);
}

function wpbb_adaptive_public_content($post) {
    return wpbb_adaptive_rendered_content($post) && $post->post_status === 'publish' && $post->post_password === '';
}

function wpbb_adaptive_changed_post_meta($id, $post_id, $key) {
    // Generated artifacts are not authored Elementor content. Keep deletion and editor writes guarded.
    if (in_array($key, ['_elementor_css', '_elementor_page_assets', '_elementor_element_cache'], true)
        && in_array(current_filter(), ['added_post_meta', 'updated_post_meta'], true)) {
        wpbb_change_event('public_content', $key, 'cache_activity'); return;
    }
    if (preg_match('/^_(?:elementor_|wp_page_template$|product_attributes$|sku$|virtual$|downloadable$|price$|regular_price$|sale_price$|stock(?:_|$)|manage_stock$|tax_|wpc)/D', $key)
        && wpbb_adaptive_public_content(get_post($post_id))) {
        wpbb_adaptive_changed('public_content', $key);
    }
}

function wpbb_adaptive_monitor_install() {
    foreach (['activated_plugin', 'deactivated_plugin'] as $event) {
        add_action($event, static function ($file) {
            // The job pauses while WPBlackBox is inactive. Its version and active set
            // are checked when it resumes, including if new files were installed.
            if ($file !== plugin_basename(__DIR__ . '/wpblackbox.php')) wpbb_adaptive_changed('software');
        }, 10, 1);
    }
    add_action('switch_theme', static function () { wpbb_adaptive_changed('software'); }, 10, 0);
    add_action('upgrader_process_complete', static function ($upgrader, $update) {
        $result = $upgrader->skin->result ?? null;
        // WordPress first inspects an uploaded ZIP and shows a confirmation without replacing files.
        if (($update['action'] ?? null) === 'install' && empty($upgrader->skin->overwrite)
            && is_wp_error($result) && $result->get_error_code() === 'folder_exists') return;
        if (in_array($update['type'] ?? '', ['core', 'plugin', 'theme'], true)) wpbb_adaptive_changed('software');
    }, 10, 2);
    add_action('post_updated', static function ($id, $after, $before) {
        if (!wpbb_adaptive_public_content($after) && !wpbb_adaptive_public_content($before)) return;
        foreach (['post_content', 'post_excerpt', 'post_title', 'post_name', 'post_password',
            'post_parent', 'post_type', 'menu_order'] as $field) {
            if ($after->$field === $before->$field) continue;
            wpbb_adaptive_changed('public_content', $after->post_type . ':post_updated');
            return;
        }
    }, 10, 3);
    add_action('transition_post_status', static function ($after, $before, $post) {
        if ($after === $before || !in_array('publish', [$after, $before], true) || !wpbb_adaptive_rendered_content($post)) return;
        if ($before === 'new' && $post->post_type === 'wp_navigation') {
            // Core materializes its existing menu fallback during the first render.
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 16) as $frame) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Intentional diagnostic instrumentation; bounded stack attribution without arguments or scoped PHP error observation.
                if (($frame['class'] ?? '') === 'WP_Navigation_Fallback'
                    && in_array($frame['function'] ?? '', ['create_default_fallback', 'create_classic_menu_fallback'], true)) return;
            }
        }
        wpbb_adaptive_changed('public_content', $post->post_type . ':transition_status');
    }, 10, 3);
    add_action('before_delete_post', static function ($id, $post) {
        if (wpbb_adaptive_public_content($post)) wpbb_adaptive_changed('public_content', $post->post_type . ':delete');
    }, 10, 2);
    add_action('wp_update_nav_menu', static function () { wpbb_adaptive_changed('public_content', 'navigation'); }, 10, 0);
    add_action('edited_term', static function ($id, $group, $taxonomy) {
        if (is_taxonomy_viewable($taxonomy)) wpbb_adaptive_changed('public_content', 'term_update');
    }, 10, 3);
    foreach (['added_term_relationship', 'deleted_term_relationships'] as $event) {
        add_action($event, static function ($id, $relationship, $taxonomy) {
            $post = get_post($id);
            if (wpbb_adaptive_public_content($post)) {
                wpbb_adaptive_changed('public_content', $post->post_type . ':' . sanitize_key($taxonomy) . ':term_assignment');
            }
        }, 10, 3);
    }
    add_action('updated_option', 'wpbb_adaptive_changed_option', 10, 3);
    add_action('added_option', static function ($option, $value) {
        wpbb_adaptive_changed_option($option, null, $value);
    }, 10, 2);
    add_action('deleted_option', 'wpbb_adaptive_changed_option', 10, 1);
    foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $event) {
        add_action($event, 'wpbb_adaptive_changed_post_meta', 10, 3);
    }
}
wpbb_adaptive_monitor_install();
