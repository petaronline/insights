<?php
require_once __DIR__ . '/includes/db.php';
$active = 'accounts';
$pageTitle = 'Accounts';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_priority'], $_POST['account_id'], $_POST['priority'])) {
    require_once __DIR__ . '/includes/auth.php';
    require_login();
    $aid = (int)$_POST['account_id'];
    $pri = $_POST['priority'];
    if (in_array($pri, ['high','normal','low'], true)) {
        $stmt = db()->prepare("UPDATE accounts SET sync_priority = :p WHERE id = :id");
        $stmt->execute([':p' => $pri, ':id' => $aid]);
    }
    header('Location: accounts.php?updated=1');
    exit;
}

// Save goals
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_goals'])) {
    require_once __DIR__ . '/includes/auth.php';
    require_login();
    $month = $_POST['month_key'] ?? date('Y-m');
    if (preg_match('/^\d{4}-\d{2}$/', $month)) {
        foreach (($_POST['goals'] ?? []) as $accountId => $metrics) {
            $accountId = (int)$accountId;
            if (!$accountId) continue;
            foreach ($metrics as $metric => $target) {
                $target = (int)$target;
                if (!in_array($metric, ['reach','views','interactions','followers'])) continue;
                if ($target > 0) {
                    $stmt = db()->prepare("
                        INSERT INTO goals (account_id, month_key, metric, target)
                        VALUES (:aid, :ym, :m, :t)
                        ON DUPLICATE KEY UPDATE target = VALUES(target)
                    ");
                    $stmt->execute([':aid' => $accountId, ':ym' => $month, ':m' => $metric, ':t' => $target]);
                } else {
                    $stmt = db()->prepare("DELETE FROM goals WHERE account_id=:aid AND month_key=:ym AND metric=:m");
                    $stmt->execute([':aid' => $accountId, ':ym' => $month, ':m' => $metric]);
                }
            }
        }
    }
    header('Location: accounts.php?goals_saved=1&m=' . urlencode($month));
    exit;
}

require_once __DIR__ . '/includes/header.php';

[$selFilter, $selParams] = selector_sql_filter('a.id');

$stmt = db()->prepare("
    SELECT a.*,
           (SELECT COUNT(*) FROM posts p WHERE p.account_id = a.id) AS total_posts,
           (SELECT COUNT(*) FROM posts p WHERE p.account_id = a.id AND p.published_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) AS recent_posts
    FROM accounts a
    WHERE a.is_active=1 AND a.is_tracked=1 AND $selFilter
    ORDER BY FIELD(a.sync_priority, 'high', 'normal', 'low'), a.platform, a.name
");
$stmt->execute($selParams);
$accounts = $stmt->fetchAll();

// Goals state for the picker
$editMonth = $_GET['m'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $editMonth)) $editMonth = date('Y-m');
$monthOptions = [];
for ($i = -6; $i <= 3; $i++) {
    $ts = strtotime(date('Y-m-01') . " $i months");
    $monthOptions[] = date('Y-m', $ts);
}
$goalsTableExists = false;
try { db()->query("SELECT 1 FROM goals LIMIT 1"); $goalsTableExists = true; } catch (Throwable $e) {}
$existingGoals = [];
if ($goalsTableExists) {
    $stmt = db()->prepare("SELECT account_id, metric, target FROM goals WHERE month_key = :ym");
    $stmt->execute([':ym' => $editMonth]);
    foreach ($stmt->fetchAll() as $g) {
        $existingGoals[$g['account_id']][$g['metric']] = (int)$g['target'];
    }
}
?>

<div class="page-head">
    <h1>Tracked <em>accounts</em></h1>
    <div class="sub"><strong><?= count($accounts) ?></strong> tracked · <a href="settings.php" style="color:var(--primary);font-weight:600;">Connect more →</a></div>
</div>

<?php if (!empty($_GET['updated'])): ?>
    <div class="banner good">✓ Priority updated.</div>
<?php endif; ?>
<?php if (!empty($_GET['goals_saved'])): ?>
    <div class="banner good">✓ Goals saved for <?= h(date('F Y', strtotime($editMonth . '-01'))) ?>.</div>
<?php endif; ?>

<div class="bento" style="margin-bottom:24px;">
    <div class="box span-12 tint">
        <div style="display:flex;gap:24px;flex-wrap:wrap;font-size:13px;">
            <div><strong style="color:var(--ink);">Priority</strong> controls smart-sync frequency:</div>
            <div><span style="background:var(--ink);color:white;padding:2px 10px;border-radius:999px;font-size:11px;font-weight:700;">HIGH</span> · posts ~15 min, insights ~2 h</div>
            <div><span style="background:var(--card);color:var(--ink);padding:2px 10px;border-radius:999px;font-size:11px;font-weight:700;border:1px solid var(--rule);">NORMAL</span> · posts ~1 h, insights ~6 h</div>
            <div><span style="color:var(--ink-3);padding:2px 10px;font-size:11px;font-weight:700;">LOW</span> · posts ~4 h, insights ~24 h</div>
        </div>
    </div>
</div>

<?php if (empty($accounts)): ?>
    <div class="empty">
        <h3>No tracked accounts</h3>
        Go to <a href="settings.php#pages" style="color:var(--primary);font-weight:600;">Settings → Connected Pages</a> to enable some.
    </div>
<?php else: ?>
    <div class="account-grid">
        <?php foreach ($accounts as $a): ?>
            <div class="account-cell">
                <div class="account-card">
                    <?php if ($a['profile_picture']): ?>
                        <img src="<?= h($a['profile_picture']) ?>" alt="">
                    <?php else: ?>
                        <span class="account-pic-empty"></span>
                    <?php endif; ?>
                    <div class="info">
                        <div class="name"><?= h($a['name']) ?></div>
                        <div class="handle">
                            <span class="t-platform <?= h($a['platform']) ?>"><?= h($a['platform']) ?></span>
                            <?php if ($a['username']): ?> @<?= h($a['username']) ?><?php endif; ?>
                        </div>
                        <div class="handle" style="font-size:11px;margin-top:4px;">
                            <?= (int)$a['recent_posts'] ?> posts · 30d · <?= (int)$a['total_posts'] ?> total
                        </div>
                    </div>
                    <div class="followers">
                        <div class="num"><?= format_number($a['followers_count']) ?></div>
                        <div class="lbl">Followers</div>
                    </div>
                </div>

                <?php if (!empty($a['last_error'])): ?>
                    <div style="font-size:11px;color:var(--bad);background:var(--bad-soft);padding:6px 10px;border-radius:8px;">
                        ⚠ <?= h(mb_substr($a['last_error'], 0, 100)) ?>
                    </div>
                <?php endif; ?>

                <div class="account-controls">
                    <form method="post" class="priority-form">
                        <input type="hidden" name="set_priority" value="1">
                        <input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
                        <span class="priority-label">Priority</span>
                        <?php foreach (['high','normal','low'] as $pri): ?>
                            <button type="submit" name="priority" value="<?= $pri ?>"
                                    class="priority-btn <?= $a['sync_priority']===$pri ? 'is-active' : '' ?>">
                                <?= strtoupper($pri) ?>
                            </button>
                        <?php endforeach; ?>
                    </form>
                    <a href="api/sync_now.php?type=account&id=<?= (int)$a['id'] ?>&return=accounts.php"
                       class="btn ghost sm">Sync now</a>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($goalsTableExists && !empty($accounts)): ?>
<!-- ============================================================ -->
<!-- MONTHLY GOALS                                                -->
<!-- ============================================================ -->
<div class="box" style="padding:24px;margin-top:32px;">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:20px;">
        <div>
            <h2 style="margin:0 0 4px;font-size:18px;font-weight:700;letter-spacing:-0.01em;">Monthly goals</h2>
            <p style="margin:0;color:var(--ink-3);font-size:13px;">The dashboard's gauge cycles through every metric you set a goal for.</p>
        </div>
        <form method="get" style="margin:0;">
            <label style="display:flex;gap:8px;align-items:center;font-size:13px;color:var(--ink-2);">
                <span>Editing:</span>
                <select name="m" onchange="this.form.submit()" style="padding:6px 10px;border:1px solid var(--rule);border-radius:6px;background:white;font-size:14px;">
                    <?php foreach ($monthOptions as $m): ?>
                        <option value="<?= $m ?>" <?= $m === $editMonth ? 'selected' : '' ?>>
                            <?= date('F Y', strtotime($m . '-01')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
        </form>
    </div>

    <form method="post">
        <input type="hidden" name="month_key" value="<?= h($editMonth) ?>">
        <div style="border:1px solid var(--rule);border-radius:8px;overflow:hidden;">
            <table style="width:100%;border-collapse:collapse;">
                <thead>
                    <tr style="background:#fafafa;">
                        <th style="text-align:left;padding:14px 16px;font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;">Account</th>
                        <th style="text-align:right;padding:14px 16px;font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;">Reach</th>
                        <th style="text-align:right;padding:14px 16px;font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;">Views</th>
                        <th style="text-align:right;padding:14px 16px;font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;">Interactions</th>
                        <th style="text-align:right;padding:14px 16px;font-size:11px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;">Followers</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($accounts as $a): ?>
                        <tr style="border-top:1px solid var(--rule);">
                            <td style="padding:12px 16px;">
                                <div style="display:flex;align-items:center;gap:10px;">
                                    <?php if ($a['profile_picture']): ?>
                                        <img src="<?= h($a['profile_picture']) ?>" alt="" style="width:28px;height:28px;border-radius:50%;object-fit:cover;">
                                    <?php endif; ?>
                                    <div>
                                        <div style="font-weight:600;font-size:14px;"><?= h($a['name']) ?></div>
                                        <div style="font-size:11px;color:var(--ink-3);"><?= h($a['platform']) ?><?= $a['username'] ? ' · @' . h($a['username']) : '' ?></div>
                                    </div>
                                </div>
                            </td>
                            <?php foreach (['reach','views','interactions','followers'] as $m): ?>
                                <td style="padding:12px 16px;text-align:right;">
                                    <?php if ($m === 'reach' && $a['platform'] === 'threads'): ?>
                                        <span style="color:var(--ink-3);font-size:12px;">N/A</span>
                                    <?php else: ?>
                                        <input type="number" min="0" step="1"
                                               name="goals[<?= $a['id'] ?>][<?= $m ?>]"
                                               value="<?= $existingGoals[$a['id']][$m] ?? '' ?>"
                                               placeholder="—"
                                               style="width:100px;padding:6px 10px;border:1px solid var(--rule);border-radius:6px;font-family:inherit;font-size:13px;text-align:right;">
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div style="margin-top:16px;display:flex;gap:8px;align-items:center;">
            <button type="submit" name="save_goals" value="1" class="btn primary">Save goals for <?= date('F Y', strtotime($editMonth . '-01')) ?></button>
            <span style="color:var(--ink-3);font-size:12px;">Leave blank or set 0 to remove a goal.</span>
        </div>
    </form>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
