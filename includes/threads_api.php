<?php
/**
 * Thin wrapper around Meta's Threads API (graph.threads.net).
 *
 * Distinct from GraphAPI because:
 *   - Different host (graph.threads.net, not graph.facebook.com)
 *   - Per-user long-lived tokens (60-day lifetime), not System User tokens
 *   - Refresh flow uses /refresh_access_token with grant_type=th_refresh_token
 *
 * Tokens are stored on the accounts row (accounts.access_token) just like
 * the existing Page tokens — there's no shared/global Threads token.
 */

require_once __DIR__ . '/../config.php';

if (!defined('THREADS_API_VERSION')) define('THREADS_API_VERSION', 'v1.0');
if (!defined('THREADS_API_BASE'))    define('THREADS_API_BASE', 'https://graph.threads.net/' . THREADS_API_VERSION);

class ThreadsAPI {

    /**
     * GET request. $token is required (Threads has no anonymous endpoints).
     */
    public static function get($path, $params = [], $token = null) {
        if ($token) {
            $params['access_token'] = $token;
        }
        $url = THREADS_API_BASE . '/' . ltrim($path, '/') . '?' . http_build_query($params);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'SocialDashboard/1.0',
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['error' => ['message' => 'cURL error: ' . $err]];
        }

        $data = json_decode($response, true);
        if ($httpCode >= 400) {
            self::logError($path, $data);
        }
        return $data ?: ['error' => ['message' => 'Empty response', 'http_code' => $httpCode]];
    }

    /**
     * Auto-paginate via cursor. Threads supports `before` / `after` cursors
     * in the same paging.next URL pattern as Graph API, so we just follow `next`.
     */
    public static function getAll($path, $params = [], $token = null, $maxPages = 20) {
        $all = [];
        $page = 0;
        $next = null;
        $start = microtime(true);
        $maxSeconds = 60;

        do {
            $res = $next
                ? self::getByUrl($next)
                : self::get($path, $params, $token);

            if (!empty($res['data'])) {
                $all = array_merge($all, $res['data']);
            }
            $next = $res['paging']['next'] ?? null;
            $page++;

            if (microtime(true) - $start > $maxSeconds) {
                error_log("[ThreadsAPI] getAll($path) hit {$maxSeconds}s ceiling at page $page");
                break;
            }
        } while ($next && $page < $maxPages);

        return $all;
    }

    private static function getByUrl($url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
        return json_decode($response, true) ?: [];
    }

    private static function logError($path, $data) {
        $msg  = $data['error']['message'] ?? 'Unknown error';
        $code = $data['error']['code']    ?? '?';
        error_log("[ThreadsAPI] $path — code $code: $msg");
    }

    /**
     * Refresh a long-lived Threads token. Returns the new token info or error.
     * The refresh endpoint takes the *current* long-lived token and returns
     * a new one (also 60-day). Per Meta's docs, you can refresh any time
     * after the token is at least 24 hours old.
     *
     * Response shape on success:
     *   { access_token: "...", token_type: "bearer", expires_in: 5183944 }
     */
    public static function refreshLongLivedToken($currentToken) {
        return self::get('/refresh_access_token', [
            'grant_type' => 'th_refresh_token',
        ], $currentToken);
    }

    /**
     * Convenience: validate a token by hitting /me. Returns ['ok'=>bool, ...].
     */
    public static function testToken($token) {
        if (empty($token)) {
            return ['ok' => false, 'error' => 'Token is empty'];
        }
        $res = self::get('/me', [
            'fields' => 'id,username,name,threads_profile_picture_url',
        ], $token);

        if (!empty($res['error'])) {
            return ['ok' => false, 'error' => $res['error']['message'] ?? 'Unknown error'];
        }
        if (empty($res['id'])) {
            return ['ok' => false, 'error' => 'Token returned no Threads user'];
        }
        return [
            'ok'              => true,
            'id'              => $res['id'],
            'username'        => $res['username'] ?? '',
            'name'            => $res['name'] ?? ($res['username'] ?? '?'),
            'profile_picture' => $res['threads_profile_picture_url'] ?? null,
        ];
    }
}
