# Backend

**English** · [Deutsch](README.de.md)

Self-hosted backend of the **JustWeird Tracking Platform** for standard shared web hosting (no Composer, Node.js, or SSH required). The system is currently under development and designed to keep hardware requirements low.

## Requirements

- **PHP:** 64-bit, version `>= 8.2` and `< 9.0` (extensions: `pdo_mysql`, `json`, `mbstring`, `fileinfo`, `tokenizer`, `ctype`; `zip` additionally for online updates)
- **Database:** MySQL / MariaDB
- **Cron job:** PHP CLI task on your hosting provider (for automatic track derivation and cleanup)

## Installation & Initial Setup

1. Extract `backend-vVERSION.zip` from the releases and upload all files (including `.htaccess` and `BUILD.json`, using FTP **binary mode**) into your web directory.
2. Open the URL of the web directory in your browser — the installer starts automatically.
3. Fill in **Installation**: environment (`Production` or `Development`), public base URL (without `index.php`), and sender email address.
4. Fill in **Database**: server (prefilled from the base URL), port (`3306`), database name, user, password, table prefix (`tp_`), and optionally *“Drop existing tables if present”*.
5. Create the **first operator account** (password at least 12 characters), accept the terms and privacy notice, and submit. The installer locks itself automatically afterward.

## Cron Job (Track Derivation & Cleanup)

Uploads store raw positions immediately. Tracks are derived exclusively via **PHP CLI** using `cron.php` — calling it over HTTP intentionally returns `404`.

- **Hosting panel (e.g., Plesk):** Task type **“Run a PHP script”**, script path `<webroot>/cron.php`, PHP `8.2`–`8.5`, schedule `* * * * *` (every minute) or `*/5 * * * *` (every 5 minutes). Arguments are optional.
- **Crontab example:**
  ```cron
  */5 * * * * /usr/bin/php /path/to/backend/cron.php --max-points=5000
  ```
- **Options (optional):** `--max-points=1..5000` (default: `5000`), `--locale=de|en` (default: `de`, output language only), `--db-host=HOST` (otherwise read from `config/runtime.php`).
- **Notes:** Max. 30 seconds per run; concurrent runs are safe via database locks. Always store logs outside the web root.
- **Automatic cleanup:** When idle, `cron.php` permanently removes deleted tracks (`invalid`, including their orphaned raw positions), superseded tracks (`superseded`), and obsolete operational data (expired sessions, tokens, rate limits, conflicts, completed commands, and finished jobs) after **90 days** by default. Configurable under **System → Configuration** (`0` disables cleanup); active tracks and positions are never deleted.
- **Exit codes:**
  - `0` — OK (remaining work may continue in the next run)
  - `1` — Error in PHP version, `config/runtime.php`, DB connection, or pending migrations
  - `2` — At least one job failed or was excluded due to corrupted data
  - `3` — Backend update active (maintenance lock)

## Update

1. Open **System update** in the operator area.
2. Upload the matching update ZIP (`backend-vSOURCE-auf-TARGET-update.zip`).
3. Start the update and run through all displayed steps until completion.

## Devices & USB Flasher

- Devices can be created directly with an optional device token (`dvt_...`) or configured later in device settings.
- The **USB Flasher** link in the header (`assets/flasher/`) opens the [Browser / USB Flasher](../flasher/README.md) in a new tab.

## Screenshots

![Track view in the backend](screenshot-tracks.png)
