ini_set('display_errors', '1');
error_reporting(E_ALL);
<?php
/**
 * Threads connect endpoint.
 *
 * Takes a long-lived Threads token (pasted by the admin from
 * Meta Developer Dashboard → Threads use case → User Token Generator),
 * validates it against /me, and inserts/updates an accounts row.
 *
 * The same flow handles re-connecting: if the platform_id already exists,
 * we just refresh the token + profile fields and leave is_tracked as-is.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/threads_api.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../settings.php#threads');
    exit;
}

$token = trim($_POST['threads_token'] ?? '');
$track = isset($_POST['track_immediately']);

if ($token === '') {
    header('Location: ../settings.php?threads_err=' . urlencode('Token is empty') . '#threads');
    exit;
}

// Validate by hitting /me on the Threads API
$test = ThreadsAPI::testToken($token);
if (!$test['ok']) {
    header('Location: ../settings.php?threads_err=' . urlencode($test['error']) . '#threads');
    exit;
}

// Long-lived Threads tokens are 60 days. We don't get a precise expiry
// back from the User Token Generator, so we record `now + 60 days` as a
// conservative estimate. The refresh cron will update this field with
// the real `expires_in` value once it runs.
$expiresAt = date('Y-m-d H:i:s', time() + (60 * 86400));

// Preserve existing is_tracked if account already exists
$stmt = db()->prepare("SELECT is_tracked FROM accounts WHERE platform='threads' AND platform_id = :pid");
$stmt->execute([':pid' => $test['id']]);
$existing = $stmt->fetch();
$tracked = $existing ? (int)$existing['is_tracked'] : ($track ? 1 : 0);

$stmt = db()->prepare("
    INSERT INTO accounts (platform, platform_id, name, username, access_token, token_expires_at, profile_picture, is_active, is_tracked)
    VALUES ('threads', :pid, :name, :username, :token, :expires, :pic, 1, :tracked)
    ON DUPLICATE KEY UPDATE
        name             = VALUES(name),
        username         = VALUES(username),
        access_token     = VALUES(access_token),
        token_expires_at = VALUES(token_expires_at),
        profile_picture  = VALUES(profile_picture),
        is_active        = 1
");
$stmt->execute([
    ':pid'      => $test['id'],
    ':name'     => $test['name'],
    ':username' => $test['username'],
    ':token'    => $token,
    ':expires'  => $expiresAt,
    ':pic'      => $test['profile_picture'],
    ':tracked'  => $tracked,
]);

$msg = $existing
    ? "Refreshed token for @{$test['username']}"
    : "Connected @{$test['username']}";

header('Location: ../settings.php?threads_ok=' . urlencode($msg) . '#threads');
exit;
