-- ============================================================
-- Social Media Dashboard — Database Schema
-- Single consolidated schema. Imported by install.php.
-- ============================================================

-- ===== Tracked accounts =====
CREATE TABLE IF NOT EXISTS accounts (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    platform        ENUM('facebook', 'instagram', 'threads') NOT NULL,
    platform_id     VARCHAR(64) NOT NULL,
    name            VARCHAR(255) NOT NULL,
    username        VARCHAR(255) DEFAULT NULL,
    access_token    TEXT DEFAULT NULL,
    token_expires_at DATETIME DEFAULT NULL,
    profile_picture TEXT,
    followers_count INT DEFAULT 0,
    is_active       TINYINT(1) DEFAULT 1,
    is_tracked      TINYINT(1) DEFAULT 0,
    sync_priority   ENUM('high','normal','low') DEFAULT 'normal',
    last_synced_posts        DATETIME DEFAULT NULL,
    last_synced_insights     DATETIME DEFAULT NULL,
    last_synced_demographics DATETIME DEFAULT NULL,
    last_error      TEXT DEFAULT NULL,
    last_error_at   DATETIME DEFAULT NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_platform_id (platform, platform_id),
    INDEX idx_sync_sched (is_active, sync_priority, last_synced_posts),
    INDEX idx_tracked (is_active, is_tracked)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ===== Posts =====
CREATE TABLE IF NOT EXISTS posts (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    account_id      INT NOT NULL,
    platform_post_id VARCHAR(128) NOT NULL,
    post_type       VARCHAR(32),
    permalink       TEXT,
    caption         TEXT,
    media_url       TEXT,
    thumbnail_url   TEXT,
    published_at    DATETIME,
    reach           INT DEFAULT 0,
    impressions     INT DEFAULT 0,
    likes           INT DEFAULT 0,
    comments        INT DEFAULT 0,
    shares          INT DEFAULT 0,
    saves           INT DEFAULT 0,
    video_views     INT DEFAULT 0,
    engagement      INT DEFAULT 0,
    raw_insights    JSON,
    fetched_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_account_post (account_id, platform_post_id),
    INDEX idx_published (published_at),
    INDEX idx_account (account_id),
    FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ===== Daily account-level insights =====
CREATE TABLE IF NOT EXISTS account_insights_daily (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    account_id      INT NOT NULL,
    date            DATE NOT NULL,
    reach           INT DEFAULT 0,
    reach_7d        INT DEFAULT 0,
    reach_28d       INT DEFAULT 0,
    interactions    INT DEFAULT 0,
    views           INT DEFAULT 0,
    viewers         INT DEFAULT 0,
    impressions     INT DEFAULT 0,
    profile_views   INT DEFAULT 0,
    follower_count  INT DEFAULT 0,
    follows         INT DEFAULT 0,
    website_clicks  INT DEFAULT 0,
    -- Used by Monthly Report (paid+organic split, FB primarily):
    --   views_total    = page_impressions          (FB total content impressions)
    --   views_organic  = page_impressions_organic  (FB organic content impressions)
    --   reach_organic  = page_impressions_organic_unique  (FB organic reach)
    -- IG mirrors total values until that platform's paid split is added.
    views_total     INT DEFAULT 0,
    views_organic   INT DEFAULT 0,
    reach_organic   INT DEFAULT 0,
    UNIQUE KEY uniq_account_date (account_id, date),
    FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ===== Audience demographics =====
CREATE TABLE IF NOT EXISTS audience_demographics (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    account_id      INT NOT NULL,
    breakdown_type  ENUM('age', 'gender', 'country', 'city', 'age_gender') NOT NULL,
    breakdown_key   VARCHAR(128) NOT NULL,
    value           INT DEFAULT 0,
    fetched_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_account_breakdown (account_id, breakdown_type, breakdown_key),
    FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ===== Sync log =====
CREATE TABLE IF NOT EXISTS sync_log (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    job_type    VARCHAR(64),
    account_id  INT DEFAULT NULL,
    status      ENUM('success', 'error') DEFAULT 'success',
    message     TEXT,
    items_synced INT DEFAULT 0,
    started_at  DATETIME,
    finished_at DATETIME,
    INDEX idx_type_time (job_type, started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ===== Monthly goals =====
CREATE TABLE IF NOT EXISTS goals (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    account_id  INT NOT NULL,
    month_key   CHAR(7) NOT NULL,
    metric      ENUM('reach','views','interactions','followers') NOT NULL DEFAULT 'reach',
    target      INT NOT NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_acc_month_metric (account_id, month_key, metric),
    FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ===== App settings (key-value, used for branding + Meta token override) =====
-- Recognized keys:
--   org_name         · Organization name
--   dashboard_title  · Sidebar title (default "Social Media Dashboard")
--   user_name        · User display name for greetings
--   logo_path        · Relative URL to uploaded logo
--   admin_email      · Email shown on login for "Forgot password? Contact admin"
--   META_SYSTEM_USER_TOKEN · Optional override of config.php
--   META_BUSINESS_ID · Optional override of config.php
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key   VARCHAR(64) NOT NULL PRIMARY KEY,
    setting_value TEXT,
    updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ===== Dashboard users =====
CREATE TABLE IF NOT EXISTS users (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(64) NOT NULL UNIQUE,
    email         VARCHAR(255) DEFAULT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_login_at DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ===== Reports — auto-generated insights (per platform, per period) =====
-- period_key formats:
--   weekly:  YYYY-MM-WN     e.g. "2026-04-W2"  (W1..W5 within month)
--   monthly: YYYY-MM        e.g. "2026-04"
-- Rows are created on first view of a closed period (or by Monday cron),
-- holding auto-generated text. User edits update insights_text/next_steps_text in place.
-- 'is_edited' flips to 1 once the user touches the row, so the cron / regenerator
-- doesn't overwrite their words.
CREATE TABLE IF NOT EXISTS report_insights (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    report_type     ENUM('weekly','monthly') NOT NULL,
    platform        ENUM('facebook','instagram','threads') NOT NULL,
    period_key      VARCHAR(32) NOT NULL,
    insights_text   TEXT,
    next_steps_text TEXT,
    is_edited       TINYINT(1) DEFAULT 0,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_report (report_type, platform, period_key),
    INDEX idx_lookup (report_type, platform)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
