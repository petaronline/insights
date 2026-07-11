<?php
/**
 * Daily auto-sync entry point. Fetches the last 7 days of all metrics
 * for all tracked accounts. Designed to run via cron.
 *
 *   * /15 * * * * /usr/local/bin/php /path/to/cron/auto_sync.php
 *   (every 15 min — keeps today's data fresh)
 *
 *   0 5 * * * /usr/local/bin/php /path/to/cron/auto_sync.php days=30
 *   (full 30-day refresh once a day at 5am)
 *
 * Logs to cron.log alongside this script.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/graph_api.php';
require_once __DIR__ . '/../includes/sync_lib.php';

$days = 7;
foreach ($argv as $arg) {
    if (preg_match('/^days=(\d+)$/', $arg, $m)) $days = (int)$m[1];
}

$startedAt = date('Y-m-d H:i:s');
$logFile   = __DIR__ . '/cron.log';

$logFh = fopen($logFile, 'a');
if (!$logFh) {
    fwrite(STDERR, "Cannot write to $logFile\n");
    exit(1);
}

// sync_lib.php's log_line() will pick this up if set
$GLOBALS['logFh'] = $logFh;

$out = function($msg) use ($logFh) {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
    fwrite($logFh, $line);
    if (defined('STDOUT')) fwrite(STDOUT, $line);
};

$out("=== AUTO SYNC START · $days days ===");

try {
    $accounts = db()->query("SELECT * FROM accounts WHERE is_active=1 AND is_tracked=1")->fetchAll();
    $out("Accounts: " . count($accounts));

    foreach ($accounts as $acc) {
        $out("→ {$acc['name']} ({$acc['platform']})");
        try {
            sync_account_insights_for_account($acc, $days);
        } catch (Throwable $e) {
            $out("  ERROR: " . $e->getMessage());
        }
    }

    $out("=== DONE ===");
} catch (Throwable $e) {
    $out("FATAL: " . $e->getMessage());
}

fclose($logFh);
