<?php
/**
 * Refresh long-lived Threads tokens before they expire.
 *
 * Threads tokens are 60-day. This script refreshes any whose
 * token_expires_at is within the next 10 days, giving plenty of
 * grace window even if the cron misses a run.
 *
 * Run daily:
 *   0 4 * * * /usr/local/bin/php /path/to/cron/refresh_threads_tokens.php
 *
 * Logs to refresh_threads.log alongside this script.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/sync_lib.php';

$logFile = __DIR__ . '/refresh_threads.log';
$logFh = fopen($logFile, 'a');
if (!$logFh) {
    fwrite(STDERR, "Cannot write to $logFile\n");
    exit(1);
}
$GLOBALS['logFh'] = $logFh;

$thresholdDays = 10;
foreach ($argv as $arg) {
    if (preg_match('/^days=(\d+)$/', $arg, $m)) $thresholdDays = (int)$m[1];
}

$header = '[' . date('Y-m-d H:i:s') . "] === THREADS TOKEN REFRESH START (threshold={$thresholdDays}d) ===\n";
fwrite($logFh, $header);

try {
    $count = refresh_threads_tokens_due($thresholdDays);
    fwrite($logFh, '[' . date('Y-m-d H:i:s') . "] Refreshed $count token(s)\n");
} catch (Throwable $e) {
    fwrite($logFh, '[' . date('Y-m-d H:i:s') . "] FATAL: " . $e->getMessage() . "\n");
}

fwrite($logFh, '[' . date('Y-m-d H:i:s') . "] === DONE ===\n");
fclose($logFh);
