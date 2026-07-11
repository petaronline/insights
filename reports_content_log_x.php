<?php
/**
 * Content Log w/ X
 *
 * Same as the Content Log report, but with a file-upload field for an X
 * (Twitter) native analytics CSV. Uploaded X posts are parsed and merged
 * in-memory with the FB / Insta / Threads posts from the database, then shown
 * in a combined preview and exported as a single Excel file.
 *
 * Stateless: the uploaded CSV is held only for the current request. The
 * preview keeps it in a hidden field (base64) so the Export button can POST
 * it to api/export.php and produce the merged download without storing
 * anything in the database.
 *
 * Date range comes from the shared top-bar date picker (daterange.php).
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_login();

require_once __DIR__ . '/includes/daterange.php';
require_once __DIR__ . '/includes/content_log_lib.php';

$active = 'reports';
$pageTitle = 'Content Log w/ X';

require_once __DIR__ . '/includes/header.php';

// Resolved global date range (raw Y-m-d).
[, , $drLabel, , $rangeFrom, $rangeTo] = daterange_current();

// ---- Handle an uploaded X CSV (if any) ----
$xRows      = [];
$xErrors    = [];
$xParsed    = 0;
$xCsvB64    = '';        // carried into the export form
$xFileName  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['x_csv'])) {
    $f = $_FILES['x_csv'];
    if ($f['error'] === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'])) {
        $xFileName = $f['name'];
        $raw = file_get_contents($f['tmp_name']);
        if ($raw !== false && $raw !== '') {
            $res     = content_log_parse_x_csv($raw, $rangeFrom, $rangeTo);
            $xRows   = $res['rows'];
            $xErrors = $res['errors'];
            $xParsed = $res['parsed'];
            $xCsvB64 = base64_encode($raw);
        } else {
            $xErrors[] = 'Could not read the uploaded file.';
        }
    } else {
        $xErrors[] = 'Upload failed (error code ' . (int)$f['error'] . ').';
    }
}

// ---- DB rows (FB / Insta / Threads) for the range, all networks ----
$dbRows = content_log_db_rows($rangeFrom, $rangeTo, '');

// ---- Merge + sort: date, network (FB, Insta, Threads, Twitter), time ----
$rows = content_log_merge_and_sort($dbRows, $xRows);

$xCount = count($xRows);
?>

<div class="page-head">
    <h1>Content Log <em>w/ X</em></h1>
    <div class="sub">Same as the Content Log, plus Twitter/X. Upload your X native CSV export below — its posts are merged with Facebook, Instagram and Threads for the selected date range, then exported as one Excel file. Nothing from the upload is stored; re-upload each time.</div>
</div>

<!-- Sub-tabs -->
<div class="report-subtabs">
    <a href="reports_weekly.php" class="report-subtab">Weekly</a>
    <a href="reports_monthly.php" class="report-subtab">Monthly</a>
    <a href="reports_content_log.php" class="report-subtab">Content Log</a>
    <a href="reports_content_log_x.php" class="report-subtab is-active">Content Log w/ X</a>
    <a href="reports_traffic.php" class="report-subtab">Traffic</a>
</div>

<!-- X upload -->
<form method="post" action="reports_content_log_x.php" enctype="multipart/form-data" class="card" style="padding:16px;margin-bottom:18px;display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
    <div style="flex:1;min-width:240px;">
        <label style="display:block;font-weight:600;margin-bottom:4px;">Upload X (Twitter) CSV</label>
        <div class="sub" style="opacity:0.7;">X native export — "Post id, Date, Post text, Post Link, Impressions, …". Posts outside <?= h($drLabel) ?> are ignored.</div>
    </div>
    <input type="file" name="x_csv" accept=".csv,text/csv" required
           style="max-width:320px;">
    <button type="submit" class="btn primary sm">Upload &amp; merge</button>
    <?php if ($xFileName !== ''): ?>
        <span class="picker-count" style="opacity:0.75;">
            <?= h($xFileName) ?> — <?= $xCount ?> X posts in range<?= $xParsed ? " (of $xParsed parsed)" : '' ?>
        </span>
    <?php endif; ?>
</form>

<?php if (!empty($xErrors)): ?>
    <div class="card" style="padding:12px 16px;margin-bottom:18px;border-left:3px solid var(--accent);">
        <?php foreach ($xErrors as $e): ?>
            <div class="sub"><?= h($e) ?></div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- Filter row: range label + export -->
<div class="report-filter-row">
    <div class="picker-count" style="opacity:0.7;">
        <?= h($drLabel) ?> · <?= count($rows) ?> posts<?= $xCount ? " (incl. $xCount from X)" : '' ?>
    </div>

    <div class="report-actions" style="margin-left:auto;">
        <?php if (!empty($rows)): ?>
            <form method="post" action="api/export.php" style="display:inline;">
                <input type="hidden" name="type" value="content_log_x">
                <input type="hidden" name="from" value="<?= h($rangeFrom) ?>">
                <input type="hidden" name="to"   value="<?= h($rangeTo) ?>">
                <?php if ($xCsvB64 !== ''): ?>
                    <input type="hidden" name="x_csv" value="<?= h($xCsvB64) ?>">
                <?php endif; ?>
                <button type="submit" class="btn primary sm">Export to Excel</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if (empty($rows)): ?>
    <div class="empty">
        <h3>No posts in this range</h3>
        <p>No posts were published between <?= h($rangeFrom) ?> and <?= h($rangeTo) ?>. Adjust the date range above, upload an X CSV, or check that accounts are synced.</p>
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
                    $err = $r['err'] === '' ? '—' : str_replace('.', ',', $r['err']);
                ?>
                    <tr<?= $r['platform'] === 'twitter' ? ' style="background:rgba(29,161,242,0.06);"' : '' ?>>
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
                        <td style="text-align:right;"><?= number_format($r['impressions']) ?></td>
                        <td style="text-align:right;"><?= number_format($r['interactions']) ?></td>
                        <td style="text-align:right;"><?= h($err) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="sub" style="margin-top:10px;opacity:0.6;">
        Preview hides the manual columns (Type, Format, Registrations, First deposit, Direct links). The Excel export includes them as empty columns. X rows are tinted blue.
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
