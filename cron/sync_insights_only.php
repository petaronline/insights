<?php
/**
 * Insights-only sync. Fast — only fetches page-level daily insights, skips posts.
 * Use this to populate account_insights_daily in seconds instead of running the
 * full backfill which hangs on per-post insights calls.
 *
 * Usage:
 *   /usr/local/bin/php cron/sync_insights_only.php days=365
 *   /usr/local/bin/php cron/sync_insights_only.php days=730 account_id=2
 */

$IS_CLI = (php_sapi_name() === 'cli');
if (!$IS_CLI) {
    require_once __DIR__ . '/../includes/auth.php';
    require_login();
    session_write_close();
}

require_once __DIR__ . '/../includes/sync_lib.php';

@set_time_limit(300);
@ini_set('memory_limit', '256M');
error_reporting(E_ALL);
ini_set('display_errors', '1');

if (!$IS_CLI) {
    header('Content-Type: text/plain');
    while (ob_get_level() > 0) @ob_end_flush();
    @ob_implicit_flush(true);
}

// Args
$args = [];
if ($IS_CLI && isset($argv)) {
    foreach (array_slice($argv, 1) as $a) {
        if (strpos($a, '=') !== false) { [$k, $v] = explode('=', $a, 2); $args[$k] = $v; }
    }
} else { $args = $_GET; }
$days = isset($args['days']) ? max(7, min(730, (int)$args['days'])) : 365;
$only = isset($args['account_id']) ? (int)$args['account_id'] : null;

echo "================================================================\n";
echo "INSIGHTS-ONLY SYNC · $days days · " . date('Y-m-d H:i:s') . "\n";
if ($only) echo "Account ID: $only\n";
echo "================================================================\n\n";

$accts = db()->query("SELECT * FROM accounts WHERE is_active=1 AND is_tracked=1" . ($only ? " AND id=$only" : ''))->fetchAll();

if (!$accts) {
    echo "No tracked accounts found.\n";
    exit;
}

foreach ($accts as $i => $acc) {
    $n = $i + 1; $tot = count($accts);
    $t = microtime(true);
    echo "[$n/$tot] -> {$acc['name']} ({$acc['platform']})\n";

    try {
        sync_account_insights_for_account($acc, $days);
        $el = round(microtime(true) - $t, 1);

        // Verify what landed in the DB
        $stmt = db()->prepare("SELECT COUNT(*) AS n, MIN(date) AS d_min, MAX(date) AS d_max, SUM(reach) AS reach_total FROM account_insights_daily WHERE account_id = :aid");
        $stmt->execute([':aid' => $acc['id']]);
        $r = $stmt->fetch();
        echo "  OK in {$el}s · {$r['n']} day-rows · {$r['d_min']} → {$r['d_max']} · total reach: {$r['reach_total']}\n\n";
    } catch (Throwable $e) {
        echo "  XX " . $e->getMessage() . "\n\n";
    }
}

echo "================================================================\n";
echo "DONE\n";
