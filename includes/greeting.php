<?php
/**
 * Generate a deterministic-per-day greeting line.
 * Uses (date + name) as seed so the message stays consistent through the day,
 * then changes the next day.
 */

function greeting_line($name = null) {
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }

    $now = time();
    // Reuse cached greeting if still fresh (under 1 hour) AND name hasn't changed
    if (isset($_SESSION['greeting_text'], $_SESSION['greeting_until'], $_SESSION['greeting_name'])
        && $_SESSION['greeting_until'] > $now
        && $_SESSION['greeting_name'] === ($name ?: 'there')) {
        return $_SESSION['greeting_text'];
    }

    $name = $name ?: 'there';
    $day  = date('l');                  // Monday, Tuesday...
    $hour = (int)date('G');

    $partOfDay = $hour < 5  ? 'late' :
                 ($hour < 12 ? 'morning' :
                 ($hour < 17 ? 'afternoon' :
                 ($hour < 22 ? 'evening' : 'late')));

    // Mix of playful (B) and motivational (D)
    $templates = [
        // Day-based playful
        "Yo $name, it's $day. Let's see what the algorithm did.",
        "Hey $name. $day energy, $day numbers.",
        "$name — it's $day. Time to look at the receipts.",
        "$day, $name. Numbers don't lie. (Usually.)",
        "Heads up, $name — $day's data is in.",
        "$day check-in, $name. Here's where things stand.",

        // Day-based motivational
        "Hey $name. New $day, new reach.",
        "$day already, $name? You got this.",
        "Welcome back, $name. Today's chart, today's wins.",
        "Up and at it, $name. $day's a good day to grow.",
        "$name — every $day is a chance to top yesterday.",
        "Let's go, $name. Posts compound.",

        // Time-of-day flavor
        "Good $partOfDay, $name. The data is fresh.",
        "Hi $name. $partOfDay numbers are looking like this.",
        "$partOfDay, $name. Here's what the audience did.",

        // Generic but warm
        "Welcome back, $name. Numbers below.",
        "Hey $name — time for the daily peek.",
        "$name. Today's snapshot.",
        "Here's the latest, $name.",
        "$name, you made it. Here are your numbers.",
    ];

    $chosen = $templates[mt_rand(0, count($templates) - 1)];
    $_SESSION['greeting_text']  = $chosen;
    $_SESSION['greeting_until'] = $now + 3600;  // 1 hour cache
    $_SESSION['greeting_name']  = $name;
    return $chosen;
}
