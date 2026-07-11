<?php
require_once __DIR__ . '/includes/db.php';
$active = 'sync_log';
$pageTitle = 'Sync Log';
require_once __DIR__ . '/includes/header.php';

$logs = db()->query("
    SELECT s.*, a.name AS account_name, a.platform
    FROM sync_log s
    LEFT JOIN accounts a ON a.id = s.account_id
    ORDER BY s.id DESC
    LIMIT 100
")->fetchAll();

$recentErrors = (int)db()->query("SELECT COUNT(*) FROM sync_log WHERE status='error' AND finished_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
$recentSuccess = (int)db()->query("SELECT COUNT(*) FROM sync_log WHERE status='success' AND finished_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
?>

<div class="page-head">
    <h1>Sync <em>history</em></h1>
    <div class="sub">When data flowed in, and what stuttered.</div>
</div>

<?php if (!empty($_GET['synced'])): ?>
    <div class="banner good">✓ Sync started in the background. Refresh in a few seconds to see new entries.</div>
<?php endif; ?>

<div class="bento" style="margin-bottom:24px;">
    <div class="box span-4 accent">
        <div class="kpi">
            <div class="kpi-label" style="color:rgba(15,17,21,0.7);">Successful · 24h</div>
            <div class="kpi-value"><?= $recentSuccess ?></div>
        </div>
    </div>
    <div class="box span-4" style="<?= $recentErrors > 0 ? 'background:var(--bad-soft);' : '' ?>">
        <div class="kpi">
            <div class="kpi-label" style="<?= $recentErrors > 0 ? 'color:var(--bad);' : '' ?>">Errors · 24h</div>
            <div class="kpi-value" style="<?= $recentErrors > 0 ? 'color:var(--bad);' : '' ?>"><?= $recentErrors ?></div>
        </div>
    </div>
    <div class="box span-4" style="display:flex;flex-direction:column;justify-content:center;gap:8px;">
        <a href="api/sync_now.php?type=smart&return=sync_log.php" class="btn primary">
            <?= icon('sync', 14) ?> Sync now (smart)
        </a>
        <a href="api/sync_now.php?type=full&return=sync_log.php" class="btn ghost sm">Full resync (slow)</a>
    </div>
</div>

<div class="table-box">
    <table class="posts">
        <thead>
            <tr>
                <th>When</th>
                <th>Job</th>
                <th>Account</th>
                <th>Status</th>
                <th style="text-align:right;">Items</th>
                <th>Message</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($logs as $l): ?>
                <tr>
                    <td style="white-space:nowrap;color:var(--ink-3);font-size:12px;"><?= h(date('M j · H:i', strtotime($l['finished_at']))) ?></td>
                    <td><code><?= h($l['job_type']) ?></code></td>
                    <td>
                        <?php if ($l['account_name']): ?>
                            <span class="t-platform <?= h($l['platform']) ?>"><?= h($l['platform']) ?></span>
                            <?= h($l['account_name']) ?>
                        <?php else: ?>
                            <span style="color:var(--ink-3);">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="status-pill <?= h($l['status']) ?>">
                            <?= h($l['status']) ?>
                        </span>
                    </td>
                    <td class="t-num"><?= (int)$l['items_synced'] ?></td>
                    <td style="font-size:12px;color:var(--ink-2);"><?= h($l['message']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (empty($logs)): ?>
                <tr><td colspan="6" style="text-align:center;padding:48px;color:var(--ink-3);">No sync runs yet</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
