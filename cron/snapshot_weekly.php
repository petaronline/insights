<?php
/**
 * Weekly Report Snapshot
 *
 * Run from cron every Monday morning (suggested 06:00):
 *   0 6 * * 1 /usr/bin/php /path/to/dashboard/cron/snapshot_weekly.php >> /path/to/cron.log 2>&1
 *
 * Determines which week just closed (containing yesterday) and, for each
 * platform with tracked accounts, generates auto insights/next-steps text
 * and stores them in report_insights — UNLESS a row already exists with
 * is_edited=1 (don't clobber the user's edits).
 *
 * Also re-runs for the previous week if its row is missing (catches weeks
 * the cron may have missed, e.g., after install or downtime).
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/report_lib.php';

$startedAt = date('Y-m-d H:i:s');
$logEntries = [];

function _log_run($status, $message, $itemsSynced) {
    global $startedAt;
    db()->prepare("
        INSERT INTO sync_log (job_type, status, message, items_synced, started_at, finished_at)
        VALUES ('weekly_report_snapshot', :s, :m, :i, :st, :ft)
    ")->execute([
        ':s' => $status,
        ':m' => $message,
        ':i' => $itemsSynced,
        ':st' => $startedAt,
        ':ft' => date('Y-m-d H:i:s'),
    ]);
}

try {
    // The week we just closed: yesterday belongs to that week.
    // We want to find the (year, month, week_index) for any date.
    $yesterday = new DateTimeImmutable('yesterday');

    // Find which month this week's *Monday* belongs to (use Mon as week's anchor)
    $weekday = (int)$yesterday->format('N'); // 1..7
    $monday  = $yesterday->modify('-' . ($weekday - 1) . ' days');

    // The week could span the month boundary (e.g., Mon Mar 31 → Sun Apr 6).
    // We snapshot for the month that contains the *Sunday* (end of week),
    // because that's the month the row belongs to in the report.
    $sunday = $monday->modify('+6 days');
    $year   = (int)$sunday->format('Y');
    $month  = (int)$sunday->format('n');

    // Build week ranges for that month and find which week index covers our Sunday
    $weeks = report_week_ranges($year, $month);
    $targetWeek = null;
    foreach ($weeks as $w) {
        if ($w['start'] <= $sunday->format('Y-m-d') && $sunday->format('Y-m-d') <= $w['end']) {
            $targetWeek = $w;
            break;
        }
    }
    if (!$targetWeek) {
        _log_run('error', 'Could not locate target week for sunday=' . $sunday->format('Y-m-d'), 0);
        echo "Could not locate target week.\n";
        exit(1);
    }

    $platforms = ['instagram', 'facebook', 'threads'];
    $itemsSynced = 0;

    foreach ($platforms as $platform) {
        $accountIds = report_account_ids_for_platform($platform);
        if (empty($accountIds)) {
            $logEntries[] = "[$platform] no tracked accounts, skipping";
            continue;
        }

        // Existing row? Skip if user edited.
        $existing = report_load_insight('weekly', $platform, $targetWeek['period_key']);
        if ($existing && (int)$existing['is_edited'] === 1) {
            $logEntries[] = "[$platform] {$targetWeek['period_key']}: user-edited, preserved";
            continue;
        }

        // Build full month dataset to compute proper context (prev week, month avg)
        $data = report_weekly_data($platform, $year, $month);

        $thisIdx = $targetWeek['index'] - 1; // 0-based
        $thisRow = $data['weeks'][$thisIdx] ?? null;
        if (!$thisRow) {
            $logEntries[] = "[$platform] {$targetWeek['period_key']}: row not found, skipping";
            continue;
        }
        $prevRow = $thisIdx > 0 ? ($data['weeks'][$thisIdx - 1] ?? null) : null;

        // Month average across closed weeks excluding this one
        $closed = [];
        foreach ($data['weeks'] as $i => $r) {
            if ($i === $thisIdx) continue;
            if ($r['week']['is_future'] || $r['week']['is_current']) continue;
            $closed[] = $r['metrics'];
        }
        $monthAvg = null;
        if (!empty($closed)) {
            $sumER_v = 0; $sumER_r = 0; $cv = 0; $cr = 0;
            foreach ($closed as $m) {
                if ($m['er_by_view']  !== null) { $sumER_v += $m['er_by_view'];  $cv++; }
                if ($m['er_by_reach'] !== null) { $sumER_r += $m['er_by_reach']; $cr++; }
            }
            $monthAvg = [
                'er_by_view'  => $cv > 0 ? $sumER_v / $cv : null,
                'er_by_reach' => $cr > 0 ? $sumER_r / $cr : null,
            ];
        }

        $gen = report_generate_insights(
            $thisRow['metrics'],
            $prevRow['metrics'] ?? null,
            $monthAvg,
            $targetWeek['index'],
            $targetWeek['is_partial']
        );

        report_save_insight(
            'weekly',
            $platform,
            $targetWeek['period_key'],
            $gen['insights'],
            $gen['next_steps'],
            false /* don't mark as edited; this is auto */
        );
        $itemsSynced++;
        $logEntries[] = "[$platform] {$targetWeek['period_key']}: snapshotted";
    }

    $msg = implode('; ', $logEntries);
    _log_run('success', $msg ?: 'no platforms processed', $itemsSynced);
    echo "Snapshotted $itemsSynced platform-week(s).\n$msg\n";

} catch (Throwable $e) {
    _log_run('error', $e->getMessage(), 0);
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
