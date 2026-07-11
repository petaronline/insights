<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/settings_lib.php';
require_once __DIR__ . '/includes/greeting.php';
$active = 'dashboard';
$pageTitle = 'Dashboard';
require_once __DIR__ . '/includes/header.php';

// ============================================================================
// Filters
// ============================================================================
[$selFilter, $selParams] = selector_sql_filter('p.account_id', 'sp');
[$insFilter, $insParams] = selector_sql_filter('aid.account_id', 'si');
[$accFilter, $accParams] = selector_sql_filter('id', 'sa');
[$dateFrom, $dateTo, $drLabel] = daterange_current();
$preset = $_SESSION['dr_preset'] ?? '30d';

// Pick the right reach metric based on the preset
$reachMode = 'sum_daily';
if (in_array($preset, ['today', 'yesterday'])) {
    $reachMode = 'point_day';
} elseif ($preset === '7d') {
    $reachMode = 'point_week';
} elseif ($preset === '30d') {
    $reachMode = 'point_28d';
}

// ============================================================================
// Reach (BM-matching)
// ============================================================================
$paramsK = $insParams + [':df' => $dateFrom, ':dt' => $dateTo];

if ($reachMode === 'point_week' || $reachMode === 'point_28d') {
    $col = $reachMode === 'point_week' ? 'reach_7d' : 'reach_28d';
    // Get the most recent date where this rolling column has a real value (not zero/null)
    $stmt = db()->prepare("SELECT MAX(aid.date) AS d FROM account_insights_daily aid WHERE aid.date <= :dt AND aid.$col > 0 AND $insFilter");
    $stmt->execute($insParams + [':dt' => $dateTo]);
    $endDate = $stmt->fetch()['d'] ?? null;
    if ($endDate) {
        $stmt = db()->prepare("SELECT COALESCE(SUM(aid.$col),0) AS reach FROM account_insights_daily aid WHERE aid.date = :d AND $insFilter");
        $stmt->execute($insParams + [':d' => $endDate]);
        $reachVal = (int)$stmt->fetch()['reach'];
    } else $reachVal = 0;
} else {
    $stmt = db()->prepare("SELECT COALESCE(SUM(aid.reach),0) AS reach FROM account_insights_daily aid WHERE aid.date BETWEEN :df AND :dt AND $insFilter");
    $stmt->execute($paramsK);
    $reachVal = (int)$stmt->fetch()['reach'];
}

// ============================================================================
// Views, Interactions (period sums)
// ============================================================================
$stmt = db()->prepare("
    SELECT
        COALESCE(SUM(aid.views), 0)        AS views,
        COALESCE(SUM(aid.interactions), 0) AS interactions
    FROM account_insights_daily aid
    WHERE aid.date BETWEEN :df AND :dt AND $insFilter
");
$stmt->execute($paramsK);
$vi = $stmt->fetch();
$viewsVal = (int)$vi['views'];
$interactionsVal = (int)$vi['interactions'];

// Viewers (FB only — IG column will be 0)
$stmt = db()->prepare("SELECT COALESCE(SUM(viewers),0) AS viewers FROM account_insights_daily aid WHERE aid.date BETWEEN :df AND :dt AND $insFilter");
$stmt->execute($paramsK);
$viewersVal = (int)$stmt->fetch()['viewers'];

// Detect platform for layout rendering
$platform = selector_platform();

// Post-level engagement (likes+comments+shares+saves on posts published in range).
// Used for IG engagement rate; FB uses page-level page_post_engagements (synced into interactions column).
$stmt = db()->prepare("
    SELECT
        COALESCE(SUM(p.likes), 0)    AS likes,
        COALESCE(SUM(p.comments), 0) AS comments,
        COALESCE(SUM(p.shares), 0)   AS shares,
        COALESCE(SUM(p.saves), 0)    AS saves
    FROM posts p
    WHERE p.published_at BETWEEN :df AND :dt2 AND $selFilter
");
$stmt->execute($selParams + [':df' => $dateFrom . ' 00:00:00', ':dt2' => $dateTo . ' 23:59:59']);
$postEng = $stmt->fetch();
$postLevelEng = (int)$postEng['likes'] + (int)$postEng['comments'] + (int)$postEng['shares'] + (int)$postEng['saves'];

// Engagement value:
//   FB → synced page_post_engagements (column: interactions). Matches Meta Business Suite "Engagement".
//   IG → post-level likes+comments+shares+saves (avoids the inflated total_interactions number).
//   Threads → same as IG: post-level sum (likes + replies + shares + reposts+quotes).
$engagementVal = $platform === 'facebook' ? $interactionsVal : $postLevelEng;

// For Threads, the dashboard's "Interactions" KPI also comes from the post-level sum,
// because we don't write the `interactions` column during Threads sync (no equivalent
// Meta-side "interactions" timeseries metric exists for Threads).
if ($platform === 'threads') {
    $interactionsVal = $postLevelEng;
}

// Engagement rate denominator differs by platform:
//   FB / IG → engagement / reach (Meta's own definition)
//   Threads → engagement / views (Threads has no reach; views is the closest analog
//             of "how many times your content was seen")
if ($platform === 'threads') {
    $engagementRate = $viewsVal > 0 ? ($engagementVal / $viewsVal) * 100 : 0;
} else {
    $engagementRate = $reachVal > 0 ? ($engagementVal / $reachVal) * 100 : 0;
}
if ($engagementRate > 999.9) $engagementRate = 999.9;

// ============================================================================
// New follows in range = SUM of daily new follows over the period (matches Meta Business Suite "Follows")
// FB writes page_daily_follows → follows column. IG writes follower_count daily delta → follows column.
// ============================================================================
$stmt = db()->prepare("
    SELECT COALESCE(SUM(follows), 0) AS n
    FROM account_insights_daily aid
    WHERE aid.date BETWEEN :df AND :dt AND $insFilter
");
$stmt->execute($insParams + [':df' => $dateFrom, ':dt' => $dateTo]);
$newFollowers = (int)$stmt->fetch()['n'];

// ============================================================================
// Monthly goal (always current month, ignores date picker)
// ============================================================================
$thisMonth = date('Y-m');
$monthStart = date('Y-m-01');
$monthEnd   = date('Y-m-t');
$today      = date('Y-m-d');
$daysInMonth = (int)date('t');
$dayOfMonth  = (int)date('j');
$monthProgress = $dayOfMonth / $daysInMonth;

// ============================================================================
// Goals — gather every metric that has a target this month (for the carousel)
// ============================================================================
$selectedIds = selector_ids();
$selMode = selector_mode();

// Fetch goal targets for each metric for selected accounts
$goalTargets = ['reach' => 0, 'views' => 0, 'interactions' => 0, 'followers' => 0];
$goalsTableExists = false;
try { db()->query("SELECT 1 FROM goals LIMIT 1"); $goalsTableExists = true; } catch (Throwable $e) {}

if ($goalsTableExists) {
    if ($selMode === 'all' || empty($selectedIds)) {
        $stmt = db()->prepare("
            SELECT g.metric, COALESCE(SUM(g.target),0) AS t
            FROM goals g JOIN accounts a ON a.id = g.account_id
            WHERE g.month_key = :ym AND a.is_active=1 AND a.is_tracked=1
            GROUP BY g.metric
        ");
        $stmt->execute([':ym' => $thisMonth]);
    } else {
        $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
        $stmt = db()->prepare("SELECT metric, COALESCE(SUM(target),0) AS t FROM goals WHERE month_key = ? AND account_id IN ($placeholders) GROUP BY metric");
        $stmt->execute(array_merge([$thisMonth], $selectedIds));
    }
    foreach ($stmt->fetchAll() as $r) {
        if (isset($goalTargets[$r['metric']])) $goalTargets[$r['metric']] = (int)$r['t'];
    }
}

// Current MTD totals for each metric (selector-aware)
$stmt = db()->prepare("
    SELECT
        COALESCE(SUM(aid.reach),0)        AS reach,
        COALESCE(SUM(aid.views),0)        AS views,
        COALESCE(SUM(aid.interactions),0) AS interactions
    FROM account_insights_daily aid
    WHERE aid.date BETWEEN :df AND :dt AND $insFilter
");
$stmt->execute($insParams + [':df' => $monthStart, ':dt' => $today]);
$mtdRow = $stmt->fetch();

// Followers MTD = end_of_month_so_far - start_of_month
$startFollowers = 0;
$endFollowers   = 0;
$stmt = db()->prepare("SELECT COALESCE(SUM(follower_count),0) AS n FROM account_insights_daily aid WHERE date = :d AND $insFilter");
$stmt->execute($insParams + [':d' => $monthStart]);
$startFollowers = (int)$stmt->fetch()['n'];
$stmt = db()->prepare("SELECT MAX(date) AS d FROM account_insights_daily aid WHERE date <= :d AND $insFilter");
$stmt->execute($insParams + [':d' => $today]);
$endDateForFollowers = $stmt->fetch()['d'] ?? null;
if ($endDateForFollowers) {
    $stmt = db()->prepare("SELECT COALESCE(SUM(follower_count),0) AS n FROM account_insights_daily aid WHERE date = :d AND $insFilter");
    $stmt->execute($insParams + [':d' => $endDateForFollowers]);
    $endFollowers = (int)$stmt->fetch()['n'];
}
$mtdFollowersGained = $endFollowers - $startFollowers;

// Compose carousel items — only metrics with a goal set
$mtdValues = [
    'reach'        => (int)$mtdRow['reach'],
    'views'        => (int)$mtdRow['views'],
    'interactions' => (int)$mtdRow['interactions'],
    'followers'    => $mtdFollowersGained,
];
$metricLabels = [
    'reach'        => 'Reach',
    'views'        => 'Views',
    'interactions' => 'Interactions',
    'followers'    => 'New followers',
];

$goalsList = [];
foreach ($goalTargets as $metric => $target) {
    if ($target <= 0) continue;
    // Threads has no reach metric — never show reach goals for Threads-only views
    if ($metric === 'reach' && $platform === 'threads') continue;
    $current = $mtdValues[$metric];
    $progress = $target > 0 ? min(1, max(0, $current / $target)) : 0;
    $goalsList[] = [
        'metric'   => $metric,
        'label'    => $metricLabels[$metric],
        'target'   => $target,
        'current'  => $current,
        'progress' => $progress,
    ];
}

// For backward compat with later code referencing reach goal specifically
$goalReach = $goalTargets['reach'];
$mtdReach  = (int)$mtdRow['reach'];
$goalProgress = $goalReach > 0 ? min(1, $mtdReach / $goalReach) : 0;
$expectedProgress = $monthProgress;
$onPace = $goalReach > 0 ? ($goalProgress >= $expectedProgress * 0.95) : null;

// Total followers (selector-aware)
$stmt = db()->prepare("SELECT COALESCE(SUM(followers_count),0) AS t FROM accounts WHERE is_active=1 AND $accFilter");
$stmt->execute($accParams);
$totalFollowers = (int)$stmt->fetch()['t'];

// ============================================================================
// Time series for chart (reach + views + interactions per day)
// ============================================================================
$stmt = db()->prepare("
    SELECT aid.date AS d,
           COALESCE(SUM(aid.reach),0)        AS reach,
           COALESCE(SUM(aid.views),0)        AS views,
           COALESCE(SUM(aid.interactions),0) AS interactions
    FROM account_insights_daily aid
    WHERE aid.date BETWEEN :df AND :dt AND $insFilter
    GROUP BY aid.date
    ORDER BY aid.date
");
$stmt->execute($paramsK);
$series = [];
foreach ($stmt->fetchAll() as $r) $series[$r['d']] = $r;

$labels = [];
$reachData = [];
$viewsData = [];
$interactionsData = [];
$cursor = strtotime(substr($dateFrom, 0, 10));
$end    = strtotime(substr($dateTo, 0, 10));
while ($cursor <= $end) {
    $key = date('Y-m-d', $cursor);
    $labels[]            = date('M j', $cursor);
    $reachData[]         = isset($series[$key]) ? (int)$series[$key]['reach'] : 0;
    $viewsData[]         = isset($series[$key]) ? (int)$series[$key]['views'] : 0;
    $interactionsData[]  = isset($series[$key]) ? (int)$series[$key]['interactions'] : 0;
    $cursor += 86400;
}

// ============================================================================
// Engagement breakdown (likes, comments, shares) for posts published in range
// ============================================================================
$stmt = db()->prepare("
    SELECT
        COALESCE(SUM(p.likes),0)    AS likes,
        COALESCE(SUM(p.comments),0) AS comments,
        COALESCE(SUM(p.shares),0)   AS shares,
        COALESCE(SUM(p.saves),0)    AS saves
    FROM posts p
    WHERE p.published_at BETWEEN :df AND :dt AND $selFilter
");
$stmt->execute($selParams + [':df' => $dateFrom, ':dt' => $dateTo]);
$engBreak = $stmt->fetch();

// Total posts published in range
$stmt = db()->prepare("
    SELECT COUNT(*) AS n
    FROM posts p
    WHERE p.published_at BETWEEN :df AND :dt AND $selFilter
");
$stmt->execute($selParams + [':df' => $dateFrom, ':dt' => $dateTo]);
$postsCount = (int)$stmt->fetch()['n'];

// ============================================================================
// Top posts in range
// ============================================================================
$stmt = db()->prepare("
    SELECT p.*, a.name AS account_name, a.platform, a.username
    FROM posts p JOIN accounts a ON a.id = p.account_id
    WHERE p.published_at BETWEEN :df AND :dt AND $selFilter
    ORDER BY p.engagement DESC LIMIT 6
");
$stmt->execute($selParams + [':df' => $dateFrom, ':dt' => $dateTo]);
$topPosts = $stmt->fetchAll();
?>

<?php
    $userDisplayName = app_setting('user_name', '');
    $greeting = greeting_line($userDisplayName);
?>
<div class="page-head">
    <h1><?= h($greeting) ?></h1>
    <div class="sub">
        Showing <strong><?= h($drLabel) ?></strong> · <strong><?= h($selLabel) ?></strong> · <?= format_number($totalFollowers) ?> followers tracked
    </div>
</div>

<!-- ROW 1: Goal carousel (bigger) + 6 KPIs -->
<div class="bento" style="grid-template-columns: minmax(340px, 1.6fr) 3fr;gap:16px;align-items:stretch;">

    <!-- ARC GAUGE CAROUSEL -->
    <div class="box primary" style="padding:24px;display:flex;flex-direction:column;align-items:center;min-height:400px;position:relative;">
        <div style="display:flex;justify-content:space-between;align-items:center;width:100%;">
            <div style="font-size:13px;color:rgba(255,255,255,0.7);font-weight:600;text-transform:uppercase;letter-spacing:0.06em;">
                Goal · <?= date('F Y') ?>
            </div>
            <?php if (count($goalsList) > 1): ?>
                <div style="display:flex;gap:6px;align-items:center;">
                    <span id="goalIdx" style="font-size:11px;color:rgba(255,255,255,0.6);font-weight:600;">1/<?= count($goalsList) ?></span>
                    <button type="button" id="goalPrev" aria-label="Previous goal" style="background:rgba(255,255,255,0.12);border:none;color:white;width:30px;height:30px;border-radius:50%;cursor:pointer;display:grid;place-items:center;font-size:14px;line-height:1;">‹</button>
                    <button type="button" id="goalNext" aria-label="Next goal" style="background:rgba(255,255,255,0.12);border:none;color:white;width:30px;height:30px;border-radius:50%;cursor:pointer;display:grid;place-items:center;font-size:14px;line-height:1;">›</button>
                </div>
            <?php endif; ?>
        </div>

        <?php if (empty($goalsList)): ?>
            <div style="text-align:center;flex:1;display:flex;flex-direction:column;justify-content:center;align-items:center;">
                <div style="color:white;font-size:26px;font-weight:700;">No goals set</div>
                <div style="margin-top:12px;">
                    <a href="accounts.php" style="color:#B5FF00;font-weight:600;text-decoration:none;font-size:14px;">Set monthly goals →</a>
                </div>
            </div>
        <?php else: ?>
            <div id="goalCarousel" style="flex:1;width:100%;display:flex;align-items:center;justify-content:center;position:relative;">
                <?php foreach ($goalsList as $i => $g):
                    $pct = round($g['progress'] * 100);
                    $angle = (-225 + ($expectedProgress * 270)) * M_PI / 180;
                    $tx = 160 + 130 * cos($angle);
                    $ty = 180 + 130 * sin($angle);
                    $isPace = ($g['progress'] >= $expectedProgress * 0.95);
                ?>
                    <div class="goal-slide<?= $i === 0 ? ' is-active' : '' ?>" data-idx="<?= $i ?>" data-pct="<?= min(100, $pct) ?>">
                        <div style="position:relative;width:320px;height:210px;margin:0 auto;">
                            <svg width="320" height="210" viewBox="0 0 320 210" style="overflow:visible;">
                                <path d="M 30 180 A 130 130 0 1 1 290 180" fill="none" stroke="rgba(255,255,255,0.18)" stroke-width="22" stroke-linecap="round"/>
                                <path class="gauge-fill" d="M 30 180 A 130 130 0 1 1 290 180"
                                      fill="none" stroke="#B5FF00" stroke-width="22" stroke-linecap="round"
                                      pathLength="100"
                                      stroke-dasharray="0 100"
                                      data-target="<?= min(100, $pct) ?>"/>
                                <circle cx="<?= round($tx, 1) ?>" cy="<?= round($ty, 1) ?>" r="5" fill="white" opacity="0.7"/>
                            </svg>
                            <div class="gauge-center">
                                <div class="gauge-pct" data-target="<?= $pct ?>"><?= $pct ?>%</div>
                                <div class="gauge-label"><?= h($g['label']) ?></div>
                            </div>
                        </div>
                        <div class="gauge-meta">
                            <div class="gauge-meta-num">
                                <?= format_number($g['current']) ?> <span style="color:rgba(255,255,255,0.5);font-weight:400;">/ <?= format_number($g['target']) ?></span>
                            </div>
                            <div class="gauge-meta-sub">
                                Day <?= $dayOfMonth ?>/<?= $daysInMonth ?> ·
                                <strong style="color:<?= $isPace ? '#B5FF00' : '#ffd1d1' ?>;"><?= $isPace ? 'On pace' : 'Behind' ?></strong>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($platform === 'facebook'): ?>
        <!-- FACEBOOK LAYOUT — Views/Viewers/Reach + Engagement/EngRate/NewFollowers in 3x2, then 5-card breakdown -->
        <div style="display:grid;grid-template-columns:repeat(3,1fr);grid-template-rows:1fr 1fr;gap:16px;">
            <div class="box big-kpi">
                <div class="box-label">Views</div>
                <div class="big-num"><?= format_number($viewsVal) ?></div>
                <div class="box-sub"><?= h($drLabel) ?></div>
            </div>
            <div class="box big-kpi">
                <div class="box-label">Viewers</div>
                <div class="big-num"><?= format_number($viewersVal) ?></div>
                <div class="box-sub"><?= h($drLabel) ?></div>
            </div>
            <div class="box accent big-kpi">
                <div class="box-label">Reach</div>
                <div class="big-num"><?= format_number($reachVal) ?></div>
                <div class="box-sub"><?= h($drLabel) ?></div>
            </div>

            <div class="box big-kpi">
                <div class="box-label">Engagement</div>
                <div class="big-num"><?= format_number($engagementVal) ?></div>
                <div class="box-sub"><?= h($drLabel) ?></div>
            </div>
            <div class="box big-kpi">
                <div class="box-label">Engagement rate</div>
                <div class="big-num"><?= number_format($engagementRate, 1) ?><span style="font-size:0.6em;color:var(--ink-3);">%</span></div>
                <div class="box-sub">engagement / reach</div>
            </div>
            <div class="box big-kpi">
                <div class="box-label">New follows</div>
                <div class="big-num" style="<?= $newFollowers < 0 ? 'color:#dc2626;' : '' ?>"><?= ($newFollowers >= 0 ? '+' : '') . format_number($newFollowers) ?></div>
                <div class="box-sub"><?= h($drLabel) ?></div>
            </div>
        </div>
    </div>

    <!-- FB ROW 3: Posts published + Likes + Comments + Saves + Shares (5 cards, full width below the bento) -->
    <div class="bento" style="grid-template-columns: repeat(5, 1fr);gap:16px;margin-top:16px;">
        <div class="box" style="padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
            <div style="font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.06em;">📝 Posts published</div>
            <div style="font-family:'Space Grotesk',sans-serif;font-size:32px;font-weight:700;letter-spacing:-0.02em;line-height:1;"><?= format_number($postsCount) ?></div>
        </div>
        <div class="box" style="padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
            <div style="font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.06em;">♥ Likes</div>
            <div style="font-family:'Space Grotesk',sans-serif;font-size:32px;font-weight:700;letter-spacing:-0.02em;line-height:1;"><?= format_number($engBreak['likes']) ?></div>
        </div>
        <div class="box" style="padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
            <div style="font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.06em;">💬 Comments</div>
            <div style="font-family:'Space Grotesk',sans-serif;font-size:32px;font-weight:700;letter-spacing:-0.02em;line-height:1;"><?= format_number($engBreak['comments']) ?></div>
        </div>
        <div class="box" style="padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
            <div style="font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.06em;">⌘ Saves</div>
            <div style="font-family:'Space Grotesk',sans-serif;font-size:32px;font-weight:700;letter-spacing:-0.02em;line-height:1;"><?= format_number($engBreak['saves']) ?></div>
        </div>
        <div class="box" style="padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
            <div style="font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.06em;">↗ Shares</div>
            <div style="font-family:'Space Grotesk',sans-serif;font-size:32px;font-weight:700;letter-spacing:-0.02em;line-height:1;"><?= format_number($engBreak['shares']) ?></div>
        </div>
    </div>
    <?php else: ?>
    <!-- INSTAGRAM (& mixed/all) LAYOUT -->
    <?php
    // For Threads: pull THE top post by views in the current date range. We store
    // Threads post views in `posts.impressions`, so order by that.
    $topThread = null;
    if ($platform === 'threads') {
        [$postFilter, $postParams] = selector_sql_filter('p.account_id');
        $stmt = db()->prepare("
            SELECT p.caption, p.permalink, p.impressions AS views,
                   p.likes, p.comments, p.shares, p.saves, p.published_at
            FROM posts p
            JOIN accounts a ON a.id = p.account_id
            WHERE a.platform = 'threads'
              AND p.published_at BETWEEN :df AND :dt
              AND $postFilter
            ORDER BY p.impressions DESC
            LIMIT 1
        ");
        $stmt->execute($postParams + [
            ':df' => $dateFrom . ' 00:00:00',
            ':dt' => $dateTo   . ' 23:59:59',
        ]);
        $topThread = $stmt->fetch() ?: null;
    }
    ?>
    <!-- KPI GRID 3x2 -->
    <div style="display:grid;grid-template-columns:repeat(3,1fr);grid-template-rows:1fr 1fr;gap:16px;">
        <div class="box big-kpi">
            <div class="box-label">Views</div>
            <div class="big-num"><?= format_number($viewsVal) ?></div>
            <div class="box-sub"><?= h($drLabel) ?></div>
        </div>

        <?php if ($platform === 'threads'): ?>
            <!-- Threads: replace Reach with the single top-performing thread by views -->
            <div class="box accent big-kpi" style="display:flex;flex-direction:column;justify-content:center;">
                <div class="box-label">Top thread</div>
                <?php if (!$topThread): ?>
                    <div class="big-num" style="font-size:32px;color:rgba(255,255,255,0.7);">—</div>
                    <div class="box-sub">No posts in range</div>
                <?php else: ?>
                    <?php
                        $snippet = trim(preg_replace('/\s+/', ' ', (string)($topThread['caption'] ?? '')));
                        if (mb_strlen($snippet) > 140) {
                            $snippet = mb_substr($snippet, 0, 137) . '…';
                        }
                        if ($snippet === '') $snippet = '(no text)';
                        $href = $topThread['permalink'] ?: '#';
                        $tEng = (int)$topThread['likes'] + (int)$topThread['comments']
                              + (int)$topThread['shares'] + (int)$topThread['saves'];
                    ?>
                    <a href="<?= h($href) ?>" target="_blank" rel="noopener"
                       style="display:block;text-decoration:none;color:inherit;margin-top:6px;">
                        <div style="font-family:'Space Grotesk',sans-serif;font-size:34px;font-weight:700;letter-spacing:-0.02em;line-height:1;">
                            <?= format_number($topThread['views']) ?>
                            <span style="font-size:14px;font-weight:600;opacity:0.75;letter-spacing:0;margin-left:4px;">views</span>
                        </div>
                        <div style="font-size:13px;font-weight:500;line-height:1.45;margin-top:10px;opacity:0.95;max-height:5.8em;overflow:hidden;">
                            <?= h($snippet) ?>
                        </div>
                        <div style="font-size:11px;font-weight:600;letter-spacing:0.04em;text-transform:uppercase;opacity:0.7;margin-top:10px;">
                            <?= format_number($tEng) ?> interactions · <?= h(date('M j', strtotime($topThread['published_at']))) ?>
                        </div>
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="box accent big-kpi">
                <div class="box-label">Reach</div>
                <div class="big-num"><?= format_number($reachVal) ?></div>
                <div class="box-sub"><?= h($drLabel) ?></div>
            </div>
        <?php endif; ?>

        <div class="box big-kpi">
            <div class="box-label">Interactions</div>
            <div class="big-num"><?= format_number($interactionsVal) ?></div>
            <div class="box-sub"><?= h($drLabel) ?></div>
        </div>

        <div class="box big-kpi">
            <div class="box-label">Engagement rate</div>
            <div class="big-num"><?= number_format($engagementRate, 1) ?><span style="font-size:0.6em;color:var(--ink-3);">%</span></div>
            <div class="box-sub"><?= $platform === 'threads' ? 'engagement / views' : 'engagement / reach' ?></div>
        </div>

        <div class="box big-kpi">
            <div class="box-label">New follows</div>
            <div class="big-num" style="<?= $newFollowers < 0 ? 'color:#dc2626;' : '' ?>"><?= ($newFollowers >= 0 ? '+' : '') . format_number($newFollowers) ?></div>
            <div class="box-sub"><?= h($drLabel) ?></div>
        </div>

        <div class="box big-kpi">
            <div class="box-label">Posts published</div>
            <div class="big-num"><?= format_number($postsCount) ?></div>
            <div class="box-sub"><?= h($drLabel) ?></div>
        </div>
    </div>
</div>

<!-- ROW 1.5: Engagement breakdown strip -->
<div class="bento" style="grid-template-columns: repeat(4, 1fr);gap:16px;margin-top:16px;">
    <div class="box" style="padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
        <div style="font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.06em;">♥ Likes</div>
        <div style="font-family:'Space Grotesk',sans-serif;font-size:32px;font-weight:700;letter-spacing:-0.02em;line-height:1;"><?= format_number($engBreak['likes']) ?></div>
    </div>
    <div class="box" style="padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
        <div style="font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.06em;">💬 Comments</div>
        <div style="font-family:'Space Grotesk',sans-serif;font-size:32px;font-weight:700;letter-spacing:-0.02em;line-height:1;"><?= format_number($engBreak['comments']) ?></div>
    </div>
    <div class="box" style="padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
        <div style="font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.06em;">↗ Shares</div>
        <div style="font-family:'Space Grotesk',sans-serif;font-size:32px;font-weight:700;letter-spacing:-0.02em;line-height:1;"><?= format_number($engBreak['shares']) ?></div>
    </div>
    <div class="box" style="padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
        <div style="font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.06em;">
            <?php if ($platform === 'threads'): ?>
                🔁 Reposts
            <?php else: ?>
                ⌘ Saves
            <?php endif; ?>
        </div>
        <div style="font-family:'Space Grotesk',sans-serif;font-size:32px;font-weight:700;letter-spacing:-0.02em;line-height:1;"><?= format_number($engBreak['saves']) ?></div>
    </div>
</div>
<?php endif; ?>

<!-- ROW 2: chart -->
<div class="bento" style="margin-top:16px;">
    <div class="box span-12">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:12px;">
            <div>
                <div class="box-label">Daily activity</div>
                <div class="box-title"><?php if ($platform === 'threads'): ?>Views &amp; Interactions over time<?php else: ?>Reach, Views &amp; Interactions over time<?php endif; ?></div>
            </div>
            <div class="chart-toggles" style="display:flex;gap:8px;">
                <?php if ($platform !== 'threads'): ?>
                    <label class="chart-toggle is-active" data-line="reach"><span class="dot" style="background:#002F5E;"></span> Reach</label>
                <?php endif; ?>
                <label class="chart-toggle is-active" data-line="views"><span class="dot" style="background:#9333ea;"></span> Views</label>
                <label class="chart-toggle is-active" data-line="interactions"><span class="dot" style="background:#16a34a;"></span> Interactions</label>
            </div>
        </div>
        <div style="position:relative;height:300px;width:100%;">
            <canvas id="activityChart"></canvas>
        </div>
    </div>
</div>

<!-- ROW 3: Top posts -->
<div style="margin-top:32px;">
    <h2 style="font-size:20px;font-weight:700;letter-spacing:-0.01em;">Top posts <span style="color:var(--ink-3);font-weight:500;font-size:14px;">· published <?= h($drLabel) ?></span></h2>
</div>

<?php if (empty($topPosts)): ?>
    <div class="empty"><h3>No posts in this range</h3>Try a wider date range or run a sync.</div>
<?php else: ?>
<div class="bento" style="margin-top:12px;">
    <?php foreach ($topPosts as $p): ?>
        <a href="<?= h($p['permalink'] ?? '#') ?>" target="_blank" rel="noopener" class="box span-4 post-card" style="text-decoration:none;color:inherit;">
            <?php if ($p['thumbnail_url']): ?>
                <img src="<?= h($p['thumbnail_url']) ?>" alt="" style="width:100%;height:160px;object-fit:cover;border-radius:8px;margin-bottom:12px;">
            <?php endif; ?>
            <div style="font-size:11px;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;font-weight:600;margin-bottom:6px;">
                <?= h($p['platform']) ?> · <?= h(date('M j', strtotime($p['published_at']))) ?>
            </div>
            <div style="font-size:13px;line-height:1.4;color:var(--ink-1);max-height:64px;overflow:hidden;"><?= h(mb_strimwidth($p['caption'] ?? '(no caption)', 0, 120, '…')) ?></div>
            <div style="display:flex;gap:16px;margin-top:12px;font-size:12px;color:var(--ink-2);">
                <span>♥ <?= format_number($p['likes']) ?></span>
                <span>💬 <?= format_number($p['comments']) ?></span>
                <span>↗ <?= format_number($p['shares']) ?></span>
            </div>
        </a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Chart -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function() {
    const labels = <?= json_encode($labels) ?>;
    const datasets = [
        <?php if ($platform !== 'threads'): ?>
        { id: 'reach',        label: 'Reach',        data: <?= json_encode($reachData) ?>,
          borderColor: '#002F5E', backgroundColor: 'rgba(0,47,94,0.1)', tension: 0.3, fill: false, borderWidth: 2 },
        <?php endif; ?>
        { id: 'views',        label: 'Views',        data: <?= json_encode($viewsData) ?>,
          borderColor: '#9333ea', backgroundColor: 'rgba(147,51,234,0.1)', tension: 0.3, fill: false, borderWidth: 2 },
        { id: 'interactions', label: 'Interactions', data: <?= json_encode($interactionsData) ?>,
          borderColor: '#16a34a', backgroundColor: 'rgba(22,163,74,0.1)', tension: 0.3, fill: false, borderWidth: 2 },
    ];

    const ctx = document.getElementById('activityChart').getContext('2d');
    const chart = new Chart(ctx, {
        type: 'line',
        data: { labels, datasets: datasets.map(d => ({...d, hidden: false})) },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { display: false } },
            scales: {
                x: { grid: { display: false }, ticks: { font: { size: 11 } } },
                y: { beginAtZero: true, grid: { color: '#f3f4f6' }, ticks: { font: { size: 11 } } }
            }
        }
    });

    // Toggles
    document.querySelectorAll('.chart-toggle').forEach(toggle => {
        toggle.addEventListener('click', () => {
            const lineId = toggle.dataset.line;
            const idx = chart.data.datasets.findIndex(d => d.id === lineId);
            if (idx === -1) return;
            const meta = chart.getDatasetMeta(idx);
            meta.hidden = !meta.hidden;
            toggle.classList.toggle('is-active', !meta.hidden);
            chart.update();
        });
    });
})();
</script>

<style>
/* Goal carousel — slide + fade transitions */
#goalCarousel {
    min-height: 360px;
}
.goal-slide {
    position: absolute;
    inset: 0;
    text-align: center;
    width: 100%;
    opacity: 0;
    transform: translateX(20px);
    pointer-events: none;
    transition: opacity 0.45s ease, transform 0.45s ease;
    display: flex;
    flex-direction: column;
    justify-content: center;
}
.goal-slide.is-active {
    opacity: 1;
    transform: translateX(0);
    pointer-events: auto;
}
.goal-slide.is-leaving-left {
    opacity: 0;
    transform: translateX(-20px);
}
.goal-slide.is-leaving-right {
    opacity: 0;
    transform: translateX(20px);
}
.gauge-fill {
    transition: stroke-dasharray 1.1s cubic-bezier(0.22, 1, 0.36, 1);
}
.gauge-center {
    position: absolute; inset: 0;
    display: flex; flex-direction: column;
    align-items: center; justify-content: center;
    padding-top: 70px;
    opacity: 0;
    animation: gaugeFadeIn 0.6s 0.4s ease forwards;
}
.gauge-pct {
    font-family: 'Space Grotesk', -apple-system, system-ui, sans-serif;
    font-size: 72px;
    font-weight: 700;
    color: white;
    line-height: 1;
    letter-spacing: -0.04em;
}
.gauge-label {
    font-size: 13px;
    color: rgba(255,255,255,0.85);
    margin-top: 8px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.08em;
}
.gauge-meta {
    margin-top: 32px;
    opacity: 0;
    animation: gaugeFadeIn 0.6s 0.6s ease forwards;
}
.gauge-meta-num {
    color: white;
    font-size: 20px;
    font-weight: 600;
    font-family: 'Space Grotesk', -apple-system, system-ui, sans-serif;
    letter-spacing: -0.02em;
}
.gauge-meta-sub {
    font-size: 12px;
    color: rgba(255,255,255,0.7);
    margin-top: 8px;
    font-weight: 500;
}
@keyframes gaugeFadeIn {
    to { opacity: 1; }
}

/* Gauge typography — tabular numbers */
.gauge-pct,
.gauge-meta-num {
    font-feature-settings: "tnum" on, "lnum" on;
}
.big-kpi {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    min-height: 200px;
    padding: 24px;
}
.big-kpi .box-label {
    font-size: 13px;
    font-weight: 600;
    color: var(--ink-3);
    text-transform: uppercase;
    letter-spacing: 0.06em;
}
.big-kpi .big-num {
    font-family: 'Space Grotesk', -apple-system, system-ui, sans-serif;
    font-size: 56px;
    font-weight: 700;
    letter-spacing: -0.03em;
    line-height: 1;
    color: var(--ink-1);
    margin: 14px 0 8px;
    font-feature-settings: "tnum" on, "lnum" on;
}
.big-kpi .box-sub {
    font-size: 13px;
    color: var(--ink-3);
    font-weight: 500;
}
.box.accent.big-kpi .box-label,
.box.accent.big-kpi .box-sub {
    color: var(--ink-1);
}
.box.accent.big-kpi .box-label { opacity: 0.7; }
.chart-toggle {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    background: white;
    border: 1px solid var(--rule);
    border-radius: 999px;
    font-size: 12px;
    font-weight: 500;
    cursor: pointer;
    user-select: none;
    transition: all 0.15s;
}
.chart-toggle:not(.is-active) { opacity: 0.4; }
.chart-toggle:hover { border-color: var(--ink-3); }
.chart-toggle .dot {
    width: 10px; height: 10px; border-radius: 50%; display: inline-block;
}
.box.accent .num, .box.accent .box-label, .box.accent .box-sub {
    color: var(--ink-1);
}
.box.accent .box-label { opacity: 0.7; }
</style>

<script>
// Goal carousel with sliding animation + animated gauge fill
(function() {
    var slides = document.querySelectorAll('.goal-slide');
    if (!slides.length) return;

    // Animate the gauge stroke-dasharray on load (and on each slide change)
    function animateGaugeIn(slide) {
        var fill = slide.querySelector('.gauge-fill');
        if (!fill) return;
        var target = parseFloat(fill.dataset.target || '0');
        // Reset to 0, then on next frame set the target so transition kicks in
        fill.setAttribute('stroke-dasharray', '0 100');
        requestAnimationFrame(function() {
            requestAnimationFrame(function() {
                fill.setAttribute('stroke-dasharray', target + ' 100');
            });
        });
    }

    // Initial animation
    animateGaugeIn(document.querySelector('.goal-slide.is-active'));

    if (slides.length < 2) return;

    var idx = 0;
    var indicator = document.getElementById('goalIdx');

    function go(next) {
        if (next === idx) return;
        var dir = (next > idx || (idx === slides.length - 1 && next === 0)) ? 'right' : 'left';
        // Reverse case: wrapping from 0 to last should slide right-to-left
        if (idx === 0 && next === slides.length - 1) dir = 'left';

        var current = slides[idx];
        var incoming = slides[next];

        // Outgoing
        current.classList.remove('is-active');
        current.classList.add(dir === 'right' ? 'is-leaving-left' : 'is-leaving-right');

        // Incoming — start off-screen on opposite side
        incoming.style.transition = 'none';
        incoming.classList.remove('is-leaving-left', 'is-leaving-right');
        incoming.classList.add(dir === 'right' ? 'is-leaving-right' : 'is-leaving-left');

        // Force reflow then transition in
        void incoming.offsetWidth;
        incoming.style.transition = '';
        incoming.classList.remove('is-leaving-left', 'is-leaving-right');
        incoming.classList.add('is-active');

        animateGaugeIn(incoming);

        if (indicator) indicator.textContent = (next + 1) + '/' + slides.length;
        idx = next;

        // Clean up old slide classes after transition
        setTimeout(function() {
            current.classList.remove('is-leaving-left', 'is-leaving-right');
        }, 500);
    }

    document.getElementById('goalPrev')?.addEventListener('click', function() {
        go((idx - 1 + slides.length) % slides.length);
    });
    document.getElementById('goalNext')?.addEventListener('click', function() {
        go((idx + 1) % slides.length);
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
