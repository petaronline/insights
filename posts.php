<?php
require_once __DIR__ . '/includes/db.php';
$active = 'posts';
$pageTitle = 'Posts & Reels';
require_once __DIR__ . '/includes/header.php';

[$selFilter, $selParams] = selector_sql_filter('p.account_id');
[$dateFrom, $dateTo, $drLabel] = daterange_current();

$platformFilter = $_GET['platform'] ?? '';
$sort           = $_GET['sort'] ?? 'date';

// Media type filter — values: 'all' (default = posts+reels, no stories),
// 'image', 'carousel', 'reel', 'story'
$mediaType = $_GET['mt'] ?? 'all';

$where  = [$selFilter, "p.published_at BETWEEN :df AND :dt"];
$params = $selParams + [':df' => $dateFrom, ':dt' => $dateTo];

if (in_array($platformFilter, ['facebook','instagram','threads'], true)) {
    $where[] = 'a.platform = :plat';
    $params[':plat'] = $platformFilter;
}

// Map media-type filter → SQL.
// LIKE patterns make this resilient to platform-specific post_type variations:
//   IG: IMAGE, VIDEO, CAROUSEL_ALBUM, STORY, REELS
//   FB: added_photos, added_video, mobile_status_update, shared_story, published_story
switch ($mediaType) {
    case 'image':
        $where[] = "(p.post_type IN ('IMAGE','photo','added_photos','mobile_status_update','shared_story','published_story') OR p.post_type LIKE '%photo%')";
        break;
    case 'carousel':
        $where[] = "(p.post_type = 'CAROUSEL_ALBUM')";
        break;
    case 'reel':
        // FB videos and IG reels both go here
        $where[] = "(p.post_type IN ('VIDEO','video','added_video','REELS') OR p.post_type LIKE '%video%' OR p.post_type LIKE '%reel%')";
        break;
    case 'story':
        $where[] = "(p.post_type = 'STORY')";
        break;
    case 'all':
    default:
        // Default = posts + reels, exclude IG stories
        $where[] = "(p.post_type IS NULL OR p.post_type <> 'STORY')";
        break;
}

$orderMap = [
    'date'       => 'p.published_at DESC',
    'engagement' => 'p.engagement DESC',
    'reach'      => 'p.reach DESC',
    'likes'      => 'p.likes DESC',
];
$order = $orderMap[$sort] ?? $orderMap['date'];

$sql = "SELECT p.*, a.name AS account_name, a.platform, a.username
        FROM posts p
        JOIN accounts a ON a.id = p.account_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY $order
        LIMIT 200";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$posts = $stmt->fetchAll();

// Compute per-type counts so the chips can show how many would match.
// We use LIKE patterns to be tolerant of post_type values across platforms:
//   IG: IMAGE, VIDEO, CAROUSEL_ALBUM, STORY, REELS
//   FB: added_photos, added_video, mobile_status_update, shared_story, published_story
$countsSql = "SELECT
    SUM(CASE
        WHEN p.post_type IN ('IMAGE','photo','added_photos','mobile_status_update','shared_story','published_story')
          OR p.post_type LIKE '%photo%' THEN 1 ELSE 0 END) AS img,
    SUM(CASE WHEN p.post_type = 'CAROUSEL_ALBUM' THEN 1 ELSE 0 END) AS car,
    SUM(CASE
        WHEN p.post_type IN ('VIDEO','video','added_video','REELS')
          OR p.post_type LIKE '%video%'
          OR p.post_type LIKE '%reel%' THEN 1 ELSE 0 END) AS reel,
    SUM(CASE WHEN p.post_type = 'STORY' THEN 1 ELSE 0 END) AS story,
    SUM(CASE WHEN p.post_type IS NULL OR p.post_type <> 'STORY' THEN 1 ELSE 0 END) AS not_story
    FROM posts p
    JOIN accounts a ON a.id = p.account_id
    WHERE $selFilter AND p.published_at BETWEEN :df AND :dt"
    . ($platformFilter ? " AND a.platform = :plat" : "");
$cstmt = db()->prepare($countsSql);
$cparams = $selParams + [':df' => $dateFrom, ':dt' => $dateTo];
if ($platformFilter) $cparams[':plat'] = $platformFilter;
$cstmt->execute($cparams);
$counts = $cstmt->fetch();

// Helper to build links preserving other filter state
$buildLink = function($overrides) {
    $q = array_merge($_GET, $overrides);
    return 'posts.php?' . http_build_query($q);
};
?>

<div class="page-head">
    <h1>Posts &amp; <em>reels</em></h1>
    <div class="sub"><strong><?= count($posts) ?></strong> results · <?= h($drLabel) ?> · <?= h($selLabel) ?></div>
</div>

<!-- Media type chips -->
<div style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap;">
    <?php
    $chips = [
        ['all',      'All posts',  (int)($counts['not_story'] ?? 0)],
        ['image',    'Images',     (int)($counts['img']       ?? 0)],
        ['carousel', 'Carousels',  (int)($counts['car']       ?? 0)],
        ['reel',     'Reels',      (int)($counts['reel']      ?? 0)],
        ['story',    'Stories',    (int)($counts['story']     ?? 0)],
    ];
    foreach ($chips as [$val, $label, $count]):
        $isActive = $mediaType === $val;
        $disabled = $count === 0;
    ?>
        <a href="<?= h($buildLink(['mt' => $val])) ?>"
           class="mt-chip <?= $isActive ? 'is-active' : '' ?> <?= $disabled ? 'is-disabled' : '' ?>"
           <?= $disabled ? 'onclick="return false;"' : '' ?>>
            <?= h($label) ?>
            <span class="mt-count"><?= $count ?></span>
        </a>
    <?php endforeach; ?>
</div>

<form class="filter-bar" method="get">
    <input type="hidden" name="mt" value="<?= h($mediaType) ?>">
    <select name="platform" onchange="this.form.submit()">
        <option value="">All platforms</option>
        <option value="facebook"  <?= $platformFilter==='facebook'?'selected':'' ?>>Facebook only</option>
        <option value="instagram" <?= $platformFilter==='instagram'?'selected':'' ?>>Instagram only</option>
        <option value="threads"   <?= $platformFilter==='threads'?'selected':'' ?>>Threads only</option>
    </select>
    <select name="sort" onchange="this.form.submit()">
        <option value="date"       <?= $sort==='date'?'selected':'' ?>>Newest first</option>
        <option value="engagement" <?= $sort==='engagement'?'selected':'' ?>>Most engagement</option>
        <option value="reach"      <?= $sort==='reach'?'selected':'' ?>>Most reach</option>
        <option value="likes"      <?= $sort==='likes'?'selected':'' ?>>Most likes</option>
    </select>
    <a class="btn ghost sm" href="posts.php">Reset</a>
    <a class="btn sm" href="api/export.php?type=posts&<?= http_build_query($_GET) ?>">Export CSV</a>
</form>

<?php if (empty($posts)): ?>
    <div class="empty"><h3>No posts in this range</h3>Try widening the date range, switching media type, or running a sync.</div>
<?php else: ?>
    <div class="table-box">
        <table class="posts">
            <thead>
                <tr>
                    <th></th>
                    <th>Account</th>
                    <th>Type</th>
                    <th>Caption</th>
                    <th>Published</th>
                    <th style="text-align:right;">Reach</th>
                    <th style="text-align:right;">Likes</th>
                    <th style="text-align:right;">Comm.</th>
                    <th style="text-align:right;">Shares</th>
                    <th style="text-align:right;"><?= $platformFilter === 'threads' ? 'Reposts' : 'Saves' ?></th>
                    <th style="text-align:right;">Engage</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($posts as $p):
                    // Render media type tag
                    $typeRaw = $p['post_type'] ?? '';
                    $typeMap = [
                        // Instagram
                        'IMAGE'          => ['Image',    '#3b82f6'],
                        'CAROUSEL_ALBUM' => ['Carousel', '#a855f7'],
                        'VIDEO'          => ['Reel',     '#ec4899'],
                        'REELS'          => ['Reel',     '#ec4899'],
                        'STORY'          => ['Story',    '#f59e0b'],
                        // Facebook
                        'photo'                  => ['Image', '#3b82f6'],
                        'added_photos'           => ['Image', '#3b82f6'],
                        'video'                  => ['Video', '#ec4899'],
                        'added_video'            => ['Video', '#ec4899'],
                        'mobile_status_update'   => ['Status', '#6b7280'],
                        'published_story'        => ['Status', '#6b7280'],
                        'shared_story'           => ['Shared', '#06b6d4'],
                        'created_event'          => ['Event',  '#10b981'],
                        'wall_post'              => ['Status', '#6b7280'],
                    ];
                    [$typeLabel, $typeColor] = $typeMap[$typeRaw] ?? [$typeRaw ?: '—', '#9ca3af'];
                ?>
                    <tr>
                        <td>
                            <?php if ($p['thumbnail_url']): ?>
                                <img class="t-thumb" src="<?= h($p['thumbnail_url']) ?>" loading="lazy" alt="">
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="t-platform <?= h($p['platform']) ?>"><?= h($p['platform']) ?></span><br>
                            <small style="color:var(--ink-3);"><?= h($p['account_name']) ?></small>
                        </td>
                        <td>
                            <span style="display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600;background:<?= $typeColor ?>1a;color:<?= $typeColor ?>;">
                                <?= h($typeLabel) ?>
                            </span>
                        </td>
                        <td class="t-caption"><?= h(mb_substr($p['caption'] ?? '', 0, 120)) ?><?= mb_strlen($p['caption'] ?? '') > 120 ? '…' : '' ?></td>
                        <td style="color:var(--ink-3);font-size:12px;"><?= h(date('M j, Y', strtotime($p['published_at']))) ?></td>
                        <td class="t-num"><?= ($p['reach'] === null) ? '<span style="color:var(--ink-3);">—</span>' : format_number($p['reach']) ?></td>
                        <td class="t-num"><?= format_number($p['likes']) ?></td>
                        <td class="t-num"><?= format_number($p['comments']) ?></td>
                        <td class="t-num"><?= format_number($p['shares']) ?></td>
                        <td class="t-num"><?= format_number($p['saves']) ?></td>
                        <td class="t-num" style="color:var(--primary);"><?= format_number($p['engagement']) ?></td>
                        <td>
                            <?php if ($p['permalink']): ?>
                                <a href="<?= h($p['permalink']) ?>" target="_blank" rel="noopener" style="color:var(--primary);font-weight:600;">→</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<style>
.mt-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 14px;
    background: white;
    border: 1px solid var(--rule);
    border-radius: 999px;
    font-size: 13px;
    font-weight: 500;
    color: var(--ink-2);
    text-decoration: none;
    transition: all 0.15s;
}
.mt-chip:hover { border-color: var(--ink-2); color: var(--ink); }
.mt-chip.is-active {
    background: var(--primary);
    border-color: var(--primary);
    color: white;
}
.mt-chip.is-disabled {
    opacity: 0.4;
    pointer-events: none;
    cursor: not-allowed;
}
.mt-chip .mt-count {
    font-size: 11px;
    background: rgba(0,0,0,0.08);
    padding: 2px 8px;
    border-radius: 999px;
    font-weight: 600;
    color: var(--ink-2);
}
.mt-chip.is-active .mt-count {
    background: rgba(255,255,255,0.2);
    color: white;
}
</style>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
