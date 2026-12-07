<?php
if (!defined('ABSPATH')) exit;

const WPBB_MAINTENANCE_JOURNAL = 'wpbb_database_maintenance_journal';
const WPBB_MAINTENANCE_PREFIXES = ['wpbb_content_profile_', 'wpbb_native_browser_'];
const WPBB_MAINTENANCE_LIMIT = 10;

function wpbb_database_maintenance_table() {
    global $wpdb;
    if (is_multisite() || wp_using_ext_object_cache()) return null;
    $table = wpbb_database_table_name($wpdb->options);
    if (!$table) return null;
    $engine = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
        $wpdb->options
    ));
    return $engine === 'InnoDB' && (int) $wpdb->get_var('SELECT @@autocommit') === 1 ? $table : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
}

/** Reserve cleanup for exact transient namespaces written exclusively by GTG AdminLogic. */
function wpbb_database_maintenance_rows($table) {
    global $wpdb;
    $timeout = '_transient_timeout_';
    $prefixes = array_map(static function ($prefix) use ($wpdb, $timeout) {
        return $wpdb->esc_like($timeout . $prefix) . '%';
    }, WPBB_MAINTENANCE_PREFIXES);
    $as_of = time() - MINUTE_IN_SECONDS;
    $candidates = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
        "SELECT expiry.option_name AS expiry_name, payload.option_name AS payload_name
        FROM %i expiry JOIN %i payload
            ON payload.option_name = CONCAT('_transient_', SUBSTRING(expiry.option_name, %d))
        WHERE (expiry.option_name LIKE %s OR expiry.option_name LIKE %s)
            AND expiry.option_value REGEXP '^[0-9]{10}$' AND CAST(expiry.option_value AS UNSIGNED) < %d
            AND expiry.autoload IN ('off', 'no') AND payload.autoload IN ('off', 'no')
            AND OCTET_LENGTH(payload.option_value) <= 4096
        ORDER BY expiry.option_id LIMIT %d",
        $table, $table, strlen($timeout) + 1, $prefixes[0], $prefixes[1], $as_of, WPBB_MAINTENANCE_LIMIT * 2
    ), ARRAY_A);
    if ($wpdb->last_error || !is_array($candidates)) return null;
    $rows = [];
    foreach ($candidates as $candidate) {
        $suffix = substr($candidate['expiry_name'], strlen($timeout));
        if (!preg_match('/^(?:wpbb_content_profile_|wpbb_native_browser_)[a-f0-9]{32}$/D', $suffix)
            || $candidate['payload_name'] !== '_transient_' . $suffix) continue;
        $pair = wpbb_database_maintenance_pair($table, $candidate['expiry_name'], $candidate['payload_name']);
        if ($pair === null) return null;
        if (count($pair) !== 2 || !wpbb_database_maintenance_eligible($pair, $as_of)) continue;
        $rows[] = $pair;
        if (count($rows) >= WPBB_MAINTENANCE_LIMIT) break;
    }
    return $rows;
}

function wpbb_database_maintenance_pair($table, $timeout, $payload, $ids = []) {
    global $wpdb;
    if ($ids) {
        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
            "SELECT option_id, option_name, option_value, autoload FROM %i
            WHERE option_name IN (%s, %s) OR option_id IN (%d, %d) ORDER BY option_id FOR UPDATE",
            $table, $timeout, $payload, $ids[0], $ids[1]
        ), ARRAY_A);
    } else {
        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
            "SELECT option_id, option_name, option_value, autoload FROM %i
            WHERE option_name IN (%s, %s) ORDER BY option_id", $table, $timeout, $payload
        ), ARRAY_A);
    }
    return is_array($rows) && !$wpdb->last_error ? $rows : null;
}

function wpbb_database_maintenance_eligible($pair, $cutoff) {
    $names = array_column($pair, null, 'option_name');
    if (count($names) !== 2) return false;
    foreach ($names as $name => $row) {
        if (!in_array($row['autoload'], ['off', 'no'], true) || strlen($row['option_value']) > 4096) return false;
    }
    foreach ($names as $name => $row) {
        if (!preg_match('/^_transient_timeout_((?:wpbb_content_profile_|wpbb_native_browser_)[a-f0-9]{32})$/D', $name, $match)) continue;
        return isset($names['_transient_' . $match[1]]) && preg_match('/^[0-9]{10}$/D', $row['option_value'])
            && (int) $row['option_value'] < $cutoff;
    }
    return false;
}

function wpbb_database_maintenance_digest($rows) {
    return hash_hmac('sha256', serialize($rows), wp_salt('auth'));
}

function wpbb_database_maintenance_preview() {
    $table = wpbb_database_maintenance_table();
    $rows = $table ? wpbb_database_maintenance_rows($table) : null;
    if ($rows === null) return null;
    $bytes = 0;
    foreach ($rows as $pair) $bytes += array_sum(array_map('strlen', array_column($pair, 'option_value')));
    return ['pairs' => count($rows), 'bytes' => $bytes, 'digest' => wpbb_database_maintenance_digest($rows), 'stamp' => time()];
}

function wpbb_database_maintenance_apply($table, $digest, $stamp) {
    $rows = wpbb_database_maintenance_rows($table);
    if (!$rows || !hash_equals(wpbb_database_maintenance_digest($rows), $digest)) return false;
    return wpbb_database_maintenance_change($table, $rows, $digest, $stamp, false);
}

function wpbb_database_maintenance_restore($table, $digest) {
    $record = get_option(WPBB_MAINTENANCE_JOURNAL, []);
    if (($record['state'] ?? null) !== 'removed' || !is_string($record['digest'] ?? null)
        || !hash_equals($record['digest'], $digest)) return false;
    $rows = $record['rows'];
    $integrity = $record['integrity'] ?? null;
    if (!$rows || ($integrity !== null ? !hash_equals($integrity, hash('sha256', serialize($rows)))
        : !hash_equals(wpbb_database_maintenance_digest($rows), $digest))) return false;
    return wpbb_database_maintenance_change($table, $rows, $digest, (int) $record['preview'], true);
}

function wpbb_database_maintenance_change($table, $rows, $digest, $stamp, $restore) {
    global $wpdb;
    add_option(WPBB_MAINTENANCE_JOURNAL, [], '', false);
    $connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
    if ($connection <= 0 || $wpdb->query('START TRANSACTION') === false) return false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic state or transaction access requires the current database revision, not a cached option.
    $committed = false;
    $names = [];
    try {
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE", // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic state or transaction access requires the current database revision, not a cached option.
            $table, WPBB_MAINTENANCE_JOURNAL));
        $old = maybe_unserialize($raw);
        if (!is_array($old) || ($restore ? ($old['state'] ?? '') !== 'removed' || $old['digest'] !== $digest
            : ($old['state'] ?? '') === 'removed' || ($old['digest'] ?? '') === $digest)) return false;
        foreach ($rows as $pair) {
            if (count($pair) !== 2 || !wpbb_database_maintenance_eligible($pair, $stamp - MINUTE_IN_SECONDS)) return false;
            $pair_names = array_column($pair, 'option_name');
            $ids = array_map('intval', array_column($pair, 'option_id'));
            $live = wpbb_database_maintenance_pair($table, $pair_names[0], $pair_names[1], $ids);
            if ($restore) {
                if ($live !== []) return false;
                foreach ($pair as $row) {
                    // WordPress can reconnect and retry a query. A new connection cannot write outside this transaction.
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Transactional restore and deletion must retain connection and row guards; WordPress option APIs cannot express this transaction.
                    if ($wpdb->query($wpdb->prepare("INSERT INTO %i (option_id, option_name, option_value, autoload)
                        SELECT %d, %s, %s, %s WHERE CONNECTION_ID() = %d", $table, (int) $row['option_id'], $row['option_name'],
                        $row['option_value'], $row['autoload'], $connection)) !== 1) return false;
                }
            } else {
                if ($live !== $pair) return false;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Transactional restore and deletion must retain connection and row guards; WordPress option APIs cannot express this transaction.
                if ($wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_id IN (%d, %d)
                    AND CONNECTION_ID() = %d", $table, $ids[0], $ids[1], $connection)) !== 2) return false;
            }
            $verified = wpbb_database_maintenance_pair($table, $pair_names[0], $pair_names[1], $ids);
            if ($verified !== ($restore ? $pair : [])) return false;
            $names = array_merge($names, $pair_names);
        }
        $journal = ['state' => $restore ? 'restored' : 'removed', 'digest' => $digest, 'preview' => $stamp,
            'pairs' => count($rows), 'changed' => time(), 'rows' => $restore ? [] : $rows];
        if (!$restore) $journal['integrity'] = hash('sha256', serialize($rows));
        $encoded = serialize($journal);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Transactional restore and deletion must retain connection and row guards; WordPress option APIs cannot express this transaction.
        if ($wpdb->query($wpdb->prepare("UPDATE %i SET option_value = %s WHERE option_name = %s
            AND BINARY option_value = BINARY %s AND CONNECTION_ID() = %d",
            $table, $encoded, WPBB_MAINTENANCE_JOURNAL, $raw, $connection)) !== 1 || $wpdb->query('COMMIT') === false) return false;
        $committed = true;
    } finally {
        if (!$committed) $wpdb->query('ROLLBACK'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic state or transaction access requires the current database revision, not a cached option.
    }
    foreach ($names as $name) wp_cache_delete($name, 'options');
    wpbb_admin_option_invalidate(WPBB_MAINTENANCE_JOURNAL);
    return wpbb_admin_option_raw(WPBB_MAINTENANCE_JOURNAL) === $encoded;
}

function wpbb_database_maintenance_post() {
    $action = is_string($_POST['operation'] ?? null) ? wp_unslash($_POST['operation']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $digest = is_string($_POST['digest'] ?? null) ? wp_unslash($_POST['digest']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action; Exact scalar input is checked by the surrounding strict allowlist, format, type, origin or signature validation; normalization must not change signed bytes or identifiers.
    $stamp = is_string($_POST['stamp'] ?? null) ? sanitize_text_field(wp_unslash($_POST['stamp'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Administrator capability, method and action-specific nonce checked by wpbb_dashboard_post_allowed before state mutation; selector fields may be needed to derive nonce action.
    if (!in_array($action, ['apply', 'restore'], true) || !preg_match('/^[a-f0-9]{64}$/D', $digest)
        || !preg_match('/^[0-9]{10}$/D', $stamp)
        || !wpbb_dashboard_post_allowed("wpbb_maintenance_{$action}_{$digest}_{$stamp}")) {
        wp_die('Forbidden', '', ['response' => 403]);
    }
    global $wpdb;
    $previous = $wpdb->suppress_errors(true);
    try {
        $table = wpbb_database_maintenance_table();
        $success = $table && ($action === 'restore' ? wpbb_database_maintenance_restore($table, $digest)
            : (int) $stamp >= time() - 300 && (int) $stamp <= time() && wpbb_database_maintenance_apply($table, $digest, (int) $stamp));
    } finally {
        $wpdb->suppress_errors($previous);
    }
    if (!$success) wp_die('The maintenance could not complete safely. Refresh the preview or review the recovery status.', '',
        ['response' => 409, 'back_link' => true]);
    wp_safe_redirect(wpbb_dashboard_url('database'));
    exit;
}
add_action('admin_post_wpbb_database_maintenance', 'wpbb_database_maintenance_post');

function wpbb_database_maintenance_form($action, $digest, $stamp) {
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
        . '<input type="hidden" name="action" value="wpbb_database_maintenance">'
        . '<input type="hidden" name="operation" value="' . esc_attr($action) . '">'
        . '<input type="hidden" name="digest" value="' . esc_attr($digest) . '">'
        . '<input type="hidden" name="stamp" value="' . esc_attr($stamp) . '">';
    wp_nonce_field("wpbb_maintenance_{$action}_{$digest}_{$stamp}");
    submit_button($action === 'apply' ? 'Approve cleanup of these records' : 'Restore the removed records', 'secondary', 'submit', false);
    echo '</form>';
}

function wpbb_database_maintenance_view($show_preview) {
    echo '<section class="wpbb-panel"><h2>Clean up expired GTG AdminLogic test records</h2>';
    echo '<p>Cleanup covers expired GTG AdminLogic test records in matching pairs. WordPress content, store data and other integrations stay protected.</p>';
    $journal = get_option(WPBB_MAINTENANCE_JOURNAL, []);
    if (($journal['state'] ?? null) === 'removed') {
        echo '<p role="status">' . esc_html(sprintf('%d pairs were removed and verified. A local recovery copy is available.', $journal['pairs'])) . '</p>';
        wpbb_database_maintenance_form('restore', $journal['digest'], (string) time());
    } elseif ($show_preview) {
        $preview = wpbb_database_maintenance_preview();
        if ($preview === null) {
            echo '<p>Cleanup requires a supported single-site database using InnoDB and the standard WordPress transient store.</p>';
        } elseif ($preview['pairs'] === 0) {
            echo '<p>No expired GTG AdminLogic test record pairs qualify for cleanup.</p>';
        } else {
            echo '<p>' . esc_html(sprintf('%d expired record pairs (%s). GTG AdminLogic will store a local copy of these exact records for recovery.',
                $preview['pairs'], size_format($preview['bytes'], 1))) . '</p>';
            wpbb_database_maintenance_form('apply', $preview['digest'], (string) $preview['stamp']);
        }
    } else {
        if (($journal['state'] ?? null) === 'restored') echo '<p role="status">The removed records were restored and verified.</p>';
        echo '<p><a class="button" href="' . esc_url(wpbb_dashboard_url('database', [
            'maintenance' => wp_create_nonce('wpbb_database_maintenance_preview'),
        ])) . '">Preview GTG AdminLogic cleanup</a></p>';
    }
    echo '</section>';
}
