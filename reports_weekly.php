<?php
/**
 * Weekly Report
 *
 * Per-platform (IG / FB / Threads) view of weekly Instagram performance,
 * mirroring the user's _REPORT__1xB_MTD2026.xlsx layout so rows can be
 * copy-pasted directly into email/PPT/Sheets.
 *
 * Query params:
 *   ?platform=instagram|facebook|threads   (default: first available)
 *   ?month=YYYY-MM                          (default: current month)
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_login();

require_once __DIR__ . '/includes/report_lib.php';
require_once __DIR__ . '/includes/settings_lib.php';

$active = 'reports';
$pageTitle = 'Weekly Report';

// ---- Resolve platform ----
$availablePlatforms = db()->query("
    SELECT DISTINCT platform
    FROM accounts
    WHERE is_active = 1 AND is_tracked = 1
    ORDER BY FIELD(platform, 'instagram', 'facebook', 'threads')
")->fetchAll(PDO::FETCH_COLUMN);

$platformOrder = ['instagram', 'facebook', 'threads'];
$availablePlatforms = array_values(array_intersect($platformOrder, $availablePlatforms));

$platform = $_GET['platform'] ?? ($availablePlatforms[0] ?? 'instagram');
if (!in_array($platform, $platformOrder, true)) $platform = 'instagram';

// ---- Resolve month ----
$today = new DateTimeImmutable('today');
$monthParam = $_GET['month'] ?? $today->format('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthParam)) {
    $monthParam = $today->format('Y-m');
}
[$year, $month] = array_map('intval', explode('-', $monthParam));
$selectedDate = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));

// ---- Build month list (12 most recent months) ----
$monthOptions = [];
for ($i = 0; $i < 12; $i++) {
    $d = $today->modify("first day of -$i months");
    $monthOptions[] = [
        'value' => $d->format('Y-m'),
        'label' => $d->format('F Y'),
    ];
}

// ---- Fetch data ----
$data = report_weekly_data($platform, $year, $month);
$weekRows = $data['weeks'];
$total    = $data['total'];
$accountIds = $data['meta']['account_ids'];

// Compute month average for closed weeks (used by insight generator for context)
$closedMetrics = [];
foreach ($weekRows as $r) {
    if ($r['week']['is_future'] || $r['week']['is_current']) continue;
    if ($r['metrics']['posts'] == 0 && $r['metrics']['views'] == 0) continue;
    $closedMetrics[] = $r['metrics'];
}
$monthAvg = null;
if (!empty($closedMetrics)) {
    $sumER_v = 0; $sumER_r = 0; $cv = 0; $cr = 0;
    foreach ($closedMetrics as $m) {
        if ($m['er_by_view']  !== null) { $sumER_v += $m['er_by_view'];  $cv++; }
        if ($m['er_by_reach'] !== null) { $sumER_r += $m['er_by_reach']; $cr++; }
    }
    $monthAvg = [
        'er_by_view'  => $cv > 0 ? $sumER_v / $cv : null,
        'er_by_reach' => $cr > 0 ? $sumER_r / $cr : null,
    ];
}

// Resolve insights for each row
function resolve_row_insights($platform, $periodKey, $generated, $isClosed) {
    if (!$isClosed) {
        // Live week — always show generated, no persistence, no editing
        return [
            'insights'   => $generated['insights'],
            'next_steps' => $generated['next_steps'],
            'is_edited'  => false,
            'is_live'    => true,
        ];
    }
    $stored = report_load_insight('weekly', $platform, $periodKey);
    if ($stored) {
        return [
            'insights'   => $stored['insights_text'] ?? '',
            'next_steps' => $stored['next_steps_text'] ?? '',
            'is_edited'  => (int)$stored['is_edited'] === 1,
            'is_live'    => false,
        ];
    }
    // No stored row → persist auto text now (so subsequent loads are consistent)
    report_save_insight('weekly', $platform, $periodKey, $generated['insights'], $generated['next_steps'], false);
    return [
        'insights'   => $generated['insights'],
        'next_steps' => $generated['next_steps'],
        'is_edited'  => false,
        'is_live'    => false,
    ];
}

// Build the row insights array (parallel to $weekRows)
$rowInsights = [];
foreach ($weekRows as $i => $r) {
    $w = $r['week'];
    if ($w['is_future']) {
        $rowInsights[] = ['insights' => '', 'next_steps' => '', 'is_edited' => false, 'is_live' => false, 'is_future' => true];
        continue;
    }
    $prev = $i > 0 ? $weekRows[$i - 1] : null;
    $gen = report_generate_insights(
        $r['metrics'],
        $prev['metrics'] ?? null,
        $monthAvg,
        $w['index'],
        $w['is_partial']
    );
    $isClosed = !$w['is_current'] && !$w['is_future'];
    $resolved = resolve_row_insights($platform, $w['period_key'], $gen, $isClosed);
    $resolved['is_future'] = false;
    $rowInsights[] = $resolved;
}

// Total row insights — only meaningful once month has any closed weeks
$periodKeyMonth = $data['meta']['period_key_month'] . '-TOTAL';
$totalGen = report_generate_total_insights($total['metrics'], $weekRows, $platform);
$lastDayOfSelectedMonth = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->modify('last day of this month');
$monthOver = $today > $lastDayOfSelectedMonth;
$totalResolved = $monthOver
    ? resolve_row_insights($platform, $periodKeyMonth, $totalGen, true)
    : ['insights' => $totalGen['insights'], 'next_steps' => $totalGen['next_steps'], 'is_edited' => false, 'is_live' => true, 'is_future' => false];

// ---- Helpers for rendering ----
function rep_num($n) {
    if ($n === null || $n === '') return '—';
    return number_format((int)$n);
}
function rep_pct($p) {
    if ($p === null) return '—';
    return number_format($p, 2) . '%';
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-head">
    <h1>Weekly <em>Report</em></h1>
    <div class="sub">Mon–Sun weeks within a calendar month. Auto-snapshots every Monday morning. Click any insight cell to edit.</div>
</div>

<!-- Sub-tabs (Weekly active, Monthly available) -->
<div class="report-subtabs">
    <a href="reports_weekly.php?platform=<?= h($platform) ?>&month=<?= h($monthParam) ?>" class="report-subtab is-active">Weekly</a>
    <a href="reports_monthly.php?month=<?= h($monthParam) ?>" class="report-subtab">Monthly</a>
    <a href="reports_content_log.php" class="report-subtab">Content Log</a>
    <a href="reports_content_log_x.php" class="report-subtab">Content Log w/ X</a>
    <a href="reports_traffic.php" class="report-subtab">Traffic</a>
</div>

<!-- Filter row: platform tabs + month picker -->
<div class="report-filter-row">
    <div class="report-platform-tabs">
        <?php foreach ($platformOrder as $p):
            $disabled = !in_array($p, $availablePlatforms, true);
            $url = 'reports_weekly.php?platform=' . urlencode($p) . '&month=' . urlencode($monthParam);
            $cls = 'report-platform-tab';
            if ($p === $platform) $cls .= ' is-active';
            if ($disabled) $cls .= ' is-disabled';
        ?>
            <?php if ($disabled): ?>
                <span class="<?= $cls ?>" title="No tracked <?= h(ucfirst($p)) ?> accounts">
                    <?= h(ucfirst($p)) ?>
                </span>
            <?php else: ?>
                <a href="<?= h($url) ?>" class="<?= $cls ?>"><?= h(ucfirst($p)) ?></a>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>

    <form method="get" action="reports_weekly.php" class="report-month-form">
        <input type="hidden" name="platform" value="<?= h($platform) ?>">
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

<?php if (empty($accountIds)): ?>
    <div class="empty">
        <h3>No tracked <?= h(ucfirst($platform)) ?> accounts</h3>
        <p>Connect and track at least one <?= h(ucfirst($platform)) ?> account in <a href="accounts.php">Accounts</a> to populate this report.</p>
    </div>
<?php else: ?>

<!-- ============== THE REPORT CARD ============== -->
<div class="report-card" id="reportCard"
     data-platform="<?= h($platform) ?>"
     data-month-key="<?= h($data['meta']['period_key_month']) ?>">

    <!-- Header band -->
    <div class="report-card-band">
        <div class="report-band-title">
            <?= h(app_setting('org_name', '1xBet Serbia')) ?> — Social Media Report
        </div>
        <div class="report-band-meta">
            <span class="report-band-meta-item">
                <span class="rb-label">Platform</span>
                <span class="rb-value"><?= h(ucfirst($platform)) ?></span>
            </span>
            <span class="report-band-meta-item">
                <span class="rb-label">Month</span>
                <span class="rb-value"><?= h($data['meta']['month_label']) ?></span>
            </span>
            <span class="report-band-meta-item">
                <span class="rb-label">Year</span>
                <span class="rb-value"><?= (int)$year ?></span>
            </span>
        </div>
    </div>

    <!-- Table -->
    <div class="report-table-wrap">
    <table class="report-table" id="reportTable">
        <thead>
            <tr>
                <th class="rt-period">Period</th>
                <th class="rt-range">Date Range</th>
                <th class="rt-num">New Followers</th>
                <th class="rt-num">Views</th>
                <th class="rt-num">Organic Views</th>
                <th class="rt-num">Interactions</th>
                <th class="rt-num">Reach</th>
                <th class="rt-num">No. of Posts</th>
                <th class="rt-pct">ER by View</th>
                <th class="rt-pct">ER by Reach</th>
                <th class="rt-text">General Insights</th>
                <th class="rt-text">Next Steps</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($weekRows as $i => $r):
            $w = $r['week']; $m = $r['metrics']; $ins = $rowInsights[$i];
            $rowClass = 'rt-week-row';
            if ($i % 2 === 1) $rowClass .= ' rt-zebra';
            if ($w['is_current']) $rowClass .= ' is-current';
            if ($w['is_future'])  $rowClass .= ' is-future';
        ?>
            <tr class="<?= $rowClass ?>" data-week-key="<?= h($w['period_key']) ?>">
                <td class="rt-period"><?= h($w['label']) ?>
                    <?php if ($w['is_current']): ?><span class="rt-tag-current">Live</span><?php endif; ?>
                </td>
                <td class="rt-range"><?= h($w['range']) ?></td>
                <td class="rt-num"><?= $w['is_future'] ? '—' : rep_num($m['new_followers']) ?></td>
                <td class="rt-num"><?= $w['is_future'] ? '—' : rep_num($m['views']) ?></td>
                <td class="rt-num"><?= $w['is_future'] ? '—' : rep_num($m['organic_views']) ?></td>
                <td class="rt-num"><?= $w['is_future'] ? '—' : rep_num($m['interactions']) ?></td>
                <td class="rt-num"><?= $w['is_future'] ? '—' : rep_num($m['reach']) ?></td>
                <td class="rt-num"><?= $w['is_future'] ? '—' : rep_num($m['posts']) ?></td>
                <td class="rt-pct"><?= $w['is_future'] ? '—' : rep_pct($m['er_by_view']) ?></td>
                <td class="rt-pct"><?= $w['is_future'] ? '—' : rep_pct($m['er_by_reach']) ?></td>
                <td class="rt-text">
                    <?php if (!$w['is_future']): ?>
                    <div class="rt-text-cell <?= $ins['is_edited'] ? 'is-edited' : '' ?> <?= $ins['is_live'] ? 'is-live' : '' ?>"
                         contenteditable="<?= $ins['is_live'] ? 'false' : 'true' ?>"
                         data-field="insights"
                         data-period-key="<?= h($w['period_key']) ?>"
                         data-platform="<?= h($platform) ?>"
                    ><?= h($ins['insights']) ?></div>
                    <?php if (!$ins['is_live']): ?>
                        <div class="rt-text-meta">
                            <span class="rt-text-status" data-key="<?= h($w['period_key']) ?>-insights">
                                <?= $ins['is_edited'] ? 'Edited' : 'Auto' ?>
                            </span>
                            <a href="#" class="rt-regen" data-period-key="<?= h($w['period_key']) ?>" data-platform="<?= h($platform) ?>">Regenerate</a>
                        </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </td>
                <td class="rt-text">
                    <?php if (!$w['is_future']): ?>
                    <div class="rt-text-cell <?= $ins['is_edited'] ? 'is-edited' : '' ?> <?= $ins['is_live'] ? 'is-live' : '' ?>"
                         contenteditable="<?= $ins['is_live'] ? 'false' : 'true' ?>"
                         data-field="next_steps"
                         data-period-key="<?= h($w['period_key']) ?>"
                         data-platform="<?= h($platform) ?>"
                    ><?= h($ins['next_steps']) ?></div>
                    <?php if (!$ins['is_live']): ?>
                        <div class="rt-text-meta">
                            <span class="rt-text-status" data-key="<?= h($w['period_key']) ?>-next_steps">
                                <?= $ins['is_edited'] ? 'Edited' : 'Auto' ?>
                            </span>
                        </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>

            <!-- Total row -->
            <?php $tm = $total['metrics']; ?>
            <tr class="rt-total-row">
                <td class="rt-period">Full Month Total</td>
                <td class="rt-range"><?= h($total['range']) ?></td>
                <td class="rt-num"><?= rep_num($tm['new_followers']) ?></td>
                <td class="rt-num"><?= rep_num($tm['views']) ?></td>
                <td class="rt-num"><?= rep_num($tm['organic_views']) ?></td>
                <td class="rt-num"><?= rep_num($tm['interactions']) ?></td>
                <td class="rt-num"><?= rep_num($tm['reach']) ?></td>
                <td class="rt-num"><?= rep_num($tm['posts']) ?></td>
                <td class="rt-pct"><?= rep_pct($tm['er_by_view']) ?></td>
                <td class="rt-pct"><?= rep_pct($tm['er_by_reach']) ?></td>
                <td class="rt-text">
                    <div class="rt-text-cell <?= $totalResolved['is_edited'] ? 'is-edited' : '' ?> <?= $totalResolved['is_live'] ? 'is-live' : '' ?>"
                         contenteditable="<?= $totalResolved['is_live'] ? 'false' : 'true' ?>"
                         data-field="insights"
                         data-period-key="<?= h($periodKeyMonth) ?>"
                         data-platform="<?= h($platform) ?>"
                    ><?= h($totalResolved['insights']) ?></div>
                </td>
                <td class="rt-text">
                    <div class="rt-text-cell <?= $totalResolved['is_edited'] ? 'is-edited' : '' ?> <?= $totalResolved['is_live'] ? 'is-live' : '' ?>"
                         contenteditable="<?= $totalResolved['is_live'] ? 'false' : 'true' ?>"
                         data-field="next_steps"
                         data-period-key="<?= h($periodKeyMonth) ?>"
                         data-platform="<?= h($platform) ?>"
                    ><?= h($totalResolved['next_steps']) ?></div>
                </td>
            </tr>
        </tbody>
    </table>
    </div>
</div>

<div class="report-footnote">
    <strong>Formulas:</strong>
    ER by View = (Interactions ÷ Views) × 100 ·
    ER by Reach = (Interactions ÷ Reach) × 100 ÷ Posts ·
    New Followers = sum of daily gross new follows (Meta "Follows" metric)
</div>

<script>
(function() {
    // Inline edit — debounced auto-save on blur / Enter
    var saveTimers = {};

    document.querySelectorAll('.rt-text-cell[contenteditable="true"]').forEach(function(cell) {
        var field      = cell.getAttribute('data-field');
        var periodKey  = cell.getAttribute('data-period-key');
        var platform   = cell.getAttribute('data-platform');
        var statusEl   = document.querySelector('[data-key="' + periodKey + '-' + field + '"]');

        cell.addEventListener('blur', function() { saveCell(cell, field, periodKey, platform, statusEl); });
        cell.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) {
                e.preventDefault();
                cell.blur();
            }
        });
    });

    function saveCell(cell, field, periodKey, platform, statusEl) {
        var value = cell.innerText.trim();
        var fd = new FormData();
        fd.append('report_type', 'weekly');
        fd.append('platform', platform);
        fd.append('period_key', periodKey);
        fd.append('field', field);
        fd.append('value', value);

        if (statusEl) statusEl.textContent = 'Saving…';

        fetch('api/report_save_insight.php', {
            method: 'POST', body: fd, credentials: 'same-origin'
        }).then(function(r) { return r.json(); })
        .then(function(j) {
            if (j.ok) {
                cell.classList.add('is-edited');
                if (statusEl) statusEl.textContent = 'Edited';
            } else {
                if (statusEl) statusEl.textContent = 'Save failed';
            }
        }).catch(function() {
            if (statusEl) statusEl.textContent = 'Save failed';
        });
    }

    // Regenerate
    document.querySelectorAll('.rt-regen').forEach(function(link) {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            if (!confirm('Replace your edits with auto-generated text for this row?')) return;
            var periodKey = link.getAttribute('data-period-key');
            var platform  = link.getAttribute('data-platform');
            var url = 'api/report_save_insight.php?action=regenerate'
                + '&report_type=weekly'
                + '&platform=' + encodeURIComponent(platform)
                + '&period_key=' + encodeURIComponent(periodKey);
            fetch(url, { credentials: 'same-origin' }).then(function() {
                location.reload();
            });
        });
    });

    // Copy table button — selects + copies the inner table HTML so paste preserves structure
    var copyBtn = document.getElementById('repCopyBtn');
    var table   = document.getElementById('reportTable');
    if (copyBtn && table) {
        copyBtn.addEventListener('click', function() {
            var range = document.createRange();
            range.selectNode(table);
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
            try {
                document.execCommand('copy');
                copyBtn.textContent = 'Copied ✓';
                setTimeout(function() { copyBtn.textContent = 'Copy table'; }, 1800);
            } catch (e) {
                copyBtn.textContent = 'Copy failed';
            }
            sel.removeAllRanges();
        });
    }
})();
</script>

<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
