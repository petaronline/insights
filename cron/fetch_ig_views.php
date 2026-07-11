<?php
/**
 * Standalone IG views + interactions fetcher.
 * Pulls per-day total_value metrics for last N days. Writes directly to DB.
 * Prints everything. No silent failures.
 *
 * Usage: php fetch_ig_views.php [days=30] [account_id=2]
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/graph_api.php';

ini_set('display_errors', '1');
error_reporting(E_ALL);

$days = 30;
$accId = 2;
foreach ($argv as $arg) {
    if (preg_match('/^days=(\d+)$/', $arg, $m))       $days  = (int)$m[1];
    if (preg_match('/^account_id=(\d+)$/', $arg, $m)) $accId = (int)$m[1];
}

echo "================================================================\n";
echo "IG VIEWS + INTERACTIONS SYNC\n";
echo "Days: $days · Account: $accId\n";
echo "================================================================\n\n";

$acc = db()->prepare("SELECT * FROM accounts WHERE id = ? AND platform = 'instagram'");
$acc->execute([$accId]);
$acc = $acc->fetch();

if (!$acc) {
    echo "ERROR: No Instagram account with id=$accId\n";
    exit(1);
}

echo "Account: {$acc['name']} (@{$acc['username']})\n";
echo "Platform ID: {$acc['platform_id']}\n";
echo "Has account token: " . (!empty($acc['access_token']) ? 'YES (len=' . strlen($acc['access_token']) . ')' : 'NO, will use system') . "\n\n";

$token = !empty($acc['access_token']) ? $acc['access_token'] : meta_token();

$metrics = [
    ['total_interactions', 'interactions'],
    ['views',              'views'],
];

$success = 0;
$errors  = 0;
$start   = microtime(true);
$dumpedFirst = false;

for ($d = 0; $d <= $days; $d++) {
    $dayStart = strtotime(date('Y-m-d', time() - $d * 86400));
    $dayEnd   = $dayStart + 86399;
    $dateStr  = date('Y-m-d', $dayStart);

    $line = "[$d/$days] $dateStr · ";

    foreach ($metrics as [$metric, $col]) {
        $params = [
            'metric'      => $metric,
            'metric_type' => 'total_value',
            'period'      => 'day',
            'since'       => $dayStart,
            'until'       => $dayEnd,
        ];
        $res = GraphAPI::get('/' . $acc['platform_id'] . '/insights', $params, $token);

        // Dump full response for today's call so we can see what Meta says
        if ($d === 0 && !$dumpedFirst) {
            echo "\n>>> TODAY'S RAW RESPONSE for $metric ($dateStr) <<<\n";
            echo "Params: " . json_encode($params) . "\n";
            echo "Response: " . json_encode($res, JSON_PRETTY_PRINT) . "\n\n";
            $dumpedFirst = true;
        }

        if (!empty($res['error'])) {
            $line .= "$col=ERR ";
            $errors++;
            continue;
        }

        $val = 0;
        foreach ($res['data'] ?? [] as $m) {
            $tv = $m['total_value']['value'] ?? null;
            if (is_numeric($tv)) { $val = (int)$tv; break; }
        }

        try {
            $stmt = db()->prepare("
                INSERT INTO account_insights_daily (account_id, date, $col)
                VALUES (:aid, :date, :val)
                ON DUPLICATE KEY UPDATE $col = VALUES($col)
            ");
            $stmt->execute([':aid' => $acc['id'], ':date' => $dateStr, ':val' => $val]);
            $line .= "$col=$val ";
            $success++;
        } catch (PDOException $e) {
            $line .= "$col=DBERR(" . substr($e->getMessage(), 0, 40) . ") ";
            $errors++;
        }
        usleep(50000); // 50ms pacing
    }

    echo $line . "\n";
}

$elapsed = round(microtime(true) - $start, 1);
echo "\n================================================================\n";
echo "DONE: $success writes, $errors errors, {$elapsed}s\n";
echo "================================================================\n";
