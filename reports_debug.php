<?php
/**
 * Reports Debug — daily breakdown of account_insights_daily for a selected
 * account + month. Lets us see exactly which days have data and what values.
 *
 *   /reports_debug.php
 *   /reports_debug.php?account=2&month=2026-03
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/includes/report_lib.php';

$active = 'reports';
$pageTitle = 'Reports Debug';

$accId = isset($_GET['account']) && ctype_digit($_GET['account']) ? (int)$_GET['account'] : 0;

$today = new DateTimeImmutable('today');
$monthParam = $_GET['month'] ?? $today->format('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthParam)) $monthParam = $today->format('Y-m');
[$year, $month] = array_map('intval', explode('-', $monthParam));
$monthStart = sprintf('%04d-%02d-01', $year, $month);
$monthEnd   = (new DateTimeImmutable($monthStart))->modify('last day of this month')->format('Y-m-d');

_ensure_report_tables();

$accounts = db()->query("
    SELECT id, platform, name, username
    FROM accounts WHERE is_active=1 AND is_tracked=1
    ORDER BY platform, name
")->fetchAll();

$rows = [];
$selectedAcc = null;
if ($accId > 0) {
    foreach ($accounts as $a) if ((int)$a['id'] === $accId) $selectedAcc = $a;
    if ($selectedAcc) {
        $stmt = db()->prepare("
            SELECT date, reach, reach_7d, reach_28d, views, interactions, follows, follower_count,
                   views_total, views_organic, reach_organic
            FROM account_insights_daily
            WHERE account_id = :id AND date BETWEEN :s AND :e
            ORDER BY date
        ");
        $stmt->execute([':id' => $accId, ':s' => $monthStart, ':e' => $monthEnd]);
        $rows = $stmt->fetchAll();
    }
}

// Summary stats
$sums = [
    'reach' => 0, 'views' => 0, 'interactions' => 0, 'follows' => 0,
    'views_total' => 0, 'views_organic' => 0, 'reach_organic' => 0,
];
$lastReach28d = 0;
foreach ($rows as $r) {
    foreach ($sums as $k => $_) {
        if (isset($r[$k])) $sums[$k] += (int)$r[$k];
    }
    if ((int)($r['reach_28d'] ?? 0) > 0) $lastReach28d = (int)$r['reach_28d']; // last non-zero
}
$daysInMonth = (int)(new DateTimeImmutable($monthEnd))->format('j');

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-head">
    <h1>Reports <em>Debug</em></h1>
    <div class="sub">Daily breakdown of <code>account_insights_daily</code> for diagnosing missing/wrong values.</div>
</div>

<form method="get" action="reports_debug.php" style="display:flex;gap:10px;align-items:center;margin-bottom:20px;flex-wrap:wrap;">
    <label class="report-month-label">Account</label>
    <select name="account" class="report-month-select">
        <option value="0">— pick one —</option>
        <?php foreach ($accounts as $a): ?>
            <option value="<?= (int)$a['id'] ?>" <?= $accId === (int)$a['id'] ? 'selected' : '' ?>>
                [<?= h($a['platform']) ?>] <?= h($a['name']) ?><?= $a['username'] ? ' (@' . h($a['username']) . ')' : '' ?>
            </option>
        <?php endforeach; ?>
    </select>
    <label class="report-month-label">Month</label>
    <input type="month" name="month" value="<?= h($monthParam) ?>" style="padding:8px 14px;border:1px solid var(--rule);border-radius:999px;">
    <button type="submit" class="btn primary">View</button>
</form>

<?php if (!$selectedAcc): ?>
    <div class="empty"><h3>Pick an account and month above</h3></div>
<?php elseif (empty($rows)): ?>
    <div class="empty">
        <h3>No daily rows for this account in <?= h($monthParam) ?></h3>
        <p>Either the sync hasn't backfilled this period, or the account had no activity. Run /backfill.php first.</p>
    </div>
<?php else: ?>
    <div class="box" style="margin-bottom:16px;">
        <h3 style="font-size:16px;margin-bottom:10px;">
            <span class="t-platform <?= h($selectedAcc['platform']) ?>"><?= h($selectedAcc['platform']) ?></span>
            <?= h($selectedAcc['name']) ?>
            — <?= h((new DateTimeImmutable($monthStart))->format('F Y')) ?>
        </h3>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px;font-size:13px;line-height:1.8;">
            <div>Coverage: <strong><?= count($rows) ?> / <?= $daysInMonth ?> days</strong></div>
            <div>Σ reach (daily summed): <strong><?= number_format($sums['reach']) ?></strong></div>
            <div>End-of-period reach_28d: <strong><?= number_format($lastReach28d) ?></strong> ← this is what monthly report now uses</div>
            <div>Σ views: <strong><?= number_format($sums['views']) ?></strong></div>
            <div>Σ interactions: <strong><?= number_format($sums['interactions']) ?></strong></div>
            <div>Σ follows (new followers): <strong><?= number_format($sums['follows']) ?></strong></div>
        </div>
    </div>

    <div class="table-box" style="margin-bottom:24px;">
        <table class="posts" style="font-size:12px;">
            <thead>
                <tr>
                    <th>Date</th>
                    <th class="t-num">reach</th>
                    <th class="t-num">reach_7d</th>
                    <th class="t-num">reach_28d</th>
                    <th class="t-num">views</th>
                    <th class="t-num">interactions</th>
                    <th class="t-num">follows<br><small style="font-weight:400;color:var(--ink-3);">(new followers)</small></th>
                    <th class="t-num">follower_count<br><small style="font-weight:400;color:var(--ink-3);">(total)</small></th>
                    <th class="t-num">views_total</th>
                    <th class="t-num">views_organic</th>
                    <th class="t-num">reach_organic</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><strong><?= h($r['date']) ?></strong> <span style="color:var(--ink-3);font-size:10px;">(<?= h(date('D', strtotime($r['date']))) ?>)</span></td>
                        <td class="t-num"><?= number_format((int)$r['reach']) ?></td>
                        <td class="t-num" style="color:var(--ink-3);"><?= number_format((int)$r['reach_7d']) ?></td>
                        <td class="t-num"><strong><?= number_format((int)$r['reach_28d']) ?></strong></td>
                        <td class="t-num"><?= number_format((int)$r['views']) ?></td>
                        <td class="t-num"><?= number_format((int)$r['interactions']) ?></td>
                        <td class="t-num" style="<?= (int)$r['follows'] === 0 ? 'color:#bbb;' : '' ?>"><?= number_format((int)$r['follows']) ?></td>
                        <td class="t-num" style="color:var(--ink-3);"><?= number_format((int)$r['follower_count']) ?></td>
                        <td class="t-num" style="color:var(--ink-3);"><?= number_format((int)($r['views_total'] ?? 0)) ?></td>
                        <td class="t-num" style="color:var(--ink-3);"><?= number_format((int)($r['views_organic'] ?? 0)) ?></td>
                        <td class="t-num" style="color:var(--ink-3);"><?= number_format((int)($r['reach_organic'] ?? 0)) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
