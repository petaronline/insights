<?php
/**
 * Account Selector
 *
 * Manages which accounts the user is currently viewing.
 * Selection persists in $_SESSION['selected_accounts'] across pages.
 *
 * Modes:
 *   - 'all'     → all active accounts (no filter)
 *   - 'single'  → one account, stored in $_SESSION['selected_accounts'] as [id]
 *   - 'multi'   → several accounts, stored as [id, id, id]
 *
 * URL params that update the selection:
 *   ?sel=all
 *   ?sel=single&acc=5
 *   ?sel=multi&accs=1,3,7
 *
 * After updating, the page reloads without the params to keep URLs clean.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db.php';

function selector_init() {
    start_session_if_needed();

    // Defaults: first Instagram account if available, else first account, else all
    if (!isset($_SESSION['sel_mode'])) {
        $defaultId = null;
        try {
            $row = db()->query("SELECT id FROM accounts WHERE is_active=1 AND is_tracked=1 AND platform='instagram' ORDER BY id LIMIT 1")->fetch();
            if ($row) $defaultId = (int)$row['id'];
            if (!$defaultId) {
                $row = db()->query("SELECT id FROM accounts WHERE is_active=1 AND is_tracked=1 ORDER BY id LIMIT 1")->fetch();
                if ($row) $defaultId = (int)$row['id'];
            }
        } catch (Throwable $e) { /* DB not ready, fall through */ }

        if ($defaultId) {
            $_SESSION['sel_mode'] = 'single';
            $_SESSION['selected_accounts'] = [$defaultId];
        } else {
            $_SESSION['sel_mode'] = 'all';
            $_SESSION['selected_accounts'] = [];
        }
    }

    // Handle updates from URL/form
    if (isset($_GET['sel']) || isset($_GET['ap_apply'])) {
        $mode = $_GET['sel'] ?? 'all';

        // If user posted from the new form-based picker, gather IDs from ap_ids[]
        $formIds = [];
        if (isset($_GET['ap_ids']) && is_array($_GET['ap_ids'])) {
            $formIds = array_values(array_unique(array_filter(array_map('intval', $_GET['ap_ids']))));
        }

        if ($mode === 'all') {
            $_SESSION['sel_mode'] = 'all';
            $_SESSION['selected_accounts'] = [];
        } elseif ($mode === 'single') {
            // Prefer ap_ids[] from form, fall back to legacy ?acc=
            $id = !empty($formIds) ? $formIds[0] : ((!empty($_GET['acc']) && ctype_digit($_GET['acc'])) ? (int)$_GET['acc'] : null);
            if ($id) {
                $_SESSION['sel_mode'] = 'single';
                $_SESSION['selected_accounts'] = [$id];
            }
        } elseif ($mode === 'multi') {
            $ids = !empty($formIds) ? $formIds : (
                !empty($_GET['accs']) ? array_filter(array_map('intval', explode(',', $_GET['accs']))) : []
            );
            if (!empty($ids)) {
                $_SESSION['sel_mode'] = 'multi';
                $_SESSION['selected_accounts'] = array_values(array_unique($ids));
            }
        }

        // Redirect to strip the params
        $uri = strtok($_SERVER['REQUEST_URI'], '?');
        $keep = $_GET;
        unset($keep['sel'], $keep['acc'], $keep['accs'], $keep['ap_ids'], $keep['ap_apply']);
        if (!empty($keep)) {
            $uri .= '?' . http_build_query($keep);
        }
        header('Location: ' . $uri);
        exit;
    }
}

/** Returns current mode: 'all', 'single', or 'multi' */
function selector_mode() {
    return $_SESSION['sel_mode'] ?? 'all';
}

/** Returns array of currently selected account IDs (empty for 'all' mode) */
function selector_ids() {
    return $_SESSION['selected_accounts'] ?? [];
}

/** Human-readable label for the current selection */
function selector_label() {
    $mode = selector_mode();
    if ($mode === 'all') return 'All accounts';
    $ids = selector_ids();
    if (empty($ids)) return 'All accounts';

    if ($mode === 'single') {
        $stmt = db()->prepare("SELECT platform, name, username FROM accounts WHERE id = :id");
        $stmt->execute([':id' => $ids[0]]);
        $a = $stmt->fetch();
        if (!$a) return 'All accounts';
        return ucfirst($a['platform']) . ' · ' . $a['name'];
    }

    $count = count($ids);
    return $count . ' accounts selected';
}

/**
 * Returns SQL WHERE fragment and params to filter by selection.
 * Pass the column name that refers to accounts.id.
 *
 * In 'all' mode this returns a clause that limits to tracked accounts so
 * untracked Pages (discovered but not opted into) never appear in metrics.
 */
function selector_sql_filter($col = 'account_id', $paramPrefix = 'sel') {
    $ids = selector_ids();
    $mode = selector_mode();

    if ($mode === 'all' || empty($ids)) {
        // Restrict to tracked accounts via a subquery so callers don't have to JOIN accounts manually
        return ["$col IN (SELECT id FROM accounts WHERE is_active=1 AND is_tracked=1)", []];
    }

    $placeholders = [];
    $params = [];
    foreach ($ids as $i => $id) {
        $key = ':' . $paramPrefix . '_' . $i;
        $placeholders[] = $key;
        $params[$key] = $id;
    }
    $clause = "$col IN (" . implode(',', $placeholders) . ")";
    return [$clause, $params];
}

/** Returns all tracked, active accounts for the picker UI */
function selector_account_list() {
    return db()->query("
        SELECT id, platform, name, username, profile_picture, followers_count
        FROM accounts
        WHERE is_active = 1 AND is_tracked = 1
        ORDER BY platform, name
    ")->fetchAll();
}

/**
 * Returns the platform of the currently selected accounts.
 * 'facebook' / 'instagram' if all selected accounts share one platform,
 * 'mixed' otherwise (or in 'all' mode with both kinds tracked).
 */
function selector_platform() {
    $ids = selector_ids();
    $mode = selector_mode();

    if ($mode === 'all' || empty($ids)) {
        $platforms = db()->query("SELECT DISTINCT platform FROM accounts WHERE is_active=1 AND is_tracked=1")->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $placeholders = [];
        $params = [];
        foreach ($ids as $i => $id) {
            $key = ':p_' . $i;
            $placeholders[] = $key;
            $params[$key] = $id;
        }
        $stmt = db()->prepare("SELECT DISTINCT platform FROM accounts WHERE id IN (" . implode(',', $placeholders) . ")");
        $stmt->execute($params);
        $platforms = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    if (count($platforms) === 1) return $platforms[0];
    return 'mixed';
}
