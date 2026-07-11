<?php
/**
 * Monthly Report Snapshot
 *
 * Run from cron on the 1st of each month (suggested 07:00):
 *   0 7 1 * * /usr/bin/php /path/to/dashboard/cron/snapshot_monthly.php >> /var/log/dashboard_monthly.log 2>&1
 *
 * Snapshots auto-generated insights for the month that just ended (last month
 * relative to today). Stores per-platform rows in `report_insights` —
 * skipping any row that was already user-edited (is_edited=1).
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/report_lib.php';

$startedAt = date('Y-m-d H:i:s');
$logEntries = [];

function _log_run($status, $message, $itemsSynced) {
    global $startedAt;
    db()->prepare("
        INSERT INTO sync_log (job_type, status, message, items_synced, started_at, finished_at)
        VALUES ('monthly_report_snapshot', :s, :m, :i, :st, :ft)
    ")->execute([
        ':s' => $status, ':m' => $message, ':i' => $itemsSynced,
        ':st' => $startedAt, ':ft' => date('Y-m-d H:i:s'),
    ]);
}

try {
    // The month we just closed = last month
    $today = new DateTimeImmutable('today');
    $lastMonth = $today->modify('first day of last month');
    $year  = (int)$lastMonth->format('Y');
    $month = (int)$lastMonth->format('n');
    $periodKey = $lastMonth->format('Y-m');

    $platforms = ['facebook', 'instagram'];  // Threads excluded from monthly per spec
    $itemsSynced = 0;

    foreach ($platforms as $platform) {
        $accountIds = report_account_ids_for_platform($platform);
        if (empty($accountIds)) {
            $logEntries[] = "[$platform] no tracked accounts, skipping";
            continue;
        }

        $existing = report_load_insight('monthly', $platform, $periodKey);
        if ($existing && (int)$existing['is_edited'] === 1) {
            $logEntries[] = "[$platform] $periodKey: user-edited, preserved";
            continue;
        }

        // Build the platform's prev-vs-curr dataset, where "curr" is the
        // just-closed month from our perspective.
        $platformData = report_monthly_platform_data($platform, $year, $month);
        $gen = report_generate_monthly_insights($platformData, $platform);

        report_save_insight('monthly', $platform, $periodKey,
            $gen['insights'], $gen['next_steps'], false);

        $itemsSynced++;
        $logEntries[] = "[$platform] $periodKey: snapshotted";
    }

    $msg = implode('; ', $logEntries) ?: 'no platforms processed';
    _log_run('success', $msg, $itemsSynced);
    echo "Snapshotted $itemsSynced platform(s) for $periodKey.\n$msg\n";

} catch (Throwable $e) {
    _log_run('error', $e->getMessage(), 0);
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
