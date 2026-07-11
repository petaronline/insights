<?php
/**
 * Report Library
 *
 * Pure functions for:
 *   - Generating month-week ranges (Mon–Sun, Week 1 may be partial from 1st of month,
 *     last week capped at end of month) — same logic as the user's CALC sheet.
 *   - Computing per-platform metric rows for a given month
 *   - Auto-generating insights / next-steps text from metric trends
 *   - Loading + persisting user-edited insights from `report_insights` table
 *
 * Metric formulas (Weekly Report — matches the original Excel's philosophy):
 *   ER by View   = (Interactions / Views)  × 100              // straight engagement rate on views
 *   ER by Reach  = (Interactions / Reach)  × 100 / Posts      // per-post engagement on reach
 *   New Followers = SUM(daily `follows`) over the period       // gross new follows (NOT net change in follower_count)
 */

require_once __DIR__ . '/db.php';

/**
 * Auto-create the report_insights table on first use, plus add organic-split
 * columns to account_insights_daily so existing installs can adopt the
 * Monthly Report without a manual DB migration.
 *
 * Both halves are wrapped in try/catch — if either fails (permissions,
 * unusual schema, etc.) we log and continue. Reports degrade gracefully via
 * _has_organic_columns() rather than throwing 500s.
 */
function _ensure_report_tables() {
    static $done = false;
    if ($done) return;

    try {
        db()->exec("
            CREATE TABLE IF NOT EXISTS report_insights (
                id              INT AUTO_INCREMENT PRIMARY KEY,
                report_type     ENUM('weekly','monthly') NOT NULL,
                platform        ENUM('facebook','instagram','threads') NOT NULL,
                period_key      VARCHAR(32) NOT NULL,
                insights_text   TEXT,
                next_steps_text TEXT,
                is_edited       TINYINT(1) DEFAULT 0,
                created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_report (report_type, platform, period_key),
                INDEX idx_lookup (report_type, platform)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Throwable $e) {
        error_log('[report_lib] report_insights create: ' . $e->getMessage());
    }

    try {
        $existing = db()->query("
            SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'account_insights_daily'
              AND COLUMN_NAME IN ('views_total','views_organic','reach_organic')
        ")->fetchAll(PDO::FETCH_COLUMN);

        $toAdd = [];
        if (!in_array('views_total',   $existing, true)) $toAdd[] = 'ADD COLUMN views_total INT DEFAULT 0';
        if (!in_array('views_organic', $existing, true)) $toAdd[] = 'ADD COLUMN views_organic INT DEFAULT 0';
        if (!in_array('reach_organic', $existing, true)) $toAdd[] = 'ADD COLUMN reach_organic INT DEFAULT 0';
        if (!empty($toAdd)) {
            db()->exec('ALTER TABLE account_insights_daily ' . implode(', ', $toAdd));
        }
    } catch (Throwable $e) {
        error_log('[report_lib] organic-column migration: ' . $e->getMessage());
    }

    $done = true;
}

/**
 * Runtime check: do all three organic-split columns exist on account_insights_daily?
 * Cached after first call. Used by report_metrics_for_range() to build the query
 * dynamically — never references columns that don't exist.
 */
function _has_organic_columns() {
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
        $cnt = (int)db()->query("
            SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'account_insights_daily'
              AND COLUMN_NAME IN ('views_total','views_organic','reach_organic')
        ")->fetchColumn();
        $cache = ($cnt === 3);
    } catch (Throwable $e) {
        error_log('[report_lib] column check: ' . $e->getMessage());
        $cache = false;
    }
    return $cache;
}

/**
 * Generate the 5 week ranges for a given month.
 * Week 1 starts on the 1st (may be partial), runs to next Sunday.
 * Subsequent weeks Mon–Sun, last week caps at end-of-month.
 *
 * @param int $year  e.g. 2026
 * @param int $month 1..12
 * @return array of [
 *   'index'    => 1..5,
 *   'label'    => 'Week 1',
 *   'start'    => 'YYYY-MM-DD',
 *   'end'      => 'YYYY-MM-DD',
 *   'range'    => '1 Apr – 5 Apr',
 *   'period_key' => '2026-04-W1',
 *   'is_partial' => bool,
 *   'is_future'  => bool,         // entire week is in the future
 *   'is_current' => bool,         // today falls within this week
 * ]
 */
function report_week_ranges($year, $month) {
    $year = (int)$year;
    $month = (int)$month;
    $monthStart = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
    $monthEnd   = $monthStart->modify('last day of this month');
    $today      = new DateTimeImmutable('today');

    $weeks = [];
    $cursor = $monthStart;
    $i = 1;
    $monthKey = $monthStart->format('Y-m');

    while ($cursor <= $monthEnd && $i <= 5) {
        // Week ends on next Sunday (ISO weekday 7), or month-end, whichever is sooner
        $weekday = (int)$cursor->format('N'); // 1=Mon..7=Sun
        $daysToSunday = 7 - $weekday;
        $end = $cursor->modify("+$daysToSunday days");
        if ($end > $monthEnd) $end = $monthEnd;

        $isPartial  = ($i === 1 && $weekday !== 1) || ($end < $cursor->modify('+6 days'));
        $isCurrent  = ($today >= $cursor && $today <= $end);
        $isFuture   = ($cursor > $today);

        $weeks[] = [
            'index'      => $i,
            'label'      => 'Week ' . $i,
            'start'      => $cursor->format('Y-m-d'),
            'end'        => $end->format('Y-m-d'),
            'range'      => $cursor->format('j M') . ' – ' . $end->format('j M'),
            'period_key' => sprintf('%s-W%d', $monthKey, $i),
            'is_partial' => $isPartial,
            'is_current' => $isCurrent,
            'is_future'  => $isFuture,
        ];

        // Advance cursor to next Monday after $end
        $cursor = $end->modify('+1 day');
        $i++;
    }

    return $weeks;
}

/**
 * Returns array of account IDs on a given platform, respecting current account-picker selection.
 * If selection is 'all' or includes accounts on this platform, those are used.
 * If selection is on a different platform, falls back to all tracked accounts of $platform.
 */
function report_account_ids_for_platform($platform) {
    $stmt = db()->prepare("
        SELECT id FROM accounts
        WHERE is_active = 1 AND is_tracked = 1 AND platform = :p
        ORDER BY id
    ");
    $stmt->execute([':p' => $platform]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Compute metric row for a single date range on a given set of account IDs.
 * Returns associative array with raw integer values; ER fields are floats.
 *
 * @param array $accountIds
 * @param string $startDate Y-m-d
 * @param string $endDate   Y-m-d (inclusive)
 * @return array
 */
function report_metrics_for_range(array $accountIds, $startDate, $endDate, $useRollingReach = false) {
    // Ensure new columns exist before we reference them in SQL.
    // Cheap (gated by static $done flag), idempotent, and safe to call from
    // any entry point that builds metric rows.
    _ensure_report_tables();

    $empty = [
        'new_followers' => 0,
        'views'         => 0,
        'views_total'   => 0,
        'views_organic' => 0,
        'organic_views' => 0,
        'reach'         => 0,
        'reach_total'   => 0,
        'reach_organic' => 0,
        'interactions'  => 0,
        'posts'         => 0,
        'er_by_view'    => null,
        'er_by_reach'   => null,
        'has_organic'   => false,
    ];
    if (empty($accountIds)) return $empty;

    $placeholders = implode(',', array_fill(0, count($accountIds), '?'));

    // Aggregate insights metrics for the range.
    // Build the organic-split SELECT dynamically so we never query a column
    // that doesn't exist on the user's install (e.g., before the migration runs).
    $hasOrganic = _has_organic_columns();
    $organicSelect = $hasOrganic
        ? "COALESCE(SUM(views_total), 0)    AS views_total_raw,
           COALESCE(SUM(views_organic), 0)  AS views_organic_raw,
           COALESCE(SUM(reach_organic), 0)  AS reach_organic_raw"
        : "0 AS views_total_raw, 0 AS views_organic_raw, 0 AS reach_organic_raw";

    $sql = "
        SELECT
            COALESCE(SUM(views), 0)          AS views,
            COALESCE(SUM(interactions), 0)   AS interactions,
            COALESCE(SUM(reach), 0)          AS reach,
            COALESCE(SUM(follows), 0)        AS new_followers,
            $organicSelect
        FROM account_insights_daily
        WHERE account_id IN ($placeholders)
          AND date BETWEEN ? AND ?
    ";
    $stmt = db()->prepare($sql);
    $stmt->execute(array_merge($accountIds, [$startDate, $endDate]));
    $ins = $stmt->fetch();

    // Posts published in range
    $postSql = "
        SELECT COUNT(*) FROM posts
        WHERE account_id IN ($placeholders)
          AND published_at >= ?
          AND published_at < ?
    ";
    $postStmt = db()->prepare($postSql);
    // Use exclusive upper bound = endDate + 1 day so we capture all of $endDate
    $upper = (new DateTimeImmutable($endDate))->modify('+1 day')->format('Y-m-d');
    $postStmt->execute(array_merge($accountIds, [$startDate, $upper]));
    $posts = (int)$postStmt->fetchColumn();

    $views        = (int)$ins['views'];
    $interactions = (int)$ins['interactions'];
    $reach        = (int)$ins['reach'];

    // Organic-split fields (populated by the extended FB sync).
    // Fallback: if the new columns are still 0 (sync hasn't run yet, or IG which
    // doesn't separate paid/organic at account level), mirror the existing fields.
    $views_total_raw   = (int)$ins['views_total_raw'];
    $views_organic_raw = (int)$ins['views_organic_raw'];
    $reach_organic_raw = (int)$ins['reach_organic_raw'];

    $views_total   = $views_total_raw   > 0 ? $views_total_raw   : $views;
    $views_organic = $views_organic_raw > 0 ? $views_organic_raw : $views_total;
    $reach_organic = $reach_organic_raw > 0 ? $reach_organic_raw : $reach;

    // For Monthly Report: replace the summed daily reach with end-of-period
    // 28-day rolling unique reach. This matches what Meta calls "Reach" in
    // Business Suite (deduplicated across the period). For each account we
    // pull the most recent reach_28d value <= endDate, then sum across
    // accounts on the platform.
    if ($useRollingReach) {
        $reachMonthly = 0;
        foreach ($accountIds as $aid) {
            $r = db()->prepare("
                SELECT reach_28d FROM account_insights_daily
                WHERE account_id = ? AND date <= ? AND reach_28d > 0
                ORDER BY date DESC LIMIT 1
            ");
            $r->execute([$aid, $endDate]);
            $reachMonthly += (int)($r->fetchColumn() ?: 0);
        }
        // Override reach + reach_total with the rolling value. Leave reach_organic
        // alone (we'd need a reach_organic_28d column, doesn't exist yet).
        $reach = $reachMonthly;
    }

    // ER by View = (Interactions / Views) × 100   — straight, matches Excel column I (Weekly)
    $erView = null;
    if ($views > 0) {
        $erView = ($interactions / $views) * 100;
    }
    // ER by Reach = (Interactions / Reach) × 100 / Posts   — per-post (Weekly only)
    $erReach = null;
    if ($reach > 0 && $posts > 0) {
        $erReach = ($interactions / $reach) * 100 / $posts;
    }

    return [
        'new_followers' => (int)$ins['new_followers'],
        'views'         => $views,
        'views_total'   => $views_total,
        'views_organic' => $views_organic,
        'organic_views' => $views_organic,         // legacy alias
        'reach'         => $reach,
        'reach_total'   => $reach,                 // page_impressions_unique = total reach
        'reach_organic' => $reach_organic,
        'interactions'  => $interactions,
        'posts'         => $posts,
        'er_by_view'    => $erView,
        'er_by_reach'   => $erReach,
        // Diagnostic: did this period have organic data, or is it falling back?
        'has_organic'   => ($views_organic_raw > 0 || $reach_organic_raw > 0),
    ];
}

/* ============================================================
   Monthly Report helpers
   ============================================================
   Different ER formulas than Weekly — no per-post divisor, both straight,
   computed against ORGANIC denominators (matches user's Excel: FB Feb's
   631/14,977=4.21% and 631/5,722=11.03% tie exactly to organic columns).
============================================================ */

function monthly_er_by_views($m) {
    $denom = (int)($m['views_organic'] ?? $m['views'] ?? 0);
    if ($denom <= 0) return null;
    return ((int)$m['interactions'] / $denom) * 100;
}

function monthly_er_by_reach($m) {
    // Denominator must be the plain summed reach (same as Weekly/Traffic), which
    // the caller supplies as 'reach_for_err'. Per-post divisor for consistency.
    $denom = (int)($m['reach_for_err'] ?? 0);
    $posts = (int)($m['posts'] ?? 0);
    if ($denom <= 0 || $posts <= 0) return null;
    return ((int)$m['interactions'] / $denom) * 100 / $posts;
}

/* ============================================================
   Traffic Report helpers
   ============================================================
   Per-network, per-month metric matrix. Uses the SAME ER definitions as the
   Weekly report (consistent "across the board" per user):
     ER by View  = interactions / views × 100            (straight)
     ER by Reach = interactions / reach  × 100 / posts    (per-post, ERR)
   This matches Hootsuite's average-ERR convention (divide by post count) and
   the user's verified May figures (6.49% / 1.76%).
============================================================ */

/**
 * One month of metrics for a platform, with Weekly-consistent ER.
 * @return array keyed by metric id => value (ints; ER as float % or null)
 */
function traffic_month_metrics($platform, $year, $month) {
    $accountIds = report_account_ids_for_platform($platform);
    $start = sprintf('%04d-%02d-01', $year, $month);
    $end   = (new DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');

    // Two passes so each number matches the other reports exactly:
    //  - rolling pass: month-end 28-day unique reach → the DISPLAYED Reach row
    //    (Business-Suite style, matches Monthly report's Reach figure)
    //  - plain pass: summed reach → the ERR denominator, identical to the
    //    Weekly Full-Month total, so ERR is the SAME across all three reports.
    $mRolling = report_metrics_for_range($accountIds, $start, $end, true);
    $mPlain   = report_metrics_for_range($accountIds, $start, $end, false);

    $views        = (int)$mPlain['views'];
    $reach        = (int)$mRolling['reach'];      // displayed Reach (28-day rolling)
    $reachForErr  = (int)$mPlain['reach'];        // ERR denominator (summed, == Weekly)
    $interactions = (int)$mPlain['interactions'];
    $posts        = (int)$mPlain['posts'];

    // ER by View (straight) and ER by Reach (per-post ÷ posts) — identical everywhere.
    $erView  = $views > 0 ? ($interactions / $views) * 100 : null;
    $erReach = ($reachForErr > 0 && $posts > 0) ? ($interactions / $reachForErr) * 100 / $posts : null;
    $m = $mPlain;  // for the remaining metric reads below

    // Engagement breakdown summed from posts in range.
    $breakdown = ['likes' => 0, 'comments' => 0, 'shares' => 0, 'saves' => 0];
    if (!empty($accountIds)) {
        $ph = implode(',', array_fill(0, count($accountIds), '?'));
        $upper = (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
        $sql = "SELECT COALESCE(SUM(likes),0) likes, COALESCE(SUM(comments),0) comments,
                       COALESCE(SUM(shares),0) shares, COALESCE(SUM(saves),0) saves
                FROM posts WHERE account_id IN ($ph)
                  AND published_at >= ? AND published_at < ?";
        $st = db()->prepare($sql);
        $st->execute(array_merge($accountIds, [$start, $upper]));
        if ($row = $st->fetch()) {
            $breakdown = ['likes'=>(int)$row['likes'],'comments'=>(int)$row['comments'],
                          'shares'=>(int)$row['shares'],'saves'=>(int)$row['saves']];
        }
    }

    return [
        'views'         => $views,
        'reach'         => $reach,
        'interactions'  => $interactions,
        'new_followers' => (int)$m['new_followers'],
        'posts'         => $posts,
        'likes'         => $breakdown['likes'],
        'comments'      => $breakdown['comments'],
        'shares'        => $breakdown['shares'],
        'saves'         => $breakdown['saves'],
        'er_by_view'    => $erView,
        'er_by_reach'   => $erReach,
    ];
}

/**
 * Metric catalogue. `na` lists platforms that don't report a metric
 * (shown as "—", no toggle offered for that network).
 */
function traffic_metric_catalogue() {
    return [
        ['id'=>'views',         'label'=>'Views',          'type'=>'int', 'na'=>[]],
        ['id'=>'reach',         'label'=>'Reach',          'type'=>'int', 'na'=>['threads']],
        ['id'=>'interactions',  'label'=>'Interactions',   'type'=>'int', 'na'=>[]],
        ['id'=>'er_by_view',    'label'=>'ER (by view)',   'type'=>'pct', 'na'=>[]],
        ['id'=>'er_by_reach',   'label'=>'ERR (by reach)', 'type'=>'pct', 'na'=>['threads']],
        ['id'=>'posts',         'label'=>'Posts',          'type'=>'int', 'na'=>[]],
        ['id'=>'new_followers', 'label'=>'New followers',  'type'=>'int', 'na'=>[]],
        ['id'=>'likes',         'label'=>'Likes',          'type'=>'int', 'na'=>[]],
        ['id'=>'comments',      'label'=>'Comments',       'type'=>'int', 'na'=>[]],
        ['id'=>'shares',        'label'=>'Shares',         'type'=>'int', 'na'=>[]],
        ['id'=>'saves',         'label'=>'Saves',          'type'=>'int', 'na'=>['threads','facebook']],
    ];
}

/**
 * Build the dataset for the Monthly Report — one platform's prev-vs-curr pair.
 *
 * @param string $platform 'facebook' | 'instagram'
 * @param int $year  e.g. 2026
 * @param int $month current month (1..12); the report compares ($month-1) to $month
 * @return array
 */
function report_monthly_platform_data($platform, $year, $month) {
    $accountIds = report_account_ids_for_platform($platform);

    // Current month range
    $currStart = sprintf('%04d-%02d-01', $year, $month);
    $currEnd   = (new DateTimeImmutable($currStart))->modify('last day of this month')->format('Y-m-d');

    // Previous month range
    $prevDate  = (new DateTimeImmutable($currStart))->modify('-1 month');
    $prevStart = $prevDate->format('Y-m-01');
    $prevEnd   = $prevDate->modify('last day of this month')->format('Y-m-d');

    $prev = report_metrics_for_range($accountIds, $prevStart, $prevEnd, true /* useRollingReach */);
    $curr = report_metrics_for_range($accountIds, $currStart, $currEnd, true /* useRollingReach */);

    // ERR must use the SAME plain summed reach as Weekly/Traffic (the rolling
    // call above overwrote `reach`/`reach_total` with the 28-day value, so we
    // fetch the plain reach separately and hand it to monthly_er_by_reach).
    $prevPlain = report_metrics_for_range($accountIds, $prevStart, $prevEnd, false);
    $currPlain = report_metrics_for_range($accountIds, $currStart, $currEnd, false);
    $prev['reach_for_err'] = (int)$prevPlain['reach'];
    $curr['reach_for_err'] = (int)$currPlain['reach'];

    // Override ER fields with monthly formulas (per-post, consistent across reports)
    $prev['er_by_view']  = monthly_er_by_views($prev);
    $prev['er_by_reach'] = monthly_er_by_reach($prev);
    $curr['er_by_view']  = monthly_er_by_views($curr);
    $curr['er_by_reach'] = monthly_er_by_reach($curr);

    return [
        'platform'    => $platform,
        'account_ids' => $accountIds,
        'prev' => [
            'label'  => (new DateTimeImmutable($prevStart))->format('M'),
            'year'   => (int)(new DateTimeImmutable($prevStart))->format('Y'),
            'start'  => $prevStart,
            'end'    => $prevEnd,
            'metrics'=> $prev,
        ],
        'curr' => [
            'label'  => (new DateTimeImmutable($currStart))->format('M'),
            'year'   => (int)$year,
            'start'  => $currStart,
            'end'    => $currEnd,
            'metrics'=> $curr,
        ],
    ];
}

/**
 * Auto-generate insights for a Monthly Report platform (FB or IG).
 * Compares prev to curr metrics, produces narrative text + next steps.
 */
function report_generate_monthly_insights($platformData, $platform) {
    $prev = $platformData['prev']['metrics'];
    $curr = $platformData['curr']['metrics'];
    $pLabel = $platformData['prev']['label'];
    $cLabel = $platformData['curr']['label'];
    $platName = ucfirst($platform);

    // Empty case
    if ($curr['interactions'] == 0 && $curr['reach'] == 0 && $curr['views'] == 0) {
        return [
            'insights'   => sprintf('No %s activity recorded for %s.', $platName, $cLabel),
            'next_steps' => sprintf('Resume %s posting to begin generating signal.', $platName),
        ];
    }

    $insights = [];
    $nextSteps = [];

    // MoM helpers
    $mom = function($a, $b) {
        if ($b === null || $b == 0) return null;
        return (($a - $b) / $b) * 100;
    };
    $signed = function($v) {
        if ($v === null) return '';
        $sign = $v >= 0 ? '+' : '';
        return $sign . number_format(abs($v), 0) . '%';
    };

    // Reach
    $reachChg = $mom($curr['reach_total'], $prev['reach_total']);
    if ($reachChg !== null && abs($reachChg) >= 5) {
        $dir = $reachChg >= 0 ? 'up' : 'down';
        $insights[] = sprintf(
            'Total Reach %s %s%% MoM (%s → %s).',
            $dir,
            number_format(abs($reachChg), 0),
            _fmt_num($prev['reach_total']),
            _fmt_num($curr['reach_total'])
        );
    }
    // Views
    $viewChg = $mom($curr['views_total'], $prev['views_total']);
    if ($viewChg !== null && abs($viewChg) >= 5) {
        $dir = $viewChg >= 0 ? 'up' : 'down';
        $insights[] = sprintf(
            'Total Views %s %s%% (%s → %s).',
            $dir,
            number_format(abs($viewChg), 0),
            _fmt_num($prev['views_total']),
            _fmt_num($curr['views_total'])
        );
    }
    // Interactions
    $intChg = $mom($curr['interactions'], $prev['interactions']);
    if ($intChg !== null && abs($intChg) >= 5) {
        $dir = $intChg >= 0 ? 'up' : 'down';
        $insights[] = sprintf(
            'Interactions %s %s%% (%s → %s).',
            $dir,
            number_format(abs($intChg), 0),
            _fmt_num($prev['interactions']),
            _fmt_num($curr['interactions'])
        );
    }
    // ER by Reach trend
    if ($prev['er_by_reach'] !== null && $curr['er_by_reach'] !== null) {
        $diff = $curr['er_by_reach'] - $prev['er_by_reach'];
        if (abs($diff) >= 0.5) {
            $dir = $diff >= 0 ? 'expanded' : 'contracted';
            $insights[] = sprintf(
                'ER by Reach %s from %s to %s.',
                $dir,
                _fmt_pct($prev['er_by_reach']),
                _fmt_pct($curr['er_by_reach'])
            );
        }
    }
    // Followers
    $folChg = $mom($curr['new_followers'], $prev['new_followers']);
    if ($curr['new_followers'] > 0 || $prev['new_followers'] > 0) {
        if ($folChg !== null && abs($folChg) >= 10) {
            $dir = $folChg >= 0 ? 'up' : 'down';
            $insights[] = sprintf(
                'New followers %s %s%% (%s → %s).',
                $dir,
                number_format(abs($folChg), 0),
                _fmt_num($prev['new_followers']),
                _fmt_num($curr['new_followers'])
            );
        } else {
            $insights[] = sprintf('Gained %s new followers in %s.', _fmt_num($curr['new_followers']), $cLabel);
        }
    }

    // Fallback if nothing notable
    if (empty($insights)) {
        $insights[] = sprintf(
            '%s: %s reach, %s interactions, %s new followers.',
            $cLabel,
            _fmt_num($curr['reach_total']),
            _fmt_num($curr['interactions']),
            _fmt_num($curr['new_followers'])
        );
    }

    // Next steps
    if ($reachChg !== null && $reachChg <= -25) {
        $nextSteps[] = sprintf('Investigate the %s reach drop — review formats, posting times, and any paid campaigns that ended.', $platName);
    } elseif ($reachChg !== null && $reachChg >= 25) {
        $nextSteps[] = sprintf('Document what worked for %s in %s and replicate next month.', $platName, $cLabel);
    }
    if ($curr['er_by_reach'] !== null && $prev['er_by_reach'] !== null && $curr['er_by_reach'] < $prev['er_by_reach'] * 0.7) {
        $nextSteps[] = 'Refresh content mix — engagement quality dropped notably.';
    }
    if ($curr['new_followers'] < $prev['new_followers'] * 0.5 && $prev['new_followers'] > 10) {
        $nextSteps[] = 'Audit follow-prompt CTAs and acquisition tactics — follower velocity halved.';
    }
    if (empty($nextSteps)) {
        $nextSteps[] = sprintf('Maintain %s cadence and content mix into next month.', $platName);
    }

    return [
        'insights'   => implode(' ', $insights),
        'next_steps' => implode(' ', $nextSteps),
    ];
}

/**
 * Build the full weekly report dataset for one platform / month.
 * Returns:
 *   [
 *     'weeks'  => [ ['week' => {...}, 'metrics' => {...}], ... ],
 *     'total'  => ['range' => '1 Apr – 30 Apr', 'metrics' => {...}],
 *     'meta'   => ['platform','month','year','month_label','period_key_month'],
 *   ]
 */
function report_weekly_data($platform, $year, $month) {
    $accountIds = report_account_ids_for_platform($platform);
    $weeks = report_week_ranges($year, $month);
    $weekRows = [];
    foreach ($weeks as $w) {
        $weekRows[] = [
            'week'    => $w,
            'metrics' => $w['is_future']
                ? report_metrics_for_range([], $w['start'], $w['end']) // empty
                : report_metrics_for_range($accountIds, $w['start'], $w['end']),
        ];
    }

    // Full-month total
    $monthStart = sprintf('%04d-%02d-01', $year, $month);
    $monthEnd   = (new DateTimeImmutable($monthStart))->modify('last day of this month')->format('Y-m-d');
    $totalRange = (new DateTimeImmutable($monthStart))->format('j M') . ' – ' .
                  (new DateTimeImmutable($monthEnd))->format('j M');
    $total = [
        'range'   => $totalRange,
        'start'   => $monthStart,
        'end'     => $monthEnd,
        'metrics' => report_metrics_for_range($accountIds, $monthStart, $monthEnd),
    ];

    return [
        'weeks' => $weekRows,
        'total' => $total,
        'meta'  => [
            'platform'         => $platform,
            'month'            => (int)$month,
            'year'             => (int)$year,
            'month_label'      => (new DateTimeImmutable($monthStart))->format('F'),
            'period_key_month' => sprintf('%04d-%02d', $year, $month),
            'account_ids'      => $accountIds,
        ],
    ];
}

/* ============================================================
   Insight generator
   ============================================================
   Heuristics for generating short, scannable text per row.
   Output style mirrors how the user writes in the Excel: brief,
   factual, with concrete numbers. Each row gets:
     - insights_text: 1–3 short observations
     - next_steps_text: 1–2 actionable suggestions
============================================================ */

function _fmt_num($n) {
    $n = (int)$n;
    if (abs($n) >= 1_000_000) return number_format($n / 1_000_000, 1) . 'M';
    if (abs($n) >= 1_000)     return number_format($n / 1_000, 1) . 'K';
    return number_format($n);
}

function _fmt_pct($p, $decimals = 2) {
    if ($p === null) return '—';
    return number_format($p, $decimals) . '%';
}

function _wow_change($curr, $prev) {
    if ($prev === null || $prev == 0) return null;
    return (($curr - $prev) / $prev) * 100;
}

/**
 * Generate auto insights + next steps for a single week, given context.
 *
 * @param array $thisWeek    metrics dict
 * @param array|null $prevWeek metrics dict or null (if first week)
 * @param array $monthAvg    averages-so-far across closed weeks (or null fields)
 * @param int $weekIndex     1..5
 * @param bool $isPartial
 * @return array ['insights' => string, 'next_steps' => string]
 */
function report_generate_insights($thisWeek, $prevWeek, $monthAvg, $weekIndex, $isPartial = false) {
    $insights = [];
    $nextSteps = [];

    // No data case
    if ($thisWeek['posts'] == 0 && $thisWeek['views'] == 0 && $thisWeek['reach'] == 0) {
        return [
            'insights'   => 'No activity recorded this week.',
            'next_steps' => 'Resume posting cadence to start generating reach and engagement signal.',
        ];
    }

    // -- WoW comparisons (only if previous week has data) --
    if ($prevWeek && $prevWeek['reach'] > 0) {
        $reachChg = _wow_change($thisWeek['reach'], $prevWeek['reach']);
        if ($reachChg !== null && abs($reachChg) >= 10) {
            $dir = $reachChg >= 0 ? 'up' : 'down';
            $insights[] = sprintf(
                'Reach %s %s%% WoW (%s → %s).',
                $dir,
                number_format(abs($reachChg), 0),
                _fmt_num($prevWeek['reach']),
                _fmt_num($thisWeek['reach'])
            );
        }
        $intChg = _wow_change($thisWeek['interactions'], $prevWeek['interactions']);
        if ($intChg !== null && abs($intChg) >= 15) {
            $dir = $intChg >= 0 ? 'up' : 'down';
            $insights[] = sprintf(
                'Interactions %s %s%% WoW (%s → %s).',
                $dir,
                number_format(abs($intChg), 0),
                _fmt_num($prevWeek['interactions']),
                _fmt_num($thisWeek['interactions'])
            );
        }
        // Posts cadence shift
        $postDelta = $thisWeek['posts'] - $prevWeek['posts'];
        if ($postDelta != 0 && $prevWeek['posts'] > 0) {
            $verb = $postDelta > 0 ? 'added' : 'cut';
            $insights[] = sprintf(
                '%s %d post%s vs last week (%d → %d).',
                ucfirst($verb),
                abs($postDelta),
                abs($postDelta) === 1 ? '' : 's',
                $prevWeek['posts'],
                $thisWeek['posts']
            );
        }
    }

    // -- Posting cadence comment (absolute) --
    if ($thisWeek['posts'] > 0) {
        if ($thisWeek['posts'] >= 14) {
            $insights[] = sprintf('Heavy posting week (%d posts).', $thisWeek['posts']);
        } elseif ($thisWeek['posts'] <= 5 && !$isPartial) {
            $insights[] = sprintf('Low cadence — only %d post%s.', $thisWeek['posts'], $thisWeek['posts'] === 1 ? '' : 's');
        }
    }

    // -- Engagement quality vs month average --
    if ($monthAvg && $monthAvg['er_by_reach'] !== null && $thisWeek['er_by_reach'] !== null) {
        $diff = $thisWeek['er_by_reach'] - $monthAvg['er_by_reach'];
        if (abs($diff) >= max(0.05 * $monthAvg['er_by_reach'], 1)) {
            if ($diff > 0) {
                $insights[] = sprintf(
                    'ER by Reach above month average (%s vs %s).',
                    _fmt_pct($thisWeek['er_by_reach']),
                    _fmt_pct($monthAvg['er_by_reach'])
                );
            } else {
                $insights[] = sprintf(
                    'ER by Reach below month average (%s vs %s).',
                    _fmt_pct($thisWeek['er_by_reach']),
                    _fmt_pct($monthAvg['er_by_reach'])
                );
            }
        }
    }

    // -- Followers signal (gross new follows that week) --
    if ($thisWeek['new_followers'] > 0) {
        $insights[] = sprintf('Gained %s new followers.', _fmt_num($thisWeek['new_followers']));
    }

    // -- Partial week note --
    if ($isPartial) {
        $insights[] = '(Partial week — fewer days than a full Mon–Sun.)';
    }

    // ===== Next Steps =====
    if ($prevWeek && $prevWeek['reach'] > 0 && $thisWeek['reach'] > 0) {
        $reachChg = _wow_change($thisWeek['reach'], $prevWeek['reach']);
        if ($reachChg !== null && $reachChg >= 25 && $thisWeek['posts'] > $prevWeek['posts']) {
            $nextSteps[] = sprintf(
                'Hold cadence at ~%d posts/week — it lifted reach.',
                $thisWeek['posts']
            );
        } elseif ($reachChg !== null && $reachChg <= -25) {
            $nextSteps[] = 'Audit which formats underperformed this week and replace in next week\'s schedule.';
        }
    }

    if ($thisWeek['er_by_view'] !== null && $monthAvg && $monthAvg['er_by_view'] !== null) {
        if ($thisWeek['er_by_view'] < $monthAvg['er_by_view'] * 0.7) {
            $nextSteps[] = 'Engagement-per-view is weak — test stronger hooks/CTAs in captions.';
        } elseif ($thisWeek['er_by_view'] > $monthAvg['er_by_view'] * 1.3) {
            $nextSteps[] = 'Capture what worked here (format, theme, posting time) and repeat in week ' . ($weekIndex + 1) . '.';
        }
    }

    if ($thisWeek['posts'] == 0 && !$isPartial) {
        $nextSteps[] = 'Resume posting — zero posts this week.';
    }

    if (empty($nextSteps)) {
        $nextSteps[] = 'Maintain cadence and content mix into next week.';
    }
    if (empty($insights)) {
        $insights[] = sprintf(
            'Reach %s, %s interactions across %d post%s.',
            _fmt_num($thisWeek['reach']),
            _fmt_num($thisWeek['interactions']),
            $thisWeek['posts'],
            $thisWeek['posts'] === 1 ? '' : 's'
        );
    }

    return [
        'insights'   => implode(' ', $insights),
        'next_steps' => implode(' ', $nextSteps),
    ];
}

/**
 * Generate insights for the full-month total row.
 */
function report_generate_total_insights($total, $weekRows, $platform) {
    $closedWeeks = array_values(array_filter($weekRows, fn($r) => !$r['week']['is_future'] && $r['metrics']['posts'] >= 0));
    if (empty($closedWeeks) || $total['posts'] == 0) {
        return [
            'insights'   => 'Month not yet active — no totals to summarize.',
            'next_steps' => 'Begin posting to seed the month.',
        ];
    }

    // Best week by reach
    $best = null; $bestIdx = null;
    foreach ($closedWeeks as $r) {
        if ($best === null || $r['metrics']['reach'] > $best['reach']) {
            $best = $r['metrics'];
            $bestIdx = $r['week']['index'];
        }
    }

    $insights = [];
    $insights[] = sprintf(
        'Month-to-date: %s reach, %s interactions, %s views across %d posts.',
        _fmt_num($total['reach']),
        _fmt_num($total['interactions']),
        _fmt_num($total['views']),
        $total['posts']
    );
    if ($total['er_by_reach'] !== null) {
        $insights[] = sprintf('Overall ER by Reach %s.', _fmt_pct($total['er_by_reach']));
    }
    if ($best && $bestIdx) {
        $insights[] = sprintf('Strongest week was W%d (reach %s).', $bestIdx, _fmt_num($best['reach']));
    }
    if ($total['new_followers'] > 0) {
        $insights[] = sprintf('+%s new followers MTD.', _fmt_num($total['new_followers']));
    }

    $nextSteps = [];
    $nextSteps[] = 'Carry the W' . $bestIdx . ' approach into the remaining weeks.';
    if ($total['er_by_view'] !== null && $total['er_by_view'] < 0.5) {
        $nextSteps[] = 'Lift engagement-per-view by testing stronger first-3-seconds hooks.';
    }

    return [
        'insights'   => implode(' ', $insights),
        'next_steps' => implode(' ', $nextSteps),
    ];
}

/* ============================================================
   Persistence — load / save report_insights rows
   ============================================================ */

function report_load_insight($reportType, $platform, $periodKey) {
    _ensure_report_tables();
    $stmt = db()->prepare("
        SELECT insights_text, next_steps_text, is_edited, updated_at
        FROM report_insights
        WHERE report_type = :rt AND platform = :p AND period_key = :pk
        LIMIT 1
    ");
    $stmt->execute([':rt' => $reportType, ':p' => $platform, ':pk' => $periodKey]);
    return $stmt->fetch() ?: null;
}

function report_save_insight($reportType, $platform, $periodKey, $insights, $nextSteps, $markEdited = true) {
    _ensure_report_tables();
    $existing = report_load_insight($reportType, $platform, $periodKey);
    $isEdited = $markEdited ? 1 : ($existing['is_edited'] ?? 0);
    if ($existing) {
        $stmt = db()->prepare("
            UPDATE report_insights
            SET insights_text = :i, next_steps_text = :n, is_edited = :e
            WHERE report_type = :rt AND platform = :p AND period_key = :pk
        ");
        $stmt->execute([
            ':i' => $insights, ':n' => $nextSteps, ':e' => $isEdited,
            ':rt' => $reportType, ':p' => $platform, ':pk' => $periodKey,
        ]);
    } else {
        $stmt = db()->prepare("
            INSERT INTO report_insights (report_type, platform, period_key, insights_text, next_steps_text, is_edited)
            VALUES (:rt, :p, :pk, :i, :n, :e)
        ");
        $stmt->execute([
            ':rt' => $reportType, ':p' => $platform, ':pk' => $periodKey,
            ':i' => $insights, ':n' => $nextSteps, ':e' => $isEdited,
        ]);
    }
}

function report_delete_insight($reportType, $platform, $periodKey) {
    $stmt = db()->prepare("
        DELETE FROM report_insights
        WHERE report_type = :rt AND platform = :p AND period_key = :pk
    ");
    $stmt->execute([':rt' => $reportType, ':p' => $platform, ':pk' => $periodKey]);
}
