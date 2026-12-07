<?php
if (!defined('ABSPATH')) exit;

/** Validate a current-site table name before preparing an SQL identifier. */
function wpbb_database_table_name($table) {
    return is_string($table) && preg_match('/^[a-zA-Z0-9_]+$/D', $table) ? $table : null;
}

/** Aggregate current-site storage evidence without collecting option names or values. */
function wpbb_database_health($ownership = null) {
    global $wpdb;
    $options = $wpdb->options;
    $posts = $wpdb->posts;
    $postmeta = $wpdb->postmeta;
    foreach ([$options, $posts, $postmeta, $wpdb->prefix] as $identifier) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $identifier)) {
            return ['status' => 'unavailable'];
        }
    }
    $autoload_values = function_exists('wp_autoload_values_to_autoload')
        ? wp_autoload_values_to_autoload() : ['yes'];
    $limit = max(1, (int) apply_filters('site_status_autoloaded_options_size_limit', 800000)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Existing WordPress core Site Health filter, not a plugin-defined hook.
    $previous = $wpdb->suppress_errors(true);
    try {
        $autoload = ['records' => 0, 'value_bytes' => 0];
        if ($autoload_values) {
            // WordPress permits a filter to remove values from its four autoload states.
            $autoload_values = array_values(array_unique($autoload_values));
            [$first, $second, $third, $fourth] = array_pad($autoload_values, 4, $autoload_values[0]);
            $autoload = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
                "SELECT COUNT(*) AS records, COALESCE(SUM(OCTET_LENGTH(option_value)), 0) AS value_bytes
                FROM %i WHERE autoload IN (%s, %s, %s, %s)",
                $options, $first, $second, $third, $fourth
            ), ARRAY_A);
        }
        $timeout_prefix = '_transient_timeout_';
        $expired = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
            "SELECT COUNT(*) AS timeout_records, COUNT(value_row.option_id) AS value_records,
                COALESCE(SUM(OCTET_LENGTH(expiry.option_value) + COALESCE(OCTET_LENGTH(value_row.option_value), 0)), 0) AS value_bytes
            FROM %i expiry
            LEFT JOIN %i value_row
                ON value_row.option_name = CONCAT('_transient_', SUBSTRING(expiry.option_name, %d))
            WHERE expiry.option_name LIKE %s AND expiry.option_name <> %s
                AND expiry.option_value REGEXP '^[0-9]{1,10}$' AND CAST(expiry.option_value AS UNSIGNED) < %d",
            $options, $options, strlen($timeout_prefix) + 1, $wpdb->esc_like($timeout_prefix) . '%', $timeout_prefix, time()
        ), ARRAY_A);
        $revisions = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
            "SELECT COUNT(*) AS records FROM %i WHERE post_type = 'revision'", $posts
        ), ARRAY_A);
        $table_health = wpbb_database_table_health();
        $relationships = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
            "SELECT COUNT(*) AS sampled, COUNT(*) - COUNT(parent.ID) AS missing_parent
            FROM (SELECT post_id FROM %i ORDER BY meta_id DESC LIMIT 5000) meta_sample
            LEFT JOIN %i parent ON parent.ID = meta_sample.post_id", $postmeta, $posts
        ), ARRAY_A);
    } finally {
        $wpdb->suppress_errors($previous);
    }

    return [
        'status' => $autoload && $expired && $revisions && $table_health && $relationships ? 'measured' : 'partial',
        'scope' => 'current_site',
        'persistent_object_cache' => (bool) wp_using_ext_object_cache(),
        'autoload' => $autoload ? array_map('intval', $autoload) + ['site_health_limit_bytes' => $limit] : null,
        'expired_transients' => $expired ? array_map('intval', $expired) : null,
        'revisions' => $revisions ? array_map('intval', $revisions) : null,
        'tables' => $table_health,
        'ownership' => wpbb_database_ownership_summary(['database_ownership' => $ownership]),
        'postmeta_sample' => $relationships ? array_map('intval', $relationships) + ['limit' => 5000] : null,
        'scheduled_hooks' => wpbb_database_scheduled_hooks(),
    ];
}

function wpbb_database_table_health() {
    global $wpdb;
    $prefix = $wpdb->prefix;
    $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
        "SELECT TABLE_NAME, DATA_LENGTH, INDEX_LENGTH, DATA_FREE
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE %s",
        $wpdb->esc_like($prefix) . '%'
    ), ARRAY_A);
    if ($wpdb->last_error) return null;

    $core = array_fill_keys($wpdb->tables('all'), true);
    $main_site_prefix = is_multisite() && $prefix === $wpdb->base_prefix;
    $classes = array_fill_keys(['wordpress_core', 'protected_integration_namespace', 'unknown'], [
        'tables' => 0, 'allocated_bytes_estimate' => 0, 'largest_engine_reported_free_bytes' => 0,
    ]);
    foreach ((array) $rows as $row) {
        $name = $row['TABLE_NAME'];
        if (strpos($name, $prefix) !== 0) continue;
        $suffix = substr($name, strlen($prefix));
        if ($main_site_prefix && preg_match('/^[0-9]+_/', $suffix)) continue;
        if (isset($core[$name])) {
            $class = 'wordpress_core';
        } elseif (preg_match('/^(?:wc|woocommerce|actionscheduler)_/', $suffix)) {
            $class = 'protected_integration_namespace';
        } else {
            $class = 'unknown';
        }
        $classes[$class]['tables']++;
        $classes[$class]['allocated_bytes_estimate'] += (int) $row['DATA_LENGTH'] + (int) $row['INDEX_LENGTH'];
        $classes[$class]['largest_engine_reported_free_bytes'] = max(
            $classes[$class]['largest_engine_reported_free_bytes'], (int) $row['DATA_FREE']
        );
    }
    return $classes;
}

function wpbb_database_scheduled_hooks() {
    $hooks = [];
    $events = 0;
    foreach ((array) _get_cron_array() as $bucket) {
        foreach ((array) $bucket as $hook => $scheduled) {
            $hooks[$hook] = true;
            $events += count((array) $scheduled);
        }
    }
    $without_callback = 0;
    foreach ($hooks as $hook => $_) {
        $without_callback += (int) !has_action($hook);
    }
    return ['events' => $events, 'hooks' => count($hooks),
            'hooks_without_callback_in_this_context' => $without_callback];
}

/** Collect a bounded, read-only preview without exporting option names or values. */
function wpbb_database_transient_preview($limit) {
    global $wpdb;
    $options = $wpdb->options;
    if (!is_int($limit) || $limit < 1 || $limit > 200 || !preg_match('/^[a-zA-Z0-9_]+$/D', $options)) {
        return null;
    }
    $as_of = time();
    $timeout_prefix = '_transient_timeout_';
    $previous = $wpdb->suppress_errors(true);
    try {
        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
            "SELECT expiry.option_id AS timeout_id, value_row.option_id AS value_id,
              SUBSTRING(expiry.option_name, %d) AS transient_key,
              CAST(expiry.option_value AS UNSIGNED) AS expiry_timestamp,
              OCTET_LENGTH(expiry.option_value) + COALESCE(OCTET_LENGTH(value_row.option_value), 0) AS value_bytes
            FROM %i expiry
            LEFT JOIN %i value_row
              ON value_row.option_name = CONCAT('_transient_', SUBSTRING(expiry.option_name, %d))
            WHERE expiry.option_name LIKE %s AND expiry.option_name <> %s
              AND expiry.option_value REGEXP '^[0-9]{1,10}$' AND CAST(expiry.option_value AS UNSIGNED) < %d
            ORDER BY expiry.option_id LIMIT %d",
            strlen($timeout_prefix) + 1, $options, $options, strlen($timeout_prefix) + 1, $wpdb->esc_like($timeout_prefix) . '%',
            $timeout_prefix, $as_of, $limit + 1
        ), ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) return null;
    } finally {
        $wpdb->suppress_errors($previous);
    }
    $records = [];
    $value_records = 0;
    $bytes = 0;
    $ownership_counts = ['protected_integration_namespace' => 0, 'unresolved' => 0];
    foreach (array_slice($rows, 0, $limit) as $row) {
        $value_records += (int) ($row['value_id'] !== null);
        $bytes += (int) $row['value_bytes'];
        $protected = preg_match('/^(?:wc|woocommerce|actionscheduler)_/i', $row['transient_key']);
        $ownership = $protected ? 'protected_integration_namespace' : 'unresolved';
        $ownership_counts[$ownership]++;
        $records[] = [
            'timeout_id' => (int) $row['timeout_id'],
            'value_id' => $row['value_id'] === null ? null : (int) $row['value_id'],
            'expiry_timestamp' => (int) $row['expiry_timestamp'],
            'value_bytes' => (int) $row['value_bytes'],
            'ownership' => $ownership,
        ];
    }
    return [
        'as_of_utc' => gmdate('c', $as_of), 'site_scope' => 'current_site',
        'storage' => 'database', 'persistent_object_cache' => (bool) wp_using_ext_object_cache(),
        'timeout_records' => count($records), 'matching_value_records' => $value_records,
        'inspected_records' => count($records) + $value_records, 'deletion_eligible_records' => 0,
        'ownership_timeout_counts' => $ownership_counts,
        'stored_value_bytes_estimate' => $bytes, 'more_records_exist' => count($rows) > $limit,
        'records' => $records,
    ];
}

function wpbb_database_findings($health) {
    $rows = [];
    $autoload = $health['autoload'] ?? null;
    if ($autoload && $autoload['value_bytes'] >= $autoload['site_health_limit_bytes']) {
        $rows[] = [
            'kind' => 'Autoload payload', 'target' => 'Options loaded with WordPress',
            'evidence' => $autoload, 'risk' => 'Changing autoload can add queries or affect integrations.',
            'proposed_test' => 'Identify active consumers, then compare cache and request costs in a disposable copy.',
        ];
    }
    $expired = $health['expired_transients'] ?? null;
    if ($expired && $expired['timeout_records'] > 0) {
        $rows[] = [
            'kind' => 'Expired transient inventory', 'target' => 'Stored transient timeouts and matching values',
            'evidence' => $expired, 'risk' => 'Active code may renew a transient before a cleanup runs.',
            'proposed_test' => 'Recheck expiry and ownership against an exact dry run and verify backup restoration.',
        ];
    }
    $revisions = $health['revisions'] ?? null;
    if ($revisions && $revisions['records'] > 0) {
        $rows[] = [
            'kind' => 'Revision retention review', 'target' => 'Saved content revisions',
            'evidence' => $revisions, 'risk' => 'Revisions may be needed for editorial and business recovery.',
            'proposed_test' => 'Confirm retention requirements and estimate eligible revisions in a disposable copy.',
        ];
    }
    $relationships = $health['postmeta_sample'] ?? null;
    if ($relationships && $relationships['missing_parent'] > 0) {
        $rows[] = [
            'kind' => 'Metadata relationship review', 'target' => 'Sampled post metadata with missing parents',
            'evidence' => $relationships, 'risk' => 'Parent absence is a structural observation. Ownership needs review.',
            'proposed_test' => 'Check the complete relation and verify the component and site context in a disposable copy.',
        ];
    }
    $ownership = $health['ownership'] ?? null;
    $unknown = $ownership ? ['tables' => $ownership['groups']['unidentified'] ?? 0, 'limited' => $ownership['limited']]
        : ($health['tables']['unknown'] ?? null);
    if ($unknown && $unknown['tables'] > 0) {
        $rows[] = [
            'kind' => 'Table ownership review', 'target' => 'Tables with unresolved ownership',
            'evidence' => $unknown, 'risk' => 'These tables can support active extensions and external integrations.',
            'proposed_test' => 'Verify exact source and runtime references before estimating any correction.',
        ];
    }
    $scheduled = $health['scheduled_hooks'] ?? null;
    if ($scheduled && $scheduled['hooks_without_callback_in_this_context'] > 0) {
        $rows[] = [
            'kind' => 'Scheduled hook review', 'target' => 'Hooks without callbacks in the diagnostic context',
            'evidence' => $scheduled, 'risk' => 'Scheduled callbacks can be registered only during cron or another request.',
            'proposed_test' => 'Compare callback registration in isolated frontend, admin and cron contexts.',
        ];
    }
    return $rows;
}

function wpbb_database_health_panel($health) {
    if (!$health) return;
    $autoload = $health['autoload'] ?? null;
    $expired = $health['expired_transients'] ?? null;
    $revisions = $health['revisions'] ?? null;
    $ownership = $health['ownership'] ?? null;
    $unknown = $ownership ? ['tables' => $ownership['groups']['unidentified'] ?? 0] : ($health['tables']['unknown'] ?? null);
    $sample = $health['postmeta_sample'] ?? null;
    echo '<div class="wpbb-panel"><h2>Database health</h2>';
    wpbb_rows(['Observation', 'Measured quantity'], [
        ['Autoloaded option values', $autoload ? size_format($autoload['value_bytes']) : 'Unavailable'],
        ['Expired transient timeout records', $expired ? number_format_i18n($expired['timeout_records']) : 'Unavailable'],
        ['Saved content revisions', $revisions ? number_format_i18n($revisions['records']) : 'Unavailable'],
        ['Tables with unresolved ownership', $unknown ? number_format_i18n($unknown['tables']) : 'Unavailable'],
        ['Missing parents in post metadata sample', $sample ? number_format_i18n($sample['missing_parent']) : 'Unavailable'],
    ]);
    echo '<p>These records describe stored data. Performance impact needs a separate experiment.</p></div>';
}

/** Use the same saved ownership inspection in the dashboard and downloads. */
function wpbb_database_ownership_summary($report) {
    $ownership = $report['database_ownership'] ?? [];
    $labels = [
        'wordpress_core' => 'WordPress core', 'woocommerce' => 'WooCommerce', 'shared' => 'Shared',
        'active_plugin' => 'Active plugin association', 'inactive_plugin' => 'Inactive plugin association',
        'possible_residual' => 'Possible residual', 'unidentified' => 'Unidentified',
    ];
    if (isset($ownership['counts']) && is_array($ownership['counts'])) {
        $groups = [];
        foreach ($labels as $key => $label) {
            $value = $ownership['counts'][$label] ?? 0;
            if (is_int($value) && $value >= 0) $groups[$key] = $value;
        }
        return ['scope' => 'reviewed_table_sample', 'limited' => ($ownership['limited'] ?? null) === true,
            'groups' => $groups, 'labels' => $labels];
    }
    $legacy = $report['database_health']['tables'] ?? [];
    $groups = [];
    foreach (['wordpress_core' => 'wordpress_core', 'protected_integration' => 'protected_integration_namespace',
        'unidentified' => 'unknown'] as $group => $source) {
        $value = $legacy[$source]['tables'] ?? null;
        if (is_int($value) && $value >= 0) $groups[$group] = $value;
    }
    $labels['protected_integration'] = 'Protected integration namespace';
    return $groups ? ['scope' => 'earlier_namespace_sample', 'limited' => null, 'groups' => $groups, 'labels' => $labels] : null;
}

/** Corroborate schema families with the current inventory and exact observed table names. */
function wpbb_database_ownership($plugins) {
    global $wpdb;
    $prefix = $wpdb->prefix;
    $tables = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
        "SELECT TABLE_NAME, TABLE_ROWS, DATA_LENGTH + INDEX_LENGTH AS allocated
        FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME LIMIT 501",
        $wpdb->esc_like($prefix) . '%'
    ), ARRAY_A);
    if (!is_array($tables) || $wpdb->last_error) return [];
    // Extensions can append to wpdb's table registry. Match known core properties only.
    $core = array_fill_keys([
        $wpdb->posts, $wpdb->comments, $wpdb->links, $wpdb->options, $wpdb->postmeta,
        $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->termmeta,
        $wpdb->commentmeta, $wpdb->users, $wpdb->usermeta,
    ], true);
    if (is_multisite()) {
        $core += array_fill_keys([$wpdb->blogs, $wpdb->blogmeta, $wpdb->signups,
            $wpdb->site, $wpdb->sitemeta, $wpdb->registration_log], true);
    }
    $woo = [];
    if (is_callable(['WC_Install', 'get_tables'])) {
        foreach (WC_Install::get_tables() as $name) {
            if (strpos($name, $prefix . 'wc_') === 0 || strpos($name, $prefix . 'woocommerce_') === 0) {
                $woo[$name] = true;
            }
        }
    }
    $inventory = [];
    foreach ($plugins as $plugin) {
        $slug = dirname($plugin['file']);
        if (!isset($inventory[$slug]) || $plugin['active']) $inventory[$slug] = $plugin;
    }
    $families = [
        'elementor-pro' => ['e_notes', 'e_notes_users_relations', 'e_submissions', 'e_submissions_values', 'e_submissions_actions_log'],
        'elementor' => ['e_events'],
        'the-events-calendar' => ['tec_events', 'tec_occurrences', 'tec_kv_cache', 'shepherd_tec_tasks', 'stellarwp_tec_migration_executions', 'stellarwp_tec_migration_logs'],
        'wp-store-locator' => ['wpsl_themes', 'wpsl_nominatim_cache'],
        'woo-bulk-editor' => ['woobe_history', 'woobe_history_bulk'],
        'redirection' => ['redirection_404', 'redirection_groups', 'redirection_items', 'redirection_logs'],
        'seo-by-rank-math' => ['rank_math_404_logs', 'rank_math_internal_links', 'rank_math_internal_meta', 'rank_math_redirections', 'rank_math_redirections_cache'],
        'woo-discount-rules' => ['wdr_order_discounts', 'wdr_order_item_discounts', 'wdr_rules'],
        'code-snippets' => ['snippets'],
        'google-listings-and-ads' => ['gla_attribute_mapping_rules', 'gla_budget_recommendations', 'gla_merchant_issues',
            'gla_merchant_price_benchmarks', 'gla_shipping_rates', 'gla_shipping_times'],
        'mailchimp-for-woocommerce' => ['mailchimp_carts', 'mailchimp_jobs'],
        'revslider' => ['revslider_css', 'revslider_layer_animations', 'revslider_navigations',
            'revslider_sliders', 'revslider_slides', 'revslider_static_slides'],
        'shortpixel-image-optimiser' => ['shortpixel_aipostmeta', 'shortpixel_folders',
            'shortpixel_meta', 'shortpixel_postmeta', 'shortpixel_queue'],
        'woo-cart-abandonment-recovery' => ['cartflows_ca_cart_abandonment', 'cartflows_ca_email_history',
            'cartflows_ca_email_templates', 'cartflows_ca_email_templates_meta', 'cartflows_ca_out_of_stock_notifications'],
        'woo-coupon-usage' => ['wcusage_activity', 'wcusage_api_keys', 'wcusage_clicks', 'wcusage_register'],
        'woocommerce-wholesale-payments' => ['wpay_invoices'],
        'woocommerce-wholesale-prices-premium' => ['wwpp_wholesale_role_automation_changes'],
        'wp-mail-smtp' => ['wpmailsmtp_debug_events', 'wpmailsmtp_tasks_meta'],
    ];
    $residual = [
        'wordfence' => ['Wordfence', ['wfauditevents', 'wfblockediplog', 'wfblocks7', 'wfconfig', 'wfcrawlers', 'wffilechanges', 'wffilemods',
            'wfhits', 'wfhoover', 'wfissues', 'wfknownfilelist', 'wflivetraffichuman', 'wflocs', 'wflogins', 'wfls_2fa_secrets',
            'wfls_role_counts', 'wfls_settings', 'wfnotifications', 'wfpendingissues', 'wfpklist_template_data', 'wfreversecache',
            'wfsecurityevents', 'wfsnipcache', 'wfstatus', 'wftrafficrates', 'wfwaffailures']],
        'wp-rocket' => ['WP Rocket', ['wpr_above_the_fold', 'wpr_lazy_render_content', 'wpr_performance_monitoring',
            'wpr_preconnect_external_domains', 'wpr_preload_fonts', 'wpr_rocket_cache', 'wpr_rucss_used_css']],
        'wordpress-seo' => ['Yoast SEO', ['yoast_indexable', 'yoast_indexable_hierarchy', 'yoast_migrations',
            'yoast_primary_term', 'yoast_seo_links']],
        'compressx' => ['CompressX', ['compressx_files_opt_meta']],
        'advanced-coupons-for-woocommerce-free' => ['Advanced Coupons', ['acfw_store_credits']],
    ];
    $owner_by_suffix = [];
    foreach ($families as $slug => $suffixes) {
        foreach ($suffixes as $suffix) $owner_by_suffix[$suffix] = $slug;
    }
    $residual_by_suffix = [];
    foreach ($residual as $slug => [$name, $suffixes]) {
        foreach ($suffixes as $suffix) $residual_by_suffix[$suffix] = [$slug, $name];
    }
    $out = [];
    $counts = [];
    $residual_tables = [];
    $main_site_prefix = is_multisite() && $prefix === $wpdb->base_prefix;
    foreach (array_slice($tables, 0, 500) as $row) {
        $table = $row['TABLE_NAME'];
        if (strpos($table, $prefix) !== 0) continue;
        $suffix = substr($table, strlen($prefix));
        if ($main_site_prefix && preg_match('/^[0-9]+_/', $suffix)) continue;
        $owner = $owner_by_suffix[$suffix] ?? null;
        if ($owner === null && strpos($suffix, 'wpforms_') === 0) $owner = 'wpforms';
        if ($owner === null && strpos($suffix, 'rank_math_') === 0) $owner = 'seo-by-rank-math';
        $entry = $inventory[$owner] ?? null;
        if (isset($core[$table])) {
            [$group, $name, $basis] = ['WordPress core', 'WordPress', 'Registered core table'];
        } elseif (in_array($suffix, ['actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs'], true)) {
            [$group, $name, $basis] = ['Shared', 'Action Scheduler', 'Known shared scheduler schema'];
        } elseif ($suffix === 'jetpack_sync_queue' && (isset($inventory['jetpack-boost']) || isset($inventory['woocommerce-payments']))) {
            [$group, $name, $basis] = ['Shared', 'Jetpack Sync', 'Known shared sync queue and installed integration'];
        } elseif (isset($woo[$table])) {
            [$group, $name, $basis] = ['WooCommerce', 'WooCommerce', 'WooCommerce table registry'];
        } elseif ($entry) {
            $group = $entry['active'] ? 'Active plugin association' : 'Inactive plugin association';
            $name = $entry['name'];
            $basis = isset($owner_by_suffix[$suffix]) ? 'Known table name and installed component' : 'Namespace and installed component';
        } elseif (isset($residual_by_suffix[$suffix])) {
            [$slug, $name] = $residual_by_suffix[$suffix];
            $entry = $inventory[$slug] ?? null;
            $group = $entry ? ($entry['active'] ? 'Active plugin association' : 'Inactive plugin association') : 'Possible residual';
            $basis = 'Known schema name; current consumers need verification';
            if (!$entry) $residual_tables[$slug][] = ['table' => $table, 'bytes' => (int) $row['allocated']];
        } else {
            [$group, $name, $basis] = ['Unidentified', 'Unresolved', 'No matching registered table or reviewed schema'];
        }
        $counts[$group] = ($counts[$group] ?? 0) + 1;
        $out[] = [$suffix, $name, $group, $basis, (int) $row['TABLE_ROWS'], (int) $row['allocated']];
    }
    $known_options = [
        'wordfence_version' => 'Wordfence', 'wordfence_lastSync' => 'Wordfence',
        'wp_rocket_settings' => 'WP Rocket', 'wp_rocket_version' => 'WP Rocket',
    ];
    $options = [];
    [$first, $second, $third, $fourth] = array_keys($known_options);
    $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh diagnostic database evidence.
        "SELECT option_name, OCTET_LENGTH(option_value) AS value_bytes FROM %i
        WHERE option_name IN (%s, %s, %s, %s)", $wpdb->options, $first, $second, $third, $fourth
    ), ARRAY_A);
    foreach ((array) $rows as $row) {
        if (isset($known_options[$row['option_name']])) {
            $options[] = [$row['option_name'], $known_options[$row['option_name']], (int) $row['value_bytes']];
        }
    }
    return ['counts' => $counts, 'tables' => $out, 'limited' => count($tables) > 500,
        'known_options' => $options, 'residual_tables' => $residual_tables];
}
