<?php
/**
 * Traffic Report
 *
 * Per-network, per-month metric matrix. Pick one network (FB / Insta / Threads,
 * no X), see every metric trended across the last N months (6 or 12). Each
 * metric row can be toggled on/off (client-side, instant).
 *
 * ER definitions are consistent with the Weekly report:
 *   ER (by view)  = interactions / views × 100
 *   ERR (by reach)= interactions / reach × 100 / posts   (per-post divisor)
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/includes/report_lib.php';

$active = 'reports';
$pageTitle = 'Traffic Report';

// --- Inputs ---
$platforms = ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'threads' => 'Threads'];
$platform  = $_GET['platform'] ?? 'instagram';
if (!isset($platforms[$platform])) $platform = 'instagram';

$monthsBack = (int)($_GET['months'] ?? 6);
if (!in_array($monthsBack, [6, 12], true)) $monthsBack = 6;

require_once __DIR__ . '/includes/header.php';

// --- Build the list of months (oldest → newest), ending with the current month ---
$cols = [];
$cursor = new DateTimeImmutable('first day of this month');
for ($i = $monthsBack - 1; $i >= 0; $i--) {
    $d = $cursor->modify("-$i month");
    $cols[] = [
        'year'  => (int)$d->format('Y'),
        'month' => (int)$d->format('n'),
        'label' => $d->format('M Y'),
    ];
}

// --- Gather metric data per month ---
$catalogue = traffic_metric_catalogue();
$data = [];   // data[colIndex][metricId] = value
foreach ($cols as $ci => $c) {
    $data[$ci] = traffic_month_metrics($platform, $c['year'], $c['month']);
}

// Which metrics apply to this network (drop the ones flagged N/A).
$rows = array_values(array_filter($catalogue, fn($m) => !in_array($platform, $m['na'], true)));

// Formatting helpers.
$fmt = function ($val, $type) {
    if ($val === null) return '—';
    if ($type === 'pct') return str_replace('.', ',', number_format($val, 2)) . '%';
    return number_format((int)$val);
};

$exportParams = ['type' => 'traffic', 'platform' => $platform, 'months' => $monthsBack];
$exportUrl = 'api/export.php?' . http_build_query($exportParams);
?>

<div class="page-head">
    <h1>Traffic <em>Report</em></h1>
    <div class="sub">One network at a time, every metric trended across months. Toggle metrics on or off below. ER matches the Weekly report (ER by view straight; ERR by reach per-post).</div>
</div>

<div class="report-subtabs">
    <a href="reports_weekly.php" class="report-subtab">Weekly</a>
    <a href="reports_monthly.php" class="report-subtab">Monthly</a>
    <a href="reports_content_log.php" class="report-subtab">Content Log</a>
    <a href="reports_content_log_x.php" class="report-subtab">Content Log w/ X</a>
    <a href="reports_traffic.php" class="report-subtab is-active">Traffic</a>
</div>

<!-- Controls -->
<div class="tr-controls">
    <div class="report-platform-tabs">
        <?php foreach ($platforms as $pk => $plabel):
            $cls = 'report-platform-tab' . ($pk === $platform ? ' is-active' : '');
        ?>
            <a href="reports_traffic.php?platform=<?= urlencode($pk) ?>&months=<?= $monthsBack ?>" class="<?= $cls ?>"><?= h($plabel) ?></a>
        <?php endforeach; ?>
    </div>

    <div class="tr-months">
        <span class="tr-months-label">Months</span>
        <?php foreach ([6, 12] as $mb):
            $cls = 'report-platform-tab' . ($mb === $monthsBack ? ' is-active' : '');
        ?>
            <a href="reports_traffic.php?platform=<?= urlencode($platform) ?>&months=<?= $mb ?>" class="<?= $cls ?>"><?= $mb ?></a>
        <?php endforeach; ?>
    </div>

    <div class="tr-actions">
        <a class="btn primary sm" id="tr-export" href="<?= h($exportUrl) ?>">Export to Excel</a>
    </div>
</div>

<!-- Metric toggles -->
<div class="tr-toggles">
    <span class="tr-toggles-label">Show metrics</span>
    <div class="tr-chips">
        <?php foreach ($rows as $m): ?>
            <label class="tr-chip">
                <input type="checkbox" class="metric-toggle" data-metric="<?= h($m['id']) ?>" checked>
                <span><?= h($m['label']) ?></span>
            </label>
        <?php endforeach; ?>
    </div>
</div>

<div class="tr-table-wrap">
    <table class="tr-table" id="traffic-table">
        <thead>
            <tr>
                <th class="tr-metric-col">Metric</th>
                <?php foreach ($cols as $c):
                    // Split "May 2026" → month over year for a tighter header.
                    [$mLabel, $yLabel] = explode(' ', $c['label']) + [1 => ''];
                ?>
                    <th class="tr-num"><span class="tr-mon"><?= h($mLabel) ?></span><span class="tr-yr"><?= h($yLabel) ?></span></th>
                <?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $m):
                $isEr = in_array($m['id'], ['er_by_view', 'er_by_reach'], true);
            ?>
                <tr data-metric-row="<?= h($m['id']) ?>" class="<?= $isEr ? 'tr-er-row' : '' ?>">
                    <td class="tr-metric-col"><?= h($m['label']) ?></td>
                    <?php foreach ($cols as $ci => $c):
                        $raw = $data[$ci][$m['id']] ?? null;
                        $isNa = $raw === null;
                    ?>
                        <td class="tr-num<?= $isNa ? ' tr-na' : '' ?>"><?= h($fmt($raw, $m['type'])) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="tr-foot">
    Reach &amp; ERR use month-end 28-day unique reach (Business-Suite style). “—” means the network doesn’t report that metric. Export reflects the metrics shown above.
</div>

<style>
.tr-controls{display:flex;align-items:center;gap:18px;flex-wrap:wrap;margin-bottom:14px;}
.tr-months{display:flex;align-items:center;gap:8px;}
.tr-months-label{font-size:12px;text-transform:uppercase;letter-spacing:0.06em;color:var(--ink-3);font-weight:600;}
.tr-actions{margin-left:auto;}

/* Toggle chips */
.tr-toggles{background:var(--card);border:1px solid var(--rule);border-radius:var(--radius-sm);
    padding:12px 14px;margin-bottom:16px;}
.tr-toggles-label{display:block;font-size:12px;text-transform:uppercase;letter-spacing:0.06em;
    color:var(--ink-3);font-weight:600;margin-bottom:10px;}
.tr-chips{display:flex;flex-wrap:wrap;gap:8px;}
.tr-chip{display:inline-flex;align-items:center;gap:7px;cursor:pointer;user-select:none;
    border:1px solid var(--rule);border-radius:999px;padding:5px 12px 5px 10px;
    font-size:13px;font-weight:500;color:var(--ink-2);background:var(--card-soft);
    transition:background .12s,border-color .12s,color .12s,opacity .12s;}
.tr-chip input{appearance:none;-webkit-appearance:none;width:15px;height:15px;margin:0;
    border:1.5px solid var(--ink-4);border-radius:5px;position:relative;flex:none;
    transition:background .12s,border-color .12s;}
.tr-chip input:checked{background:var(--primary);border-color:var(--primary);}
.tr-chip input:checked::after{content:"";position:absolute;left:4px;top:1px;width:4px;height:8px;
    border:solid #fff;border-width:0 2px 2px 0;transform:rotate(45deg);}
.tr-chip:has(input:checked){background:var(--primary-soft);border-color:var(--primary);color:var(--primary);}
.tr-chip:has(input:not(:checked)){opacity:0.6;}
.tr-chip:hover{border-color:var(--primary);}
.tr-chip input:focus-visible{outline:2px solid var(--accent-2);outline-offset:1px;}

/* Matrix */
.tr-table-wrap{overflow-x:auto;border:1px solid var(--rule);border-radius:var(--radius-sm);
    background:var(--card);}
.tr-table{border-collapse:collapse;width:100%;font-family:var(--font-body);}
.tr-table thead th{position:sticky;top:0;background:var(--primary);color:var(--ink-inv);
    font-weight:600;font-size:12px;text-align:right;padding:11px 16px;white-space:nowrap;
    border-bottom:2px solid var(--primary);}
.tr-table thead th.tr-metric-col{text-align:left;}
.tr-table thead .tr-mon{display:block;font-size:13px;font-weight:700;}
.tr-table thead .tr-yr{display:block;font-size:10px;opacity:0.6;font-weight:500;letter-spacing:0.04em;}
.tr-table tbody td{padding:10px 16px;border-bottom:1px solid var(--rule-soft);}
.tr-table tbody tr:last-child td{border-bottom:none;}
.tr-table tbody tr:nth-child(even){background:var(--card-tint);}
.tr-num{text-align:right;font-family:var(--font-mono);font-size:13px;font-variant-numeric:tabular-nums;
    color:var(--ink);white-space:nowrap;}
.tr-na{color:var(--ink-4);font-family:var(--font-body);}

/* Sticky metric label column */
.tr-metric-col{position:sticky;left:0;z-index:1;font-weight:600;color:var(--ink);
    font-size:13px;background:var(--card);min-width:140px;}
.tr-table tbody tr:nth-child(even) .tr-metric-col{background:var(--card-tint);}
.tr-table thead th.tr-metric-col{background:var(--primary);z-index:2;}

/* Engagement-rate rows: tinted + accented to stand apart from raw counts */
.tr-er-row td{background:var(--accent-soft) !important;}
.tr-er-row .tr-metric-col{background:var(--accent-soft) !important;color:var(--primary);}
.tr-er-row .tr-num{color:var(--primary);font-weight:600;}

.tr-foot{margin-top:10px;font-size:12px;color:var(--ink-3);line-height:1.5;}
</style>

<script>
(function () {
    var baseExport = <?= json_encode($exportUrl) ?>;

    function visibleMetrics() {
        return Array.from(document.querySelectorAll('.metric-toggle'))
            .filter(function (cb) { return cb.checked; })
            .map(function (cb) { return cb.getAttribute('data-metric'); });
    }

    function refresh() {
        document.querySelectorAll('.metric-toggle').forEach(function (cb) {
            var row = document.querySelector('tr[data-metric-row="' + cb.getAttribute('data-metric') + '"]');
            if (row) row.style.display = cb.checked ? '' : 'none';
        });
        // Keep the export link in sync with the visible metrics.
        var shown = visibleMetrics();
        var link = document.getElementById('tr-export');
        var url = baseExport + '&metrics_shown=' + encodeURIComponent(shown.join(','));
        link.setAttribute('href', url);
    }

    document.querySelectorAll('.metric-toggle').forEach(function (cb) {
        cb.addEventListener('change', refresh);
    });
    refresh();
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
