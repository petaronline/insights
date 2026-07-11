<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/settings_lib.php';

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = $_POST['username'] ?? '';
    $p = $_POST['password'] ?? '';
    if (attempt_login($u, $p)) {
        header('Location: index.php');
        exit;
    }
    $error = 'Invalid credentials.';
}

$dashboardTitle = app_setting('dashboard_title', 'Social Media Dashboard');
$adminEmail     = app_setting('admin_email', '');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · <?= h($dashboardTitle) ?></title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
<div class="login-wrap">
    <form class="login-card" method="post">
        <h1>Welcome <em>back.</em></h1>
        <div class="tag">Sign in to <?= h($dashboardTitle) ?>.</div>

        <?php if ($error): ?>
            <div class="err"><?= h($error) ?></div>
        <?php endif; ?>

        <?php if (!empty($_GET['installed'])): ?>
            <div class="banner good" style="margin-bottom:14px;">✓ Install complete. Sign in below.</div>
        <?php endif; ?>

        <label>Username</label>
        <input type="text" name="username" autocomplete="username" autofocus>

        <label>Password</label>
        <input type="password" name="password" autocomplete="current-password">

        <button type="submit" class="btn primary">Enter dashboard</button>

        <?php if ($adminEmail): ?>
            <div style="margin-top:18px;text-align:center;font-size:12px;color:var(--ink-3);">
                Forgot your password?
                <a href="mailto:<?= h($adminEmail) ?>?subject=<?= rawurlencode('Password reset request - ' . $dashboardTitle) ?>"
                   style="color:var(--primary);font-weight:500;text-decoration:none;">Contact admin</a>
            </div>
        <?php endif; ?>

        <div style="margin-top:18px;padding-top:18px;border-top:1px solid var(--rule);text-align:center;font-size:11px;color:var(--ink-3);">
            <?= h($dashboardTitle) ?> · by <strong>The Hyper Studio</strong>
        </div>
    </form>
</div>
</body>
</html>
