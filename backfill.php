<?php
/**
 * Insights Backfill — chunked, JS-driven.
 *
 * Two modes in one file:
 *   GET /backfill.php                          → renders the UI
 *   GET /backfill.php?account=ID&days=180      → JSON endpoint, syncs ONE account
 *
 * The UI lists every tracked account and sequentially POSTs to itself for
 * each one. Each account is its own request (~10s for FB, ~1-2 min for IG)
 * so we never hit a host's max_execution_time and the browser never spins
 * indefinitely.
 *
 * Idempotent: every insert uses ON DUPLICATE KEY UPDATE, so re-running is safe.
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_login();

// ============ MODE 2: JSON endpoint for ONE account ============
if (isset($_GET['account']) && ctype_digit($_GET['account'])) {
    require_once __DIR__ . '/includes/sync_lib.php';

    set_time_limit(0);
    ignore_user_abort(true);
    header('Content-Type: application/json');

    $accId = (int)$_GET['account'];
    $days  = max(1, min(730, (int)($_GET['days'] ?? 180)));
    $scope = $_GET['scope'] ?? 'both';   // 'insights' | 'posts' | 'both'
    if (!in_array($scope, ['insights', 'posts', 'both'], true)) $scope = 'both';

    $stmt = db()->prepare("SELECT * FROM accounts WHERE id = :id AND is_active = 1 AND is_tracked = 1");
    $stmt->execute([':id' => $accId]);
    $acc = $stmt->fetch();

    if (!$acc) {
        echo json_encode(['ok' => false, 'error' => 'Account not found or not tracked']);
        exit;
    }

    $tStart   = microtime(true);
    $jobStart = date('Y-m-d H:i:s');

    // CRITICAL: sync_lib calls log_line() which uses `echo`. Without buffering,
    // those lines stream into the HTTP body and corrupt our JSON response.
    // Capture and discard everything sync_lib emits to stdout.
    ob_start();
    try {
        // INSIGHTS — daily reach/views/interactions/follows for the requested window
        if ($scope === 'insights' || $scope === 'both') {
            sync_account_insights_for_account($acc, $days);
        }
        // POSTS — depth=8 paginates through up to 200 posts (25/page × 8 pages).
        // Was depth=20 (500 posts) but that takes ~3 min on IG which exceeds
        // most shared-host timeouts. 200 posts covers ~60 days of normal posting
        // volume — enough to fully backfill March + April from late April.
        // Re-run later with a wider window if you need to go further back.
        if ($scope === 'posts' || $scope === 'both') {
            sync_posts_for_account($acc, 8);
        }
        $syncLog = ob_get_clean();   // grab the captured log so we can include a tail in the response if helpful
        $elapsed = round(microtime(true) - $tStart, 1);

        // Coverage snapshot for the requested window
        $cs = db()->prepare("
            SELECT
                COUNT(*)                       AS days_with_data,
                COALESCE(SUM(reach), 0)        AS sum_reach,
                COALESCE(SUM(views), 0)        AS sum_views,
                COALESCE(SUM(interactions), 0) AS sum_interactions,
                COALESCE(SUM(follows), 0)      AS sum_follows,
                MIN(date)                      AS first_date,
                MAX(date)                      AS last_date
            FROM account_insights_daily
            WHERE account_id = :id
              AND date >= DATE_SUB(CURDATE(), INTERVAL :d DAY)
        ");
        $cs->execute([':id' => $accId, ':d' => $days]);
        $cov = $cs->fetch();

        // Posts coverage snapshot for the same window
        $ps = db()->prepare("
            SELECT COUNT(*) AS total_posts,
                   SUM(CASE WHEN post_type IS NULL OR post_type <> 'shared_story' THEN 1 ELSE 0 END) AS original_posts,
                   MIN(published_at) AS first_post,
                   MAX(published_at) AS last_post
            FROM posts
            WHERE account_id = :id
              AND published_at >= DATE_SUB(CURDATE(), INTERVAL :d DAY)
        ");
        $ps->execute([':id' => $accId, ':d' => $days]);
        $pcov = $ps->fetch();

        // Log the success
        db()->prepare("
            INSERT INTO sync_log (job_type, account_id, status, message, items_synced, started_at, finished_at)
            VALUES ('backfill_one', :aid, 'success', :m, :i, :st, :ft)
        ")->execute([
            ':aid' => $accId,
            ':m'   => "Backfill ${days}d · scope=$scope · {$acc['platform']} · {$acc['name']}",
            ':i'   => (int)$cov['days_with_data'],
            ':st'  => $jobStart,
            ':ft'  => date('Y-m-d H:i:s'),
        ]);

        echo json_encode([
            'ok'              => true,
            'elapsed'         => $elapsed,
            'days_with_data'  => (int)$cov['days_with_data'],
            'sum_reach'       => (int)$cov['sum_reach'],
            'sum_views'       => (int)$cov['sum_views'],
            'sum_interactions'=> (int)$cov['sum_interactions'],
            'sum_follows'     => (int)$cov['sum_follows'],
            'first_date'      => $cov['first_date'],
            'last_date'       => $cov['last_date'],
            'total_posts'     => (int)$pcov['total_posts'],
            'original_posts'  => (int)$pcov['original_posts'],
            'first_post'      => $pcov['first_post'],
            'last_post'       => $pcov['last_post'],
        ]);
    } catch (Throwable $e) {
        // Drop any captured log output; it shouldn't reach the client
        if (ob_get_level() > 0) ob_end_clean();
        $elapsed = round(microtime(true) - $tStart, 1);
        db()->prepare("
            INSERT INTO sync_log (job_type, account_id, status, message, items_synced, started_at, finished_at)
            VALUES ('backfill_one', :aid, 'error', :m, 0, :st, :ft)
        ")->execute([
            ':aid' => $accId,
            ':m'   => 'Backfill failed: ' . $e->getMessage(),
            ':st'  => $jobStart,
            ':ft'  => date('Y-m-d H:i:s'),
        ]);
        echo json_encode([
            'ok'      => false,
            'elapsed' => $elapsed,
            'error'   => $e->getMessage(),
        ]);
    }
    exit;
}

// ============ MODE 1: HTML page ============
$active = 'reports';
$pageTitle = 'Backfill Insights';

$days = max(1, min(730, (int)($_GET['days'] ?? 180)));

$accounts = db()->query("
    SELECT id, platform, name, username, last_synced_insights
    FROM accounts
    WHERE is_active = 1 AND is_tracked = 1
    ORDER BY platform, name
")->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-head">
    <h1>Backfill <em>Insights</em></h1>
    <div class="sub">
        Pulls the past <?= (int)$days ?> days of insights for every tracked account, one at a time.
        Stay on this page while it runs. Each row updates when its account finishes.
        FB takes ~10s. IG takes ~1–2 min per account (Meta caps us to ~70 req/min).
    </div>
</div>

<?php
$scope = $_GET['scope'] ?? 'both';
if (!in_array($scope, ['insights', 'posts', 'both'], true)) $scope = 'both';
?>
<form method="get" action="backfill.php" style="display:flex;gap:10px;align-items:center;margin-bottom:16px;flex-wrap:wrap;">
    <label class="report-month-label">Backfill window</label>
    <select name="days" class="report-month-select" onchange="this.form.submit()">
        <option value="30"  <?= $days==30  ? 'selected':'' ?>>30 days</option>
        <option value="90"  <?= $days==90  ? 'selected':'' ?>>90 days (3 months)</option>
        <option value="180" <?= $days==180 ? 'selected':'' ?>>180 days (6 months)</option>
        <option value="365" <?= $days==365 ? 'selected':'' ?>>365 days (1 year)</option>
        <option value="730" <?= $days==730 ? 'selected':'' ?>>730 days (2 years, max)</option>
    </select>
    <label class="report-month-label">Scope</label>
    <select name="scope" class="report-month-select" onchange="this.form.submit()">
        <option value="both"     <?= $scope==='both'     ? 'selected':'' ?>>Both (insights + posts)</option>
        <option value="insights" <?= $scope==='insights' ? 'selected':'' ?>>Insights only</option>
        <option value="posts"    <?= $scope==='posts'    ? 'selected':'' ?>>Posts only</option>
    </select>
    <button type="button" id="startBtn" class="btn primary">Start backfill</button>
    <button type="button" id="stopBtn" class="btn ghost" disabled>Stop after current</button>
    <span id="globalStatus" style="margin-left:auto;font-size:13px;color:var(--ink-3);"></span>
</form>

<?php if (empty($accounts)): ?>
    <div class="empty"><h3>No tracked accounts</h3></div>
<?php else: ?>
<div class="table-box">
    <table class="posts" id="bfTable">
        <thead>
            <tr>
                <th style="width:32px;">#</th>
                <th>Account</th>
                <th>Platform</th>
                <th>Status</th>
                <th class="t-num">Days w/ data</th>
                <th class="t-num">Σ Reach</th>
                <th class="t-num">Σ Views</th>
                <th class="t-num">Σ Interactions</th>
                <th class="t-num">Σ Follows</th>
                <th class="t-num">Posts<br><small style="font-weight:400;color:var(--ink-3);">(orig / total)</small></th>
                <th>Range</th>
                <th class="t-num">Time</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($accounts as $i => $acc): ?>
                <tr data-account-id="<?= (int)$acc['id'] ?>">
                    <td><?= $i + 1 ?></td>
                    <td>
                        <strong><?= h($acc['name']) ?></strong>
                        <?php if ($acc['username']): ?>
                            <div style="color:var(--ink-3);font-size:11px;">@<?= h($acc['username']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><span class="t-platform <?= h($acc['platform']) ?>"><?= h($acc['platform']) ?></span></td>
                    <td class="bf-status">Pending</td>
                    <td class="t-num bf-days">—</td>
                    <td class="t-num bf-reach">—</td>
                    <td class="t-num bf-views">—</td>
                    <td class="t-num bf-int">—</td>
                    <td class="t-num bf-follows">—</td>
                    <td class="t-num bf-posts">—</td>
                    <td class="bf-range" style="font-size:11px;color:var(--ink-3);">—</td>
                    <td class="t-num bf-time">—</td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
(function() {
    var DAYS  = <?= (int)$days ?>;
    var SCOPE = <?= json_encode($scope) ?>;
    var rows = Array.from(document.querySelectorAll('#bfTable tbody tr'));
    var startBtn = document.getElementById('startBtn');
    var stopBtn  = document.getElementById('stopBtn');
    var status   = document.getElementById('globalStatus');
    var stopRequested = false;
    var running = false;

    function fmt(n) { return Number(n || 0).toLocaleString(); }

    function setStatus(row, text, cls) {
        var cell = row.querySelector('.bf-status');
        cell.textContent = text;
        cell.style.color = cls === 'ok'      ? 'var(--good)'
                         : cls === 'fail'    ? 'var(--bad)'
                         : cls === 'running' ? 'var(--primary)'
                         : '';
        cell.style.fontWeight = cls ? '600' : '';
    }

    // Run a single backfill request for one account/scope. Returns the parsed
    // JSON (or null on hard failure). Updates the row's stat cells from the
    // response. Status text is set by the caller (which may make multiple
    // calls when scope=both and needs to coordinate the final ✓/✗).
    async function callBackfill(row, id, scope) {
        var t0 = Date.now();
        try {
            var res = await fetch('backfill.php?account=' + id + '&days=' + DAYS + '&scope=' + scope, {
                credentials: 'same-origin'
            });
            var elapsed = ((Date.now() - t0) / 1000).toFixed(1);

            if (!res.ok) {
                setStatus(row, '✗ HTTP ' + res.status + ' (' + scope + ')', 'fail');
                return null;
            }
            var raw = await res.text();
            var json;
            try {
                json = JSON.parse(raw);
            } catch (parseErr) {
                var preview = raw.replace(/\s+/g, ' ').slice(0, 200);
                setStatus(row, '✗ Bad JSON (' + scope + '): ' + preview, 'fail');
                console.error('[backfill] invalid JSON for account ' + id + ' scope=' + scope + ':', raw);
                return null;
            }
            if (!json.ok) {
                setStatus(row, '✗ ' + scope + ': ' + (json.error || 'failed'), 'fail');
                return null;
            }
            // Apply whichever cells this scope updates (response always returns all)
            row.querySelector('.bf-days').textContent = json.days_with_data + ' / ' + DAYS;
            row.querySelector('.bf-reach').textContent = fmt(json.sum_reach);
            row.querySelector('.bf-views').textContent = fmt(json.sum_views);
            row.querySelector('.bf-int').textContent   = fmt(json.sum_interactions);
            row.querySelector('.bf-follows').textContent = fmt(json.sum_follows);
            row.querySelector('.bf-posts').textContent = fmt(json.original_posts) + ' / ' + fmt(json.total_posts);
            if (json.first_date && json.last_date) {
                row.querySelector('.bf-range').textContent = json.first_date + ' → ' + json.last_date;
            }
            return json;
        } catch (e) {
            setStatus(row, '✗ ' + scope + ': ' + (e.name === 'TypeError' ? 'Connection dropped (server timeout?)' : e.message), 'fail');
            console.error('[backfill] fetch error for account ' + id + ' scope=' + scope + ':', e);
            return null;
        }
    }

    async function backfillOne(row) {
        var id = row.getAttribute('data-account-id');
        var t0 = Date.now();

        // For scope=both, split into two sequential requests (insights, then posts).
        // Combined into one request, IG accounts blow past shared-host timeouts.
        // Two smaller requests = each fits the host's per-request limit.
        if (SCOPE === 'both') {
            setStatus(row, 'Running insights…', 'running');
            var r1 = await callBackfill(row, id, 'insights');
            if (r1 === null) {
                row.querySelector('.bf-time').textContent = ((Date.now() - t0) / 1000).toFixed(1) + 's';
                return;
            }
            setStatus(row, 'Running posts…', 'running');
            var r2 = await callBackfill(row, id, 'posts');
            row.querySelector('.bf-time').textContent = ((Date.now() - t0) / 1000).toFixed(1) + 's';
            if (r2 !== null) {
                setStatus(row, '✓ Done', 'ok');
            }
        } else {
            setStatus(row, 'Running…', 'running');
            var r = await callBackfill(row, id, SCOPE);
            row.querySelector('.bf-time').textContent = ((Date.now() - t0) / 1000).toFixed(1) + 's';
            if (r !== null) {
                setStatus(row, '✓ Done', 'ok');
            }
        }
    }

    async function runAll() {
        running = true;
        stopRequested = false;
        startBtn.disabled = true;
        stopBtn.disabled = false;
        var ok = 0, fail = 0;

        for (var i = 0; i < rows.length; i++) {
            if (stopRequested) {
                status.textContent = 'Stopped at ' + (i) + '/' + rows.length;
                break;
            }
            status.textContent = 'Backfilling ' + (i + 1) + ' / ' + rows.length + '…';
            var before = rows[i].querySelector('.bf-status').textContent;
            await backfillOne(rows[i]);
            var after = rows[i].querySelector('.bf-status').textContent;
            if (after.indexOf('✓') === 0) ok++; else fail++;
        }

        if (!stopRequested) {
            status.textContent = 'Done. OK=' + ok + ' · FAIL=' + fail;
        }
        startBtn.disabled = false;
        stopBtn.disabled = true;
        running = false;
    }

    startBtn.addEventListener('click', function() {
        if (running) return;
        // Reset row state
        rows.forEach(function(r) {
            setStatus(r, 'Pending');
            ['days','reach','views','int','follows','posts','time','range'].forEach(function(k) {
                var el = r.querySelector('.bf-' + k);
                if (el) el.textContent = '—';
            });
        });
        runAll();
    });

    stopBtn.addEventListener('click', function() {
        stopRequested = true;
        stopBtn.disabled = true;
        status.textContent = 'Stopping after current account…';
    });

    // Warn before unload while running
    window.addEventListener('beforeunload', function(e) {
        if (running) {
            e.preventDefault();
            e.returnValue = '';
        }
    });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
