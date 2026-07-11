<?php
/**
 * Full Sync — syncs every account completely.
 *
 * Use this for:
 *   - Initial data population (first run after setup)
 *   - Manual "sync everything now" from the dashboard
 *   - A nightly deep refresh (if you want one)
 *
 * For regular scheduled syncing with many accounts, use sync_smart.php instead,
 * which staggers accounts across runs to avoid Meta's rate limits.
 *
 * Cron example (daily at 3am):
 *   0 3 * * *  /usr/local/bin/php /home/USER/public_html/social-dashboard/cron/sync.php
 */

require_once __DIR__ . '/../includes/sync_lib.php';

set_time_limit(0);
ini_set('memory_limit', '256M');

$started = date('Y-m-d H:i:s');
log_line("=== FULL sync started at $started ===");

try {
    sync_facebook_pages();
    sync_instagram_accounts();
    sync_all_posts();
    sync_account_insights();
    sync_demographics();
    log_sync('full_sync', null, 'success', 'All jobs completed', 0, $started);
} catch (Exception $e) {
    log_line("FATAL: " . $e->getMessage());
    log_sync('full_sync', null, 'error', $e->getMessage(), 0, $started);
}

log_line("=== FULL sync finished at " . date('Y-m-d H:i:s') . " ===\n");
