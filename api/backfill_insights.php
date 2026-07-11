<?php
/**
 * Insights Backfill — standalone, focused.
 *
 * Pulls account insights for the past N days for every tracked account.
 * Bypasses the smart-sync scheduler entirely. Intended for one-off backfills
 * after an extended outage, after the dashboard is freshly installed, or
 * after sync_lib metric mappings change (like the recent organic-split add).
 *
 * Usage:
 *   /api/backfill_insights.php?days=180          (default platforms: all)
 *   /api/backfill_insights.php?days=180&platform=facebook
 *   /api/backfill_insights.php?days=90&account=5  (one specific account)
 *
 * Output is plain text streaming (one line per metric/account combo).
 * Tail it in the browser; refresh if it disconnects (idempotent — re-running
 * is safe because every insert uses ON DUPLICATE KEY UPDATE).
 */

require_once __DIR__ . '/../includes/auth.php';
require_login();

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/sync_lib.php';

// Streaming output
ignore_user_abort(true);
set_time_limit(0);
header('Content-Type: text/plain; charset=utf-8');
header('X-Accel-Buffering: no');           // disable nginx buffering if present
while (ob_get_level() > 0) ob_end_flush();
ob_implicit_flush(true);

$days     = max(1, min(730, (int)($_GET['days'] ?? 180)));   // cap at 2 years (Meta retention)
$platform = $_GET['platform'] ?? '';
$accId    = isset($_GET['account']) && ctype_digit($_GET['account']) ? (int)$_GET['account'] : 0;

$started = date('Y-m-d H:i:s');
echo "=== Insights Backfill ===\n";
echo "Started:  $started\n";
echo "Days:     $days\n";
echo "Platform: " . ($platform ?: 'all') . "\n";
echo "Account:  " . ($accId ?: 'all tracked') . "\n";
echo str_repeat('-', 60) . "\n\n";
flush();

// Build account list
$where = "WHERE is_active = 1 AND is_tracked = 1";
$params = [];
if ($platform && in_array($platform, ['facebook','instagram','threads'], true)) {
    $where .= " AND platform = :p";
    $params[':p'] = $platform;
}
if ($accId > 0) {
    $where .= " AND id = :id";
    $params[':id'] = $accId;
}
$stmt = db()->prepare("SELECT * FROM accounts $where ORDER BY platform, name");
$stmt->execute($params);
$accounts = $stmt->fetchAll();

if (empty($accounts)) {
    echo "✗ No matching tracked accounts found.\n";
    exit;
}

echo "Will sync " . count($accounts) . " account(s):\n";
foreach ($accounts as $a) {
    echo "  · [{$a['platform']}] {$a['name']}" . ($a['username'] ? " (@{$a['username']})" : '') . "\n";
}
echo "\n";
flush();

// Run insights sync per account
$totalOK = 0;
$totalFail = 0;
foreach ($accounts as $i => $acc) {
    $n = $i + 1;
    $total = count($accounts);
    $tStart = microtime(true);
    echo "[$n/$total] {$acc['platform']} · {$acc['name']} ... ";
    flush();

    try {
        sync_account_insights_for_account($acc, $days);
        $elapsed = round(microtime(true) - $tStart, 1);
        echo "OK · {$elapsed}s\n";
        $totalOK++;
    } catch (Throwable $e) {
        $elapsed = round(microtime(true) - $tStart, 1);
        echo "FAIL · {$elapsed}s · " . $e->getMessage() . "\n";
        $totalFail++;
    }
    flush();
}

// Verify what's now in the DB for the requested range
$rangeEnd   = date('Y-m-d');
$rangeStart = date('Y-m-d', time() - $days * 86400);
echo "\n" . str_repeat('-', 60) . "\n";
echo "Coverage check ($rangeStart → $rangeEnd):\n\n";
flush();

foreach ($accounts as $acc) {
    $stmt = db()->prepare("
        SELECT
            COUNT(*) AS days_with_rows,
            COALESCE(SUM(reach), 0)        AS sum_reach,
            COALESCE(SUM(views), 0)        AS sum_views,
            COALESCE(SUM(interactions), 0) AS sum_interactions,
            COALESCE(SUM(follows), 0)      AS sum_follows,
            MIN(date)                      AS first_date,
            MAX(date)                      AS last_date
        FROM account_insights_daily
        WHERE account_id = :id
          AND date BETWEEN :s AND :e
    ");
    $stmt->execute([':id' => $acc['id'], ':s' => $rangeStart, ':e' => $rangeEnd]);
    $r = $stmt->fetch();

    echo "  [{$acc['platform']}] {$acc['name']}\n";
    echo "      days w/ rows: " . (int)$r['days_with_rows'] . " / $days\n";
    echo "      first→last:   " . ($r['first_date'] ?: 'none') . " → " . ($r['last_date'] ?: 'none') . "\n";
    echo "      Σ reach:        " . number_format((int)$r['sum_reach']) . "\n";
    echo "      Σ views:        " . number_format((int)$r['sum_views']) . "\n";
    echo "      Σ interactions: " . number_format((int)$r['sum_interactions']) . "\n";
    echo "      Σ follows:      " . number_format((int)$r['sum_follows']) . "\n\n";
}

// Log to sync_log
db()->prepare("
    INSERT INTO sync_log (job_type, status, message, items_synced, started_at, finished_at)
    VALUES ('backfill_insights', :s, :m, :i, :st, :ft)
")->execute([
    ':s' => $totalFail ? 'error' : 'success',
    ':m' => "backfill ${days}d · OK={$totalOK} · FAIL={$totalFail}" . ($platform ? " · platform={$platform}" : ''),
    ':i' => $totalOK,
    ':st' => $started,
    ':ft' => date('Y-m-d H:i:s'),
]);

echo str_repeat('-', 60) . "\n";
echo "Done. OK={$totalOK} · FAIL={$totalFail}\n";
echo "Finished: " . date('Y-m-d H:i:s') . "\n";
