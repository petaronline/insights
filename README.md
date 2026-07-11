# Social Media Dashboard

A self-hosted PHP dashboard for organic Facebook & Instagram analytics, pulling data from Meta's Graph API.

**By The Hyper Studio.**

---

## What it does

- Tracks daily reach, views, interactions, and follower growth for every Facebook Page and Instagram Business account assigned to your Meta Business Manager
- Compares performance against monthly goals (per-account, per-metric)
- Shows a bento-style dashboard with KPI cards, an animated goal gauge, and a daily activity chart
- Logs every post & reel with engagement metrics, filterable by media type
- Background-syncs data automatically while you browse

---

## Requirements

- **PHP 8.1 or newer**
- **MySQL 5.7+** (or MariaDB 10.3+)
- **PHP extensions:** `pdo_mysql`, `curl`, `gd` or `imagick`
- A **Meta Business Manager account** with at least one Facebook Page and one connected Instagram Business account
- Web hosting with cron (cPanel works perfectly)

---

## Installation

**Step 1.** Upload all files to your domain root (e.g. `public_html/`).

**Step 2.** Make the install directory writable:
```bash
chmod 755 /path/to/installed/dashboard
```

**Step 3.** Visit `https://yourdomain.com/install.php` in your browser.

**Step 4.** Follow the 6-step wizard:
1. **Welcome** — pre-flight system check
2. **Database** — connection details for an empty MySQL database
3. **Schema** — auto-runs all migrations
4. **Admin user** — username, email (for password recovery), password
5. **Branding** — organization name, dashboard title, logo upload
6. **Meta API** — system user token + Business ID (optional, can add later)

**Step 5.** After install completes, **delete `install.php`** for security.

**Step 6.** Set up the cron job (instructions shown at the end of the wizard).

---

## Setting up Meta API access

You need a **System User token** from Meta Business Manager.

1. Go to [business.facebook.com/settings/system-users](https://business.facebook.com/settings/system-users)
2. Create a System User (or use existing one)
3. Click **Add Assets** → assign the Pages & Instagram accounts you want to track
4. Click **Generate Token** with these permissions:
   - `pages_show_list`
   - `pages_read_engagement`
   - `instagram_basic`
   - `instagram_manage_insights`
   - `business_management`
   - `read_insights`
5. Copy the token and paste it into the install wizard (or Settings → API Credentials)
6. Find your **Business ID** under Business Settings → Business Info, paste that too

System User tokens never expire and see every asset in your Business — far better than personal access tokens.

---

## Adding Threads accounts

Threads is supported alongside Facebook & Instagram, but uses a different auth model — each Threads account is connected with its own long-lived (60-day) access token rather than a shared System User token.

**One-time setup (per Meta App):**

1. In your existing Meta app at [developers.facebook.com](https://developers.facebook.com), open **Use cases** and click **Customize** on **Access the Threads API**.
2. Under **Permissions and features**, add `threads_basic` and `threads_manage_insights`.
3. Under **App roles** (or **Threads Testers**), add the Threads handle of every account you want to track.

**Per-account connection:**

1. In the Threads use case settings, scroll to **User Token Generator**.
2. Click **Generate Access Token** next to the Threads handle. Approve in the popup.
3. Copy the long-lived token.
4. In the dashboard, go to **Settings → Threads**, paste the token, and click **Connect Threads account**.

**Schema migration (if upgrading an existing install):**

```sql
-- Run once via phpMyAdmin or mysql CLI:
ALTER TABLE accounts MODIFY platform ENUM('facebook', 'instagram', 'threads') NOT NULL;
```

Or just import `schema_threads.sql` from the project root.

**Token refresh cron** (Threads tokens expire after 60 days):

```
0 4 * * * /usr/local/bin/php /home/yourcpanel/public_html/cron/refresh_threads_tokens.php
```

The script refreshes any token within 10 days of expiring.

**Metric mapping:** Threads insights map to the existing schema columns as follows — `views` → reach + impressions, `likes` → likes, `replies` → comments, `reposts` → shares, `quotes` → saves. The "engagement" total sums all four interaction types.

---

## Cron setup

Add to cPanel → Cron Jobs:

**Schedule:** `*/30 * * * *` (every 30 minutes)
**Command:**
```
/usr/local/bin/php /home/yourcpanel/public_html/cron/auto_sync.php
```

(Replace the path with your actual install path.)

The dashboard also auto-syncs in the background each time you load it, so cron is mostly for keeping data fresh while you're not looking.

---

## File structure

```
.
├── index.php              Main dashboard
├── posts.php              Posts & reels table
├── demographics.php       Audience breakdown
├── accounts.php           Tracked account management + monthly goals
├── settings.php           Branding + API credentials + connected pages
├── sync_log.php           Sync history log
├── login.php / logout.php
├── install.php            First-run setup wizard (delete after install)
├── config.php             Auto-generated by installer
│
├── api/                   AJAX endpoints (sync_now, sync_tick, export)
├── cron/                  Background scripts (auto_sync, sync, fetch_ig_views)
├── includes/              Shared PHP (db, auth, sync_lib, graph_api, etc.)
├── assets/css/            Stylesheet
├── assets/fonts/          Self-hosted TT Norms font
├── uploads/               User-uploaded logo (created by installer)
└── schema*.sql            Database schema + migrations
```

---

## Lost your password?

There's no built-in password reset email. Two options:

**A. Contact admin** — the login page shows a `mailto:` link to whoever's email was used during install.

**B. Manual reset via phpMyAdmin** — generate a bcrypt hash and update the users table:

```bash
php -r "echo password_hash('newpass', PASSWORD_DEFAULT);"
```

Then in phpMyAdmin:
```sql
UPDATE users SET password_hash = '<paste_hash_here>' WHERE username = 'your-username';
```

---

## Customization

Most styling lives in `assets/css/app.css`. Color tokens are CSS custom properties at the top — change `--primary`, `--accent`, `--ink` to re-skin without hunting through the file.

Greeting messages on the dashboard are in `includes/greeting.php` — edit the `$templates` array to change the tone.

Goal gauge animation timings are in `index.php` (search for `gaugeFadeIn`).

---

## Tech stack

- PHP 8.1+ with PDO
- MySQL/MariaDB
- Vanilla JS (no build step)
- Flatpickr for date picker
- Self-hosted TT Norms + Space Grotesk + JetBrains Mono fonts
- Meta Graph API v25.0

---

Built with care. Issues, ideas, or improvements: contact The Hyper Studio.
