<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/ai-evidence.php';
require_once __DIR__ . '/ai-provider.php';

function wpbb_ai_admin_status($report, $job) {
    try {
        $assessment = wpbb_ai_assessment($report, $job, get_option('wpbb_lab_intelligence', []));
    } catch (Throwable $failure) {
        $assessment = ['display' => [], 'fresh' => false];
    }
    return ['assessment' => $assessment];
}

function wpbb_ai_settings($status) {
    echo '<section class="wpbb-panel" id="wpbb-ai-settings"><h2>GTG Intelligence</h2><p>'
        . esc_html__('Local diagnostic assessment', 'gtg-adminlogic') . '</p><p>'
        . esc_html__('GTG Intelligence assesses diagnostic observations on this site.', 'gtg-adminlogic') . '</p></section>';
}

function wpbb_ai_overview_items($display, $items, $facts) {
    $groups = [
        'availability' => 1, 'correction' => 2, 'plugin' => 1, 'overlap' => 1,
        'database' => 1, 'php_errors' => 1, 'jobs' => 1,
    ];
    $selected = [];
    $urgent = [];
    $verified = [];
    foreach ($facts as $id => $fact) {
        $data = $fact['data'];
        if (($fact['kind'] === 'availability' && array_sum(array_column($data['routes'], 'failed')) > 0)
            || ($fact['kind'] === 'php_errors' && array_sum($data['category_counts'] ?? []) > 0)) {
            $urgent[$id] = true;
        }
        if ($fact['kind'] === 'correction' && array_intersect(array_column($data['routes'], 'status'), ['verified', 'historical_verified'])) {
            $verified[$id] = true;
        }
    }
    foreach (array_keys($urgent + $verified + $items + $display) as $id) {
        $kind = $display[$id]['kind'];
        if (empty($groups[$kind])) continue;
        if ($kind === 'correction') {
            $states = array_column($facts[$id]['data']['routes'], 'status');
            $completed = array_intersect($states, ['verified', 'historical_verified', 'inconclusive', 'rejected', 'awaiting_browser']);
            if (!$completed && !isset($items[$id])) continue;
        }
        $groups[$kind]--;
        $selected[] = $id;
    }
    return $selected;
}

function wpbb_ai_panel($report, $tab, $status) {
    $assessment = $status['assessment'];
    $display = $assessment['display'];
    if (!$display && $tab !== 'overview') return;
    $titles = ['overview' => 'What needs attention', 'corrective' => 'Correction assessment',
        'plugins' => 'Plugin assessment', 'database' => 'Database assessment', 'errors' => 'Error assessment'];
    echo '<section class="wpbb-panel" id="wpbb-ai-assessment"><h2>' . esc_html($titles[$tab]) . '</h2>';
    echo '<p class="wpbb-status">Local diagnostic intelligence is active.</p>';
    if ($report && !$assessment['fresh']) echo '<p>Run a fresh scan for current findings.</p>';
    if ($tab === 'overview') {
        $ids = wpbb_ai_overview_items($display, [], $assessment['facts'] ?? []);
    } else {
        $kinds = [
            'corrective' => ['correction', 'candidate_group'], 'plugins' => ['plugin', 'overlap', 'residual'],
            'database' => ['database'], 'errors' => ['php_errors', 'jobs'],
        ][$tab];
        $ids = array_keys(array_filter($display, static function ($entry) use ($kinds) {
            return in_array($entry['kind'], $kinds, true);
        }));
    }
    if ($tab === 'overview') echo '<div class="wpbb-grid">';
    foreach ($ids as $id) {
        $entry = $display[$id];
        $collapsed = $tab === 'corrective' || $tab === 'plugins';
        if ($collapsed) echo '<details class="wpbb-card"><summary>' . esc_html($entry['title']) . '</summary>';
        elseif ($tab === 'overview') echo '<article class="wpbb-card"><h3>' . esc_html($entry['title']) . '</h3>';
        else echo '<h3>' . esc_html($entry['title']) . '</h3>';
        foreach ($entry['summary'] as $line) echo '<p>' . esc_html($line) . '</p>';
        if ($entry['focus']) echo '<p>' . esc_html(reset($entry['focus'])) . '</p>';
        if ($tab === 'corrective' && $entry['kind'] === 'correction' && isset($entry['focus']['scope'])) {
            echo '<p>' . esc_html($entry['focus']['risk']) . '</p>';
        }
        if ($collapsed) echo '</details>';
        elseif ($tab === 'overview') echo '</article>';
    }
    if ($tab === 'overview') {
        echo '</div>';
        if ($display) wpbb_action('Open Website Improvements', 'Review grouped findings and route-level verification.', 'corrective');
    }
    echo '</section>';
}
