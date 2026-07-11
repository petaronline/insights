<?php
$_configPath = __DIR__ . '/../config.php';
if (!file_exists($_configPath)) {
    // Fresh install — bounce to the wizard
    if (basename($_SERVER['PHP_SELF']) !== 'install.php') {
        header('Location: install.php');
        exit;
    }
}
require_once $_configPath;

function _db_connect() {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    // Bump session timeout for long-running CLI scripts (sync, backfill).
    // 8 hours is more than enough; cPanel default is often 60s for shared hosts.
    try { $pdo->exec("SET SESSION wait_timeout = 28800"); } catch (Throwable $e) {}
    return $pdo;
}

function db($forceReconnect = false) {
    static $pdo = null;
    if ($pdo === null || $forceReconnect) {
        try {
            $pdo = _db_connect();
        } catch (PDOException $e) {
            die('Database connection failed. Check config.php. Error: ' . htmlspecialchars($e->getMessage()));
        }
    }
    return $pdo;
}

/**
 * Run a callable with one auto-retry if the MySQL connection has gone away.
 * Used inside long sync loops where connection idle-timeout can kill us.
 */
function db_with_retry(callable $fn) {
    try {
        return $fn();
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        if (stripos($msg, 'gone away') !== false || stripos($msg, 'Lost connection') !== false) {
            db(true); // force reconnect
            return $fn();
        }
        throw $e;
    }
}
