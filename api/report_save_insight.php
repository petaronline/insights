<?php
/**
 * POST /api/report_save_insight.php
 * Body: report_type, platform, period_key, field ('insights'|'next_steps'), value
 *
 * Saves an inline edit to a single field. Marks the row as is_edited=1 so the
 * cron / regenerator won't overwrite it.
 *
 * GET ?action=regenerate&report_type=&platform=&period_key=
 *   Deletes the saved row so next page-load regenerates auto text.
 */

require_once __DIR__ . '/../includes/auth.php';
require_login();

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/report_lib.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? 'save';

$reportType = $_POST['report_type'] ?? $_GET['report_type'] ?? '';
$platform   = $_POST['platform']   ?? $_GET['platform']   ?? '';
$periodKey  = $_POST['period_key'] ?? $_GET['period_key'] ?? '';

if (!in_array($reportType, ['weekly', 'monthly'], true) ||
    !in_array($platform, ['facebook', 'instagram', 'threads'], true) ||
    $periodKey === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid params']);
    exit;
}

if ($action === 'regenerate') {
    report_delete_insight($reportType, $platform, $periodKey);
    echo json_encode(['ok' => true, 'regenerated' => true]);
    exit;
}

$field = $_POST['field'] ?? '';
$value = trim((string)($_POST['value'] ?? ''));

if (!in_array($field, ['insights', 'next_steps'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid field']);
    exit;
}

$existing = report_load_insight($reportType, $platform, $periodKey);
$insights  = $existing['insights_text']   ?? '';
$nextSteps = $existing['next_steps_text'] ?? '';

if ($field === 'insights')   $insights  = $value;
if ($field === 'next_steps') $nextSteps = $value;

report_save_insight($reportType, $platform, $periodKey, $insights, $nextSteps, true);

echo json_encode(['ok' => true, 'saved_at' => date('c')]);
