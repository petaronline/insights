<?php
/**
 * Monthly Report
 *
 * Compares previous month vs current month, side-by-side, for Facebook and Instagram.
 * Layout mirrors the user-supplied screenshot: 4 data columns
 *   (FB prev | FB curr | IG prev | IG curr), 8 metric rows.
 * Threads is intentionally excluded from this report.
 *
 * Insights & Next Steps live as separate editable sections below the metrics
 * table — keeps the table itself clean for copy-paste into PPT/email.
 *
 * Query params:
 *   ?month=YYYY-MM   (default: current month — the "current" column)
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_login();

require_once __DIR__ . '/includes/report_lib.php';
require_once __DIR__ . '/includes/settings_lib.php';

$active = 'reports';
$pageTitle = 'Monthly Report';

// ---- Resolve month ----
$today = new DateTimeImmutable('today');
$monthParam = $_GET['month'] ?? $today->format('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthParam)) {
    $monthParam = $today->format('Y-m');
}
[$year, $month] = array_map('intval', explode('-', $monthParam));

// Build month list (12 most recent months)
$monthOptions = [];
for ($i = 0; $i < 12; $i++) {
    $d = $today->modify("first day of -$i months");
    $monthOptions[] = ['value' => $d->format('Y-m'), 'label' => $d->format('F Y')];
}

// ---- Fetch data for FB and IG ----
$fbData = report_monthly_platform_data('facebook',  $year, $month);
$igData = report_monthly_platform_data('instagram', $year, $month);

$hasFB = !empty($fbData['account_ids']);
$hasIG = !empty($igData['account_ids']);

// Resolve insights (same persistence pattern as weekly)
$periodKey = sprintf('%04d-%02d', $year, $month);
$monthOver = $today > (new DateTimeImmutable($fbData['curr']['end']));

function resolve_monthly_insights($platform, $periodKey, $platformData, $isClosed) {
    $generated = report_generate_monthly_insights($platformData, $platform);
    if (!$isClosed) {
        return [
            'insights'   => $generated['insights'],
            'next_steps' => $generated['next_steps'],
            'is_edited'  => false,
            'is_live'    => true,
        ];
    }
    $stored = report_load_insight('monthly', $platform, $periodKey);
    if ($stored) {
        return [
            'insights'   => $stored['insights_text']   ?? '',
            'next_steps' => $stored['next_steps_text'] ?? '',
            'is_edited'  => (int)$stored['is_edited'] === 1,
            'is_live'    => false,
        ];
    }
    report_save_insight('monthly', $platform, $periodKey, $generated['insights'], $generated['next_steps'], false);
    return [
        'insights'   => $generated['insights'],
        'next_steps' => $generated['next_steps'],
        'is_edited'  => false,
        'is_live'    => false,
    ];
}

$fbInsights = $hasFB ? resolve_monthly_insights('facebook',  $periodKey, $fbData, $monthOver) : null;
$igInsights = $hasIG ? resolve_monthly_insights('instagram', $periodKey, $igData, $monthOver) : null;

// ---- Render helpers ----
function rep_num($n) { return ($n === null || $n === '') ? '—' : number_format((int)$n); }
function rep_pct($p) { return ($p === null) ? '—' : number_format($p, 2) . '%'; }

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-head">
    <h1>Monthly <em>Report</em></h1>
    <div class="sub">Side-by-side comparison: previous month vs selected month. Facebook and Instagram only. Insights below the table are editable; the table itself is one Cmd+C away from your deck.</div>
</div>

<!-- Sub-tabs -->
<div class="report-subtabs">
    <a href="reports_weekly.php?month=<?= h($monthParam) ?>" class="report-subtab">Weekly</a>
    <span class="report-subtab is-active">Monthly</span>
    <a href="reports_content_log.php" class="report-subtab">Content Log</a>
    <a href="reports_content_log_x.php" class="report-subtab">Content Log w/ X</a>
    <a href="reports_traffic.php" class="report-subtab">Traffic</a>
</div>

<!-- Filter row -->
<div class="report-filter-row">
    <form method="get" action="reports_monthly.php" class="report-month-form">
        <label class="report-month-label">Month</label>
        <select name="month" onchange="this.form.submit()" class="report-month-select">
            <?php foreach ($monthOptions as $opt): ?>
                <option value="<?= h($opt['value']) ?>" <?= $opt['value'] === $monthParam ? 'selected' : '' ?>>
                    <?= h($opt['label']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </form>
    <div class="report-actions">
        <button type="button" class="btn ghost sm" id="repCopyBtn">Copy table</button>
    </div>
</div>

<?php if (!$hasFB && !$hasIG): ?>
    <div class="empty">
        <h3>No tracked Facebook or Instagram accounts</h3>
        <p>Connect at least one Facebook or Instagram account in <a href="accounts.php">Accounts</a> to populate this report.</p>
    </div>
<?php else: ?>

<?php
// Diagnose: do we have organic data for the months we're showing?
$organicMissing = [];
if ($hasFB) {
    if (!$fbData['prev']['metrics']['has_organic']) $organicMissing[] = 'Facebook ' . $fbData['prev']['label'];
    if (!$fbData['curr']['metrics']['has_organic']) $organicMissing[] = 'Facebook ' . $fbData['curr']['label'];
}
?>
<?php if (!empty($organicMissing)): ?>
    <div class="banner warn" style="margin-bottom:16px;">
        <span>⚠</span>
        <span>
            <strong>Organic-split data not yet synced</strong> for: <?= h(implode(', ', $organicMissing)) ?>.
            The "Organic" columns are mirroring totals until the FB sync re-runs with the new metrics.
            Trigger a sync now from
            <a href="api/sync_now.php?type=full&return=reports_monthly.php?month=<?= h($monthParam) ?>" style="text-decoration:underline;font-weight:600;">Sync now (full)</a>,
            or wait for the next scheduled sync. Meta retains ~2 years of Page insights so historical months will populate.
        </span>
    </div>
<?php endif; ?>

<!-- ============ THE MONTHLY REPORT CARD ============ -->
<div class="report-card">
    <div class="report-card-band">
        <div class="report-band-title">
            <?= h(app_setting('org_name', '1xBet Serbia')) ?> — Monthly Report
        </div>
        <div class="report-band-meta">
            <span class="report-band-meta-item">
                <span class="rb-label">Compare</span>
                <span class="rb-value">
                    <?= h($fbData['prev']['label']) ?> <?= (int)$fbData['prev']['year'] ?>
                    →
                    <?= h($fbData['curr']['label']) ?> <?= (int)$fbData['curr']['year'] ?>
                </span>
            </span>
        </div>
    </div>

    <div class="report-table-wrap">
    <table class="month-table" id="monthTable">
        <thead>
            <tr>
                <th class="mt-rowlabel"></th>
                <?php if ($hasFB): ?>
                    <th class="mt-prev mt-fb">FACEBOOK <?= h(strtoupper($fbData['prev']['label'])) ?></th>
                    <th class="mt-curr mt-fb">FACEBOOK <?= h(strtoupper($fbData['curr']['label'])) ?></th>
                <?php endif; ?>
                <?php if ($hasIG): ?>
                    <th class="mt-prev mt-ig">INSTAGRAM <?= h(strtoupper($igData['prev']['label'])) ?></th>
                    <th class="mt-curr mt-ig">INSTAGRAM <?= h(strtoupper($igData['curr']['label'])) ?></th>
                <?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php
            // Each row: ['label' => '...', 'key' => '...', 'fmt' => 'num'|'pct']
            $rows = [
                ['label' => 'TOTAL VIEWS',             'key' => 'views_total',   'fmt' => 'num'],
                ['label' => 'VIEWS organic',           'key' => 'views_organic', 'fmt' => 'num'],
                ['label' => 'TOTAL REACH',             'key' => 'reach_total',   'fmt' => 'num'],
                ['label' => 'REACH organic',           'key' => 'reach_organic', 'fmt' => 'num'],
                ['label' => 'INTERACTIONS',            'key' => 'interactions',  'fmt' => 'num'],
                ['label' => 'ENGAGEMENT RATE BY VIEWS','key' => 'er_by_view',    'fmt' => 'pct'],
                ['label' => 'ENGAGEMENT RATE BY REACH','key' => 'er_by_reach',   'fmt' => 'pct'],
                ['label' => 'NEW FOLLOWERS',           'key' => 'new_followers', 'fmt' => 'num'],
            ];
            foreach ($rows as $row):
                $cells = [];
                if ($hasFB) {
                    $cells[] = ['v' => $fbData['prev']['metrics'][$row['key']] ?? null, 'cls' => 'mt-prev'];
                    $cells[] = ['v' => $fbData['curr']['metrics'][$row['key']] ?? null, 'cls' => 'mt-curr'];
                }
                if ($hasIG) {
                    $cells[] = ['v' => $igData['prev']['metrics'][$row['key']] ?? null, 'cls' => 'mt-prev'];
                    $cells[] = ['v' => $igData['curr']['metrics'][$row['key']] ?? null, 'cls' => 'mt-curr'];
                }
            ?>
                <tr>
                    <td class="mt-rowlabel"><?= h($row['label']) ?></td>
                    <?php foreach ($cells as $cell):
                        $val = $row['fmt'] === 'pct' ? rep_pct($cell['v']) : rep_num($cell['v']);
                    ?>
                        <td class="mt-data <?= h($cell['cls']) ?>"><?= $val ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<!-- ============ INSIGHTS & NEXT STEPS ============ -->
<div class="month-commentary">
    <?php if ($hasFB): ?>
        <div class="month-platform-block month-platform-fb">
            <div class="month-platform-head">
                <span class="month-platform-badge mt-fb">Facebook</span>
                <span class="month-platform-period">
                    <?= h($fbData['prev']['label']) ?> <?= (int)$fbData['prev']['year'] ?>
                    →
                    <?= h($fbData['curr']['label']) ?> <?= (int)$fbData['curr']['year'] ?>
                </span>
            </div>
            <div class="month-commentary-row">
                <div class="month-commentary-cell">
                    <div class="month-commentary-label">General Insights</div>
                    <div class="rt-text-cell <?= $fbInsights['is_edited'] ? 'is-edited' : '' ?> <?= $fbInsights['is_live'] ? 'is-live' : '' ?>"
                         contenteditable="<?= $fbInsights['is_live'] ? 'false' : 'true' ?>"
                         data-field="insights"
                         data-period-key="<?= h($periodKey) ?>"
                         data-platform="facebook"
                         data-report-type="monthly"
                    ><?= h($fbInsights['insights']) ?></div>
                    <?php if (!$fbInsights['is_live']): ?>
                        <div class="rt-text-meta">
                            <span class="rt-text-status" data-key="<?= h($periodKey) ?>-fb-insights">
                                <?= $fbInsights['is_edited'] ? 'Edited' : 'Auto' ?>
                            </span>
                            <a href="#" class="rt-regen" data-period-key="<?= h($periodKey) ?>" data-platform="facebook" data-report-type="monthly">Regenerate</a>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="month-commentary-cell">
                    <div class="month-commentary-label">Next Steps</div>
                    <div class="rt-text-cell <?= $fbInsights['is_edited'] ? 'is-edited' : '' ?> <?= $fbInsights['is_live'] ? 'is-live' : '' ?>"
                         contenteditable="<?= $fbInsights['is_live'] ? 'false' : 'true' ?>"
                         data-field="next_steps"
                         data-period-key="<?= h($periodKey) ?>"
                         data-platform="facebook"
                         data-report-type="monthly"
                    ><?= h($fbInsights['next_steps']) ?></div>
                    <?php if (!$fbInsights['is_live']): ?>
                        <div class="rt-text-meta">
                            <span class="rt-text-status" data-key="<?= h($periodKey) ?>-fb-next_steps">
                                <?= $fbInsights['is_edited'] ? 'Edited' : 'Auto' ?>
                            </span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($hasIG): ?>
        <div class="month-platform-block month-platform-ig">
            <div class="month-platform-head">
                <span class="month-platform-badge mt-ig">Instagram</span>
                <span class="month-platform-period">
                    <?= h($igData['prev']['label']) ?> <?= (int)$igData['prev']['year'] ?>
                    →
                    <?= h($igData['curr']['label']) ?> <?= (int)$igData['curr']['year'] ?>
                </span>
            </div>
            <div class="month-commentary-row">
                <div class="month-commentary-cell">
                    <div class="month-commentary-label">General Insights</div>
                    <div class="rt-text-cell <?= $igInsights['is_edited'] ? 'is-edited' : '' ?> <?= $igInsights['is_live'] ? 'is-live' : '' ?>"
                         contenteditable="<?= $igInsights['is_live'] ? 'false' : 'true' ?>"
                         data-field="insights"
                         data-period-key="<?= h($periodKey) ?>"
                         data-platform="instagram"
                         data-report-type="monthly"
                    ><?= h($igInsights['insights']) ?></div>
                    <?php if (!$igInsights['is_live']): ?>
                        <div class="rt-text-meta">
                            <span class="rt-text-status" data-key="<?= h($periodKey) ?>-ig-insights">
                                <?= $igInsights['is_edited'] ? 'Edited' : 'Auto' ?>
                            </span>
                            <a href="#" class="rt-regen" data-period-key="<?= h($periodKey) ?>" data-platform="instagram" data-report-type="monthly">Regenerate</a>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="month-commentary-cell">
                    <div class="month-commentary-label">Next Steps</div>
                    <div class="rt-text-cell <?= $igInsights['is_edited'] ? 'is-edited' : '' ?> <?= $igInsights['is_live'] ? 'is-live' : '' ?>"
                         contenteditable="<?= $igInsights['is_live'] ? 'false' : 'true' ?>"
                         data-field="next_steps"
                         data-period-key="<?= h($periodKey) ?>"
                         data-platform="instagram"
                         data-report-type="monthly"
                    ><?= h($igInsights['next_steps']) ?></div>
                    <?php if (!$igInsights['is_live']): ?>
                        <div class="rt-text-meta">
                            <span class="rt-text-status" data-key="<?= h($periodKey) ?>-ig-next_steps">
                                <?= $igInsights['is_edited'] ? 'Edited' : 'Auto' ?>
                            </span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<div class="report-footnote">
    <strong>Formulas:</strong>
    ER by Views = (Interactions ÷ Organic Views) × 100 ·
    ER by Reach = (Interactions ÷ Organic Reach) × 100 ·
    New Followers = SUM of daily gross new follows.
    <em>Note:</em> Total and Organic columns currently mirror each other since no paid campaigns are running. When ads start, the sync will be extended to populate them separately.
</div>

<script>
(function() {
    document.querySelectorAll('.rt-text-cell[contenteditable="true"]').forEach(function(cell) {
        var field      = cell.getAttribute('data-field');
        var periodKey  = cell.getAttribute('data-period-key');
        var platform   = cell.getAttribute('data-platform');
        var reportType = cell.getAttribute('data-report-type') || 'weekly';
        var statusKey  = periodKey + '-' + (platform === 'facebook' ? 'fb' : 'ig') + '-' + field;
        var statusEl   = document.querySelector('[data-key="' + statusKey + '"]');

        cell.addEventListener('blur', function() {
            var fd = new FormData();
            fd.append('report_type', reportType);
            fd.append('platform', platform);
            fd.append('period_key', periodKey);
            fd.append('field', field);
            fd.append('value', cell.innerText.trim());
            if (statusEl) statusEl.textContent = 'Saving…';
            fetch('api/report_save_insight.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(j) {
                    if (j.ok) {
                        cell.classList.add('is-edited');
                        if (statusEl) statusEl.textContent = 'Edited';
                    } else if (statusEl) statusEl.textContent = 'Save failed';
                })
                .catch(function() { if (statusEl) statusEl.textContent = 'Save failed'; });
        });
        cell.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); cell.blur(); }
        });
    });

    document.querySelectorAll('.rt-regen').forEach(function(link) {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            if (!confirm('Replace your edits with auto-generated text?')) return;
            var url = 'api/report_save_insight.php?action=regenerate'
                + '&report_type=' + encodeURIComponent(link.getAttribute('data-report-type') || 'weekly')
                + '&platform='    + encodeURIComponent(link.getAttribute('data-platform'))
                + '&period_key='  + encodeURIComponent(link.getAttribute('data-period-key'));
            fetch(url, { credentials: 'same-origin' }).then(function() { location.reload(); });
        });
    });

    var copyBtn = document.getElementById('repCopyBtn');
    var table   = document.getElementById('monthTable');
    if (copyBtn && table) {
        copyBtn.addEventListener('click', function() {
            var range = document.createRange();
            range.selectNode(table);
            var sel = window.getSelection();
            sel.removeAllRanges(); sel.addRange(range);
            try {
                document.execCommand('copy');
                copyBtn.textContent = 'Copied ✓';
                setTimeout(function() { copyBtn.textContent = 'Copy table'; }, 1800);
            } catch (e) { copyBtn.textContent = 'Copy failed'; }
            sel.removeAllRanges();
        });
    }
})();
</script>

<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
