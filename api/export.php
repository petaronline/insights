<?php
/**
 * CSV Export endpoint.
 * Usage: api/export.php?type=posts[&platform=...&account=...&sort=...]
 *        api/export.php?type=accounts
 *        api/export.php?type=demographics&account=123
 *        api/export.php?type=daily_insights&account=123
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();

$type = $_REQUEST['type'] ?? 'posts';
$ts   = date('Y-m-d_His');
$filename = "export_{$type}_{$ts}.csv";

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
// UTF-8 BOM so Excel opens it correctly
fwrite($out, "\xEF\xBB\xBF");

switch ($type) {

    case 'posts':
        $where = ['1=1']; $params = [];
        if (!empty($_GET['account']) && ctype_digit($_GET['account'])) {
            $where[] = 'p.account_id = :aid';
            $params[':aid'] = (int)$_GET['account'];
        }
        if (in_array($_GET['platform'] ?? '', ['facebook','instagram'], true)) {
            $where[] = 'a.platform = :plat';
            $params[':plat'] = $_GET['platform'];
        }
        $orderMap = [
            'date'=>'p.published_at DESC',
            'engagement'=>'p.engagement DESC',
            'reach'=>'p.reach DESC',
            'likes'=>'p.likes DESC',
        ];
        $order = $orderMap[$_GET['sort'] ?? 'date'] ?? 'p.published_at DESC';

        fputcsv($out, [
            'Platform','Account','Handle','Post Type','Published','Caption','Permalink',
            'Reach','Impressions','Likes','Comments','Shares','Saves','Video Views','Engagement',
        ]);

        $sql = "SELECT p.*, a.name AS account_name, a.platform, a.username
                FROM posts p JOIN accounts a ON a.id=p.account_id
                WHERE " . implode(' AND ',$where) . " ORDER BY $order";
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        while ($r = $stmt->fetch()) {
            fputcsv($out, [
                $r['platform'], $r['account_name'], $r['username'],
                $r['post_type'], $r['published_at'],
                str_replace(["\r","\n"], ' ', (string)$r['caption']),
                $r['permalink'],
                $r['reach'], $r['impressions'], $r['likes'], $r['comments'],
                $r['shares'], $r['saves'], $r['video_views'], $r['engagement'],
            ]);
        }
        break;

    case 'accounts':
        fputcsv($out, ['Platform','Account ID','Name','Username','Followers','Active','Created','Last Updated']);
        $rows = db()->query("SELECT * FROM accounts ORDER BY platform, name")->fetchAll();
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['platform'], $r['platform_id'], $r['name'], $r['username'],
                $r['followers_count'], $r['is_active'] ? 'yes' : 'no',
                $r['created_at'], $r['updated_at'],
            ]);
        }
        break;

    case 'demographics':
        if (empty($_GET['account']) || !ctype_digit($_GET['account'])) {
            fputcsv($out, ['Error: account parameter required']);
            break;
        }
        $aid = (int)$_GET['account'];
        fputcsv($out, ['Breakdown Type','Key','Value','Last Fetched']);
        $stmt = db()->prepare("SELECT * FROM audience_demographics WHERE account_id=:aid ORDER BY breakdown_type, value DESC");
        $stmt->execute([':aid'=>$aid]);
        while ($r = $stmt->fetch()) {
            fputcsv($out, [$r['breakdown_type'], $r['breakdown_key'], $r['value'], $r['fetched_at']]);
        }
        break;

    case 'daily_insights':
        $where = '1=1'; $params = [];
        if (!empty($_GET['account']) && ctype_digit($_GET['account'])) {
            $where = 'account_id = :aid';
            $params[':aid'] = (int)$_GET['account'];
        }
        fputcsv($out, ['Account','Date','Reach','Impressions','Profile Views','Follower Count','Follows','Website Clicks']);
        $sql = "SELECT i.*, a.name AS account_name
                FROM account_insights_daily i
                JOIN accounts a ON a.id=i.account_id
                WHERE $where
                ORDER BY i.date DESC";
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        while ($r = $stmt->fetch()) {
            fputcsv($out, [
                $r['account_name'], $r['date'], $r['reach'], $r['impressions'],
                $r['profile_views'], $r['follower_count'], $r['follows'], $r['website_clicks'],
            ]);
        }
        break;

    case 'content_log':
    case 'content_log_x':
        // Per-post content log for a date range, across all connected networks.
        // 'content_log_x' additionally merges Twitter/X rows from an uploaded
        // X-native CSV (posted as base64 in the `x_csv` field). Type/Format and
        // Registrations/First deposit/Direct links are left blank to fill by hand.
        require_once __DIR__ . '/../includes/content_log_lib.php';

        $from = $_REQUEST['from'] ?? date('Y-m-01');
        $to   = $_REQUEST['to']   ?? date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to   = date('Y-m-d');
        if (strtotime($from) > strtotime($to)) [$from, $to] = [$to, $from];

        $platformFilter = in_array($_REQUEST['platform'] ?? '', ['facebook','instagram','threads'], true)
            ? $_REQUEST['platform'] : '';

        $dbRows = content_log_db_rows($from, $to, $platformFilter);

        $xRows = [];
        if ($type === 'content_log_x' && !empty($_POST['x_csv'])) {
            $decoded = base64_decode($_POST['x_csv'], true);
            if ($decoded !== false && $decoded !== '') {
                $res = content_log_parse_x_csv($decoded, $from, $to);
                $xRows = $res['rows'];
            }
        }

        $rows = content_log_merge_and_sort($dbRows, $xRows);

        fputcsv($out, content_log_csv_header());
        foreach ($rows as $r) {
            fputcsv($out, content_log_csv_line($r));
        }
        break;

    case 'traffic':
        // Per-network monthly matrix: metrics as rows, months as columns.
        require_once __DIR__ . '/../includes/report_lib.php';

        $platforms = ['instagram','facebook','threads'];
        $platform = in_array($_REQUEST['platform'] ?? '', $platforms, true) ? $_REQUEST['platform'] : 'instagram';
        $monthsBack = (int)($_REQUEST['months'] ?? 6);
        if (!in_array($monthsBack, [6,12], true)) $monthsBack = 6;

        $cols = [];
        $cursor = new DateTimeImmutable('first day of this month');
        for ($i = $monthsBack - 1; $i >= 0; $i--) {
            $d = $cursor->modify("-$i month");
            $cols[] = ['year'=>(int)$d->format('Y'),'month'=>(int)$d->format('n'),'label'=>$d->format('M Y')];
        }

        $catalogue = traffic_metric_catalogue();
        $rows = array_values(array_filter($catalogue, fn($m) => !in_array($platform, $m['na'], true)));

        // Respect the metric toggles from the page: metrics_shown is a CSV of
        // metric ids that are currently visible. If absent, export everything.
        if (isset($_REQUEST['metrics_shown']) && $_REQUEST['metrics_shown'] !== '') {
            $shown = array_filter(array_map('trim', explode(',', $_REQUEST['metrics_shown'])));
            if ($shown) {
                $rows = array_values(array_filter($rows, fn($m) => in_array($m['id'], $shown, true)));
            }
        }

        $data = [];
        foreach ($cols as $ci => $c) $data[$ci] = traffic_month_metrics($platform, $c['year'], $c['month']);

        // Header: Metric + month labels
        $header = ['Metric'];
        foreach ($cols as $c) $header[] = $c['label'];
        fputcsv($out, $header);

        foreach ($rows as $m) {
            $line = [$m['label']];
            foreach ($cols as $ci => $c) {
                $v = $data[$ci][$m['id']] ?? null;
                if ($v === null) { $line[] = ''; }
                elseif ($m['type'] === 'pct') { $line[] = number_format($v, 2, '.', '') . '%'; }
                else { $line[] = (int)$v; }
            }
            fputcsv($out, $line);
        }
        break;

    default:
        fputcsv($out, ['Error: unknown export type']);
}

fclose($out);
exit;
