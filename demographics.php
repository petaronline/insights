<?php
require_once __DIR__ . '/includes/db.php';
$active = 'demographics';
$pageTitle = 'Audience';
require_once __DIR__ . '/includes/header.php';

$selMode = selector_mode();
$selIds  = selector_ids();

if ($selMode === 'all' || empty($selIds)) {
    $rows = db()->query("SELECT id FROM accounts WHERE is_active=1 AND is_tracked=1")->fetchAll();
    $activeIds = array_map(fn($r) => (int)$r['id'], $rows);
} else {
    $activeIds = $selIds;
}

$headingAccount = null;
$headingFollowers = 0;
if (count($activeIds) === 1) {
    $stmt = db()->prepare("SELECT * FROM accounts WHERE id = :id");
    $stmt->execute([':id' => $activeIds[0]]);
    $headingAccount = $stmt->fetch();
    $headingFollowers = (int)($headingAccount['followers_count'] ?? 0);
} elseif (!empty($activeIds)) {
    $in = implode(',', array_map('intval', $activeIds));
    $headingFollowers = (int)db()->query("SELECT COALESCE(SUM(followers_count),0) FROM accounts WHERE id IN ($in)")->fetchColumn();
}

function fetchDemo($accountIds, $type) {
    if (empty($accountIds)) return [];
    $in = implode(',', array_map('intval', $accountIds));
    $sql = "SELECT breakdown_key, SUM(value) AS value
            FROM audience_demographics
            WHERE account_id IN ($in) AND breakdown_type = :t
            GROUP BY breakdown_key
            ORDER BY value DESC
            LIMIT 12";
    $stmt = db()->prepare($sql);
    $stmt->execute([':t' => $type]);
    return $stmt->fetchAll();
}

$ageGender = fetchDemo($activeIds, 'age_gender');
$ages      = fetchDemo($activeIds, 'age');
$genders   = fetchDemo($activeIds, 'gender');
$countries = fetchDemo($activeIds, 'country');
$cities    = fetchDemo($activeIds, 'city');

function renderBars($rows) {
    if (empty($rows)) {
        echo '<div style="padding:24px;text-align:center;color:var(--ink-3);font-size:13px;">No data yet</div>';
        return;
    }
    $max = max(array_column($rows, 'value')) ?: 1;
    foreach ($rows as $r) {
        $pct = round(($r['value'] / $max) * 100, 1);
        echo '<div class="bar-row">';
        echo '<div class="label">' . h($r['breakdown_key']) . '</div>';
        echo '<div class="track"><div class="fill" style="width:' . $pct . '%"></div></div>';
        echo '<div class="value">' . format_number($r['value']) . '</div>';
        echo '</div>';
    }
}
?>

<div class="page-head">
    <h1>Who's <em>watching</em></h1>
    <div class="sub">
        <?php if ($headingAccount): ?>
            <strong><?= h($headingAccount['name']) ?></strong> · <?= format_number($headingFollowers) ?> followers
        <?php elseif (count($activeIds) > 1): ?>
            Combined audience across <strong><?= count($activeIds) ?></strong> accounts · <?= format_number($headingFollowers) ?> total followers
        <?php else: ?>
            No accounts selected
        <?php endif; ?>
    </div>
</div>

<?php if (empty($activeIds)): ?>
    <div class="empty"><h3>No tracked accounts</h3>Visit Connect Pages to enable some.</div>
<?php else: ?>
    <div class="bento">
        <div class="box span-6">
            <div class="box-label">Age distribution</div>
            <div class="box-title" style="margin-bottom:16px;">Followers by age bracket</div>
            <?php renderBars($ages ?: $ageGender); ?>
        </div>
        <div class="box span-6">
            <div class="box-label">Gender</div>
            <div class="box-title" style="margin-bottom:16px;">Audience composition</div>
            <?php renderBars($genders); ?>
        </div>
        <div class="box span-6">
            <div class="box-label">Geography</div>
            <div class="box-title" style="margin-bottom:16px;">Top countries</div>
            <?php renderBars($countries); ?>
        </div>
        <div class="box span-6">
            <div class="box-label">Geography</div>
            <div class="box-title" style="margin-bottom:16px;">Top cities</div>
            <?php renderBars($cities); ?>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
