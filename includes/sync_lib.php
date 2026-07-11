<?php
/**
 * Sync Library — shared by cron/sync.php (full) and cron/sync_smart.php (staggered).
 *
 * All functions here are stateless and can be called in any order.
 * Each function updates the relevant `last_synced_*` column on the account
 * after completion.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings_lib.php';
require_once __DIR__ . '/graph_api.php';
require_once __DIR__ . '/threads_api.php';

/** Return the best token for this account: page token if set, else system user / fallback */
/** Return the best token for this account: page token if set, else system user / fallback */
function account_token($acc) {
    return !empty($acc['access_token']) ? $acc['access_token'] : meta_token_effective();
}

// ==================================================================
// TOP-LEVEL OPERATIONS
// ==================================================================

/**
 * Discovery — list all Pages owned by your Business Manager.
 * Only works with System User tokens + META_BUSINESS_ID set.
 * Falls back to /me/accounts otherwise.
 *
 * Inserts/updates accounts with is_tracked=0 — the user opts in via Connect page.
 */
function discover_business_pages() {
    $start = date('Y-m-d H:i:s');
    log_line("-- Discovering Pages");
    $count = 0;
    $usingSystemUser = meta_uses_system_user();

    if ($usingSystemUser && meta_business_id_effective() !== '') {
        // System User: use the Business owned_pages endpoint
        $pages = GraphAPI::getAll('/' . meta_business_id_effective() . '/owned_pages', [
            'fields' => 'id,name,followers_count,fan_count,picture{url},access_token',
        ], meta_token_effective());

        // Some Business endpoints don't return access_token directly. If the first
        // page is missing it, also fetch /me/accounts which returns Page tokens
        // for every Page the System User is assigned to.
        $needsTokens = !empty($pages) && empty($pages[0]['access_token']);
        if ($needsTokens) {
            log_line("   Fetching individual Page tokens via /me/accounts");
            $accounts = GraphAPI::getAll('/me/accounts', [
                'fields' => 'id,access_token',
            ], meta_token_effective());
            $tokenMap = [];
            foreach ($accounts as $a) {
                if (!empty($a['access_token'])) $tokenMap[$a['id']] = $a['access_token'];
            }
            foreach ($pages as &$p) {
                if (empty($p['access_token']) && !empty($tokenMap[$p['id']])) {
                    $p['access_token'] = $tokenMap[$p['id']];
                }
            }
            unset($p);
        }
    } else {
        // User token: use /me/accounts (only Pages the personal user admins)
        $pages = GraphAPI::getAll('/me/accounts', [
            'fields' => 'id,name,access_token,followers_count,fan_count,picture{url}',
        ], meta_token_effective());
    }

    foreach ($pages as $p) {
        // Final fallback: explicitly fetch the access_token for this individual Page
        // using the System User token. Works in many cases where /me/accounts and /owned_pages don't include it.
        if (empty($p['access_token']) && $usingSystemUser) {
            $tokRes = GraphAPI::get('/' . $p['id'], ['fields' => 'access_token'], meta_token_effective());
            if (!empty($tokRes['access_token'])) {
                $p['access_token'] = $tokRes['access_token'];
                log_line("   Fetched Page token individually for {$p['name']}");
            }
        }

        if (empty($p['access_token'])) {
            log_line("   WARNING: No Page token for {$p['name']} — insights will likely fail. Make sure System User has Full Control on this Page.");
        }
        $pageToken = $p['access_token'] ?? null;
        $followers = $p['followers_count'] ?? $p['fan_count'] ?? 0;

        // Check if it exists, preserve is_tracked if so
        $stmt = db()->prepare("SELECT is_tracked FROM accounts WHERE platform='facebook' AND platform_id = :pid");
        $stmt->execute([':pid' => $p['id']]);
        $existing = $stmt->fetch();
        $tracked = $existing ? (int)$existing['is_tracked'] : 0;

        $stmt = db()->prepare("
            INSERT INTO accounts (platform, platform_id, name, access_token, profile_picture, followers_count, is_active, is_tracked)
            VALUES ('facebook', :pid, :name, :token, :pic, :followers, 1, :tracked)
            ON DUPLICATE KEY UPDATE
                name = VALUES(name),
                access_token = COALESCE(VALUES(access_token), access_token),
                profile_picture = VALUES(profile_picture),
                followers_count = VALUES(followers_count),
                is_active = 1
        ");
        $stmt->execute([
            ':pid'       => $p['id'],
            ':name'      => $p['name'],
            ':token'     => $pageToken,
            ':pic'       => $p['picture']['data']['url'] ?? null,
            ':followers' => $followers,
            ':tracked'   => $tracked,
        ]);
        $count++;
    }

    // Then discover IG accounts linked to those Pages
    $igCount = discover_instagram_accounts();

    log_line("   Discovered $count Pages, $igCount Instagram accounts");
    log_sync('discover', null, 'success', "Found $count Pages + $igCount IG", $count + $igCount, $start);
    return $count + $igCount;
}

function discover_instagram_accounts() {
    $fbPages = db()->query("SELECT id, platform_id, access_token FROM accounts WHERE platform='facebook' AND is_active=1")->fetchAll();
    $count = 0;

    foreach ($fbPages as $page) {
        try {
            // Use page token if we have it, otherwise the system user token
            $token = $page['access_token'] ?: meta_token_effective();
            $res = GraphAPI::get('/' . $page['platform_id'], [
                'fields' => 'instagram_business_account{id,username,name,profile_picture_url,followers_count}',
            ], $token);

            if (empty($res['instagram_business_account'])) continue;
            $ig = $res['instagram_business_account'];

            // Preserve is_tracked
            $stmt = db()->prepare("SELECT is_tracked FROM accounts WHERE platform='instagram' AND platform_id = :pid");
            $stmt->execute([':pid' => $ig['id']]);
            $existing = $stmt->fetch();
            $tracked = $existing ? (int)$existing['is_tracked'] : 0;

            $stmt = db()->prepare("
                INSERT INTO accounts (platform, platform_id, name, username, access_token, profile_picture, followers_count, is_active, is_tracked)
                VALUES ('instagram', :pid, :name, :username, :token, :pic, :followers, 1, :tracked)
                ON DUPLICATE KEY UPDATE
                    name = VALUES(name),
                    username = VALUES(username),
                    access_token = VALUES(access_token),
                    profile_picture = VALUES(profile_picture),
                    followers_count = VALUES(followers_count),
                    is_active = 1
            ");
            $stmt->execute([
                ':pid'       => $ig['id'],
                ':name'      => $ig['name'] ?? $ig['username'],
                ':username'  => $ig['username'] ?? null,
                ':token'     => $token,
                ':pic'       => $ig['profile_picture_url'] ?? null,
                ':followers' => $ig['followers_count'] ?? 0,
                ':tracked'   => $tracked,
            ]);
            $count++;
        } catch (Exception $e) {
            log_line("   IG discovery failed for page {$page['platform_id']}: " . $e->getMessage());
        }
    }
    return $count;
}

// Legacy alias for back-compat
function sync_facebook_pages() { return discover_business_pages(); }
function sync_instagram_accounts() { return discover_instagram_accounts(); }

// Sync posts for ALL active+tracked accounts
function sync_all_posts() {
    $accounts = db()->query("SELECT * FROM accounts WHERE is_active=1 AND is_tracked=1")->fetchAll();
    foreach ($accounts as $acc) {
        sync_posts_for_account($acc);
    }
}

// Sync posts for a single account (handles FB, IG, and Threads)
function sync_posts_for_account($acc, $depth = 4) {
    if ($acc['platform'] === 'facebook') {
        sync_facebook_posts($acc, $depth);
    } elseif ($acc['platform'] === 'threads') {
        sync_threads_posts($acc, $depth);
    } else {
        sync_instagram_posts($acc, $depth);
    }
    mark_account_synced($acc['id'], 'posts');
}

function sync_facebook_posts($acc, $depth = 4) {
    $start = date('Y-m-d H:i:s');
    $mode = $depth >= 20 ? 'BACKFILL' : 'recent';
    log_line("-- FB posts ($mode): {$acc['name']}");

    try {
        log_line("   [step 1] fetching posts list (depth=$depth)...");
        $tFetch = microtime(true);
        $posts = GraphAPI::getAll('/' . $acc['platform_id'] . '/posts', [
            'fields' => 'id,message,created_time,permalink_url,full_picture,attachments{media,type},status_type',
            'limit'  => 100,
        ], account_token($acc), $depth);
        $tFetchEnd = round(microtime(true) - $tFetch, 1);
        log_line("   [step 1] got " . count($posts) . " posts in {$tFetchEnd}s");

        $count = 0;
        $total = count($posts);
        foreach ($posts as $post) {
            $count++;
            $tPost = microtime(true);

            $reach = 0;
            $impressions = 0;
            try {
                // Only post_media_view works at post level in v25 (April 2026).
                // post_impressions and post_impressions_unique return (#100) errors.
                // post_media_view = total views — used for both reach and impressions
                // until Meta's "Page Viewer" rollout differentiates them in mid-2026.
                $insights = GraphAPI::get('/' . $post['id'] . '/insights', [
                    'metric' => 'post_media_view',
                ], account_token($acc));
                if (empty($insights['error'])) {
                    foreach ($insights['data'] ?? [] as $m) {
                        $val = is_numeric($m['values'][0]['value'] ?? 0) ? (int)$m['values'][0]['value'] : 0;
                        if ($m['name'] === 'post_media_view') {
                            $impressions = $val;
                            $reach = $val;
                        }
                    }
                }
            } catch (Exception $ie) {
                log_line("   insights skipped for post {$post['id']}: " . $ie->getMessage());
            }

            $engage = GraphAPI::get('/' . $post['id'], [
                'fields' => 'likes.summary(true).limit(0),comments.summary(true).limit(0),shares',
            ], account_token($acc));

            $likes    = $engage['likes']['summary']['total_count']    ?? 0;
            $comments = $engage['comments']['summary']['total_count'] ?? 0;
            $shares   = $engage['shares']['count']                    ?? 0;

            upsert_post([
                'account_id'       => $acc['id'],
                'platform_post_id' => $post['id'],
                'post_type'        => $post['status_type'] ?? ($post['attachments']['data'][0]['type'] ?? 'status'),
                'permalink'        => $post['permalink_url'] ?? null,
                'caption'          => $post['message'] ?? null,
                'media_url'        => $post['full_picture'] ?? null,
                'thumbnail_url'    => $post['full_picture'] ?? null,
                'published_at'     => isset($post['created_time']) ? date('Y-m-d H:i:s', strtotime($post['created_time'])) : null,
                'reach'            => $reach,
                'impressions'      => $impressions,
                'likes'            => $likes,
                'comments'         => $comments,
                'shares'           => $shares,
                'engagement'       => $likes + $comments + $shares,
                'raw_insights'     => json_encode(['v' => 'apr2026']),
            ]);

            $tPostEnd = round(microtime(true) - $tPost, 2);
            if ($depth >= 20 || $count % 10 === 0 || $count === $total) {
                log_line("   [post $count/$total] {$tPostEnd}s · reach=$reach · imp=$impressions · likes=$likes");
            }
        }
        log_sync('posts_fb', $acc['id'], 'success', "Synced $count posts", $count, $start);
        clear_account_error($acc['id']);
    } catch (Exception $e) {
        log_sync('posts_fb', $acc['id'], 'error', $e->getMessage(), 0, $start);
        log_line("   ERROR on {$acc['name']}: " . $e->getMessage());
        record_account_error($acc['id'], $e->getMessage());
    }
}

function sync_instagram_posts($acc, $depth = 4) {
    $start = date('Y-m-d H:i:s');
    $tStart = microtime(true);
    $mode = $depth >= 20 ? 'BACKFILL' : 'recent';
    log_line("-- IG posts ($mode): {$acc['name']}");

    try {
        log_line("   [step 1] fetching IG media list (depth=$depth, limit=25)...");
        $tFetch = microtime(true);
        // Use limit=25 instead of 100 — IG /media is much faster with smaller pages
        $media = GraphAPI::getAll('/' . $acc['platform_id'] . '/media', [
            'fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,like_count,comments_count',
            'limit'  => 25,
        ], account_token($acc), $depth);
        $tFetchEnd = round(microtime(true) - $tFetch, 1);
        log_line("   [step 1] got " . count($media) . " media in {$tFetchEnd}s");

        $count = 0;
        $total = count($media);
        $maxRuntime = 240; // hard ceiling — abort if we're still going after 4 min

        foreach ($media as $m) {
            $count++;
            $tPost = microtime(true);

            // Bail if we've blown past the runtime ceiling
            if (microtime(true) - $tStart > $maxRuntime) {
                log_line("   [TIMEOUT] hit {$maxRuntime}s ceiling, stopping at $count/$total");
                break;
            }

            // IG media metrics, current as of Graph API v22+ (2025/2026):
            //   - `impressions` and `video_views`/`plays` are DEPRECATED → use `views`
            //   - `views` is the universal view count for both feed posts and reels
            $metricList = 'views,reach,likes,comments,shares,saved';

            $insights = GraphAPI::get('/' . $m['id'] . '/insights', [
                'metric' => $metricList,
            ], account_token($acc));

            $metrics = parse_ig_insights($insights);

            // If the combined call errored (e.g. one metric not valid for this
            // media type), retry with the minimal safe set so we still capture
            // views + reach instead of writing all-zeros.
            if (empty($metrics) && !empty($insights['error'])) {
                log_line("   [media $count] insights error, retrying minimal: " . ($insights['error']['message'] ?? '?'));
                $retry = GraphAPI::get('/' . $m['id'] . '/insights', [
                    'metric' => 'views,reach',
                ], account_token($acc));
                $metrics = parse_ig_insights($retry);
                if (!empty($metrics)) $insights = $retry;
            }

            $igViews = $metrics['views'] ?? 0;

            upsert_post([
                'account_id'       => $acc['id'],
                'platform_post_id' => $m['id'],
                'post_type'        => $m['media_type'] ?? null,
                'permalink'        => $m['permalink'] ?? null,
                'caption'          => $m['caption'] ?? null,
                'media_url'        => $m['media_url'] ?? null,
                'thumbnail_url'    => $m['thumbnail_url'] ?? ($m['media_url'] ?? null),
                'published_at'     => isset($m['timestamp']) ? date('Y-m-d H:i:s', strtotime($m['timestamp'])) : null,
                'reach'            => $metrics['reach'] ?? 0,
                'impressions'      => $igViews,
                'likes'            => $metrics['likes'] ?? ($m['like_count'] ?? 0),
                'comments'         => $metrics['comments'] ?? ($m['comments_count'] ?? 0),
                'shares'           => $metrics['shares'] ?? 0,
                'saves'            => $metrics['saved'] ?? 0,
                'video_views'      => $igViews,
                'engagement'       => ($metrics['likes'] ?? 0) + ($metrics['comments'] ?? 0) + ($metrics['shares'] ?? 0) + ($metrics['saved'] ?? 0),
                'raw_insights'     => json_encode($insights),
            ]);

            $tPostEnd = round(microtime(true) - $tPost, 2);
            // Progress log: every post during BACKFILL, every 10th otherwise
            if ($depth >= 20 || $count % 10 === 0 || $count === $total) {
                $reach = $metrics['reach'] ?? 0;
                $likes = $metrics['likes'] ?? ($m['like_count'] ?? 0);
                log_line("   [media $count/$total] {$tPostEnd}s · reach=$reach · likes=$likes");
            }
        }
        log_sync('posts_ig', $acc['id'], 'success', "Synced $count media", $count, $start);
        clear_account_error($acc['id']);
    } catch (Exception $e) {
        log_sync('posts_ig', $acc['id'], 'error', $e->getMessage(), 0, $start);
        log_line("   ERROR on {$acc['name']}: " . $e->getMessage());
        record_account_error($acc['id'], $e->getMessage());
    }
}

function sync_account_insights_for_account($acc, $daysBack = 30) {
    // Threads has a completely different insights shape — handle it separately.
    if ($acc['platform'] === 'threads') {
        sync_threads_account_insights($acc, $daysBack);
        return;
    }

    // Each entry: [metric_name, period, target_column].
    // For reach we fetch all 3 period variants Meta supports — that's how we
    // match Business Manager's "Last 7 days" / "Last 30 days" reach KPIs.
    if ($acc['platform'] === 'facebook') {
        // Verified working metrics for v25 (April 2026):
        //   page_impressions_unique         → Reach (Meta calls this "Total Reach")
        //   page_media_view                 → Views (total content displays)
        //   page_posts_impressions_unique   → Viewers (unique people who saw posts; what Meta calls "Viewers" in BM)
        //   page_post_engagements           → Engagement (post likes+comments+shares+reactions+clicks)
        //   page_follows                    → follower_count (lifetime total)
        //   page_daily_follows              → follows (gross new follows that day, matches Meta "Follows")
        // Note: page_media_viewers / page_media_view_unique / page_views_unique all return
        // "invalid metric" as of April 2026 — Meta announced them but hasn't shipped them.
        $metricsList = [
            ['page_impressions_unique',     'day',     'reach'],
            ['page_impressions_unique',     'week',    'reach_7d'],
            ['page_impressions_unique',     'days_28', 'reach_28d'],
            ['page_post_engagements',       'day',     'interactions'],
            ['page_follows',                'day',     'follower_count'],
            ['page_daily_follows',          'day',     'follows'],
            ['page_media_view',             'day',     'views'],
            ['page_posts_impressions_unique','day',    'viewers'],
            ['page_views_total',            'day',     'profile_views'],
            // Organic-split metrics (used by Monthly Report):
            //   page_impressions                 → views_total    (total content impressions, paid+organic)
            //   page_impressions_organic         → views_organic  (organic content impressions only)
            //   page_impressions_organic_unique  → reach_organic  (organic reach)
            ['page_impressions',                'day',     'views_total'],
            ['page_impressions_organic',        'day',     'views_organic'],
            ['page_impressions_organic_unique', 'day',     'reach_organic'],
        ];
        // FB doesn't use total_value metrics
        $totalValueMetrics = [];
    } else {
        $metricsList = [
            ['reach',          'day',     'reach'],
            ['reach',          'week',    'reach_7d'],
            ['reach',          'days_28', 'reach_28d'],
        ];
        // IG metrics that require metric_type=total_value (no period param).
        // Returns ONE aggregate per request — we issue per-day requests to get line data.
        //
        // follows_and_unfollows is requested with breakdown=follow_type so we can
        // pull GROSS follows (not net of unfollows). The `follower_count` daily
        // metric returns net change which is what was wrong before — March showed
        // 24 instead of 272 because ~248 unfollows were being subtracted out.
        $totalValueMetrics = [
            ['total_interactions',  'interactions'],
            ['views',               'views'],
            ['follows_and_unfollows','follows'],
        ];
    }

    // FB allows 90-day windows; IG enforces a 30-day max per request
    $chunkDays = $acc['platform'] === 'facebook' ? 90 : 30;
    $chunk     = $chunkDays * 86400;

    $now      = time();
    $oldestTs = $now - ($daysBack * 86400);
    $totalDays = 0;
    $errors    = [];

    log_line("   insights: starting {$acc['name']} · " . count($metricsList) . " metric/period combos · $daysBack days · $chunkDays-day chunks");

    // Track columns that already received data — skip subsequent fallback metrics
    // for the same column (e.g., if page_media_views works, skip page_media_view).
    $columnsFilled = [];

    try {
        foreach ($metricsList as [$metric, $period, $targetCol]) {
            // Skip if a previous metric already filled this column
            if (isset($columnsFilled[$targetCol]) && $columnsFilled[$targetCol] > 0) {
                log_line("     · $metric/$period → $targetCol → SKIPPED (already filled)");
                continue;
            }

            $until = $now;
            $perMetric = 0;

            while ($until > $oldestTs) {
                $since = max($oldestTs, $until - $chunk);

                $res = GraphAPI::get('/' . $acc['platform_id'] . '/insights', [
                    'metric' => $metric,
                    'period' => $period,
                    'since'  => $since,
                    'until'  => $until,
                ], account_token($acc));

                if (!empty($res['error'])) {
                    $errors[] = "$metric/$period: " . ($res['error']['message'] ?? '?');
                    break;
                }

                if (!empty($res['data'])) {
                    foreach ($res['data'] as $metricData) {
                        foreach ($metricData['values'] ?? [] as $v) {
                            $endTime = $v['end_time'] ?? '';
                            if (!$endTime) continue;
                            $ts = strtotime($endTime);
                            if (!$ts) continue;
                            // FB's end_time is the END boundary of the daily bucket — for data
                            // covering Apr 26 it returns "2026-04-27T07:00:00+0000", so we
                            // subtract 1 day. IG's end_time IS the data date already (no shift).
                            if ($acc['platform'] === 'facebook') {
                                $date = date('Y-m-d', $ts - 86400);
                            } else {
                                $date = substr($endTime, 0, 10);
                            }

                            $val = is_numeric($v['value'] ?? 0) ? (int)$v['value'] : 0;

                            $stmt = db()->prepare("
                                INSERT INTO account_insights_daily (account_id, date, $targetCol)
                                VALUES (:aid, :date, :val)
                                ON DUPLICATE KEY UPDATE $targetCol = VALUES($targetCol)
                            ");
                            $stmt->execute([
                                ':aid'  => $acc['id'],
                                ':date' => $date,
                                ':val'  => $val,
                            ]);
                            $perMetric++;
                            $totalDays++;
                        }
                    }
                }

                $until = $since - 1;
                if ($since <= $oldestTs) break;
            }
            $columnsFilled[$targetCol] = ($columnsFilled[$targetCol] ?? 0) + $perMetric;
            log_line("     · $metric/$period → $targetCol → $perMetric rows");
        }

        // Total-value metrics: IG only. One API call per day per metric.
        // Full historical range supported (Meta retains ~2 years).
        // Pacing: ~200 req/hr per account limit. We sleep 50ms between calls
        // (≈ 70 req/min) to leave headroom for other syncs.
        if ($acc['platform'] === 'instagram' && !empty($totalValueMetrics)) {
            $tvDays = $daysBack;
            log_line("   total_value metrics: $tvDays days × " . count($totalValueMetrics) . " metrics");
            $tvStart = microtime(true);
            $tvCount = 0;
            for ($d = 0; $d < $tvDays; $d++) {
                $dayStart = strtotime(date('Y-m-d', $now - $d * 86400));
                $dayEnd   = $dayStart + 86399;
                $dateStr  = date('Y-m-d', $dayStart);

                foreach ($totalValueMetrics as [$metric, $col]) {
                    $params = [
                        'metric'      => $metric,
                        'metric_type' => 'total_value',
                        'period'      => 'day',
                        'since'       => $dayStart,
                        'until'       => $dayEnd,
                    ];
                    // follows_and_unfollows must be requested with a breakdown to
                    // separate gross follows from unfollows. Without breakdown the
                    // API returns a combined or net figure that's not useful.
                    if ($metric === 'follows_and_unfollows') {
                        $params['breakdown'] = 'follow_type';
                    }

                    $res = GraphAPI::get('/' . $acc['platform_id'] . '/insights', $params, account_token($acc));

                    if (!empty($res['error'])) {
                        $errors[] = "$metric ($dateStr): " . ($res['error']['message'] ?? '?');
                        // If we hit rate limit, back off and retry later
                        if (stripos($res['error']['message'] ?? '', 'rate') !== false) {
                            log_line("     · rate-limited at day $d, sleeping 60s...");
                            sleep(60);
                        }
                        continue;
                    }

                    $val = 0;
                    foreach ($res['data'] ?? [] as $m) {
                        $tv = $m['total_value'] ?? null;
                        if (!is_array($tv)) continue;

                        // Breakdown shape (used by follows_and_unfollows w/ follow_type):
                        //   total_value.breakdowns[].results[].dimension_values[0] = "FOLLOW" / "UNFOLLOW"
                        //   total_value.breakdowns[].results[].value                = count
                        if (!empty($tv['breakdowns']) && is_array($tv['breakdowns'])) {
                            foreach ($tv['breakdowns'] as $bd) {
                                foreach (($bd['results'] ?? []) as $result) {
                                    $dimKey = strtoupper((string)($result['dimension_values'][0] ?? ''));
                                    // We only want the gross-follows side — never UNFOLLOW.
                                    // Real Meta values vary across API versions; accept FOLLOW / FOLLOWS / FOLLOWER.
                                    if (in_array($dimKey, ['FOLLOW', 'FOLLOWS', 'FOLLOWER'], true)) {
                                        $val = (int)($result['value'] ?? 0);
                                        break 3;
                                    }
                                }
                            }
                            continue;
                        }

                        // Plain shape used by total_interactions, views
                        if (isset($tv['value']) && is_numeric($tv['value'])) {
                            $val = (int)$tv['value'];
                            break;
                        }
                    }

                    db_with_retry(function() use ($col, $acc, $dateStr, $val) {
                        $stmt = db()->prepare("
                            INSERT INTO account_insights_daily (account_id, date, $col)
                            VALUES (:aid, :date, :val)
                            ON DUPLICATE KEY UPDATE $col = VALUES($col)
                        ");
                        $stmt->execute([':aid' => $acc['id'], ':date' => $dateStr, ':val' => $val]);
                    });
                    $tvCount++;
                    usleep(50000); // 50ms between calls
                }

                // Progress log every 30 days
                if ($d > 0 && $d % 30 === 0) {
                    $elapsed = round(microtime(true) - $tvStart, 1);
                    log_line("     · day $d/$tvDays · {$tvCount} writes · {$elapsed}s elapsed");
                }
            }
            $tvElapsed = round(microtime(true) - $tvStart, 1);
            log_line("     · total_value done · $tvCount writes in {$tvElapsed}s");
        }

        if (!empty($errors)) {
            log_line("   insights: errors → " . implode(' | ', $errors));
        }
        log_line("   insights: {$acc['name']} — $totalDays day-rows total");
        mark_account_synced($acc['id'], 'insights');
    } catch (Exception $e) {
        log_line("   account_insights error on {$acc['name']}: " . $e->getMessage());
        record_account_error($acc['id'], 'Account insights: ' . $e->getMessage());
    }
}

function sync_account_insights($daysBack = 30) {
    $accounts = db()->query("SELECT * FROM accounts WHERE is_active=1 AND is_tracked=1")->fetchAll();
    foreach ($accounts as $acc) {
        sync_account_insights_for_account($acc, $daysBack);
    }
    log_line("-- Account insights synced ($daysBack days)");
}

function sync_demographics_for_account($acc) {
    if ($acc['platform'] === 'instagram') {
        fetch_ig_demographics($acc);
    } elseif ($acc['platform'] === 'threads') {
        fetch_threads_demographics($acc);
    } else {
        fetch_fb_demographics($acc);
    }
    mark_account_synced($acc['id'], 'demographics');
}

function sync_demographics() {
    $accounts = db()->query("SELECT * FROM accounts WHERE is_active=1 AND is_tracked=1")->fetchAll();
    foreach ($accounts as $acc) {
        sync_demographics_for_account($acc);
    }
    log_line("-- Demographics synced");
}

function fetch_ig_demographics($acc) {
    foreach (['age', 'gender', 'country', 'city'] as $breakdown) {
        try {
            $res = GraphAPI::get('/' . $acc['platform_id'] . '/insights', [
                'metric'      => 'follower_demographics',
                'period'      => 'lifetime',
                'metric_type' => 'total_value',
                'breakdown'   => $breakdown,
            ], account_token($acc));

            $results = $res['data'][0]['total_value']['breakdowns'][0]['results'] ?? [];
            foreach ($results as $r) {
                $key = is_array($r['dimension_values']) ? implode('.', $r['dimension_values']) : $r['dimension_values'];
                $val = (int)($r['value'] ?? 0);
                save_demographic($acc['id'], $breakdown, $key, $val);
            }
        } catch (Exception $e) {
            log_line("   IG demo '{$breakdown}' failed for {$acc['name']}: " . $e->getMessage());
        }
    }
}

function fetch_fb_demographics($acc) {
    try {
        $res = GraphAPI::get('/' . $acc['platform_id'] . '/insights', [
            'metric' => 'page_fans_gender_age,page_fans_country,page_fans_city',
            'period' => 'lifetime',
        ], account_token($acc));

        foreach ($res['data'] ?? [] as $metric) {
            $values = end($metric['values'])['value'] ?? [];
            if (!is_array($values)) continue;

            $type = 'age_gender';
            if (strpos($metric['name'], 'country') !== false) $type = 'country';
            elseif (strpos($metric['name'], 'city') !== false) $type = 'city';

            foreach ($values as $key => $val) {
                save_demographic($acc['id'], $type, (string)$key, (int)$val);
            }
        }
    } catch (Exception $e) {
        log_line("   FB demo failed for {$acc['name']}: " . $e->getMessage());
    }
}

function save_demographic($accountId, $type, $key, $value) {
    $stmt = db()->prepare("
        INSERT INTO audience_demographics (account_id, breakdown_type, breakdown_key, value)
        VALUES (:aid, :type, :key, :val)
        ON DUPLICATE KEY UPDATE value = VALUES(value)
    ");
    $stmt->execute([':aid' => $accountId, ':type' => $type, ':key' => $key, ':val' => $value]);
}

// ==================================================================
// HELPERS
// ==================================================================

function upsert_post($d) {
    $stmt = db()->prepare("
        INSERT INTO posts (account_id, platform_post_id, post_type, permalink, caption, media_url, thumbnail_url,
                           published_at, reach, impressions, likes, comments, shares, saves, video_views, engagement, raw_insights)
        VALUES (:account_id, :platform_post_id, :post_type, :permalink, :caption, :media_url, :thumbnail_url,
                :published_at, :reach, :impressions, :likes, :comments, :shares, :saves, :video_views, :engagement, :raw_insights)
        ON DUPLICATE KEY UPDATE
            caption = VALUES(caption),
            media_url = VALUES(media_url),
            thumbnail_url = VALUES(thumbnail_url),
            reach = VALUES(reach),
            impressions = VALUES(impressions),
            likes = VALUES(likes),
            comments = VALUES(comments),
            shares = VALUES(shares),
            saves = VALUES(saves),
            video_views = VALUES(video_views),
            engagement = VALUES(engagement),
            raw_insights = VALUES(raw_insights)
    ");
    $d += ['saves' => 0, 'video_views' => 0, 'impressions' => 0];
    $stmt->execute([
        ':account_id'       => $d['account_id'],
        ':platform_post_id' => $d['platform_post_id'],
        ':post_type'        => $d['post_type'],
        ':permalink'        => $d['permalink'],
        ':caption'          => $d['caption'],
        ':media_url'        => $d['media_url'],
        ':thumbnail_url'    => $d['thumbnail_url'],
        ':published_at'     => $d['published_at'],
        // reach is nullable — preserve NULL for platforms (e.g. Threads) that
        // don't expose a reach metric. Cast to int only when an actual value is present.
        ':reach'            => ($d['reach'] === null) ? null : (int)$d['reach'],
        ':impressions'      => (int)$d['impressions'],
        ':likes'            => (int)$d['likes'],
        ':comments'         => (int)$d['comments'],
        ':shares'           => (int)$d['shares'],
        ':saves'            => (int)$d['saves'],
        ':video_views'      => (int)$d['video_views'],
        ':engagement'       => (int)$d['engagement'],
        ':raw_insights'     => $d['raw_insights'],
    ]);
}

function parse_fb_insights($res) {
    $out = ['reach' => 0, 'impressions' => 0];
    foreach ($res['data'] ?? [] as $m) {
        $val = $m['values'][0]['value'] ?? 0;
        if ($m['name'] === 'post_impressions')         $out['impressions'] = is_numeric($val) ? $val : 0;
        if ($m['name'] === 'post_impressions_unique')  $out['reach']       = is_numeric($val) ? $val : 0;
    }
    return $out;
}

/**
 * Fetch IG total-value metrics on demand for a given date range.
 * These metrics (views, total_interactions, accounts_engaged, etc.) only support
 * metric_type=total_value — they return ONE number for the entire window, no daily breakdown.
 * Returns ['views' => N, 'total_interactions' => N, ...] keyed by metric name.
 *
 * Cached in-memory for this request (not persisted to DB).
 */
function ig_total_value_metrics($acc, $since, $until, $metrics = ['views', 'total_interactions', 'accounts_engaged']) {
    static $cache = [];
    $key = $acc['id'] . ':' . $since . ':' . $until . ':' . implode(',', $metrics);
    if (isset($cache[$key])) return $cache[$key];

    $out = array_fill_keys($metrics, 0);

    if ($acc['platform'] !== 'instagram') {
        $cache[$key] = $out;
        return $out;
    }

    $res = GraphAPI::get('/' . $acc['platform_id'] . '/insights', [
        'metric'      => implode(',', $metrics),
        'metric_type' => 'total_value',
        'since'       => $since,
        'until'       => $until,
    ], account_token($acc));

    if (!empty($res['data'])) {
        foreach ($res['data'] as $m) {
            $name = $m['name'] ?? '';
            $val  = $m['total_value']['value'] ?? 0;
            if (in_array($name, $metrics)) {
                $out[$name] = is_numeric($val) ? (int)$val : 0;
            }
        }
    }

    $cache[$key] = $out;
    return $out;
}

function parse_ig_insights($res) {
    $out = [];
    foreach ($res['data'] ?? [] as $m) {
        $out[$m['name']] = $m['values'][0]['value'] ?? 0;
    }
    return $out;
}

function map_insight_to_column($name) {
    $map = [
        // FB — verified working April 2026 v25
        'page_impressions_unique'  => 'reach',           // unique people reached (matches BM Reach)
        'page_media_view'          => 'impressions',     // total views (matches BM Views)
        'page_post_engagements'    => 'website_clicks',  // total post engagements
        'page_follows'             => 'follower_count',  // total followers that day
        'page_views_total'         => 'profile_views',   // profile/page views
        // FB legacy (kept for old data — these now error from Meta)
        'page_impressions'         => 'impressions',
        'page_fans'                => 'follower_count',
        // Instagram — verified working April 2026 v25
        'reach'                    => 'reach',
        'follower_count'           => 'follower_count',  // IG returns daily delta of follows
    ];
    return $map[$name] ?? null;
}

function mark_account_synced($accountId, $what) {
    $col = [
        'posts'        => 'last_synced_posts',
        'insights'     => 'last_synced_insights',
        'demographics' => 'last_synced_demographics',
    ][$what] ?? null;
    if (!$col) return;

    $stmt = db()->prepare("UPDATE accounts SET $col = NOW() WHERE id = :id");
    $stmt->execute([':id' => $accountId]);
}

function record_account_error($accountId, $message) {
    $stmt = db()->prepare("UPDATE accounts SET last_error = :m, last_error_at = NOW() WHERE id = :id");
    $stmt->execute([':m' => mb_substr($message, 0, 500), ':id' => $accountId]);
}

function clear_account_error($accountId) {
    $stmt = db()->prepare("UPDATE accounts SET last_error = NULL, last_error_at = NULL WHERE id = :id");
    $stmt->execute([':id' => $accountId]);
}

function log_line($msg) {
    echo $msg . "\n";
    error_log("[sync] $msg");

    // Also write to the backfill log file if backfill.php opened one
    if (isset($GLOBALS['logFh']) && $GLOBALS['logFh']) {
        @fwrite($GLOBALS['logFh'], $msg . "\n");
        @fflush($GLOBALS['logFh']);
    }
    // CLI: flush stdout so cron output streams to a tail -f if used
    if (php_sapi_name() === 'cli') {
        @flush();
    }
}

function log_sync($type, $accountId, $status, $msg, $count, $start) {
    $stmt = db()->prepare("
        INSERT INTO sync_log (job_type, account_id, status, message, items_synced, started_at, finished_at)
        VALUES (:type, :aid, :status, :msg, :count, :start, :end)
    ");
    $stmt->execute([
        ':type'   => $type,
        ':aid'    => $accountId,
        ':status' => $status,
        ':msg'    => $msg,
        ':count'  => $count,
        ':start'  => $start,
        ':end'    => date('Y-m-d H:i:s'),
    ]);
}

// ==================================================================
// SMART-SYNC PICKER — choose which accounts are "due" right now
// ==================================================================

/**
 * Returns accounts due for a post-sync, based on priority and last_synced_posts.
 * Priority windows (how stale counts as "due"):
 *   high    → 15 min
 *   normal  → 60 min
 *   low     → 240 min (4 hours)
 */
function accounts_due_for_posts($limit = 5) {
    $sql = "
        SELECT * FROM accounts
        WHERE is_active = 1 AND is_tracked = 1
          AND (
              (sync_priority = 'high'   AND (last_synced_posts IS NULL OR last_synced_posts < DATE_SUB(NOW(), INTERVAL 15 MINUTE)))
           OR (sync_priority = 'normal' AND (last_synced_posts IS NULL OR last_synced_posts < DATE_SUB(NOW(), INTERVAL 60 MINUTE)))
           OR (sync_priority = 'low'    AND (last_synced_posts IS NULL OR last_synced_posts < DATE_SUB(NOW(), INTERVAL 240 MINUTE)))
          )
        ORDER BY
            FIELD(sync_priority, 'high', 'normal', 'low'),
            COALESCE(last_synced_posts, '1970-01-01') ASC
        LIMIT :lim
    ";
    $stmt = db()->prepare($sql);
    $stmt->bindValue(':lim', (int)$limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function accounts_due_for_insights($limit = 5) {
    // Insights change less often — refresh every 2 / 6 / 24 hours
    $sql = "
        SELECT * FROM accounts
        WHERE is_active = 1 AND is_tracked = 1
          AND (
              (sync_priority = 'high'   AND (last_synced_insights IS NULL OR last_synced_insights < DATE_SUB(NOW(), INTERVAL 2 HOUR)))
           OR (sync_priority = 'normal' AND (last_synced_insights IS NULL OR last_synced_insights < DATE_SUB(NOW(), INTERVAL 6 HOUR)))
           OR (sync_priority = 'low'    AND (last_synced_insights IS NULL OR last_synced_insights < DATE_SUB(NOW(), INTERVAL 24 HOUR)))
          )
        ORDER BY COALESCE(last_synced_insights, '1970-01-01') ASC
        LIMIT :lim
    ";
    $stmt = db()->prepare($sql);
    $stmt->bindValue(':lim', (int)$limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function accounts_due_for_demographics($limit = 3) {
    // Demographics are slow-moving — once per day is fine
    $sql = "
        SELECT * FROM accounts
        WHERE is_active = 1 AND is_tracked = 1
          AND (last_synced_demographics IS NULL OR last_synced_demographics < DATE_SUB(NOW(), INTERVAL 24 HOUR))
        ORDER BY COALESCE(last_synced_demographics, '1970-01-01') ASC
        LIMIT :lim
    ";
    $stmt = db()->prepare($sql);
    $stmt->bindValue(':lim', (int)$limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

// ==================================================================
// THREADS — posts, account insights, demographics, token refresh
// ==================================================================
//
// Metric mapping into the existing posts/account_insights schema:
//
//   POSTS:
//     Threads       →  posts column
//     ─────────────────────────────────
//     views         →  reach + impressions   (Threads doesn't separate them)
//     likes         →  likes
//     replies       →  comments              (closest analog)
//     reposts       →  shares                (closest analog)
//     quotes        →  saves                 (slot reuse — quotes are
//                                              "captured-and-redistributed",
//                                              same idea as IG saves)
//     engagement = likes + replies + reposts + quotes
//
//   ACCOUNT INSIGHTS (account_insights_daily):
//     views (per day)       →  views, impressions
//     followers (lifetime)  →  follower_count (refreshed on every sync)
//
//   DEMOGRAPHICS (audience_demographics):
//     country / city / age / gender via /me/threads_insights
//     metric=follower_demographics, breakdown=...
// ==================================================================

function sync_threads_posts($acc, $depth = 4) {
    $start = date('Y-m-d H:i:s');
    $mode = $depth >= 20 ? 'BACKFILL' : 'recent';
    log_line("-- Threads posts ($mode): {$acc['name']}");

    $token = account_token($acc);
    if (empty($token)) {
        log_line("   ERROR: no token on Threads account {$acc['name']}");
        record_account_error($acc['id'], 'No Threads access token — re-connect from Settings.');
        return;
    }

    try {
        log_line("   [step 1] fetching threads list (depth=$depth)...");
        $tFetch = microtime(true);
        $threads = ThreadsAPI::getAll('/me/threads', [
            'fields' => 'id,media_type,media_url,permalink,username,text,timestamp,shortcode,thumbnail_url,is_quote_post',
            'limit'  => 50,
        ], $token, $depth);
        $tFetchEnd = round(microtime(true) - $tFetch, 1);
        log_line("   [step 1] got " . count($threads) . " threads in {$tFetchEnd}s");

        $count = 0;
        $total = count($threads);
        foreach ($threads as $t) {
            $count++;

            // Per-post insights. Available metrics: views, likes, replies, reposts, quotes, shares
            // The Threads API has no "reach" — we leave that column NULL.
            // shares is a newer Threads metric (Meta added late 2025); we request it
            // and tolerate the metric being missing on older posts.
            $views = 0; $likes = 0; $replies = 0; $reposts = 0; $quotes = 0; $shares = 0;
            try {
                $insights = ThreadsAPI::get('/' . $t['id'] . '/insights', [
                    'metric' => 'views,likes,replies,reposts,quotes,shares',
                ], $token);
                if (empty($insights['error'])) {
                    foreach ($insights['data'] ?? [] as $m) {
                        $val = is_numeric($m['values'][0]['value'] ?? 0) ? (int)$m['values'][0]['value'] : 0;
                        switch ($m['name']) {
                            case 'views':   $views   = $val; break;
                            case 'likes':   $likes   = $val; break;
                            case 'replies': $replies = $val; break;
                            case 'reposts': $reposts = $val; break;
                            case 'quotes':  $quotes  = $val; break;
                            case 'shares':  $shares  = $val; break;
                        }
                    }
                }
            } catch (Exception $ie) {
                log_line("   insights skipped for thread {$t['id']}: " . $ie->getMessage());
            }

            $caption = $t['text'] ?? null;
            $postType = $t['media_type'] ?? 'TEXT_POST';

            // Threads → schema column mapping (revised):
            //   likes    → likes
            //   replies  → comments
            //   shares   → shares      (native Threads "shares" metric)
            //   reposts  → saves       (Threads has no saves; reposts repurposes the column)
            //   quotes   → saves       (added to reposts; both are "redistribution" actions)
            //   views    → impressions (and the dashboard's "views" column)
            //   reach    → NULL        (Threads API does not expose reach)
            //
            // engagement = likes + replies + shares + reposts + quotes
            //   (matches the dashboard's likes+comments+shares+saves sum)
            $savesCol      = $reposts + $quotes;
            $engagementSum = $likes + $replies + $shares + $reposts + $quotes;

            upsert_post([
                'account_id'       => $acc['id'],
                'platform_post_id' => $t['id'],
                'post_type'        => $postType,
                'permalink'        => $t['permalink'] ?? null,
                'caption'          => $caption,
                'media_url'        => $t['media_url'] ?? null,
                'thumbnail_url'    => $t['thumbnail_url'] ?? ($t['media_url'] ?? null),
                'published_at'     => isset($t['timestamp']) ? date('Y-m-d H:i:s', strtotime($t['timestamp'])) : null,
                'reach'            => null,                 // explicit NULL — no reach on Threads
                'impressions'      => $views,
                'likes'            => $likes,
                'comments'         => $replies,
                'shares'           => $shares,
                'saves'            => $savesCol,
                'video_views'      => 0,
                'engagement'       => $engagementSum,
                'raw_insights'     => json_encode([
                    'platform' => 'threads',
                    'views'    => $views,
                    'likes'    => $likes,
                    'replies'  => $replies,
                    'reposts'  => $reposts,
                    'quotes'   => $quotes,
                    'shares'   => $shares,
                ]),
            ]);

            if ($depth >= 20 || $count % 10 === 0 || $count === $total) {
                log_line("   [thread $count/$total] views=$views · likes=$likes · replies=$replies · reposts=$reposts");
            }
        }
        log_sync('posts_threads', $acc['id'], 'success', "Synced $count threads", $count, $start);
        clear_account_error($acc['id']);
    } catch (Exception $e) {
        log_sync('posts_threads', $acc['id'], 'error', $e->getMessage(), 0, $start);
        log_line("   ERROR on {$acc['name']}: " . $e->getMessage());
        record_account_error($acc['id'], $e->getMessage());
    }
}

function sync_threads_account_insights($acc, $daysBack = 30) {
    $start = date('Y-m-d H:i:s');
    log_line("-- Threads insights: {$acc['name']} ($daysBack days)");

    $token = account_token($acc);
    if (empty($token)) {
        record_account_error($acc['id'], 'No Threads access token — re-connect from Settings.');
        return;
    }

    // Threads API: since/until on user insights does NOT work for dates before
    // April 13, 2024 (Unix 1712991600). Clamp our window to that floor so we
    // don't waste a request asking for un-fetchable history.
    $threadsApiFloor = 1712991600; // 2024-04-13 UTC
    $now      = time();
    $oldestTs = max($threadsApiFloor, $now - ($daysBack * 86400));
    $totalDays = 0;

    // Threads' /me/threads_insights with the `views` metric supports a
    // since/until window, but in practice Meta caps each request to ~30 days.
    // We chunk to be safe — same pattern as the IG sync.
    $chunkSeconds = 30 * 86400;

    try {
        $until = $now;
        while ($until > $oldestTs) {
            $since = max($oldestTs, $until - $chunkSeconds);

            $res = ThreadsAPI::get('/me/threads_insights', [
                'metric' => 'views',
                'since'  => $since,
                'until'  => $until,
            ], $token);

            if (!empty($res['error'])) {
                $msg = $res['error']['message'] ?? '?';
                log_line("     · chunk " . date('Y-m-d', $since) . "→" . date('Y-m-d', $until) . " failed: $msg");
                // If the API says "no data" for older dates, just stop walking back.
                if (stripos($msg, 'no data') !== false || stripos($msg, 'unsupported') !== false) {
                    break;
                }
                // Otherwise advance and keep trying older chunks
                $until = $since - 1;
                continue;
            }

            foreach ($res['data'] ?? [] as $metric) {
                if (($metric['name'] ?? '') !== 'views') continue;
                foreach ($metric['values'] ?? [] as $v) {
                    $endTime = $v['end_time'] ?? '';
                    if (!$endTime) continue;
                    $date = substr($endTime, 0, 10);
                    $val  = is_numeric($v['value'] ?? 0) ? (int)$v['value'] : 0;

                    // Threads has no 'reach' metric — leave that column NULL.
                    // We only write views + impressions (mirror of views).
                    $stmt = db()->prepare("
                        INSERT INTO account_insights_daily (account_id, date, views, impressions)
                        VALUES (:aid, :date, :v1, :v2)
                        ON DUPLICATE KEY UPDATE
                            views = VALUES(views),
                            impressions = VALUES(impressions)
                    ");
                    $stmt->execute([':aid' => $acc['id'], ':date' => $date, ':v1' => $val, ':v2' => $val]);
                    $totalDays++;
                }
            }

            $until = $since - 1;
        }
        log_line("     · views → $totalDays day-rows");

        // Lifetime followers_count — single number, refresh accounts.followers_count
        // and stamp it on today's row of account_insights_daily.
        $followers = 0;
        $resF = ThreadsAPI::get('/me/threads_insights', [
            'metric' => 'followers_count',
        ], $token);
        if (empty($resF['error'])) {
            foreach ($resF['data'] ?? [] as $m) {
                if (($m['name'] ?? '') === 'followers_count') {
                    // Threads returns followers_count as either total_value or
                    // values[0].value depending on rollout — try both.
                    $followers = (int)($m['total_value']['value']
                        ?? $m['values'][0]['value']
                        ?? 0);
                }
            }
        }
        if ($followers > 0) {
            $stmt = db()->prepare("UPDATE accounts SET followers_count = :f WHERE id = :id");
            $stmt->execute([':f' => $followers, ':id' => $acc['id']]);

            $today = date('Y-m-d');
            $stmt = db()->prepare("
                INSERT INTO account_insights_daily (account_id, date, follower_count)
                VALUES (:aid, :date, :f)
                ON DUPLICATE KEY UPDATE follower_count = VALUES(follower_count)
            ");
            $stmt->execute([':aid' => $acc['id'], ':date' => $today, ':f' => $followers]);
            log_line("     · followers_count = $followers");
        }

        log_sync('insights_threads', $acc['id'], 'success', "Synced $totalDays days + followers", $totalDays, $start);
        mark_account_synced($acc['id'], 'insights');
        clear_account_error($acc['id']);
    } catch (Exception $e) {
        log_sync('insights_threads', $acc['id'], 'error', $e->getMessage(), 0, $start);
        log_line("   ERROR on {$acc['name']}: " . $e->getMessage());
        record_account_error($acc['id'], 'Threads insights: ' . $e->getMessage());
    }
}

function fetch_threads_demographics($acc) {
    $token = account_token($acc);
    if (empty($token)) return;

    // Threads supports breakdown values: country, city, age, gender
    // via /me/threads_insights?metric=follower_demographics&breakdown=...
    foreach (['country', 'city', 'age', 'gender'] as $breakdown) {
        try {
            $res = ThreadsAPI::get('/me/threads_insights', [
                'metric'    => 'follower_demographics',
                'breakdown' => $breakdown,
            ], $token);

            if (!empty($res['error'])) {
                log_line("   Threads demo '$breakdown' failed for {$acc['name']}: " . ($res['error']['message'] ?? '?'));
                continue;
            }

            // Response shape: data[0].total_value.breakdowns[0].results[]
            //   each result: { dimension_values: ["US"], value: 12345 }
            $results = $res['data'][0]['total_value']['breakdowns'][0]['results'] ?? [];
            foreach ($results as $r) {
                $dims = $r['dimension_values'] ?? [];
                $key = is_array($dims) ? implode('.', $dims) : (string)$dims;
                if ($key === '') continue;
                $val = (int)($r['value'] ?? 0);
                save_demographic($acc['id'], $breakdown, $key, $val);
            }
        } catch (Exception $e) {
            log_line("   Threads demo '$breakdown' exception for {$acc['name']}: " . $e->getMessage());
        }
    }
}

/**
 * Refresh a single Threads account's long-lived token.
 * Returns true if refreshed, false if skipped or failed.
 */
function refresh_threads_token($acc) {
    if ($acc['platform'] !== 'threads') return false;
    if (empty($acc['access_token']))    return false;

    $res = ThreadsAPI::refreshLongLivedToken($acc['access_token']);
    if (!empty($res['error']) || empty($res['access_token'])) {
        $err = $res['error']['message'] ?? 'Refresh returned no token';
        log_line("   Threads refresh failed for {$acc['name']}: $err");
        record_account_error($acc['id'], 'Token refresh: ' . $err);
        return false;
    }

    // expires_in is seconds; default to 60 days if missing
    $expiresIn = (int)($res['expires_in'] ?? (60 * 86400));
    $expiresAt = date('Y-m-d H:i:s', time() + $expiresIn);

    $stmt = db()->prepare("
        UPDATE accounts
        SET access_token = :t, token_expires_at = :e
        WHERE id = :id
    ");
    $stmt->execute([
        ':t'  => $res['access_token'],
        ':e'  => $expiresAt,
        ':id' => $acc['id'],
    ]);
    log_line("   Threads token refreshed for {$acc['name']} (expires $expiresAt)");
    clear_account_error($acc['id']);
    return true;
}

/**
 * Refresh all Threads tokens that expire within the next $thresholdDays.
 * Run from cron daily; tokens are 60-day so this gives ~10 day grace window
 * by default to catch missed runs.
 */
function refresh_threads_tokens_due($thresholdDays = 10) {
    $stmt = db()->prepare("
        SELECT * FROM accounts
        WHERE platform = 'threads' AND is_active = 1
          AND access_token IS NOT NULL
          AND (token_expires_at IS NULL
               OR token_expires_at < DATE_ADD(NOW(), INTERVAL :d DAY))
    ");
    $stmt->bindValue(':d', (int)$thresholdDays, PDO::PARAM_INT);
    $stmt->execute();
    $accounts = $stmt->fetchAll();

    $refreshed = 0;
    foreach ($accounts as $acc) {
        if (refresh_threads_token($acc)) $refreshed++;
    }
    log_line("-- Threads tokens: refreshed $refreshed of " . count($accounts) . " due");
    return $refreshed;
}
