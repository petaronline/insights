<?php
/**
 * Background sync tick. Triggered by the dashboard via fetch() if data is stale.
 *
 * Fires the insights-only sync for the last 7 days for all tracked accounts.
 * Designed to complete in <30s and not block anything.
 *
 * Returns a tiny JSON status. Frontend doesn't need to wait for it.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();

require_once __DIR__ . '/../includes/graph_api.php';
require_once __DIR__ . '/../includes/sync_lib.php';

header('Content-Type: application/json');

// Honor a marker so we don't run two ticks at once
$lockFile = __DIR__ . '/../tmp/sync_tick.lock';
@mkdir(dirname($lockFile), 0755, true);

if (file_exists($lockFile) && (time() - filemtime($lockFile)) < 60) {
    echo json_encode(['status' => 'busy', 'reason' => 'another tick running']);
    exit;
}
@touch($lockFile);

// Don't tie up the user's request — flush response, then keep working
ignore_user_abort(true);
set_time_limit(120);

// Send a quick ack and close output to client
echo json_encode(['status' => 'started']);
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    // Fallback: emit and flush
    while (ob_get_level()) ob_end_flush();
    flush();
}

// === Background work below — client has already seen the response ===
$startedAt = date('Y-m-d H:i:s');
$succeeded = 0;
$failed    = 0;
try {
    $accounts = db()->query("SELECT * FROM accounts WHERE is_active=1 AND is_tracked=1")->fetchAll();
    foreach ($accounts as $acc) {
        try {
            sync_account_insights_for_account($acc, 7);
            $succeeded++;
        } catch (Throwable $e) {
            $failed++;
            // Swallow per-account errors so one bad account doesn't kill the rest
            error_log("[sync_tick] {$acc['name']}: " . $e->getMessage());
        }
    }
    // Update last-tick timestamp
    @file_put_contents(__DIR__ . '/../tmp/last_sync_tick.txt', time());

    // Write a sync_log row so the sidebar "Last sync" reflects this
    $finishedAt = date('Y-m-d H:i:s');
    $status = $failed > 0 && $succeeded === 0 ? 'error' : 'success';
    $msg = "Tick: {$succeeded} ok" . ($failed > 0 ? ", {$failed} failed" : '');
    try {
        $stmt = db()->prepare("INSERT INTO sync_log (job_type, status, message, items_synced, started_at, finished_at) VALUES ('insights_tick', :status, :msg, :n, :s, :f)");
        $stmt->execute([':status' => $status, ':msg' => $msg, ':n' => $succeeded, ':s' => $startedAt, ':f' => $finishedAt]);
    } catch (Throwable $e) {
        error_log('[sync_tick] log write failed: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    error_log('[sync_tick] fatal: ' . $e->getMessage());
}

@unlink($lockFile);
