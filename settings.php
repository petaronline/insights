<?php
ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/settings_lib.php';
require_once __DIR__ . '/includes/auth.php';
require_login();
db()->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$active = 'settings';
$pageTitle = 'Settings';

$settingsTableExists = false;
try { db()->query("SELECT 1 FROM app_settings LIMIT 1"); $settingsTableExists = true; } catch (Throwable $e) {}

$flash = null;

// ===== Save API credentials =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_credentials'])) {
    $newToken = trim($_POST['meta_system_user_token'] ?? '');
    $newBizId = trim($_POST['meta_business_id'] ?? '');

    if ($newToken !== '') {
        $test = test_meta_token($newToken);
        if (!$test['ok']) {
            $flash = ['type' => 'bad', 'msg' => 'Token invalid: ' . $test['error']];
        } else {
            app_setting_save('META_SYSTEM_USER_TOKEN', $newToken);
            $msg = 'Token saved (verified as ' . htmlspecialchars($test['name']) . ')';
            if ($newBizId !== '') {
                app_setting_save('META_BUSINESS_ID', $newBizId);
                $msg .= '; Business ID saved';
            }
            $flash = ['type' => 'good', 'msg' => $msg];
        }
    } elseif ($newBizId !== '') {
        app_setting_save('META_BUSINESS_ID', $newBizId);
        $flash = ['type' => 'good', 'msg' => 'Business ID saved'];
    } else {
        $flash = ['type' => 'bad', 'msg' => 'Nothing to save'];
    }
}

// ===== Test current token =====
$tokenTestResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['test_token'])) {
    $tokenTestResult = test_meta_token(meta_token_effective());
}

// ===== Connected Pages: toggle tracking =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_track'], $_POST['account_id'])) {
    $aid = (int)$_POST['account_id'];
    $val = isset($_POST['track']) && $_POST['track'] === '1' ? 1 : 0;
    $stmt = db()->prepare("UPDATE accounts SET is_tracked = :v WHERE id = :id");
    $stmt->execute([':v' => $val, ':id' => $aid]);
    header('Location: settings.php?updated=1#pages');
    exit;
}

// ===== Connected Pages: discover from Business Manager =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['discover_pages'])) {
    require_once __DIR__ . '/includes/sync_lib.php';
    try {
        $found = discover_business_pages();
        $flash = ['type' => 'good', 'msg' => "Discovered $found Pages from Business Manager."];
    } catch (Exception $e) {
        $flash = ['type' => 'bad', 'msg' => 'Discovery failed: ' . $e->getMessage()];
    }
}

// ===== Connected Pages: bulk track/untrack =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_track'])) {
    $action = $_POST['bulk_track'];
    if ($action === 'all') {
        db()->exec("UPDATE accounts SET is_tracked = 1 WHERE is_active = 1");
        $flash = ['type' => 'good', 'msg' => 'All accounts now tracked.'];
    } elseif ($action === 'none') {
        db()->exec("UPDATE accounts SET is_tracked = 0 WHERE is_active = 1");
        $flash = ['type' => 'good', 'msg' => 'All accounts un-tracked.'];
    }
}

// ===== Save branding =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_branding'])) {
    $orgName        = trim($_POST['org_name'] ?? '');
    $dashboardTitle = trim($_POST['dashboard_title'] ?? '');
    $userName       = trim($_POST['user_name'] ?? '');

    if ($orgName !== '')        app_setting_save('org_name', $orgName);
    else                        app_setting_delete('org_name');

    if ($dashboardTitle !== '') app_setting_save('dashboard_title', $dashboardTitle);
    else                        app_setting_delete('dashboard_title');

    if ($userName !== '')       app_setting_save('user_name', $userName);
    else                        app_setting_delete('user_name');

    $flash = ['type' => 'good', 'msg' => 'Branding saved'];

    // Logo upload
    if (!empty($_FILES['logo']['tmp_name']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $f = $_FILES['logo'];
        if ($f['size'] > 1024 * 1024) {
            $flash = ['type' => 'bad', 'msg' => 'Logo file too large (max 1 MB)'];
        } else {
            $info = @getimagesize($f['tmp_name']);
            $allowedMime = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/svg+xml' => 'svg', 'image/webp' => 'webp'];
            $mime = $info['mime'] ?? mime_content_type($f['tmp_name']);
            if (!isset($allowedMime[$mime])) {
                $flash = ['type' => 'bad', 'msg' => 'Logo must be PNG, JPG, WebP, or SVG'];
            } else {
                $uploadsDir = __DIR__ . '/uploads';
                if (!is_dir($uploadsDir)) @mkdir($uploadsDir, 0755, true);
                if (!is_writable($uploadsDir)) {
                    $flash = ['type' => 'bad', 'msg' => 'uploads/ is not writable. Run: chmod 755 uploads'];
                } else {
                    // Delete previous logo files (any extension)
                    foreach (['png','jpg','jpeg','svg','webp'] as $oldExt) {
                        $old = $uploadsDir . '/logo.' . $oldExt;
                        if (file_exists($old)) @unlink($old);
                    }
                    $ext = $allowedMime[$mime];
                    $dest = $uploadsDir . '/logo.' . $ext;
                    if (move_uploaded_file($f['tmp_name'], $dest)) {
                        app_setting_save('logo_path', 'uploads/logo.' . $ext);
                        $flash = ['type' => 'good', 'msg' => 'Branding saved with new logo'];
                    } else {
                        $flash = ['type' => 'bad', 'msg' => 'Could not save logo file'];
                    }
                }
            }
        }
    }
}

// ===== Remove logo =====
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_logo'])) {
    $cur = app_setting('logo_path');
    if ($cur && file_exists(__DIR__ . '/' . $cur)) @unlink(__DIR__ . '/' . $cur);
    app_setting_delete('logo_path');
    $flash = ['type' => 'good', 'msg' => 'Logo removed'];
}

require_once __DIR__ . '/includes/header.php';

$currentToken     = meta_token_effective();
$currentBizId     = meta_business_id_effective();
$tokenSet         = !empty($currentToken);
$tokenMasked      = $tokenSet ? str_repeat('•', 12) . substr($currentToken, -6) : '';
$orgName          = app_setting('org_name', '');
$dashboardTitle   = app_setting('dashboard_title', 'Social Observatory');
$userName         = app_setting('user_name', '');
$logoPath         = app_setting('logo_path', '');
?>

<div class="page-head">
    <h1>Settings</h1>
    <div class="sub">API credentials, branding, and other configuration. Goals are now on the <a href="accounts.php">Accounts</a> page.</div>
</div>

<?php if ($flash): ?>
    <div class="banner <?= $flash['type'] ?>" style="margin-bottom:20px;">
        <?= $flash['type'] === 'good' ? '✓' : '✗' ?> <?= h($flash['msg']) ?>
    </div>
<?php endif; ?>

<?php if (!$settingsTableExists): ?>
    <div class="box" style="padding:24px;background:#fff7ed;border:1px solid #fed7aa;margin-bottom:24px;">
        <h3 style="margin:0 0 12px;color:#9a3412;">Run schema migration v6</h3>
        <pre style="background:white;padding:14px;border-radius:6px;overflow-x:auto;font-size:12px;">CREATE TABLE IF NOT EXISTS app_settings (
    setting_key   VARCHAR(64) NOT NULL PRIMARY KEY,
    setting_value TEXT,
    updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;</pre>
    </div>
<?php endif; ?>

<!-- ============================================================ -->
<!-- BRANDING                                                     -->
<!-- ============================================================ -->
<div class="box" style="padding:24px;margin-bottom:24px;">
    <h2 style="margin:0 0 4px;font-size:18px;font-weight:700;letter-spacing:-0.01em;">Branding</h2>
    <p style="margin:0 0 20px;color:var(--ink-3);font-size:13px;">Customize the dashboard's name, logo, and how you're greeted.</p>

    <form method="post" enctype="multipart/form-data" style="display:grid;grid-template-columns:200px 1fr;gap:24px;align-items:start;">
        <!-- Logo -->
        <div>
            <label style="display:block;font-size:12px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:8px;">Logo</label>
            <div style="width:160px;height:160px;border:2px dashed var(--rule);border-radius:12px;display:flex;align-items:center;justify-content:center;background:#fafafa;overflow:hidden;">
                <?php if ($logoPath && file_exists(__DIR__ . '/' . $logoPath)): ?>
                    <img src="<?= h($logoPath) ?>?v=<?= filemtime(__DIR__ . '/' . $logoPath) ?>" alt="Logo" style="max-width:100%;max-height:100%;">
                <?php else: ?>
                    <span style="color:var(--ink-3);font-size:12px;">No logo</span>
                <?php endif; ?>
            </div>
            <input type="file" name="logo" accept="image/png,image/jpeg,image/svg+xml,image/webp" style="margin-top:8px;font-size:12px;">
            <div style="font-size:11px;color:var(--ink-3);margin-top:4px;">200×200 recommended. PNG, JPG, SVG, WebP. Max 1MB.</div>
        </div>

        <!-- Text fields -->
        <div style="display:flex;flex-direction:column;gap:14px;">
            <div>
                <label style="display:block;font-size:12px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:6px;">Organization name</label>
                <input type="text" name="org_name" value="<?= h($orgName) ?>" placeholder="e.g. Acme Media"
                       style="width:100%;padding:10px 12px;border:1px solid var(--rule);border-radius:6px;font-family:inherit;font-size:14px;">
            </div>
            <div>
                <label style="display:block;font-size:12px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:6px;">Dashboard title <span style="color:var(--ink-3);font-weight:400;text-transform:none;letter-spacing:0;">(shown in sidebar)</span></label>
                <input type="text" name="dashboard_title" value="<?= h($dashboardTitle) ?>" placeholder="Social Observatory"
                       style="width:100%;padding:10px 12px;border:1px solid var(--rule);border-radius:6px;font-family:inherit;font-size:14px;">
            </div>
            <div>
                <label style="display:block;font-size:12px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:6px;">Your name <span style="color:var(--ink-3);font-weight:400;text-transform:none;letter-spacing:0;">(used in greetings)</span></label>
                <input type="text" name="user_name" value="<?= h($userName) ?>" placeholder="Petar"
                       style="width:100%;padding:10px 12px;border:1px solid var(--rule);border-radius:6px;font-family:inherit;font-size:14px;">
            </div>

            <div style="display:flex;gap:8px;align-items:center;margin-top:8px;">
                <button type="submit" name="save_branding" value="1" class="btn primary">Save branding</button>
                <?php if ($logoPath): ?>
                    <button type="submit" name="remove_logo" value="1" class="btn ghost sm" onclick="return confirm('Remove logo?')">Remove logo</button>
                <?php endif; ?>
            </div>
        </div>
    </form>
</div>

<!-- ============================================================ -->
<!-- API CREDENTIALS                                              -->
<!-- ============================================================ -->
<div class="box" style="padding:24px;">
    <h2 style="margin:0 0 4px;font-size:18px;font-weight:700;letter-spacing:-0.01em;">API Credentials</h2>
    <p style="margin:0 0 20px;color:var(--ink-3);font-size:13px;">Meta Graph API token and Business Manager ID. Saved values override config.php.</p>

    <?php if ($tokenTestResult !== null): ?>
        <div class="banner <?= $tokenTestResult['ok'] ? 'good' : 'bad' ?>" style="margin-bottom:16px;">
            <?php if ($tokenTestResult['ok']): ?>
                ✓ Current token works — connected as <strong><?= h($tokenTestResult['name']) ?></strong>
            <?php else: ?>
                ✗ Current token failed: <?= h($tokenTestResult['error']) ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <form method="post" style="display:flex;flex-direction:column;gap:16px;max-width:680px;">
        <div>
            <label style="display:block;font-size:12px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:6px;">Meta System User Token</label>
            <input type="password" name="meta_system_user_token"
                   placeholder="<?= $tokenSet ? 'Currently: ' . h($tokenMasked) . '  (paste new to replace)' : 'Paste long-lived system user token...' ?>"
                   autocomplete="off"
                   style="width:100%;padding:10px 12px;border:1px solid var(--rule);border-radius:6px;font-family:'JetBrains Mono',ui-monospace,monospace;font-size:13px;">
        </div>
        <div>
            <label style="display:block;font-size:12px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:6px;">Meta Business ID</label>
            <input type="text" name="meta_business_id" value="<?= h($currentBizId) ?>" placeholder="e.g. 1259789180848779"
                   style="width:100%;padding:10px 12px;border:1px solid var(--rule);border-radius:6px;font-family:'JetBrains Mono',ui-monospace,monospace;font-size:13px;">
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
            <button type="submit" name="save_credentials" value="1" class="btn primary">Save &amp; verify</button>
            <button type="submit" name="test_token" value="1" class="btn ghost sm">Test current token</button>
        </div>
    </form>
</div>

<!-- ============================================================ -->
<!-- THREADS                                                      -->
<!-- ============================================================ -->
<?php
$threadsAccounts = db()->query("
    SELECT a.*,
           (SELECT COUNT(*) FROM posts p WHERE p.account_id = a.id) AS posts_count
    FROM accounts a
    WHERE a.is_active = 1 AND a.platform = 'threads'
    ORDER BY a.name
")->fetchAll();
?>
<div class="box" id="threads" style="padding:24px;margin-top:24px;">
    <h2 style="margin:0 0 4px;font-size:18px;font-weight:700;letter-spacing:-0.01em;">Threads</h2>
    <p style="margin:0 0 20px;color:var(--ink-3);font-size:13px;">
        Threads uses per-account tokens — paste a long-lived token from Meta Developer Dashboard
        → your app → <em>Use cases</em> → <em>Access the Threads API</em> → <em>User Token Generator</em>.
        Tokens last 60 days and auto-refresh via the <code>refresh_threads_tokens.php</code> cron.
    </p>

    <?php if (!empty($_GET['threads_ok'])): ?>
        <div class="banner good" style="margin-bottom:16px;">✓ <?= h($_GET['threads_ok']) ?></div>
    <?php endif; ?>
    <?php if (!empty($_GET['threads_err'])): ?>
        <div class="banner bad" style="margin-bottom:16px;">✗ <?= h($_GET['threads_err']) ?></div>
    <?php endif; ?>

    <form method="post" action="api/threads_connect.php" style="display:flex;flex-direction:column;gap:14px;max-width:680px;margin-bottom:20px;">
        <div>
            <label style="display:block;font-size:12px;font-weight:600;color:var(--ink-3);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:6px;">Long-lived Threads Token</label>
            <textarea name="threads_token" rows="3" placeholder="Paste long-lived Threads access token..."
                      autocomplete="off" required
                      style="width:100%;padding:10px 12px;border:1px solid var(--rule);border-radius:6px;font-family:'JetBrains Mono',ui-monospace,monospace;font-size:12px;resize:vertical;"></textarea>
        </div>
        <label style="display:flex;align-items:center;gap:8px;font-size:13px;color:var(--ink-2);cursor:pointer;">
            <input type="checkbox" name="track_immediately" value="1" checked>
            Start tracking immediately
        </label>
        <div>
            <button type="submit" class="btn primary">Connect Threads account</button>
        </div>
    </form>

    <?php if (empty($threadsAccounts)): ?>
        <div style="padding:24px;text-align:center;color:var(--ink-3);font-size:14px;border:1px dashed var(--rule);border-radius:8px;">
            No Threads accounts connected yet.
        </div>
    <?php else: ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px;">
            <?php foreach ($threadsAccounts as $a): ?>
                <?php
                    $expires = $a['token_expires_at'] ? strtotime($a['token_expires_at']) : null;
                    $daysLeft = $expires ? (int)floor(($expires - time()) / 86400) : null;
                    $tokenWarn = $daysLeft !== null && $daysLeft < 7;
                ?>
                <div style="border:1px solid var(--rule);border-radius:10px;padding:14px;<?= !$a['is_tracked'] ? 'opacity:0.7;' : '' ?>">
                    <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                        <?php if ($a['profile_picture']): ?>
                            <img src="<?= h($a['profile_picture']) ?>" alt="" style="width:40px;height:40px;border-radius:50%;object-fit:cover;flex-shrink:0;">
                        <?php else: ?>
                            <div style="width:40px;height:40px;border-radius:50%;background:var(--rule);flex-shrink:0;"></div>
                        <?php endif; ?>
                        <div style="flex:1;min-width:0;">
                            <div style="font-weight:600;font-size:14px;line-height:1.2;"><?= h($a['name']) ?></div>
                            <div style="font-size:11px;color:var(--ink-3);margin-top:2px;">
                                threads<?= $a['username'] ? ' · @' . h($a['username']) : '' ?>
                            </div>
                            <div style="font-size:11px;color:var(--ink-3);margin-top:2px;">
                                <?= format_number($a['followers_count']) ?> followers · <?= (int)$a['posts_count'] ?> posts
                            </div>
                            <?php if ($daysLeft !== null): ?>
                                <div style="font-size:11px;margin-top:2px;color:<?= $tokenWarn ? 'var(--bad)' : 'var(--ink-3)' ?>;">
                                    Token: <?= $daysLeft ?>d left
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <form method="post" style="display:flex;gap:8px;align-items:center;">
                        <input type="hidden" name="toggle_track" value="1">
                        <input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
                        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:12px;font-weight:500;color:var(--ink-2);flex:1;">
                            <input type="checkbox" name="track" value="1" <?= $a['is_tracked'] ? 'checked' : '' ?> onchange="this.form.submit()" style="margin:0;">
                            <?= $a['is_tracked'] ? 'Tracking' : 'Not tracked' ?>
                        </label>
                        <?php if ($a['is_tracked']): ?>
                            <a href="api/sync_now.php?type=account&id=<?= (int)$a['id'] ?>&return=settings.php" class="btn ghost sm" style="padding:4px 10px;font-size:11px;">Sync</a>
                        <?php endif; ?>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- ============================================================ -->
<!-- CONNECTED PAGES (merged from connect.php)                    -->
<!-- ============================================================ -->
<?php
$allAccounts = db()->query("
    SELECT a.*,
           (SELECT COUNT(*) FROM posts p WHERE p.account_id = a.id) AS posts_count
    FROM accounts a
    WHERE a.is_active = 1 AND a.platform IN ('facebook','instagram')
    ORDER BY a.platform, a.name
")->fetchAll();
$trackedCount   = count(array_filter($allAccounts, fn($a) => $a['is_tracked']));
$untrackedCount = count($allAccounts) - $trackedCount;
$tokenSet       = !empty(meta_token_effective());
?>

<div class="box" id="pages" style="padding:24px;margin-top:24px;">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:12px;margin-bottom:8px;">
        <div>
            <h2 style="margin:0 0 4px;font-size:18px;font-weight:700;letter-spacing:-0.01em;">Connected Pages</h2>
            <p style="margin:0;color:var(--ink-3);font-size:13px;">
                <strong><?= count($allAccounts) ?></strong> discovered ·
                <strong><?= $trackedCount ?></strong> tracked ·
                <?= $untrackedCount ?> not tracked
            </p>
        </div>
        <form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <?php if ($tokenSet): ?>
                <button type="submit" name="discover_pages" value="1" class="btn primary">Discover from Meta</button>
            <?php endif; ?>
            <?php if (count($allAccounts) > 0): ?>
                <button type="submit" name="bulk_track" value="all" class="btn ghost sm">Track all</button>
                <button type="submit" name="bulk_track" value="none" class="btn ghost sm">Untrack all</button>
            <?php endif; ?>
        </form>
    </div>

    <?php if (!empty($_GET['updated'])): ?>
        <div class="banner good" style="margin-top:12px;">✓ Tracking updated.</div>
    <?php endif; ?>

    <?php if (!$tokenSet): ?>
        <div class="banner bad" style="margin-top:12px;">⚠ Set a Meta token above before discovering Pages.</div>
    <?php elseif (empty($allAccounts)): ?>
        <div style="padding:24px;text-align:center;color:var(--ink-3);font-size:14px;border:1px dashed var(--rule);border-radius:8px;margin-top:16px;">
            No Pages discovered yet. Click <strong>"Discover from Meta"</strong> to fetch Pages assigned to your System User.
        </div>
    <?php else: ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px;margin-top:16px;">
            <?php foreach ($allAccounts as $a): ?>
                <div style="border:1px solid var(--rule);border-radius:10px;padding:14px;<?= !$a['is_tracked'] ? 'opacity:0.7;' : '' ?>">
                    <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                        <?php if ($a['profile_picture']): ?>
                            <img src="<?= h($a['profile_picture']) ?>" alt="" style="width:40px;height:40px;border-radius:50%;object-fit:cover;flex-shrink:0;">
                        <?php else: ?>
                            <div style="width:40px;height:40px;border-radius:50%;background:var(--rule);flex-shrink:0;"></div>
                        <?php endif; ?>
                        <div style="flex:1;min-width:0;">
                            <div style="font-weight:600;font-size:14px;line-height:1.2;"><?= h($a['name']) ?></div>
                            <div style="font-size:11px;color:var(--ink-3);margin-top:2px;">
                                <?= h($a['platform']) ?><?= $a['username'] ? ' · @' . h($a['username']) : '' ?>
                            </div>
                            <div style="font-size:11px;color:var(--ink-3);margin-top:2px;">
                                <?= format_number($a['followers_count']) ?> followers · <?= (int)$a['posts_count'] ?> posts
                            </div>
                        </div>
                    </div>
                    <form method="post" style="display:flex;gap:8px;align-items:center;">
                        <input type="hidden" name="toggle_track" value="1">
                        <input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
                        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:12px;font-weight:500;color:var(--ink-2);flex:1;">
                            <input type="checkbox" name="track" value="1" <?= $a['is_tracked'] ? 'checked' : '' ?> onchange="this.form.submit()" style="margin:0;">
                            <?= $a['is_tracked'] ? 'Tracking' : 'Not tracked' ?>
                        </label>
                        <?php if ($a['is_tracked']): ?>
                            <a href="api/sync_now.php?type=account&id=<?= (int)$a['id'] ?>&return=settings.php" class="btn ghost sm" style="padding:4px 10px;font-size:11px;">Sync</a>
                        <?php endif; ?>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
