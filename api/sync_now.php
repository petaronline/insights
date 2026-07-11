<?php
/**
 * Manual Sync Trigger.
 *
 * Called from the "Sync now" button in sync_log.php (and optionally from the
 * dashboard). Runs a smart-sync in the background and redirects back.
 *
 * Because shared hosts usually don't allow real background processes,
 * this uses a trick: it sends the browser its response immediately, then
 * continues running the sync after the client disconnects.
 *
 * The 'type' param controls what runs:
 *   ?type=smart   (default) — one smart-sync batch
 *   ?type=full             — full sync of everything (slow!)
 *   ?type=account&id=123   — sync just one account's posts
 */

require_once __DIR__ . '/../includes/auth.php';
require_login();

$type = $_GET['type'] ?? 'smart';
$id   = isset($_GET['id']) && ctype_digit($_GET['id']) ? (int)$_GET['id'] : null;

// Respond to the browser first, then run the job
ignore_user_abort(true);
set_time_limit(0);

// Tell the browser we're redirecting and flush
$redirect = $_GET['return'] ?? 'sync_log.php';
$safeRedirect = filter_var($redirect, FILTER_SANITIZE_URL);
// Only allow relative URLs (no external redirects)
if (preg_match('#^[a-z]+://#i', $safeRedirect)) {
    $safeRedirect = 'sync_log.php';
}

// Build an absolute path so the redirect goes back to /dashboard-root/, not /api/
// Strip any leading slashes/dots from the return param, then prepend ../
$safeRedirect = ltrim($safeRedirect, '/.');
$absoluteRedirect = '../' . $safeRedirect;

header('Location: ' . $absoluteRedirect . '?synced=1');
header('Content-Length: 0');
header('Connection: close');

// Close session + flush so the HTTP response finishes and the user sees the redirect
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    // Fallback
    while (ob_get_level() > 0) ob_end_flush();
    flush();
}

// ------------------- Actual sync work from here on -------------------
require_once __DIR__ . '/../includes/sync_lib.php';

$started = date('Y-m-d H:i:s');

try {
    if ($type === 'full') {
        log_line("=== Manual FULL sync started ===");
        sync_facebook_pages();
        sync_instagram_accounts();
        sync_all_posts();
        // 180 days = ~6 months. Catches the previous 5 calendar months for the
        // Monthly Report's prev/curr comparison. Meta retains FB Page insights
        // for ~2 years; bump higher if you need to backfill further.
        sync_account_insights(180);
        sync_demographics();
        log_sync('manual_full', null, 'success', 'Manual full sync complete (180 days insights)', 0, $started);
    } elseif ($type === 'account' && $id) {
        $stmt = db()->prepare("SELECT * FROM accounts WHERE id = :id AND is_active = 1");
        $stmt->execute([':id' => $id]);
        $acc = $stmt->fetch();
        if ($acc) {
            log_line("=== Manual sync for {$acc['name']} ===");
            sync_posts_for_account($acc);
            // Manual per-account sync = treat it as a backfill: pull 90 days
            // of insights instead of the smart-sync default of 30. Cheap on Threads
            // (chunked) and useful for catching up after first connect.
            sync_account_insights_for_account($acc, 90);
            sync_demographics_for_account($acc);
            log_sync('manual_account', $id, 'success', "Synced {$acc['name']}", 0, $started);
        } else {
            log_sync('manual_account', $id, 'error', "Account $id not found", 0, $started);
        }
    } else {
        // Default: smart sync
        log_line("=== Manual SMART sync started ===");
        $postAccounts    = accounts_due_for_posts(10);
        $insightAccounts = accounts_due_for_insights(10);
        $demoAccounts    = accounts_due_for_demographics(5);

        foreach ($postAccounts as $acc)    sync_posts_for_account($acc);
        foreach ($insightAccounts as $acc) sync_account_insights_for_account($acc);
        foreach ($demoAccounts as $acc)    sync_demographics_for_account($acc);

        $summary = sprintf('posts:%d insights:%d demo:%d',
            count($postAccounts), count($insightAccounts), count($demoAccounts));
        log_sync('manual_smart', null, 'success', $summary,
            count($postAccounts) + count($insightAccounts) + count($demoAccounts), $started);
    }
} catch (Exception $e) {
    log_sync('manual_' . $type, $id, 'error', $e->getMessage(), 0, $started);
}
