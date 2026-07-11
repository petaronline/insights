<?php
/**
 * Read app settings with DB-first override, config.php fallback.
 * Cached per-request.
 */

function app_setting($key, $default = null) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            // Skip if table missing (during install or pre-migration)
            $rows = db()->query("SELECT setting_key, setting_value FROM app_settings")->fetchAll();
            foreach ($rows as $r) $cache[$r['setting_key']] = $r['setting_value'];
        } catch (Throwable $e) {
            // Table missing — use config.php constants only
        }
    }
    if (isset($cache[$key]) && $cache[$key] !== '') return $cache[$key];

    // Fall back to PHP constant of the same name (uppercase)
    $constName = strtoupper($key);
    if (defined($constName)) return constant($constName);

    return $default;
}

function app_setting_save($key, $value) {
    $stmt = db()->prepare("
        INSERT INTO app_settings (setting_key, setting_value)
        VALUES (:k, :v)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $stmt->execute([':k' => $key, ':v' => $value]);
}

function app_setting_delete($key) {
    $stmt = db()->prepare("DELETE FROM app_settings WHERE setting_key = :k");
    $stmt->execute([':k' => $key]);
}

/**
 * Public token getter. Use this everywhere instead of META_SYSTEM_USER_TOKEN
 * directly so DB overrides win over config.php defaults.
 */
function meta_token_effective() {
    $t = app_setting('META_SYSTEM_USER_TOKEN');
    if ($t) return $t;
    $t = app_setting('META_USER_TOKEN');
    if ($t) return $t;
    return '';
}

function meta_business_id_effective() {
    return app_setting('META_BUSINESS_ID', '');
}

/**
 * Test a Meta access token by hitting /me. Returns array with 'ok' bool.
 */
function test_meta_token($token) {
    if (empty($token)) {
        return ['ok' => false, 'error' => 'Token is empty'];
    }

    require_once __DIR__ . '/graph_api.php';
    $res = GraphAPI::get('/me', ['fields' => 'id,name'], $token);

    if (!empty($res['error'])) {
        return ['ok' => false, 'error' => $res['error']['message'] ?? 'Unknown error'];
    }
    if (empty($res['id'])) {
        return ['ok' => false, 'error' => 'Token returned no account'];
    }
    return ['ok' => true, 'id' => $res['id'], 'name' => $res['name'] ?? '?'];
}
