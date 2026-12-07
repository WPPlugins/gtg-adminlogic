<?php
if (!defined('ABSPATH')) exit;

/** Validate the same bounded correction format on both sides of the signed request. */
function wpbb_lab_plan($plan, $allow_baseline_only = false) {
    if (!is_array($plan)
        || !is_string($plan['path'] ?? null)
        || !preg_match('~^/(?:[a-z0-9_-]+/)*[a-z0-9_-]*$~Di', $plan['path'])) return null;
    if ($allow_baseline_only && ($plan['baseline_only'] ?? null) === true && count($plan) === 2) {
        return ['path' => $plan['path'], 'plugins' => [], 'callbacks' => [], 'scripts' => [], 'styles' => []];
    }
    if (array_diff(array_keys($plan), ['path', 'plugins', 'callbacks', 'scripts', 'styles'])) return null;
    $normalized = ['path' => $plan['path']];
    $patterns = [
        'plugins' => '~^(?:[a-z0-9_.-]+/)?[a-z0-9_.-]+\.php$~Di',
        'scripts' => '~^[a-z0-9_.-]+$~Di',
        'styles' => '~^[a-z0-9_.-]+$~Di',
    ];
    foreach ($patterns as $kind => $pattern) {
        $items = $plan[$kind] ?? [];
        if (!is_array($items) || array_values($items) !== $items || count($items) > 10) return null;
        foreach ($items as $item) {
            if (!is_string($item) || strlen($item) > 160 || !preg_match($pattern, $item)
                || strpos($item, '..') !== false) return null;
        }
        $normalized[$kind] = array_values(array_unique($items));
    }
    $protected_plugins = [
        'gtg-blackbox-lite/wpblackbox.php', 'gtg-blackbox/wpblackbox.php',
        'wpblackbox/wpblackbox.php', 'gtg-adminlogic/wpblackbox.php', 'gtg-adminlogic-pro/wpblackbox.php', 'woocommerce/woocommerce.php',
    ];
    if (array_intersect($normalized['plugins'], $protected_plugins)) return null;
    $normalized['callbacks'] = $plan['callbacks'] ?? [];
    if (!is_array($normalized['callbacks']) || array_values($normalized['callbacks']) !== $normalized['callbacks']
        || count($normalized['callbacks']) > 10) return null;
    foreach ($normalized['callbacks'] as $callback) {
        if (!is_array($callback) || count($callback) !== 3 || !is_int($callback['priority'] ?? null)
            || !is_string($callback['hook'] ?? null) || !preg_match('/^[a-z0-9_.:\/-]{1,100}$/Di', $callback['hook'])
            || in_array($callback['hook'], ['all', 'shutdown', 'send_headers', 'option_active_plugins'], true)
            || !is_string($callback['name'] ?? null)
            || !preg_match('/^[a-z_][a-z0-9_\\\\]*(?:::[a-z_][a-z0-9_]*)?$/Di', $callback['name'])
            || strlen($callback['name']) > 160 || stripos($callback['name'], 'wpbb_') === 0) return null;
    }
    return array_filter(array_slice($normalized, 1)) ? $normalized : null;
}

function wpbb_lab_callback_name($callable) {
    if (is_string($callable)) return $callable;
    if (is_array($callable) && count($callable) === 2) {
        $class = is_object($callable[0]) ? get_class($callable[0]) : $callable[0];
        return $class . '::' . $callable[1];
    }
    return '';
}

/** Return all handles required by the given roots, following aliases and cycles once. */
function wpbb_lab_asset_dependencies($registry, $roots) {
    $seen = array_fill_keys($roots, true);
    $required = [];
    while ($roots) {
        $handle = array_pop($roots);
        foreach ($registry->registered[$handle]->deps ?? [] as $dependency) {
            $required[$dependency] = true;
            if (!isset($seen[$dependency])) {
                $seen[$dependency] = true;
                $roots[] = $dependency;
            }
        }
    }
    return $required;
}

function wpbb_lab_asset_has_inline($registry, $handle) {
    return $registry->get_data($handle, 'before') || $registry->get_data($handle, 'after')
        || $registry->get_data($handle, 'data') || !empty($registry->registered[$handle]->textdomain);
}

function wpbb_lab_dequeue_assets($registry, $kind, $targets, &$observed) {
    $queued_targets = array_intersect($targets, $registry->queue);
    if (!$queued_targets) return;
    $kept = array_diff(array_merge($registry->queue, $registry->done), $queued_targets);
    $required = wpbb_lab_asset_dependencies($registry, $kept);
    // A protected target can itself depend on another target in the same plan.
    foreach ($queued_targets as $handle) {
        if (wpbb_lab_asset_has_inline($registry, $handle) || $registry->get_data($handle, 'module_dependencies')) {
            $required[$handle] = true;
            $required += wpbb_lab_asset_dependencies($registry, [$handle]);
        }
    }
    foreach ($queued_targets as $handle) {
        if (isset($required[$handle])) {
            $observed['protected_assets'][$kind][$handle] = true;
            continue;
        }
        $registry->dequeue($handle);
        $observed[$kind][$handle] = true;
    }
}

function wpbb_lab_plan_hooks($plan, $exclude, &$observed) {
    if ($exclude && $plan['plugins']) {
        add_filter('option_active_plugins', static function ($plugins) use ($plan) {
            return array_values(array_diff($plugins, $plan['plugins']));
        }, PHP_INT_MAX);
    }
    if ($plan['callbacks']) {
        add_action('all', static function ($hook) use ($plan, $exclude, &$observed) {
            global $wp_filter;
            foreach ($plan['callbacks'] as $index => $target) {
                if ($target['hook'] !== $hook) continue;
                $matches = [];
                foreach ($wp_filter[$hook]->callbacks[$target['priority']] ?? [] as $entry) {
                    if (strcasecmp(wpbb_lab_callback_name($entry['function']), $target['name']) === 0) {
                        $matches[] = $entry['function'];
                    }
                }
                if (count($matches) > 1) $observed['ambiguous'] = true;
                if (count($matches) !== 1) continue;
                $observed['callbacks'][$index] = !$exclude
                    || remove_filter($hook, $matches[0], $target['priority']);
            }
        }, PHP_INT_MAX);
    }
    if ($exclude && $plan['scripts']) {
        $scripts = static function () use ($plan, &$observed) {
            wpbb_lab_dequeue_assets(wp_scripts(), 'scripts', $plan['scripts'], $observed);
        };
        add_action('wp_print_scripts', $scripts, PHP_INT_MAX);
        add_action('wp_print_footer_scripts', $scripts, 9);
    }
    if ($exclude && $plan['styles']) {
        $styles = static function () use ($plan, &$observed) {
            wpbb_lab_dequeue_assets(wp_styles(), 'styles', $plan['styles'], $observed);
        };
        add_action('wp_print_styles', $styles, PHP_INT_MAX);
        add_action('wp_print_footer_scripts', $styles, 9);
    }
}

function wpbb_lab_plan_proof($plan, $exclude, $observed) {
    if (!empty($observed['ambiguous']) || !empty($observed['protected_assets'])) return false;
    $included = array_map('wp_normalize_path', get_included_files());
    foreach ($plan['plugins'] as $plugin) {
        $file = realpath(WP_PLUGIN_DIR . '/' . $plugin);
        if ($file === false || in_array(wp_normalize_path($file), $included, true) === $exclude) return false;
    }
    foreach ($plan['callbacks'] as $index => $target) {
        if (empty($observed['callbacks'][$index])) return false;
    }
    foreach (['scripts', 'styles'] as $kind) {
        if (!$plan[$kind]) continue;
        $registry = $kind === 'scripts' ? wp_scripts() : wp_styles();
        foreach ($plan[$kind] as $handle) {
            if (in_array($handle, $registry->done, true) === $exclude
                || ($exclude && empty($observed[$kind][$handle]))) return false;
        }
    }
    return true;
}

function wpbb_lab_plan_targets($plan) {
    $targets = [];
    foreach (['plugins', 'scripts', 'styles'] as $kind) {
        foreach ($plan[$kind] as $value) $targets[] = $kind . ':' . $value;
    }
    foreach ($plan['callbacks'] as $target) {
        $targets[] = 'callback:' . wp_json_encode([$target['hook'], strtolower($target['name']), $target['priority']]);
    }
    return $targets;
}

function wpbb_lab_combination($input) {
    if (!is_array($input) || count($input) !== 2) return null;
    $a = wpbb_lab_plan($input['a'] ?? null);
    $b = wpbb_lab_plan($input['b'] ?? null);
    if (!$a || !$b || $a['path'] !== $b['path']) return null;
    $targets = array_merge(wpbb_lab_plan_targets($a), wpbb_lab_plan_targets($b));
    if (count($targets) !== count(array_unique($targets))) return null;
    $combined = ['path' => $a['path']];
    foreach (['plugins', 'callbacks', 'scripts', 'styles'] as $kind) {
        $combined[$kind] = array_merge($a[$kind], $b[$kind]);
    }
    $combined = wpbb_lab_plan($combined);
    if (!$combined) return null;
    return ['a' => $a, 'b' => $b, 'combined' => $combined];
}

function wpbb_lab_plugin_requirements($active) {
    $plugins = [];
    foreach ($active as $plugin) {
        $header = get_file_data(WP_PLUGIN_DIR . '/' . $plugin, ['requires' => 'Requires Plugins']);
        $plugins[$plugin] = array_values(array_filter(array_map('trim', explode(',', strtolower($header['requires'])))));
    }
    return $plugins;
}

function wpbb_lab_dependency_conflicts($plan, $requirements) {
    $excluded = [];
    foreach ($plan['plugins'] as $plugin) {
        $slug = explode('/', strtolower($plugin), 2)[0];
        $excluded[preg_replace('/\.php$/D', '', $slug)] = $plugin;
    }
    $conflicts = [];
    foreach (array_diff_key($requirements, array_flip($plan['plugins'])) as $plugin => $requires) {
        foreach (array_intersect($requires, array_keys($excluded)) as $slug) {
            $conflicts[] = ['dependent' => $plugin, 'required' => $excluded[$slug]];
        }
    }
    return $conflicts;
}
