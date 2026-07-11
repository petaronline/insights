<?php
/**
 * Smart Sync — staggered, priority-aware.
 *
 * This is the RECOMMENDED cron target when you have many accounts.
 * Each run syncs a small batch of accounts that are "due", based on their
 * priority (high/normal/low) and when they were last synced.
 *
 * Cron example (every 15 min):
 *   slash/15 * * * *  /usr/local/bin/php /home/USER/public_html/social-dashboard/cron/sync_smart.php
 *
 * Tuning knobs (constants below):
 *   POSTS_BATCH        how many accounts to sync posts for per run
 *   INSIGHTS_BATCH     how many accounts to refresh account-level insights for
 *   DEMO_BATCH         how many accounts to refresh demographics for
 *   REFRESH_ACCOUNTS   set to true to also re-discover pages/IG from Meta (slower)
 */

require_once __DIR__ . '/../includes/sync_lib.php';

define('POSTS_BATCH', 5);
define('INSIGHTS_BATCH', 5);
define('DEMO_BATCH', 2);
define('REFRESH_ACCOUNTS', false);   // set true once a day via a separate cron if you want

set_time_limit(0);
ini_set('memory_limit', '256M');

$started = date('Y-m-d H:i:s');
log_line("=== SMART sync started at $started ===");

try {
    // Optionally re-discover pages/IG accounts (rarely needed — once a day is plenty)
    if (REFRESH_ACCOUNTS) {
        sync_facebook_pages();
        sync_instagram_accounts();
    }

    // 1) Posts for whichever accounts are due
    $postAccounts = accounts_due_for_posts(POSTS_BATCH);
    log_line("-- " . count($postAccounts) . " accounts due for post-sync");
    foreach ($postAccounts as $acc) {
        sync_posts_for_account($acc);
    }

    // 2) Account-level daily insights
    $insightAccounts = accounts_due_for_insights(INSIGHTS_BATCH);
    log_line("-- " . count($insightAccounts) . " accounts due for insights");
    foreach ($insightAccounts as $acc) {
        try {
            sync_account_insights_for_account($acc);
        } catch (Exception $e) {
            log_line("   insights error on {$acc['name']}: " . $e->getMessage());
        }
    }

    // 3) Demographics (slow-moving)
    $demoAccounts = accounts_due_for_demographics(DEMO_BATCH);
    log_line("-- " . count($demoAccounts) . " accounts due for demographics");
    foreach ($demoAccounts as $acc) {
        sync_demographics_for_account($acc);
    }

    $summary = sprintf(
        'posts:%d insights:%d demographics:%d',
        count($postAccounts), count($insightAccounts), count($demoAccounts)
    );
    log_sync('smart_sync', null, 'success', $summary,
             count($postAccounts) + count($insightAccounts) + count($demoAccounts),
             $started);

} catch (Exception $e) {
    log_line("FATAL: " . $e->getMessage());
    log_sync('smart_sync', null, 'error', $e->getMessage(), 0, $started);
}

log_line("=== SMART sync finished at " . date('Y-m-d H:i:s') . " ===\n");
