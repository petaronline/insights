<?php
require_once __DIR__ . '/auth.php';
require_login();

$active = $active ?? 'dashboard';

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings_lib.php';
require_once __DIR__ . '/selector.php';
require_once __DIR__ . '/daterange.php';
selector_init();
daterange_init();

$pickerAccounts = selector_account_list();
$fbAccounts = array_values(array_filter($pickerAccounts, fn($a) => $a['platform'] === 'facebook'));
$igAccounts = array_values(array_filter($pickerAccounts, fn($a) => $a['platform'] === 'instagram'));
$thAccounts = array_values(array_filter($pickerAccounts, fn($a) => $a['platform'] === 'threads'));

$selMode = selector_mode();
$selIds  = selector_ids();
$selLabel = selector_label();

[, , $drLabel, $drPreset, $drFromDate, $drToDate] = daterange_current();

$lastSync = db()->query("SELECT finished_at FROM sync_log ORDER BY id DESC LIMIT 1")->fetch();

// Count untracked accounts (so we can nudge user to "Connect more")
$untrackedCount = (int)db()->query("SELECT COUNT(*) FROM accounts WHERE is_active=1 AND is_tracked=0")->fetchColumn();

// Helper to render an SVG icon — no external deps
function icon($name, $size = 18) {
    $icons = [
        'home'      => '<path d="M3 12L12 4l9 8M5 10v10h4v-6h6v6h4V10"/>',
        'grid'      => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'feed'      => '<path d="M4 6h16M4 12h16M4 18h10"/>',
        'users'     => '<circle cx="9" cy="8" r="3.5"/><path d="M3 21c0-3.3 2.7-6 6-6s6 2.7 6 6"/><circle cx="17" cy="9" r="2.5"/><path d="M15 14c2.5 0 5 1.5 5 4"/>',
        'pulse'     => '<path d="M3 12h4l3-7 4 14 3-7h4"/>',
        'plug'      => '<path d="M9 4v6M15 4v6M6 10h12v3a6 6 0 0 1-12 0v-3zM12 19v3"/>',
        'gear'      => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3h0a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5h0a1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8v0a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
        'calendar'  => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 9h18M8 3v4M16 3v4"/>',
        'sync'      => '<path d="M3 12a9 9 0 0 1 15-6.7L21 8M21 3v5h-5M21 12a9 9 0 0 1-15 6.7L3 16M3 21v-5h5"/>',
        'caret'     => '<path d="M6 9l6 6 6-6"/>',
        'check'     => '<path d="M5 12l5 5L20 7"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'search'    => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-5-5"/>',
        'report'    => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h6"/>',
    ];
    $path = $icons[$name] ?? '';
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($pageTitle ?? 'Dashboard') ?> · <?= h(app_setting('dashboard_title', 'Social Observatory')) ?></title>
<link rel="stylesheet" href="assets/css/app.css?v=<?= @filemtime(__DIR__ . '/../assets/css/app.css') ?: time() ?>">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
</head>
<body>
<div class="shell">
    <aside class="sidebar">
        <div class="brand">
            <?php
                $logoPath = app_setting('logo_path', '');
                $dashTitle = app_setting('dashboard_title', 'Social Observatory');
                $orgName  = app_setting('org_name', '');
                $brandSubtitle = $orgName !== '' ? $orgName : 'Organic insights';
                $hasLogo = $logoPath && file_exists(__DIR__ . '/../' . $logoPath);
            ?>
            <div class="brand-mark">
                <?php if ($hasLogo): ?>
                    <img src="<?= h($logoPath) ?>?v=<?= filemtime(__DIR__ . '/../' . $logoPath) ?>" alt="">
                <?php else: ?>
                    <?= h(strtoupper(substr($dashTitle, 0, 2))) ?>
                <?php endif; ?>
            </div>
            <div class="brand-text"><?= h($dashTitle) ?><small><?= h($brandSubtitle) ?></small></div>
        </div>

        <nav class="nav">
            <div class="nav-label">Overview</div>
            <a href="index.php" class="<?= $active==='dashboard' ? 'active' : '' ?>"><span class="icon"><?= icon('home') ?></span> Dashboard</a>
            <a href="posts.php" class="<?= $active==='posts' ? 'active' : '' ?>"><span class="icon"><?= icon('feed') ?></span> Posts &amp; Reels</a>
            <a href="demographics.php" class="<?= $active==='demographics' ? 'active' : '' ?>"><span class="icon"><?= icon('users') ?></span> Audience</a>
            <a href="reports.php" class="<?= $active==='reports' ? 'active' : '' ?>"><span class="icon"><?= icon('report') ?></span> Reports</a>

            <div class="nav-label">Manage</div>
            <a href="accounts.php" class="<?= $active==='accounts' ? 'active' : '' ?>"><span class="icon"><?= icon('grid') ?></span> Accounts<?php if ($untrackedCount > 0): ?><span style="margin-left:auto;background:var(--accent);color:var(--ink);padding:1px 8px;border-radius:999px;font-size:11px;font-weight:700;"><?= $untrackedCount ?></span><?php endif; ?></a>

            <div class="nav-label">System</div>
            <a href="sync_log.php" class="<?= $active==='sync_log' ? 'active' : '' ?>"><span class="icon"><?= icon('pulse') ?></span> Sync Log</a>
            <a href="settings.php" class="<?= $active==='settings' ? 'active' : '' ?>"><span class="icon"><?= icon('gear') ?></span> Settings</a>
            <a href="logout.php"><span class="icon"><?= icon('logout') ?></span> Log out</a>
        </nav>

        <div class="sidebar-footer">
            Last sync<br>
            <strong><?= $lastSync ? h(date('M j · H:i', strtotime($lastSync['finished_at']))) : 'never' ?></strong>
        </div>
    </aside>

    <main class="main">

<?php /* topbar fragment — included by header.php */ ?>
        <!-- ======== TOPBAR (details-based, no JS dropdown) ======== -->
        <form class="topbar" method="get" action="<?= h(basename($_SERVER['PHP_SELF'])) ?>">

            <!-- Account picker -->
            <details class="topbar-dd" id="accountPicker">
                <summary class="pill is-mode-<?= h($selMode) ?>">
                    <span class="dot"></span>
                    <span class="pill-label"><?= h($selLabel) ?></span>
                    <span class="caret"><?= icon('caret', 12) ?></span>
                </summary>
                <div class="dd-panel">
                    <div class="picker-search">
                        <input type="text" id="apSearch" placeholder="Search accounts…" autocomplete="off">
                    </div>
                    <div class="picker-modes" id="apModes">
                        <button type="button" class="mode-btn <?= $selMode==='all' ? 'is-active' : '' ?>" data-mode="all">All</button>
                        <button type="button" class="mode-btn <?= $selMode==='single' ? 'is-active' : '' ?>" data-mode="single">Single</button>
                        <button type="button" class="mode-btn <?= $selMode==='multi' ? 'is-active' : '' ?>" data-mode="multi">Multi</button>
                    </div>
                    <input type="hidden" name="sel" id="apMode" value="<?= h($selMode) ?>">

                    <div class="picker-list" id="apList">
                        <?php if (empty($pickerAccounts)): ?>
                            <div class="picker-help">
                                No tracked accounts yet.<br>
                                <a href="settings.php#pages" style="color:var(--primary);font-weight:600;">Connect Pages →</a>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($fbAccounts)): ?>
                            <div class="picker-group-label">Facebook <span><?= count($fbAccounts) ?></span></div>
                            <?php foreach ($fbAccounts as $a): ?>
                                <label class="picker-item" data-name="<?= h(strtolower($a['name'] . ' ' . ($a['username'] ?? ''))) ?>">
                                    <input type="checkbox" class="ap-check" name="ap_ids[]" value="<?= (int)$a['id'] ?>" <?= in_array($a['id'], $selIds) ? 'checked' : '' ?>>
                                    <?php if ($a['profile_picture']): ?>
                                        <img src="<?= h($a['profile_picture']) ?>" alt="" loading="lazy">
                                    <?php else: ?>
                                        <span class="pic-empty"></span>
                                    <?php endif; ?>
                                    <span class="picker-item-info">
                                        <span class="picker-item-name"><?= h($a['name']) ?></span>
                                        <span class="picker-item-meta"><?= format_number($a['followers_count']) ?> followers</span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <?php if (!empty($igAccounts)): ?>
                            <div class="picker-group-label">Instagram <span><?= count($igAccounts) ?></span></div>
                            <?php foreach ($igAccounts as $a): ?>
                                <label class="picker-item" data-name="<?= h(strtolower($a['name'] . ' ' . ($a['username'] ?? ''))) ?>">
                                    <input type="checkbox" class="ap-check" name="ap_ids[]" value="<?= (int)$a['id'] ?>" <?= in_array($a['id'], $selIds) ? 'checked' : '' ?>>
                                    <?php if ($a['profile_picture']): ?>
                                        <img src="<?= h($a['profile_picture']) ?>" alt="" loading="lazy">
                                    <?php else: ?>
                                        <span class="pic-empty"></span>
                                    <?php endif; ?>
                                    <span class="picker-item-info">
                                        <span class="picker-item-name"><?= h($a['name']) ?></span>
                                        <span class="picker-item-meta">@<?= h($a['username']) ?> · <?= format_number($a['followers_count']) ?></span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <?php if (!empty($thAccounts)): ?>
                            <div class="picker-group-label">Threads <span><?= count($thAccounts) ?></span></div>
                            <?php foreach ($thAccounts as $a): ?>
                                <label class="picker-item" data-name="<?= h(strtolower($a['name'] . ' ' . ($a['username'] ?? ''))) ?>">
                                    <input type="checkbox" class="ap-check" name="ap_ids[]" value="<?= (int)$a['id'] ?>" <?= in_array($a['id'], $selIds) ? 'checked' : '' ?>>
                                    <?php if ($a['profile_picture']): ?>
                                        <img src="<?= h($a['profile_picture']) ?>" alt="" loading="lazy">
                                    <?php else: ?>
                                        <span class="pic-empty"></span>
                                    <?php endif; ?>
                                    <span class="picker-item-info">
                                        <span class="picker-item-name"><?= h($a['name']) ?></span>
                                        <span class="picker-item-meta">@<?= h($a['username']) ?> · <?= format_number($a['followers_count']) ?></span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <div class="picker-empty" id="apEmpty" style="display:none;">No matches.</div>
                    </div>
                    <div class="picker-footer">
                        <span class="picker-count" id="apCount"><?= h($selLabel) ?></span>
                        <button type="submit" class="btn primary sm" name="ap_apply" value="1">Apply</button>
                    </div>
                </div>
            </details>

            <!-- Date picker -->
            <details class="topbar-dd" id="datePicker">
                <summary class="pill">
                    <?= icon('calendar', 14) ?>
                    <span class="pill-label"><?= h($drLabel) ?></span>
                    <span class="caret"><?= icon('caret', 12) ?></span>
                </summary>
                <div class="dd-panel" style="width:360px;">
                    <div class="date-presets">
                        <?php
                        $presets = [
                            'today'     => 'Today',
                            'yesterday' => 'Yesterday',
                            '7d'        => 'Last 7 days',
                            'mtd'       => 'Month to date',
                            '30d'       => 'Last 30 days',
                            '90d'       => 'Last 90 days',
                            'custom'    => 'Custom',
                        ];
                        foreach ($presets as $k => $label): ?>
                            <button type="submit" name="dr" value="<?= h($k) ?>"
                                    class="date-preset-btn <?= $drPreset===$k ? 'is-active' : '' ?>"
                                    <?= $k === 'custom' ? 'formnovalidate onclick="event.preventDefault();document.getElementById(\'dpCustom\').style.display=\'\';this.classList.add(\'is-active\');"' : '' ?>>
                                <?= h($label) ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <div class="date-custom" id="dpCustom" <?= $drPreset !== 'custom' ? 'style="display:none;"' : '' ?>>
                        <div>
                            <label>From</label>
                            <input type="text" name="from" id="dpFrom" value="<?= h($drFromDate) ?>" placeholder="YYYY-MM-DD" autocomplete="off" readonly>
                        </div>
                        <div>
                            <label>To</label>
                            <input type="text" name="to" id="dpTo" value="<?= h($drToDate) ?>" placeholder="YYYY-MM-DD" autocomplete="off" readonly>
                        </div>
                    </div>
                    <div class="picker-footer">
                        <span class="picker-count">Range applies everywhere</span>
                        <button type="submit" name="dr" value="custom" class="btn primary sm">Apply</button>
                    </div>
                </div>
            </details>

            <div class="topbar-right">
                <button type="button" class="btn ghost sm" id="syncBtn" title="Sync now">
                    <span class="sync-icon"><?= icon('sync', 14) ?></span>
                    <span class="sync-label">Sync</span>
                </button>
                <a class="btn ghost sm" href="api/sync_now.php?type=full&return=<?= h(basename($_SERVER['PHP_SELF'])) ?>" title="Full resync (slow)" style="opacity:0.6;">
                    Full
                </a>
            </div>
        </form>

<script>
// Flatpickr — replace native date inputs with custom calendar
(function() {
    if (typeof flatpickr === 'undefined') return;
    var common = {
        dateFormat: 'Y-m-d',
        maxDate: 'today',
        disableMobile: true,
        monthSelectorType: 'static',
        position: 'below',
    };
    var fromEl = document.getElementById('dpFrom');
    var toEl   = document.getElementById('dpTo');
    if (fromEl) flatpickr(fromEl, Object.assign({}, common, {
        onChange: function(selected) {
            if (toEl && toEl._flatpickr && selected[0]) {
                toEl._flatpickr.set('minDate', selected[0]);
            }
        }
    }));
    if (toEl) flatpickr(toEl, common);
})();

// Sync button — fires background tick, reloads after
(function() {
    var btn = document.getElementById('syncBtn');
    if (!btn) return;
    btn.addEventListener('click', function() {
        var label = btn.querySelector('.sync-label');
        var icon = btn.querySelector('.sync-icon');
        if (label) label.textContent = 'Syncing…';
        btn.disabled = true;
        if (icon) icon.style.animation = 'spin 1s linear infinite';

        fetch('api/sync_tick.php', { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function() {
                // Wait a moment for the background work to land, then reload
                setTimeout(function() { location.reload(); }, 8000);
            })
            .catch(function() {
                if (label) label.textContent = 'Sync failed';
                btn.disabled = false;
            });
    });
})();
</script>
<style>
@keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
.sync-icon { display: inline-block; }
</style>

<script>
// MINIMAL JS — just for picker mode buttons + search filter + close-on-outside
(function() {
    // Close any open <details> when clicking outside
    document.addEventListener('click', (e) => {
        // Ignore clicks inside Flatpickr calendars (rendered outside the details)
        if (e.target.closest('.flatpickr-calendar')) return;
        document.querySelectorAll('details.topbar-dd[open]').forEach(d => {
            if (!d.contains(e.target)) d.removeAttribute('open');
        });
    });

    // ============ Account picker mode buttons ============
    const apMode  = document.getElementById('apMode');
    const apModes = document.querySelectorAll('#apModes .mode-btn');
    const apChecks = document.querySelectorAll('#apList .ap-check');

    apModes.forEach(btn => {
        btn.addEventListener('click', () => {
            const m = btn.dataset.mode;
            apModes.forEach(b => b.classList.toggle('is-active', b === btn));
            apMode.value = m;
            if (m === 'all') {
                apChecks.forEach(c => c.checked = false);
            } else if (m === 'single') {
                const checked = Array.from(apChecks).filter(c => c.checked);
                if (checked.length > 1) checked.slice(1).forEach(c => c.checked = false);
            }
        });
    });

    apChecks.forEach(c => {
        c.addEventListener('change', () => {
            const m = apMode.value;
            if (m === 'single' && c.checked) {
                apChecks.forEach(o => { if (o !== c) o.checked = false; });
            }
        });
    });

    // ============ Search filter ============
    const apSearch = document.getElementById('apSearch');
    const apItems  = document.querySelectorAll('#apList .picker-item');
    const apEmpty  = document.getElementById('apEmpty');

    if (apSearch) {
        apSearch.addEventListener('input', () => {
            const q = apSearch.value.trim().toLowerCase();
            let any = false;
            apItems.forEach(it => {
                const m = !q || it.dataset.name.includes(q);
                it.style.display = m ? '' : 'none';
                if (m) any = true;
            });
            document.querySelectorAll('#apList .picker-group-label').forEach(label => {
                let next = label.nextElementSibling;
                let has = false;
                while (next && !next.classList.contains('picker-group-label')) {
                    if (next.classList.contains('picker-item') && next.style.display !== 'none') { has = true; break; }
                    next = next.nextElementSibling;
                }
                label.style.display = has ? '' : 'none';
            });
            if (apEmpty) apEmpty.style.display = any ? 'none' : 'block';
        });
    }
})();
</script>
