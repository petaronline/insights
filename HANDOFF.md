# Insights Platform — Handoff Notes

PHP social-media analytics platform pulling Instagram / Facebook / Threads via
the Meta Graph API (v25.0), with a manual X (Twitter) CSV import path. Serbian
betting-brand content (1xBet Srbija).

## Install on a new server
1. Unzip the project to your web root (keep the folder layout).
2. **Create `config.php`** — it is intentionally NOT in this bundle (it holds
   live DB credentials). Copy `config.SAMPLE.php` → `config.php` and fill in DB
   host/name/user/pass and any Meta/Threads app credentials.
3. Run `install.php` once to create the schema (see `schema.sql`).
4. Requirements: PHP 8.x with `mbstring` and `pdo_mysql`. MySQL/MariaDB.
5. Set up cron (see "Known issues" — the post-sync cron is the weak point):
   - `cron/sync_smart.php` — posts + insights (the important one)
   - `api/sync_tick.php` — lightweight account-insights tick

## Reports (all under the Reports tab, as subtabs)
- **Weekly**, **Monthly** — pre-existing.
- **Content Log** (`reports_content_log.php`) — one row per post across FB/IG/
  Threads for the selected date range. Auto-classifies Вид/Type and Рубрика/
  Format. Exports CSV (UTF-8 BOM, opens in Excel).
- **Content Log w/ X** (`reports_content_log_x.php`) — same, plus a CSV upload
  field for an X native export. X posts are parsed and merged in-memory with the
  Meta posts. Stateless (nothing stored; re-upload each period).
- **Traffic** (`reports_traffic.php`) — per-network, per-month matrix (metrics =
  rows, months = columns). Network picker (FB/IG/Threads, no X). 6 or 12 months.
  Per-metric on/off toggles; the Excel export respects the toggles via a
  `metrics_shown` URL param.

## Shared libraries
- `includes/content_log_lib.php` — X CSV parser, row merge/sort, and the
  Type/Format auto-classifier (Serbian keyword rules; best-guess, never blank).
- `includes/report_lib.php` — all metric aggregation, including the Traffic
  helpers (`traffic_month_metrics`, `traffic_metric_catalogue`).
- `api/export.php` — all CSV export types: posts, accounts, demographics,
  daily_insights, content_log, content_log_x, traffic.

## ER / ERR formulas — IMPORTANT (these were a source of bugs)
Standardized so all three reports agree (verified May: ER 6.50%, ERR 1.77%):
- **ER (by view)** = interactions ÷ views × 100   (straight)
- **ERR (by reach)** = interactions ÷ reach × 100 ÷ posts   (per-post divisor)
- The ERR reach denominator is the **plain summed reach** (NOT the 28-day rolling
  reach, NOT organic-only). Traffic displays 28-day rolling reach in the Reach
  *row* but uses plain summed reach for the ERR *denominator*. Monthly was fixed
  to add the ÷ posts divisor and use `reach_for_err` (plain reach).

## Meta API notes
- Graph API v25.0. Do NOT migrate deprecated metrics until Meta officially
  cuts over (user's standing instruction). Old reach/impression metrics are
  being phased out around June 2026; when they go dark the symptom is reach/
  views silently reading 0 (per-metric failures are caught and skipped).
- **Instagram media: `impressions` is gone — use `views`.** Deprecated in v22+.
  `sync_lib.php` now requests `views` and writes it into the `impressions`
  column (and `video_views`). The report's "Показы/Impressions" for IG = views.
  There's a fallback to `views,reach` if the full insights call errors.

## Auto-classifier (Content Log Type/Format)
- Serbian Latin keyword rules, diacritic-normalized. Best-guess, never blank.
- Type: Awareness by default; Performance if odds/betting language.
- Format priority: Reel/GIF (post_type) → Polls (#anketa, "Ko po vama…?") →
  Odds (kvota/koeficijent) → Promo (bonus/registracija) → Stats (scores) →
  News (transfers/ugovor/zvanično) → Humor (#humor) → Info (fallback).
- KNOWN WEAK SPOTS: transfer-news mentioning "ugovor" can mis-tag as Promo;
  result recaps often fall into the Info catch-all. Obvious cases are reliable;
  nuanced ones need manual correction. Do NOT key betting detection off the
  permalink — the account handle is "1xBet_Srbija" and that caused a bug where
  every post was tagged Odds/Performance.

## Open / not-yet-built
- **Agency Monthly report** — the 4-row (Insta/FB/X/Threads) summary with
  Views / ER / ERV / # of product posts. SCOPED, NOT BUILT. ER definitions now
  settled (use the standardized formulas above). "Product post" rule still
  needs final confirmation (Type=Performance, or Format ∈ {Odds, Promo}).

## Known issues (server-side, not code)
- **Auto-sync / cron**: user reports sync only runs when the Sync button is
  pressed, and nothing synced after ~May 18 automatically. The button works
  because it runs in the browser session. `api/sync_tick.php` only does
  account-level insights, NOT posts — posts come only from `cron/sync_smart.php`.
  Check cPanel → Cron Jobs that `sync_smart.php` is still scheduled and look at
  its last output. Likely an expired token, disabled cron, or tmp/ permission
  issue. This is unresolved and is a server/runtime problem, not a code bug.

## Build / dev conventions
- Lint PHP with `php -l`. Requires php-cli + php-mbstring in the dev container.
- CSV exports use a UTF-8 BOM so Excel opens them cleanly. Preview tables show a
  comma decimal (Serbian locale, e.g. 1,77%); CSV exports use a dot (1.77%).
- `config.php` is never shipped in bundles — keep the server's own copy.
