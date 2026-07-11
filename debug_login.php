<?php
require_once __DIR__ . '/includes/db.php';
header('Content-Type: text/plain');

echo "=== LOGIN DIAGNOSTIC ===\n\n";

// 1. Show DB info
echo "DB_NAME: " . DB_NAME . "\n";
echo "DB_USER: " . DB_USER . "\n\n";

// 2. List users
echo "=== USERS TABLE ===\n";
try {
    $rows = db()->query("SELECT id, username, email, password_hash, LENGTH(password_hash) AS hl FROM users")->fetchAll();
    foreach ($rows as $r) {
        echo "id={$r['id']} username='{$r['username']}' email='{$r['email']}' hash_len={$r['hl']}\n";
        echo "   hash: {$r['password_hash']}\n\n";
    }
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}

// 3. Test verification of "password" against the stored hash
echo "=== TEST password_verify ===\n";
$stmt = db()->prepare("SELECT password_hash FROM users WHERE username = 'admin'");
$stmt->execute();
$hash = $stmt->fetchColumn();
if ($hash) {
    $r = password_verify('password', $hash);
    echo "Stored hash for 'admin': $hash\n";
    echo "password_verify('password', \$hash) = " . ($r ? 'TRUE' : 'FALSE') . "\n\n";
} else {
    echo "No user named 'admin' found\n\n";
}

// 4. Test the actual attempt_login function
echo "=== TEST attempt_login() ===\n";
require_once __DIR__ . '/includes/auth.php';
$result = attempt_login('admin', 'password');
echo "attempt_login('admin', 'password') = " . ($result ? 'TRUE' : 'FALSE') . "\n";

// 5. Inline the same logic to see where it fails
echo "\n=== TEST inline logic ===\n";
try {
    $stmt = db()->prepare("SELECT id, username, password_hash FROM users WHERE username = ? LIMIT 1");
    $stmt->execute(['admin']);
    $row = $stmt->fetch();
    echo "Row fetched: " . var_export($row, true) . "\n";
    if ($row) {
        $verify = password_verify('password', $row['password_hash']);
        echo "password_verify result: " . ($verify ? 'TRUE' : 'FALSE') . "\n";
    } else {
        echo "Row is empty\n";
    }
} catch (Throwable $e) {
    echo "EXCEPTION: " . $e->getMessage() . "\n";
}

// 6. Check what's actually in the deployed auth.php
echo "\n=== DEPLOYED AUTH.PHP CONTENT ===\n";
echo file_get_contents(__DIR__ . '/includes/auth.php');

echo "\n=== DONE ===\n";
echo "Delete this file when done: rm " . __FILE__ . "\n";
