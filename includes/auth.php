<?php
$_configPath = __DIR__ . '/../config.php';
if (!file_exists($_configPath)) {
    if (basename($_SERVER['PHP_SELF']) !== 'install.php') {
        header('Location: install.php');
        exit;
    }
}
require_once $_configPath;

function start_session_if_needed() {
    if (session_status() === PHP_SESSION_NONE) {
        if (defined('SESSION_NAME')) {
            session_name(SESSION_NAME);
        }
        session_start();
    }
}

function is_logged_in() {
    start_session_if_needed();
    return !empty($_SESSION['authed']);
}

function require_login() {
    if (!is_logged_in()) {
        header('Location: login.php');
        exit;
    }
}

function attempt_login($user, $pass) {
    if (!$user || !$pass) return false;

    // Try the users table first (new install path)
    try {
        require_once __DIR__ . '/db.php';
        $stmt = db()->prepare("SELECT id, username, password_hash FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$user]);
        $row = $stmt->fetch();
        if ($row && password_verify($pass, $row['password_hash'])) {
            start_session_if_needed();
            session_regenerate_id(true);
            $_SESSION['authed']   = true;
            $_SESSION['user_id']  = (int)$row['id'];
            $_SESSION['username'] = $row['username'];
            return true;
        }
    } catch (Throwable $e) {
        // table missing or DB issue — fall through to legacy auth
    }

    // Legacy fallback: constant-based auth (older configs)
    if (defined('DASHBOARD_USER') && defined('DASHBOARD_PASS_HASH')) {
        if ($user === DASHBOARD_USER && password_verify($pass, DASHBOARD_PASS_HASH)) {
            start_session_if_needed();
            session_regenerate_id(true);
            $_SESSION['authed']   = true;
            $_SESSION['username'] = $user;
            return true;
        }
    }

    return false;
}

function logout() {
    start_session_if_needed();
    $_SESSION = [];
    session_destroy();
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function format_number($n) {
    if ($n === null) return '—';
    if ($n >= 1_000_000) return round($n / 1_000_000, 1) . 'M';
    if ($n >= 1_000)     return round($n / 1_000, 1) . 'K';
    return number_format((int)$n);
}
