<?php
/**
 * Reports — landing page.
 * Currently routes to the Weekly Report (the only report type built so far).
 * Once Monthly Report ships, this can become a hub or keep redirecting.
 */
require_once __DIR__ . '/includes/auth.php';
require_login();

$qs = $_SERVER['QUERY_STRING'] ?? '';
$target = 'reports_weekly.php';
if ($qs) $target .= '?' . $qs;

header('Location: ' . $target, true, 302);
exit;
