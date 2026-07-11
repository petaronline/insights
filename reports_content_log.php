<?php
/**
 * Content Log Report
 *
 * One row per post, across every connected network (FB / Insta / Threads),
 * for the currently selected global date range. Mirrors the manual tracking
 * sheet layout so rows export straight to Excel.
 *
 * The date range comes from the shared top-bar date picker (daterange.php),
 * so "the specific dates" are whatever range is selected there.
 *
 * Columns (export adds the blank manual ones):
 *   Date · Type* · Format* · Social media · Link · Impressions ·
 *   Interactions · Registrations* · First deposit* · Direct links* · ERR
 *   (* = left blank, filled in by hand)
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_login();

require_once __DIR__ . '/includes/daterange.php';

$active = 'reports';
$pageTitle = 'Content Log';

// Optional platform filter (tabs). Empty = all networks.
$platformOrder = ['instagram', 'facebook', 'threads'];
$platform = $_GET['platform'] ?? '';
if (!in_array($platform, $platformOrder, true)) $platform = '';

$socialMap = ['facebook' => 'FB', 'instagram' => 'Insta', 'threads' => 'Threads'];

// header.php calls daterange_init(); we read the resolved range after include.
require_once __DIR__ . '/includes/header.php';

// Resolve current global date range (raw Y-m-d for the export link).
[, , $drLabel, , $rangeFrom, $rangeTo] = daterange_current();

// ---- Fetch posts in range (via shared lib: classifies Type/Format) ----
require_once __DIR__ . '/includes/content_log_lib.php';
$rows = content_log_db_rows($rangeFrom, $rangeTo, $platform);
$rows = content_log_merge_and_sort($rows);   // sort: date, network, time

// Build the export URL (preserves platform filter + the exact range shown).
$exportParams = ['type' => 'content_log', 'from' => $rangeFrom, 'to' => $rangeTo];
if ($platform !== '') $exportParams['platform'] = $platform;
$exportUrl = 'api/export.php?' . http_build_query($exportParams);
?>

<div class="page-head">
    <h1>Content <em>Log</em></h1>
    <div class="sub">Every post from every connected network, for the selected date range. Use the date picker above to set the range, then export to Excel. Type, Format, Registrations, First deposit and Direct links are left blank to fill in by hand.</div>
</div>

<!-- Sub-tabs -->
<div class="report-subtabs">
    <a href="reports_weekly.php" class="report-subtab">Weekly</a>
    <a href="reports_monthly.php" class="report-subtab">Monthly</a>
    <a href="reports_content_log.php<?= $platform ? '?platform=' . urlencode($platform) : '' ?>" class="report-subtab is-active">Content Log</a>
    <a href="reports_content_log_x.php" class="report-subtab">Content Log w/ X</a>
    <a href="reports_traffic.php" class="report-subtab">Traffic</a>
</div>

<!-- Filter row: platform tabs + export -->
<div class="report-filter-row">
    <div class="report-platform-tabs">
        <?php
        $allCls = 'report-platform-tab' . ($platform === '' ? ' is-active' : '');
        ?>
        <a href="reports_content_log.php" class="<?= $allCls ?>">All</a>
        <?php foreach ($platformOrder as $p):
            $cls = 'report-platform-tab' . ($p === $platform ? ' is-active' : '');
            $url = 'reports_content_log.php?platform=' . urlencode($p);
        ?>
            <a href="<?= h($url) ?>" class="<?= $cls ?>"><?= h($socialMap[$p]) ?></a>
        <?php endforeach; ?>
    </div>

    <div class="report-actions" style="margin-left:auto;">
        <span class="picker-count" style="margin-right:12px;opacity:0.7;"><?= h($drLabel) ?> · <?= count($rows) ?> posts</span>
        <a class="btn primary sm" href="<?= h($exportUrl) ?>">Export to Excel</a>
    </div>
</div>

<?php if (empty($rows)): ?>
    <div class="empty">
        <h3>No posts in this range</h3>
        <p>No posts were published between <?= h($rangeFrom) ?> and <?= h($rangeTo) ?><?= $platform ? ' on ' . h($socialMap[$platform]) : '' ?>. Adjust the date range above, or check that accounts are synced.</p>
    </div>
<?php else: ?>
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Дата/Date</th>
                    <th>Вид/Type</th>
                    <th>Рубрика/Format</th>
                    <th>Соц сеть/Social media</th>
                    <th>Ссылка/Link</th>
                    <th style="text-align:right;">Показы/Impressions</th>
                    <th style="text-align:right;">Взаимодействия/Interactions</th>
                    <th style="text-align:right;">ERR (от просмотров)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r):
                    $impressions  = (int)$r['impressions'];
                    $interactions = (int)$r['interactions'];
                    $err = $r['err'] === '' ? '—' : str_replace('.', ',', $r['err']);
                ?>
                    <tr>
                        <td><?= h($r['date_display']) ?></td>
                        <td><?= h($r['type'] ?? '') ?></td>
                        <td><?= h($r['format'] ?? '') ?></td>
                        <td><?= h($r['social']) ?></td>
                        <td style="max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                            <?php if (!empty($r['link'])): ?>
                                <a href="<?= h($r['link']) ?>" target="_blank" rel="noopener" style="color:var(--primary);"><?= h($r['link']) ?></a>
                            <?php else: ?>
                                <span style="color:var(--muted);">—</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:right;"><?= number_format($impressions) ?></td>
                        <td style="text-align:right;"><?= number_format($interactions) ?></td>
                        <td style="text-align:right;"><?= h($err) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="sub" style="margin-top:10px;opacity:0.6;">
        Preview hides the manual columns (Type, Format, Registrations, First deposit, Direct links). The Excel export includes them as empty columns.
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
