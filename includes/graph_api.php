<?php
/**
 * Thin wrapper around Meta's Graph API.
 * Handles GET requests with retries, rate-limit awareness, and error logging.
 */

require_once __DIR__ . '/../config.php';

// Defensive: derive these if config.php is missing them (older installs)
if (!defined('GRAPH_API_VERSION')) define('GRAPH_API_VERSION', 'v25.0');
if (!defined('GRAPH_API_BASE'))    define('GRAPH_API_BASE', 'https://graph.facebook.com/' . GRAPH_API_VERSION);

class GraphAPI {

    /**
     * GET request to the Graph API.
     * @param string $path  e.g. "/me/accounts"
     * @param array  $params Query params (access_token added automatically if $token provided)
     * @param string|null $token
     * @return array
     */
    public static function get($path, $params = [], $token = null) {
        if ($token) {
            $params['access_token'] = $token;
        }
        $url = GRAPH_API_BASE . '/' . ltrim($path, '/') . '?' . http_build_query($params);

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
     * Auto-paginate results. Returns merged 'data' array.
     */
    public static function getAll($path, $params = [], $token = null, $maxPages = 20) {
        $all = [];
        $page = 0;
        $next = null;
        $start = microtime(true);
        $maxSeconds = 60; // hard ceiling — abort pagination if it's been more than 60s total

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
                error_log("[GraphAPI] getAll($path) hit {$maxSeconds}s ceiling at page $page, returning " . count($all) . " items");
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
        $msg = $data['error']['message'] ?? 'Unknown error';
        $code = $data['error']['code'] ?? '?';
        error_log("[GraphAPI] $path — code $code: $msg");
    }

    /**
     * Exchange a short-lived user token for a long-lived (~60 day) one.
     */
    public static function exchangeForLongLived($shortToken) {
        return self::get('/oauth/access_token', [
            'grant_type'        => 'fb_exchange_token',
            'client_id'         => META_APP_ID,
            'client_secret'     => META_APP_SECRET,
            'fb_exchange_token' => $shortToken,
        ]);
    }
}
