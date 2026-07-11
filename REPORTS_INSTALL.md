# Reports module — install notes

## Files

**New:**
- `reports.php`, `reports_weekly.php`, `reports_monthly.php` (root)
- `includes/report_lib.php`
- `api/report_save_insight.php`
- `cron/snapshot_weekly.php`, `cron/snapshot_monthly.php`

**Modified:** `includes/header.php`, `assets/css/app.css`, `schema.sql` (auto-creates table on first use)

## Cron jobs

```
# Weekly — every Monday at 06:00 (snapshot last week)
0 6 * * 1 /usr/bin/php /full/path/to/dashboard/cron/snapshot_weekly.php >> /var/log/dashboard_weekly.log 2>&1

# Monthly — on the 1st of each month at 07:00 (snapshot last month)
0 7 1 * * /usr/bin/php /full/path/to/dashboard/cron/snapshot_monthly.php >> /var/log/dashboard_monthly.log 2>&1
```

## Formulas

### Weekly Report
- `ER by View   = (Interactions / Views) × 100`
- `ER by Reach  = (Interactions / Reach) × 100 / Posts` (per-post)
- `New Followers = SUM of daily 'follows' (gross new follows)`

### Monthly Report
- `ER by Views = (Interactions / Organic Views) × 100`  (no post divisor)
- `ER by Reach = (Interactions / Organic Reach) × 100`  (no post divisor)
- `New Followers = SUM of daily 'follows'`
- Threads excluded from monthly (FB + IG only).
- Total/Organic Views and Total/Organic Reach mirror each other until the FB sync is extended to capture organic-specific metrics (`page_impressions_organic`, `page_impressions_organic_unique`).
