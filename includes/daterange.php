<?php
/**
 * Date Range — global date filter shared across pages.
 *
 * Stores a from/to range in session. Updates via URL params:
 *   ?dr=today | yesterday | 7d | 30d | 90d
 *   ?dr=custom&from=YYYY-MM-DD&to=YYYY-MM-DD
 *
 * Usage in pages:
 *   [$dateFrom, $dateTo, $dateLabel] = daterange_current();
 *   // then use as bind params: AND p.published_at BETWEEN :from AND :to
 */

require_once __DIR__ . '/auth.php';

function daterange_init() {
    start_session_if_needed();

    if (!isset($_SESSION['dr_preset'])) {
        // Default: last 7 days
        $_SESSION['dr_preset'] = '7d';
        $_SESSION['dr_from']   = date('Y-m-d', strtotime('-6 days'));
        $_SESSION['dr_to']     = date('Y-m-d');
    }

    if (isset($_GET['dr'])) {
        $preset = $_GET['dr'];
        $today = date('Y-m-d');

        switch ($preset) {
            case 'today':
                $_SESSION['dr_preset'] = 'today';
                $_SESSION['dr_from']   = $today;
                $_SESSION['dr_to']     = $today;
                break;
            case 'yesterday':
                $y = date('Y-m-d', strtotime('-1 day'));
                $_SESSION['dr_preset'] = 'yesterday';
                $_SESSION['dr_from']   = $y;
                $_SESSION['dr_to']     = $y;
                break;
            case '7d':
                $_SESSION['dr_preset'] = '7d';
                $_SESSION['dr_from']   = date('Y-m-d', strtotime('-6 days'));
                $_SESSION['dr_to']     = $today;
                break;
            case 'mtd':
                // Month-to-date: 1st of current month → yesterday
                $monthStart = date('Y-m-01');
                $yesterday  = date('Y-m-d', strtotime('-1 day'));
                // If today is the 1st, MTD doesn't really make sense yet — fall back to today
                if ($monthStart > $yesterday) $yesterday = $monthStart;
                $_SESSION['dr_preset'] = 'mtd';
                $_SESSION['dr_from']   = $monthStart;
                $_SESSION['dr_to']     = $yesterday;
                break;
            case '30d':
                $_SESSION['dr_preset'] = '30d';
                $_SESSION['dr_from']   = date('Y-m-d', strtotime('-29 days'));
                $_SESSION['dr_to']     = $today;
                break;
            case '90d':
                $_SESSION['dr_preset'] = '90d';
                $_SESSION['dr_from']   = date('Y-m-d', strtotime('-89 days'));
                $_SESSION['dr_to']     = $today;
                break;
            case 'custom':
                $from = $_GET['from'] ?? null;
                $to   = $_GET['to']   ?? null;
                if ($from && $to && validate_date($from) && validate_date($to)) {
                    if (strtotime($from) > strtotime($to)) [$from, $to] = [$to, $from];
                    $_SESSION['dr_preset'] = 'custom';
                    $_SESSION['dr_from']   = $from;
                    $_SESSION['dr_to']     = $to;
                }
                break;
        }

        // Strip params from URL
        $uri = strtok($_SERVER['REQUEST_URI'], '?');
        $keep = $_GET;
        unset($keep['dr'], $keep['from'], $keep['to']);
        if (!empty($keep)) $uri .= '?' . http_build_query($keep);
        header('Location: ' . $uri);
        exit;
    }
}

function validate_date($d) {
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
}

/** Returns [from, to, label] for the current selection */
function daterange_current() {
    $preset = $_SESSION['dr_preset'] ?? '7d';
    $from   = $_SESSION['dr_from']   ?? date('Y-m-d', strtotime('-6 days'));
    $to     = $_SESSION['dr_to']     ?? date('Y-m-d');

    $label = match ($preset) {
        'today'     => 'Today',
        'yesterday' => 'Yesterday',
        '7d'        => 'Last 7 days',
        'mtd'       => 'Month to date',
        '30d'       => 'Last 30 days',
        '90d'       => 'Last 90 days',
        'custom'    => date('M j', strtotime($from)) . ' – ' . date('M j', strtotime($to)),
        default     => 'Last 7 days',
    };

    // SQL boundaries: include full days
    return [$from . ' 00:00:00', $to . ' 23:59:59', $label, $preset, $from, $to];
}

/** Returns previous-period range for delta comparisons */
function daterange_previous_period() {
    [$fromStr, $toStr] = daterange_current();
    $from = strtotime($fromStr);
    $to   = strtotime($toStr);
    $span = $to - $from;
    $prevTo   = $from - 1;
    $prevFrom = $prevTo - $span;
    return [date('Y-m-d H:i:s', $prevFrom), date('Y-m-d H:i:s', $prevTo)];
}

/** Day count in current range */
function daterange_days() {
    [$from, $to] = daterange_current();
    return (int)((strtotime($to) - strtotime($from)) / 86400) + 1;
}
