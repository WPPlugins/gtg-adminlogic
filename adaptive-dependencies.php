<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/adaptive-usage.php';

/** Resolve declared slugs and known companion relationships against the complete active inventory. */
function wpbb_adaptive_dependency_graph($requirements) {
    $graph = ['requires' => [], 'dependents' => [], 'unresolved' => [], 'limited' => count($requirements) > 250];
    if ($graph['limited']) return $graph;
    $index = [];
    foreach (array_keys($requirements) as $plugin) $index[wpbb_adaptive_plugin_slug($plugin)][] = $plugin;
    $companions = [
        'elementor-pro' => 'elementor', 'seo-by-rank-math-pro' => 'seo-by-rank-math',
        'woo-discount-rules-pro' => 'woo-discount-rules', 'woo-product-bundle-premium' => 'woo-product-bundle',
        'woo-bought-together-premium' => 'woo-bought-together', 'launchoverlay-pro' => 'launchoverlay-lite',
        'events-calendar-pro' => 'the-events-calendar', 'event-tickets-plus' => 'event-tickets',
        'essential-addons-for-elementor-lite' => 'elementor', 'essential-addons-elementor' => 'essential-addons-for-elementor-lite',
    ];
    foreach ($requirements as $plugin => $declared) {
        $slug = wpbb_adaptive_plugin_slug($plugin);
        $references = array_fill_keys(array_slice($declared, 0, 30), 'declared');
        if (count($declared) > 30) $graph['unresolved'][$plugin]['coverage_limit'] = 'limited';
        if (isset($companions[$slug])) $references += [$companions[$slug] => 'companion'];
        if ($slug !== 'woocommerce' && isset($index['woocommerce'])
            && preg_match('/^(?:woocommerce-|woo-|wpc-)/', $slug)) $references += ['woocommerce' => 'inferred'];
        if (count($index[$slug]) > 1) $graph['unresolved'][$plugin][$slug] = 'ambiguous';
        foreach ($references as $required => $source) {
            $targets = $index[$required] ?? [];
            if (count($targets) !== 1) {
                $graph['unresolved'][$plugin][$required] = $targets ? 'ambiguous' : 'missing';
                continue;
            }
            $graph['requires'][$plugin][$targets[0]] = $source;
            $graph['dependents'][$targets[0]][$plugin] = $source;
        }
    }
    return $graph;
}

function wpbb_adaptive_dependency_closure($edges, $start) {
    $seen = [];
    $queue = [$start];
    while ($queue) {
        foreach ($edges[array_pop($queue)] ?? [] as $target => $source) {
            if (isset($seen[$target])) continue;
            $seen[$target] = true;
            $queue[] = $target;
        }
    }
    return $seen;
}

function wpbb_adaptive_dependency_issue($graph, $excluded) {
    if (!$excluded) return '';
    if ($graph['limited']) return 'The active plugin inventory exceeds the dependency review limit.';
    foreach ($excluded as $plugin) {
        if (in_array(wpbb_adaptive_plugin_slug($plugin), ['woocommerce', 'elementor', 'elementor-pro', 'rey-core', 'wpblackbox'], true)) {
            return 'This component provides protected website, rendering or commerce functionality.';
        }
        $requirements = wpbb_adaptive_dependency_closure($graph['requires'], $plugin);
        $dependents = wpbb_adaptive_dependency_closure($graph['dependents'], $plugin);
        if (isset($requirements[$plugin])) return 'A circular plugin dependency needs review.';
        if (array_diff(array_keys($dependents), $excluded)) return 'An active component depends on this plugin.';
        foreach (array_keys($requirements + $dependents + [$plugin => true]) as $related) {
            if (!empty($graph['unresolved'][$related])) return 'A plugin dependency is missing or ambiguous.';
        }
    }
    return '';
}
