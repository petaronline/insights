<?php
/**
 * Content Log shared library.
 *
 * Builds the unified per-post row set used by the Content Log reports:
 *   - DB-backed rows for facebook / instagram / threads
 *   - Optional Twitter/X rows parsed from an uploaded X-native CSV
 *
 * A "row" is a flat associative array with these keys:
 *   date_ymd     YYYY-MM-DD   (used for sorting/filtering)
 *   date_display d.m.Y        (used for output)
 *   platform     facebook|instagram|threads|twitter
 *   social       FB|Insta|Threads|Twitter   (display label)
 *   link         permalink/URL
 *   impressions  int
 *   interactions int
 *   err          string ('' when impressions == 0, else 'NN.NN%')
 *
 * Rows are returned ordered: date ASC, then network (FB, Insta, Threads,
 * Twitter), then time within the day — i.e. day1/net1, day1/net2, day2/net1...
 */

require_once __DIR__ . '/db.php';

const CONTENT_LOG_SOCIAL = [
    'facebook'  => 'FB',
    'instagram' => 'Insta',
    'threads'   => 'Threads',
    'twitter'   => 'Twitter',
];

// Network sort weight (lower = earlier within a given day).
const CONTENT_LOG_NET_ORDER = [
    'facebook'  => 0,
    'instagram' => 1,
    'threads'   => 2,
    'twitter'   => 3,
];

/**
 * Compute ERR string. Blank when impressions is zero (avoids div-by-zero;
 * Twitter posts with 0 impressions or 0 engagement just show empty/0.00%).
 */
function content_log_err($impressions, $interactions) {
    $impressions = (int)$impressions;
    if ($impressions <= 0) return '';
    return number_format((int)$interactions / $impressions * 100, 2, '.', '') . '%';
}

/**
 * Lower-case + strip Serbian-Latin diacritics so keyword matching is robust to
 * č/ć/š/ž/đ. (Captions mix accented and unaccented spellings.)
 */
function _cl_norm($s) {
    $s = mb_strtolower((string)$s, 'UTF-8');
    $map = ['č'=>'c','ć'=>'c','š'=>'s','ž'=>'z','đ'=>'dj'];
    return strtr($s, $map);
}

/** True if any needle (already normalised) appears in the normalised haystack. */
function _cl_has($hay, array $needles) {
    foreach ($needles as $n) {
        if ($n !== '' && strpos($hay, $n) !== false) return true;
    }
    return false;
}

/**
 * Best-guess Format (Рубрика) for a post.
 *
 * Priority: explicit hashtags & media type first (high confidence), then
 * keyword signals, then a fallback. Always returns one of:
 *   Info | Stats | Odds | Reel | Humor | Promo | Polls | Text | GIF | News
 *
 * @param string      $caption
 * @param string|null $postType  platform post_type (e.g. REELS, VIDEO, TEXT_POST)
 * @param string|null $link      permalink / attached link
 * @param string      $platform
 */
function content_log_guess_format($caption, $postType = null, $link = null, $platform = '') {
    $c  = _cl_norm($caption);
    $pt = _cl_norm($postType);

    // 1. Deterministic-ish from media / post_type or explicit tag.
    if (_cl_has($pt, ['reel', 'video']) || _cl_has($c, ['#reel', '#video', '#reels'])) {
        return 'Reel';
    }
    if (_cl_has($pt, ['gif', 'animated']) || _cl_has($c, ['#gif']) || strpos(_cl_norm($link), '.gif') !== false) {
        return 'GIF';
    }
    if (_cl_has($pt, ['poll']) || _cl_has($c, ['#anketa', 'anketa', 'glasaj', 'glasajte'])) {
        return 'Polls';
    }

    // 2. Odds / betting. Match betting language only — NOT a link, because the
    // post's own permalink contains the account handle "1xBet_Srbija", which
    // would otherwise tag nearly every post on the account as Odds.
    if (_cl_has($c, ['kvota', 'kvote', 'koeficijent', 'koeficijenti', 'tiket', 'uplati', '#kvota', '#odds'])) {
        return 'Odds';
    }

    // 3. Promo / bonus.
    if (_cl_has($c, ['bonus', 'promo', 'registr', 'akcij', 'nagrad', 'poklon', 'kod ', 'promokod', '#promo', '#bonus'])) {
        return 'Promo';
    }

    // 4. Poll-style question even without the tag (lots of these in the feed).
    if (_cl_has($c, ['ko po va', 'ko ce ', 'sta je tez', 'sta mislite', 'vase misljenje', 'javite nam', 'pisite', 'u komentar'])
        || (substr_count($c, '?') >= 1 && _cl_has($c, ['vi ', 'vas', 'vase', 'tvoj', 'mislite']))) {
        return 'Polls';
    }

    // 5. Stats — numbers/figures language.
    if (_cl_has($c, ['statistik', 'brojk', 'rekord', 'gola u sezoni', 'asistencij', 'poluvreme', 'rezultat', '#stats'])
        || preg_match('/\b\d+\s*[-:]\s*\d+\b/', $c)            // score like 0-1 / 2:0
        || preg_match('/\b\d+\s*(gol|golova|poena|titul)/u', $c)) {
        return 'Stats';
    }

    // 6. Humor.
    if (_cl_has($c, ['#humor', 'humor', 'meme', 'terapij', 'bez filtera', 'haos u komentar', 'zagonetn'])) {
        return 'Humor';
    }

    // 7. News — transfers, signings, injuries, official announcements.
    if (_cl_has($c, ['transfer', 'potvrdi', 'zvanicno', 'povred', 'stigao', 'novi igrac', 'pojacanj',
                      'potpis', 'ugovor', 'pozvan', 'reprezentacij', 'selektor', 'povratak', 'prelazni rok'])) {
        return 'News';
    }

    // 8. Pure-text fallback (Threads text posts / short status with no link/media).
    if (_cl_has($pt, ['text', 'status']) && empty($link) && mb_strlen($caption) < 120) {
        return 'Text';
    }

    // 9. Default.
    return 'Info';
}

/**
 * Best-guess Type (Вид): Awareness by default, Performance when the post is
 * about odds / betting / direct conversion.
 */
function content_log_guess_type($caption, $format, $link = null) {
    if (in_array($format, ['Odds', 'Promo'], true)) return 'Performance';
    $c = _cl_norm($caption);
    if (_cl_has($c, ['kvota', 'kvote', 'koeficijent', 'tiket', 'uplati', 'registruj', 'registrac', 'bonus'])) {
        return 'Performance';
    }
    return 'Awareness';
}

/**
 * Fetch FB/IG/Threads rows from the DB for a date range.
 *
 * @param string $from  YYYY-MM-DD
 * @param string $to    YYYY-MM-DD
 * @param string $platformFilter  '' for all, or facebook|instagram|threads
 * @return array of row arrays
 */
function content_log_db_rows($from, $to, $platformFilter = '') {
    $where  = ['p.published_at BETWEEN :from AND :to'];
    $params = [':from' => $from . ' 00:00:00', ':to' => $to . ' 23:59:59'];

    if (in_array($platformFilter, ['facebook', 'instagram', 'threads'], true)) {
        $where[] = 'a.platform = :plat';
        $params[':plat'] = $platformFilter;
    }

    $sql = "SELECT p.published_at, p.permalink, p.caption, p.post_type,
                   p.impressions, p.engagement, a.platform
            FROM posts p JOIN accounts a ON a.id = p.account_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY p.published_at ASC";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    $rows = [];
    while ($r = $stmt->fetch()) {
        $impressions  = (int)$r['impressions'];
        $interactions = (int)$r['engagement'];
        $ts = $r['published_at'] ? strtotime($r['published_at']) : null;
        $format = content_log_guess_format($r['caption'], $r['post_type'], $r['permalink'], $r['platform']);
        $type   = content_log_guess_type($r['caption'], $format, $r['permalink']);
        $rows[] = [
            'date_ymd'     => $ts ? date('Y-m-d', $ts) : '',
            'date_display' => $ts ? date('d.m.Y', $ts) : '',
            'time_sort'    => $ts ?: 0,
            'platform'     => $r['platform'],
            'social'       => CONTENT_LOG_SOCIAL[$r['platform']] ?? $r['platform'],
            'type'         => $type,
            'format'       => $format,
            'link'         => $r['permalink'],
            'impressions'  => $impressions,
            'interactions' => $interactions,
            'err'          => content_log_err($impressions, $interactions),
        ];
    }
    return $rows;
}

/**
 * Parse an X (Twitter) native analytics CSV into row arrays.
 *
 * Expected header (X native export):
 *   Post id, Date, Post text, Post Link, Impressions, Likes, Engagements,
 *   Bookmarks, Shares, New follows, Replies, Reposts, Profile visits,
 *   Detail Expands, URL Clicks, Hashtag Clicks, Permalink Clicks
 *
 * Date arrives like "Sun, May 31, 2026". Interactions uses X's own
 * `Engagements` column (its native total). Captions may contain commas,
 * newlines and quotes — fgetcsv handles the quoting.
 *
 * @param string $csvText  raw file contents
 * @param string|null $from YYYY-MM-DD inclusive lower bound (optional)
 * @param string|null $to   YYYY-MM-DD inclusive upper bound (optional)
 * @return array{rows: array, errors: array, parsed: int}
 */
function content_log_parse_x_csv($csvText, $from = null, $to = null) {
    $rows   = [];
    $errors = [];
    $parsed = 0;

    // Normalise newlines, strip a UTF-8 BOM if present.
    $csvText = preg_replace('/^\xEF\xBB\xBF/', '', $csvText);
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $csvText);
    rewind($fh);

    $header = fgetcsv($fh);
    if ($header === false) {
        fclose($fh);
        return ['rows' => [], 'errors' => ['File appears to be empty.'], 'parsed' => 0];
    }
    // Map header names → index (trim, case-insensitive).
    $idx = [];
    foreach ($header as $i => $name) {
        $idx[strtolower(trim($name))] = $i;
    }
    $need = ['date', 'post link', 'impressions', 'engagements'];
    $missing = array_filter($need, fn($k) => !isset($idx[$k]));
    if ($missing) {
        fclose($fh);
        return [
            'rows'   => [],
            'errors' => ['This does not look like an X native export. Missing columns: ' . implode(', ', $missing) . '.'],
            'parsed' => 0,
        ];
    }

    $fromTs = $from ? strtotime($from . ' 00:00:00') : null;
    $toTs   = $to   ? strtotime($to   . ' 23:59:59') : null;

    while (($cols = fgetcsv($fh)) !== false) {
        if (count($cols) === 1 && trim($cols[0]) === '') continue; // blank line
        $parsed++;

        $rawDate = $cols[$idx['date']] ?? '';
        $ts = strtotime($rawDate);
        if ($ts === false) {
            $errors[] = "Skipped a row with an unrecognised date: \"" . $rawDate . "\".";
            continue;
        }
        // Range filter (so the X file can cover more than the report window).
        if ($fromTs !== null && $ts < $fromTs) continue;
        if ($toTs   !== null && $ts > $toTs)   continue;

        $impressions  = (int)($cols[$idx['impressions']]  ?? 0);
        $interactions = (int)($cols[$idx['engagements']]   ?? 0);
        $link         = $cols[$idx['post link']] ?? '';
        $caption      = isset($idx['post text']) ? ($cols[$idx['post text']] ?? '') : '';

        $format = content_log_guess_format($caption, null, $link, 'twitter');
        $type   = content_log_guess_type($caption, $format, $link);

        $rows[] = [
            'date_ymd'     => date('Y-m-d', $ts),
            'date_display' => date('d.m.Y', $ts),
            'time_sort'    => $ts,
            'platform'     => 'twitter',
            'social'       => 'Twitter',
            'type'         => $type,
            'format'       => $format,
            'link'         => $link,
            'impressions'  => $impressions,
            'interactions' => $interactions,
            'err'          => content_log_err($impressions, $interactions),
        ];
    }
    fclose($fh);

    return ['rows' => $rows, 'errors' => $errors, 'parsed' => $parsed];
}

/**
 * Merge DB rows + X rows and sort: date ASC, network order, time ASC.
 */
function content_log_merge_and_sort(array ...$rowSets) {
    $all = array_merge(...$rowSets);
    usort($all, function ($a, $b) {
        // Empty dates sink to the bottom.
        $da = $a['date_ymd'] ?: '9999-12-31';
        $db = $b['date_ymd'] ?: '9999-12-31';
        if ($da !== $db) return strcmp($da, $db);
        $na = CONTENT_LOG_NET_ORDER[$a['platform']] ?? 99;
        $nb = CONTENT_LOG_NET_ORDER[$b['platform']] ?? 99;
        if ($na !== $nb) return $na <=> $nb;
        return ($a['time_sort'] ?? 0) <=> ($b['time_sort'] ?? 0);
    });
    return $all;
}

/** CSV header row, matching the manual tracking sheet. */
function content_log_csv_header() {
    return [
        'Дата/Date',
        'Вид/Type',
        'Рубрика/Format',
        'Соц сеть/Social media',
        'Ссылка/Link',
        'Показы/Impressions',
        'Взаимодействия/Interactions',
        'Реги/Registrations',
        'ФТД/First deposit',
        'Клики/Direct links',
        'ERR (от просмотров)',
    ];
}

/** Turn one row array into a flat CSV line (with the blank manual columns). */
function content_log_csv_line(array $r) {
    return [
        $r['date_display'],
        $r['type']   ?? '',       // Вид/Type — best-guess (Awareness/Performance)
        $r['format'] ?? '',       // Рубрика/Format — best-guess
        $r['social'],
        $r['link'],
        $r['impressions'],
        $r['interactions'],
        '',                       // Реги/Registrations — manual
        '',                       // ФТД/First deposit — manual
        '',                       // Клики/Direct links — manual
        $r['err'],
    ];
}
