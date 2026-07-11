<?php
/**
 * FB Metric Diagnostic
 * Tests a comprehensive list of Page Insights metrics against your tracked FB Page
 * and reports which work, which fail, and what data they return.
 *
 * Visit: https://yourdomain.com/fb_metric_test.php
 * Delete after use.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/graph_api.php';
require_once __DIR__ . '/includes/sync_lib.php';

require_login();
header('Content-Type: text/plain; charset=utf-8');

// Find the first FB account
$acc = db()->query("SELECT * FROM accounts WHERE platform='facebook' AND is_active=1 AND is_tracked=1 LIMIT 1")->fetch();
if (!$acc) {
    die("No tracked Facebook account found.\n");
}

echo "=== FB METRIC DIAGNOSTIC ===\n";
echo "Page: {$acc['name']} (ID: {$acc['platform_id']})\n";
echo "Date: " . date('Y-m-d H:i:s') . "\n\n";

// Yesterday's window in unix timestamps
$since = strtotime('yesterday 00:00:00');
$until = strtotime('today 00:00:00');
echo "Window: " . date('Y-m-d', $since) . " (since=$since, until=$until)\n\n";

// Comprehensive metric list — old, new, and various flavors
$metrics = [
    // ===== Reach / Impressions / Views =====
    'page_impressions',
    'page_impressions_unique',
    'page_impressions_paid',
    'page_impressions_organic',
    'page_impressions_viral',
    'page_impressions_nonviral',

    // ===== New 2025+ replacements =====
    'page_views',
    'page_views_total',
    'page_views_unique',
    'page_media_view',
    'page_media_views',
    'page_media_view_unique',
    'page_media_viewers',
    'page_views_logged_in_total',
    'page_views_logged_in_unique',

    // ===== Engagement =====
    'page_engaged_users',
    'page_post_engagements',
    'page_post_engagements_unique',
    'page_consumptions',
    'page_consumptions_unique',
    'page_actions_post_reactions_total',
    'post_engagements_count',

    // ===== Followers / Fans =====
    'page_fans',
    'page_fan_adds',
    'page_fan_adds_unique',
    'page_fan_removes',
    'page_fan_removes_unique',
    'page_follows',
    'page_follows_unique',
    'page_daily_follows',
    'page_daily_follows_unique',

    // ===== Posts =====
    'page_posts_impressions',
    'page_posts_impressions_unique',
    'page_posts_engagement',

    // ===== Video =====
    'page_video_views',
    'page_video_views_unique',
    'page_video_views_paid',
    'page_video_views_organic',

    // ===== CTAs / Clicks =====
    'page_cta_clicks_logged_in_total',
    'page_total_actions',

    // ===== Negative =====
    'page_negative_feedback',
];

$results = ['working' => [], 'failed' => [], 'empty' => []];

foreach ($metrics as $metric) {
    $res = GraphAPI::get('/' . $acc['platform_id'] . '/insights', [
        'metric' => $metric,
        'period' => 'day',
        'since'  => $since,
        'until'  => $until,
    ], account_token($acc));

    if (!empty($res['error'])) {
        $errMsg = $res['error']['message'] ?? '?';
        $errCode = $res['error']['code'] ?? '?';
        // Truncate long errors
        $errShort = substr($errMsg, 0, 120);
        $results['failed'][] = "$metric (code $errCode): $errShort";
        continue;
    }

    if (empty($res['data'])) {
        $results['empty'][] = "$metric (no data array)";
        continue;
    }

    $row = $res['data'][0] ?? null;
    if (!$row) {
        $results['empty'][] = "$metric (data[0] missing)";
        continue;
    }

    $val = $row['values'][0]['value'] ?? null;
    $endTime = $row['values'][0]['end_time'] ?? '?';
    $title = $row['title'] ?? '?';
    $desc = substr($row['description'] ?? '', 0, 100);

    if ($val === null) {
        $results['empty'][] = "$metric (title: $title) — no values";
    } else {
        $valStr = is_array($val) ? json_encode($val) : (string)$val;
        $results['working'][] = sprintf(
            "%-40s = %-12s [%s]\n      title: %s\n      desc: %s",
            $metric,
            $valStr,
            substr($endTime, 0, 10),
            $title,
            $desc
        );
    }

    // Pace API calls
    usleep(100000); // 0.1s
}

echo "=== ✅ WORKING METRICS (" . count($results['working']) . ") ===\n\n";
foreach ($results['working'] as $r) {
    echo $r . "\n\n";
}

echo "\n=== ⚠️ EMPTY METRICS (" . count($results['empty']) . ") ===\n";
foreach ($results['empty'] as $r) {
    echo "  · $r\n";
}

echo "\n=== ❌ FAILED METRICS (" . count($results['failed']) . ") ===\n";
foreach ($results['failed'] as $r) {
    echo "  · $r\n";
}

echo "\n=== DONE — delete this file: rm " . __FILE__ . " ===\n";
