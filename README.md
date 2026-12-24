# Alex.bbq

A self-hosted BBQ temperature dashboard for the [Maverick ET-732](https://www.maverickthermometers.com/) wireless thermometer. The app runs on a Raspberry Pi, reads probe temperatures over GPIO, and presents live charts, cook history, and push alerts in the browser.

Built with **Laravel 13**, **Livewire 4**, **Filament 5**, and **Livewire Flux**.

---

## Table of contents

- [Overview](#overview)
- [Screenshots](#screenshots)
- [Features](#features)
- [Architecture](#architecture)
- [Requirements](#requirements)
- [Installation](#installation)
  - [Quick setup (local dev)](#quick-setup-local-dev)
  - [Local development (Laravel Herd)](#local-development-laravel-herd)
  - [Create an admin user](#create-an-admin-user)
  - [Daily backups](#daily-backups)
  - [Database transfers](#database-transfers)
  - [Push notifications](#push-notifications)
- [Configuration](#configuration)
- [Development](#development)
- [Production (Raspberry Pi)](#production-raspberry-pi)
- [Artisan commands](#artisan-commands)
- [Testing](#testing)
- [License](#license)

---

## Overview

Alex.bbq intercepts transmissions from a Maverick ET-732 BBQ thermometer using a radio frequency chip connected to a Raspberry Pi via GPIO. A small C daemon (`maverick`) decodes the wireless signal and writes 
temperature readings to SQLite. The Laravel app displays those readings in real time, stores completed cooks, and can notify you when probe temperatures drift outside your thresholds. The home page shows the active 
cook (or the most recent finished cook) with an interactive temperature chart. Authenticated users can start and stop cooks, manage smokers, configure alerts, and edit past cook details.

---

## Screenshots

Captured from a local install with seeded data (`admin@admin.com` / `password`). Regenerate with `npm run screenshots` (requires [Playwright](https://playwright.dev/) Chromium; set `APP_URL` if not using Laravel Herd).

### Dashboard

The home page shows the active cook when one is running; otherwise it displays the most recent finished cook with chart, legend, and cook notes below the chart card.

| Desktop | Mobile |
|---------|--------|
| ![Dashboard on desktop](docs/screenshots/home-desktop.webp) | ![Dashboard on mobile](docs/screenshots/home-mobile.webp) |

### Login

Email/password and passkey sign-in.

| Desktop | Mobile |
|---------|--------|
| ![Login on desktop](docs/screenshots/login-desktop.webp) | ![Login on mobile](docs/screenshots/login-mobile.webp) |

### Cook history

Browse finished cooks with date, duration, and description preview.

| Desktop | Mobile |
|---------|--------|
| ![Cook history on desktop](docs/screenshots/cooks-desktop.webp) | ![Cook history on mobile](docs/screenshots/cooks-mobile.webp) |

### Cook page

Full chart for a finished cook. Owners can edit readings and notes from the chart (⋮ menu → **Edit Details**).

| Desktop | Mobile |
|---------|--------|
| ![Cook page on desktop](docs/screenshots/cook-view-desktop.webp) | ![Cook page on mobile](docs/screenshots/cook-view-mobile.webp) |

### Statistics

Aggregate cook count, total cook time, and reading totals.

| Desktop | Mobile |
|---------|--------|
| ![Statistics on desktop](docs/screenshots/stats-desktop.webp) | ![Statistics on mobile](docs/screenshots/stats-mobile.webp) |

### Alerts

Configure food and BBQ probe temperature thresholds and notification cooldown.

| Desktop | Mobile |
|---------|--------|
| ![Alerts on desktop](docs/screenshots/alerts-desktop.webp) | ![Alerts on mobile](docs/screenshots/alerts-mobile.webp) |

### Smokers

Manage smoker names used when starting cooks.

| Desktop | Mobile |
|---------|--------|
| ![Smokers on desktop](docs/screenshots/smokers-desktop.webp) | ![Smokers on mobile](docs/screenshots/smokers-mobile.webp) |

---

## Features

### Live monitoring

- **Real-time temperature chart** — Food and BBQ probe readings plotted over time with Chart.js.
- **WebSocket updates** — Live cooks refresh automatically via [Laravel Reverb](https://laravel.com/docs/reverb) and Laravel Echo.
- **Live cook timer** — Elapsed time since the first reading for in-progress cooks.
- **Start / stop recording** — Start a new cook from the dashboard; stopping finalizes the cook and ends probe recording.
- **Cook Simulator** – Simulate cooking with realistic generated probe readings for testing on your computer.

### Cook management

- **Cook history** — Browse finished cooks with date, title, and description preview.
- **Cook descriptions** — Write detailed notes with stylized text, lists, links, and image gallery attached to each cook.
- **Individual cook pages** — Share the full chart, duration, and description (with image gallery) for any finished cook.
- **Smoker tracking** — Associate cooks with named smokers; archive or restore smokers as needed.

### Interactive charts

- **Pinch / scroll zoom** — Explore finished cooks on mobile (pinch) or desktop (Ctrl+scroll); reset zoom returns to the full timeline.
- **Finished cook editing** — Delete individual readings, ranges of points, or add notes to specific timestamps (owner only).
- **Desktop & mobile accessible** — Edit chart points on any device.
- **Touch-friendly selection** — Drag to select a range of points on mobile.

### Alerts & notifications

- **Temperature thresholds** — Set min/max ranges for food and BBQ probes.
- **Alert frequency** — Configurable cooldown (1, 3, 5, 10, or 15 minutes) to avoid notification spam.
- **Web push notifications** — Browser push alerts when temperatures go out of range during a live cook.

### Authentication & security

- **Email + password login** — Laravel Fortify.
- **Passkeys (WebAuthn)** — Passwordless sign-in support.
- **Password reset** — Standard forgot-password flow.
- **Profile & appearance settings** — Update account details and theme preferences.

### Progressive Web App

- Installable as a standalone app for quick access from phone, tablet or desktop while tending the smoker.

### Statistics

- **Total cook time** — Aggregate duration across all recorded cooks (`/stats`).

---

## Architecture

```
┌─────────────────┐ 433MHz RF chip ┌──────────────────┐
│ Maverick ET-732 │ ─────────────► │     maverick     │  (C daemon, GPIO)
│   transmitter   │                └────────┬─────────┘
└─────────────────┘                         │ writes readings
                                            ▼
                                   ┌──────────────────┐
                                   │  SQLite database │
                                   └────────┬─────────┘
                                            │
                                            ▼
                                   ┌──────────────────┐
                                   │  Laravel app     │  Livewire + Filament UI
                                   └────────┬─────────┘
                                            │ WebSockets
                                            ▼
                                   ┌──────────────────┐
                                   │  Laravel Reverb  │  live chart updates
                                   └────────┬─────────┘
                                            │
                                            ▼
                                   ┌──────────────────┐
                                   │  Browser / PWA   │
                                   └──────────────────┘
```

| Component | Role |
|-----------|------|
| `maverick.c` | Reads GPIO pin 15, decodes ET-732 RF packets, inserts readings via Artisan |
| `maverick.sh` | Start/stop/status wrapper for the daemon (uses `sudo` on the Pi) |
| `maverick-fake.sh` | Local dev substitute — runs `php artisan maverick:simulate` instead of hardware |
| `MaverickService` | PHP interface to start/stop the daemon and finalize active cooks |
| `LiveCookBroadcast` | Pushes chart update events over Reverb |
| `TemperatureAlertService` | Evaluates probe readings and sends web push notifications |

---

## Requirements

### Application

| Dependency | Version |
|------------|---------|
| PHP | 8.4.1+ with the current Composer lock file |
| Composer | 2.x |
| PHP GD | PNG and FreeType support, with DejaVu Sans Bold or Arial Bold installed |
| Node.js | 20.19+ on Node 20 or 22.12+ for Vite (local builds only) |
| SQLite | 3.x (default database) |

### Local development

- [Laravel Herd](https://herd.laravel.com/) (recommended) or any PHP 8.4.1+ environment with a web server

### Raspberry Pi requirements

- [Raspberry Pi OS](https://www.raspberrypi.com/software/) Trixie, network access and a user with sudo privileges
- BCM GPIO 15 available for the receiver, unless you skip Maverick
- A Cloudflare-managed hostname and a remotely managed Cloudflare Tunnel. The installer can install the connector on the Pi.

See [Production (Raspberry Pi)](#production-raspberry-pi) for the installation commands.

## Installation

### Quick setup (local dev)

> **Raspberry Pi?** Skip this section — use [Production (Raspberry Pi)](#production-raspberry-pi) instead.

From the project root on your Mac or PC:

```bash
composer setup
```

This runs, in order:

1. `composer install`
2. Copies `.env.example` → `.env` (if missing)
3. Creates `database/database.sqlite` (if missing)
4. `php artisan key:generate`
5. `php artisan reverb:configure --local` — generates `REVERB_APP_*` credentials and confirms local WebSocket defaults
6. `php artisan webpush:configure` — generates `VAPID_*` keys for browser push notifications
7. `php artisan migrate --force`
8. `php artisan storage:link` — symlink `public/storage` for cook description images and other public uploads
9. `php artisan pwa:generate`
10. `npm install`
11. `npm run build`

The defaults in `.env.example` target `php artisan serve` at `http://127.0.0.1:8000` with Reverb on port `8080`. No Herd or other hosting is required.

Seed the default admin account (optional but recommended for first login):

```bash
php artisan db:seed
```

Then start the development environment:

```bash
composer dev
```

This launches four processes concurrently:

- `php artisan serve` — web server at `http://127.0.0.1:8000`
- `php artisan reverb:start` — WebSocket server for live chart updates
- `php artisan pail` — log tail
- `npm run dev` — Vite hot reload

Open **http://127.0.0.1:8000** (or `http://localhost:8000` — both origins are allowed in local dev).

If you have Laravel Herd installed but are using `php artisan serve`, keep `APP_URL=http://127.0.0.1:8000` in `.env`. Vite only enables Herd TLS when `APP_URL` uses a `*.test` host.

### Local development (`php artisan serve`)

If you are not using [Laravel Herd](#local-development-laravel-herd), the defaults in `.env.example` are already set for:

```bash
php artisan serve              # http://127.0.0.1:8000
php artisan reverb:start --port=8080
```

Ensure your `.env` matches the URL you open in the browser (origin checks use `APP_URL`):

```env
APP_URL=http://127.0.0.1:8000
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
```

Browsing at `http://localhost:8000` while `APP_URL` uses `127.0.0.1` works out of the box in local dev; Reverb allows both origins automatically.

**Common symptoms when these do not match:**

- Browser DevTools shows a WebSocket attempt, but Reverb logs no connections (wrong port/scheme or rejected origin).
- Fake cook readings appear in the database but the chart does not update (Laravel is broadcasting to the wrong host/port — check `storage/logs/laravel.log` for “Live cook broadcast failed”).

Restart `php artisan serve` and `php artisan reverb:start` after changing `.env`.

If you already ran `composer setup` with an older `.env.example`, repair local defaults without rotating credentials:

```bash
php artisan reverb:configure --local
```

Then restart `php artisan serve` and `php artisan reverb:start`.

**Verify the full pipeline:**

1. Fake maverick is running — `storage/logs/maverick-fake.log` should log new readings every ~12 seconds after starting a cook.
2. Laravel is broadcasting — when a reading is logged, Reverb’s terminal should show activity on the `cooks` channel. If not, check `storage/logs/laravel.log` for `Live cook broadcast failed`.
3. The browser is subscribed — DevTools → Network → WS → Frames should show `LiveCookUpdated` events with `"type":"reading"`. The `data` field is a JSON **string**; the frontend parses it before refreshing the chart. A WS status of `101` only means the socket connected, not that events are flowing.

If readings appear in `storage/logs/maverick-fake.log` and WS frames show `LiveCookUpdated` but the chart stays frozen, rebuild frontend assets so the broadcast handler includes the JSON parse fix:

```bash
npm run build
```

Hard-refresh the browser (or unregister the service worker once) after rebuilding.

### Local development (Laravel Herd)

1. Clone the repository into your Herd sites directory (e.g. `~/Herd/alexbbq`).
2. Run `composer setup` and `php artisan db:seed`.
3. Open `https://alexbbq.test` (or your Herd domain).
4. In local mode (`APP_ENV=local`), the app automatically uses `maverick-fake.sh`, which simulates probe readings — no Raspberry Pi required.

**Reverb (live WebSocket updates):**

Set client connection settings in `.env` (see `.env.example` for the full local example). Application credentials are generated by `composer setup`:

```env
APP_URL=https://alexbbq.test
REVERB_HOST=alexbbq.test
REVERB_PORT=8080
REVERB_SCHEME=https
```

Then start Reverb:

```bash
php artisan reverb:start --port=8080
```

Reverb connection settings are injected at runtime (no `VITE_REVERB_*` build variables needed).

### Create an admin user

For local development, seed a default account once. The Pi installer handles this automatically when the users table is empty.

```bash
php artisan db:seed
```

| Field | Value |
|-------|-------|
| Email | `admin@admin.com` |
| Password | `password` |

Change the password after first login. Registration is disabled — this is intended as a single-user or small household deployment.

### Daily backups

The Pi installer enables `alexbbq-backup.timer` at 03:00 Pi local time. A missed run starts after boot. The service runs [Spatie Laravel Backup](https://spatie.be/docs/laravel-backup/v10/introduction) as the app owner and rotates dated archives after a successful backup. To run or inspect a backup from the app directory with PHP ZIP and SQLite enabled, use:

```bash
php artisan bbq:backup --isolated=1
php artisan backup:list
sudo systemctl list-timers alexbbq-backup.timer
sudo journalctl -u alexbbq-backup.service -n 30
```

The timer checks for changes every day. Each disk keeps the **10 most recent distinct states**. An unchanged run skips ZIP creation and upload. The check covers cooks, readings, smokers, account data, settings, passkey credentials, push subscriptions and the contents of referenced images. Sessions, cache entries, temporary login tokens and passkey usage timestamps are ignored.

- Run `php artisan bbq:backup --force --isolated=1` to refresh the current state even when unchanged. Once the new archive succeeds, cleanup removes the older copy of that state. Returning to a previous state also refreshes its position in the history.
- Use `bbq:backup` for manual runs. Spatie’s underlying `backup:run` bypasses change detection. Older ZIPs without fingerprints count separately until rotated out.
- An archive older than a day stays healthy if its fingerprint matches the current data. A missing archive or an older archive with outstanding changes fails monitoring. Check the timer’s journal separately for missed runs.
- Each disk is checked independently. If B2 fails, retry the same command. An up-to-date local archive is skipped and B2 gets the latest state. ZIP timestamps are UTC.

Spatie writes backup logs to a dedicated stderr channel. Manual runs show progress in your terminal and scheduled runs appear in the service journal. The installer uses filesystem access control lists (ACLs) for the app owner and `www-data` on logs, framework caches and SQLite runtime files. New logs and SQLite journals inherit access. You can run backups from your existing SSH session without joining the web server group.

Keep **both directories** under `storage/app/backups/` together. Set `BACKUP_PATH` to an absolute private path writable by the app owner to use a different location. Refresh cached configuration after changing it.

- `snapshots/` holds verified dated ZIPs containing `database.sqlite`, including committed WAL changes and an index of photos referenced by cook descriptions.
- `images/` holds one private copy per unique photo, named by its SHA-256 digest. Deleting a live photo leaves the backup intact. Spatie’s `backup:clean` rotates ZIPs only. Shared photos are retained indefinitely and excluded from the size shown in `backup:list`.

Copy the entire backup directory to secure off-device storage. A backup on the same SD card cannot protect against card failure. Keep credentials and `.env` separately. For a single portable file use the admin download below.

#### Backblaze B2 in production

Backblaze is optional. The installer and local development require no B2 credentials. Create a **private** B2 bucket and a bucket-restricted application key with permission to list, read, write and delete files for archive rotation. Use the [S3-compatible region](https://www.backblaze.com/docs/cloud-storage-use-the-aws-sdk-for-php-with-backblaze-b2) from the bucket endpoint. For example, `s3.us-west-002.backblazeb2.com` uses `us-west-002`.

The Pi installer adds missing B2 settings to the production `.env` with backups disabled by default. Fill in the four empty fields before enabling B2. Use a different prefix per installation so cleanup stays isolated.

```dotenv
B2_BACKUPS_ENABLED=true
B2_REGION=us-west-002
B2_BUCKET=your-private-bucket-name
B2_KEY_ID=your-application-key-id
B2_APPLICATION_KEY=your-application-key
B2_PREFIX=bbq
```

Use the **Bucket Name** shown on the B2 Buckets page for `B2_BUCKET`. The 24-character hexadecimal Bucket ID, bucket URL and S3 endpoint are different values. Periods are allowed. The app lowercases the bucket name for S3-compatible access (for example, `Alex.bbq` becomes `alex.bbq`). Use just the region portion of the endpoint for `B2_REGION`. The installer preserves existing values, so correct any old settings in `.env` before retrying.

After installing Composer dependencies, run as the app owner:

```bash
php artisan config:cache
php artisan bbq:backup --isolated=1
php artisan backup:list
```

Verify both disks and check `bbq/snapshots/` and `bbq/images/` in B2. Only `APP_ENV=production` with B2 enabled registers the disk. The daily job saves the local ZIP first, uploads missing photos by content hash, then publishes the B2 ZIP. A cloud failure leaves the local copy in place and fails the job. Check the service journal and retry after fixing connectivity. Existing historical ZIPs are not backfilled. Review B2 lifecycle rules for older file versions and avoid expiring images needed by retained snapshots.

For recovery, download the dated ZIP. With B2 enabled the restore can retrieve missing photos from B2 and verifies their hashes. On a local machine copy the matching `images/` folder manually. To stop cloud backups, disable `B2_BACKUPS_ENABLED` and refresh the configuration cache. Existing objects remain in the bucket.

#### Recover a daily backup

Place the shared `images/` directory under the destination app’s backup path. Extract just `database.sqlite` from the chosen trusted ZIP into a private temporary directory. From the app directory run:

```bash
php artisan bbq:restore /private/path/database.sqlite
```

The restore verifies each referenced image before committing the records. The destination must have no active cook. If the snapshot captured a cook in progress, add `--finish-active` to close the restored copy at its last reading (or its start time if it had no readings). Remove the extracted database after verification.

### Database transfers

Open **Settings → Database** as the database administrator (user ID 1 by default, configurable with `DB_ADMIN_USER_ID`). Each action requires your current password. Only import trusted files. Keep SQLite snapshots private because they include credentials and session data.

- **Download database** creates a consistent SQLite snapshot, including committed writes in the WAL. Avoid copying the live SQLite file directly.
- **Restore database** replaces accounts, settings, passkeys, push subscriptions, smokers, cooks and readings. Use matching table layouts and finish any active cook on both installations first. Check that the configured admin ID belongs to the intended person in the backup. Sign in with the restored password afterward. Passkeys may be tied to the original domain.
- **Download a cook** exports a finished cook as JSON. **Import a cook** adds a new copy under your account, including readings and notes. It matches a smoker by name or creates one. Repeated imports create additional copies.

Both formats include referenced cook photos. SQLite snapshots store them in a backup-only table and cook JSON embeds them as base64. Imports write independent copies under `storage/app/public/cooks/descriptions` and use site-relative image URLs. Run `php artisan storage:link` if this directory is not served. Older backups require the original photos to already exist locally. Missing or invalid attachments cancel the transfer. Web uploads are limited by PHP and the app (128 MiB for SQLite and 8 MiB for JSON).

#### Pull production over SSH

Connect to the home network or WireGuard. From the local project root, substitute your SSH destination and run these commands with SQLite installed on both machines.

```bash
snapshot=$(bash deploy/pull-database.sh pi@bbqpi.local) &&
php artisan bbq:restore "$snapshot"
```

The helper reads `/var/www/alexbbq/database/database.sqlite` through SQLite’s backup API and removes the temporary remote copy. It retrieves referenced images over SSH and embeds them locally. The restore command asks for confirmation. You can also use it for files larger than PHP allows.

Both restore methods save the previous local database in `storage/app/database-backups/` before replacing records in a transaction. They retain local migrations and schema, clear database sessions, reset tokens and caches, and leave `.env` unchanged. To undo a restore, run `php artisan bbq:restore storage/app/database-backups/<previous-file>.sqlite`. Remove old private backups when no longer needed.

### Push notifications

`composer setup` generates `VAPID_PUBLIC_KEY` and `VAPID_PRIVATE_KEY` automatically (`webpush:configure`). Ensure `VAPID_SUBJECT="${APP_URL}"` is set in `.env` (default in `.env.example`).

To rotate keys manually:

```bash
php artisan webpush:configure --force
```

Use `--show` to print keys without writing them. The package also ships `webpush:vapid` if you prefer that command.

Enable push notifications from **Alerts** in the app after signing in.

---

## Configuration

The minimal `.env.example` covers local setup. The Pi installer adds production settings. Optional overrides include the following.

| Variable | Description |
|----------|-------------|
| `APP_URL` | Public URL of the app (required for passkeys and push) |
| `APP_TIMEZONE` | Display timezone for cook timestamps (default: `America/New_York`) |
| `DB_CONNECTION` | Database driver (default: `sqlite`) |
| `BROADCAST_CONNECTION` | Set to `reverb` for live updates |
| `REVERB_APP_*` | Reverb application ID, key, and secret (required for live updates) |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | Browser WebSocket connection (public URL; port `443` on Pi behind Caddy) |
| `REVERB_ALLOWED_ORIGINS` | Comma-separated hostnames for WebSocket Origin checks (defaults to `APP_URL` host; full URLs are normalized) |
| `REVERB_SERVER_*` | Server-side Reverb process (default `127.0.0.1:8080` over HTTP; Pi sets `8081` for Caddy) |
| `VAPID_*` | Web push notification keys |
| `MAVERICK_SCRIPT` | Override path to start/stop script |
| `MAVERICK_BINARY` | Path to the compiled `maverick` binary (default: project root) |
| `MAVERICK_USE_SUDO` | Whether `maverick.sh` runs via `sudo` (default: `true` on Pi, `false` for fake) |
| `MAVERICK_PHP` | PHP CLI binary for `maverick-fake.sh` / `maverick-artisan.sh` when auto-detection fails |
| `MAVERICK_FAKE_INTERVAL` | Seconds between simulated readings (default: `12`) |
| `MAVERICK_FAKE_BBQ_TARGET` | Simulated pit temperature target °F (default: `225`) |
| `PWA_*` | PWA manifest overrides (`PWA_DESCRIPTION`, `PWA_THEME_COLOR`, `PWA_SHORT_NAME`, etc.; see `config/pwa.php`) |
| `CLOUDFLARE_*` | Direct hosting uses these settings for DDNS and writes the DNS token to a Caddy systemd drop-in. Omit them for tunnels. |

---

## Development

### Fake Maverick simulator

When `APP_ENV=local`, starting a cook automatically launches the fake maverick daemon (`maverick-fake.sh`). You do not need to run the simulator manually during normal development.

For debugging only:

```bash
php artisan maverick:simulate
```

Or via the wrapper script:

```bash
./maverick-fake.sh start   # background
./maverick-fake.sh status
./maverick-fake.sh stop
```

### Linting

```bash
composer lint        # fix style with Laravel Pint
composer lint:check  # check only
```

### Building assets

```bash
npm run dev    # development with HMR
npm run build  # production build
```

Keep the production Vite bundle in `public/build/` so the Pi can run without Node.js. Composer publishes the Filament and Livewire assets on install. Edit `resources/logo/logo-source.png` and run `npm run pwa:assets` to refresh the icons and startup images.

The Pi installer and `composer setup` run `php artisan pwa:generate`. It uses GD to render one startup image at a time from `public/pwa-icon-512.png`, the app name and the configured background color. Linux users need `fonts-dejavu-core` (installed automatically on the Pi). Unchanged images are skipped. Run `php artisan pwa:generate --force` to rebuild all images. The generator and the page template share `resources/data/pwa-splash-screens.json`. For a new screen size, add its media query and an `apple-splash-WIDTH-HEIGHT.png` filename using physical pixels, then regenerate the images.

### README screenshots

Requires a running app with seeded data and Playwright Chromium:

```bash
npx playwright install chromium   # first time only
APP_URL=https://alexbbq.test npm run screenshots
```

Optional env vars: `SCREENSHOT_EMAIL`, `SCREENSHOT_PASSWORD`, `SCREENSHOT_COOK_ID` (defaults: `admin@admin.com`, `password`, and a finished cook id from your database).

---

## Production (Raspberry Pi)

Use the same installer on a **Pi Zero 2 W with either 32-bit or 64-bit Raspberry Pi OS Trixie**. Cloudflare Tunnel is the default. For an existing Pi, see [Migrate an existing installation](#migrate-an-existing-installation).

### Fresh install

Log in as the project owner with sudo access. Reserve BCM GPIO 15 for the receiver. Choose a Cloudflare-managed hostname and use it in place of `bbq.example.com` below.

```bash
sudo apt update
sudo apt install -y git
sudo git clone --depth 1 --single-branch --branch main https://github.com/produktive/alexbbq.git /var/www/alexbbq
cd /var/www/alexbbq
```

### Cloudflare Tunnel

1. In Cloudflare, open **Networking → Tunnels**. Create a [remotely managed Cloudflared tunnel](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/get-started/create-remote-tunnel/) or select your existing tunnel. The connector must run on the same Pi as Alex BBQ.
2. For a new connector, copy just the token from Cloudflare’s Linux installation command. Keep it secret. The installer handles installation, so you can skip running that command separately.
3. Run the following from the project root, substituting your public hostname.

```bash
sudo DOMAIN=bbq.example.com ./deploy/install-pi-production.sh
sudo systemctl is-active cloudflared
grep '^http://' /etc/caddy/Caddyfile
```

Run the **Verify locally** command printed by the installer and check for HTTP 200. Use the same port for the Cloudflare route. The installer keeps the installed Caddy port when available. Otherwise it tries 8080, skips Reverb on 8081, then checks 8082 through 8180. For example, if Pi-hole occupies 8080, the origin will normally be `http://127.0.0.1:8082`. The Caddyfile shown above identifies the selected port after installation.

To request a specific free port, run `sudo DOMAIN=bbq.example.com CADDY_PORT=9000 ./deploy/install-pi-production.sh`. The installer rejects occupied ports, 8081 and values outside 1024–65535. If the origin changes, update the tunnel route in Cloudflare.

The installer reuses an existing `cloudflared.service`. Otherwise it installs [Cloudflare’s apt package](https://pkg.cloudflare.com/), prompts privately for the tunnel token and stores it in `/etc/cloudflared/alexbbq.token` with mode 0600. For unattended setup, supply `TUNNEL_TOKEN_FILE=/path/to/private/file` after `sudo`. The service reads the token through a systemd credential. Keep it out of the project and Laravel’s `.env`.

The installer also sets up PHP, Composer, SQLite, Laravel, Caddy, Reverb and the receiver. The Pi uses the committed frontend assets. Skip npm and `composer setup`. Expect `active` for the connector. Check that Cloudflare shows the tunnel as **Healthy**.

**First login** — If the users table is empty, the installer creates `admin@admin.com` with password `password`. Restrict public access while setting up the site and change the password under **Settings → Security** before opening access.

### Publish the hostname

#### 1. Configure the application route

In **Networking → Tunnels**, select the tunnel, then **Routes → Add route → Published application**. Edit the existing route if you already created one.

| Field | Example |
|---|---|
| Subdomain | `bbq` |
| Domain | `example.com` |
| Path | Leave blank |
| Service type | **HTTP** |
| URL | `127.0.0.1:<selected port>` (for example `127.0.0.1:8082`) |
| HTTP Host Header | Leave unset to preserve the public hostname |

Use one route for the dashboard and live WebSockets. Enable HTTPS redirects at Cloudflare for this hostname. Visitors use HTTPS. The HTTP connection between the connector and Caddy stays on the Pi. Reverb listens privately on port 8081.

#### 2. Create the proxied CNAME manually

Copy the **Tunnel ID** from **Networking → Tunnels**. Use the tunnel UUID, not the connector ID or secret token.

Open your domain in Cloudflare and go to **DNS → Records → Add record**. [Create the CNAME manually](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/routing-to-tunnel/dns/) using the values below. If the correct proxied CNAME already exists, keep it. Remove conflicting A or AAAA records for this hostname only when ready to switch.

| Field | Value |
|---|---|
| Type | CNAME |
| Name | `bbq` for this example |
| Target | `<TUNNEL-UUID>.cfargotunnel.com` using the **Tunnel ID** |
| Proxy status | Proxied |
| TTL | Auto |

Select **Save**.

#### 3. Verify public access

Test `https://bbq.example.com/up`, then verify login and live readings. No DDNS, public IP tracking or inbound port forwarding is required. On another network, reconnect the Pi to the internet.

### Change the tunnel hostname

For a Pi using the installer’s tunnel configuration, choose a time between cooks. Confirm you can log in with a password because passkeys are tied to the old hostname.

1. Add the new published application route on the existing tunnel using the current HTTP service and port (check `grep '^http://' /etc/caddy/Caddyfile`) and preserve the Host header. Manually create or update the proxied CNAME for the new hostname using the same tunnel ID. Changing an existing record redirects its traffic.
2. Run the following on the Pi, substituting the new hostname.

   ```bash
   cd /var/www/alexbbq
   sudo ./deploy/change-domain.sh bbq.example.com
   curl -I https://bbq.example.com/up
   ```

3. Check for HTTP 200, sign in and verify live updates. Register passkeys and push notifications again, and reinstall the PWA if used. Retire the old route and DNS record once verified.

The command updates `.env` and the installed Caddyfile, refreshes Laravel configuration, reloads Caddy and restarts Reverb. It saves private backups under `/var/backups/alexbbq/` and rolls back if a service update or local health check fails. Cloudflare changes are manual. To revert after a successful local change, run the command with the previous hostname and restore its route and DNS record.

### Migrate an existing installation

Back up the database, `.env` and custom service files before updating. Plan for brief downtime while changing the origin. From the updated checkout, run the [tunnel installer](#cloudflare-tunnel) with your existing public hostname and original app owner. If necessary, set `APP_USER` explicitly.

- If the existing tunnel points to `https://127.0.0.1:443`, keep that route until the installer switches Caddy. After the local health check succeeds, edit the same route to **HTTP** with the loopback URL printed by the installer. Clear the old **Origin Server Name** override. Keep the hostname, tunnel and CNAME.
- The installer preserves SQLite and an existing app key. It clears the app's DNS credentials, removes the old installer-generated Caddy token drop-in and removes the standard DDNS cron entry for this checkout and user. Check `crontab -l` for custom jobs. Previously installed custom Caddy binaries and package diversions remain in place.
- After public verification, retire only router forwards and DNS API tokens dedicated to the old setup. Keep the tunnel token and connector active.

### Direct hosting

Use `HOSTING_MODE=direct` on every run to retain the older public-IP setup. Free ports 80 and 443 for Caddy and forward HTTPS to the Pi. The direct installer disables Apache if present. Create the hostname's A record pointing to your public IPv4 address. Have the zone ID and a [Cloudflare DNS token](https://github.com/caddy-dns/cloudflare#configuration) with **Zone → DNS → Edit** and **Zone → Zone → Read** ready.

```bash
sudo HOSTING_MODE=direct DOMAIN=bbq.example.com ./deploy/install-pi-production.sh
```

Enter the DNS token and zone ID when prompted. For a static IP, add `SKIP_DDNS=1` after `sudo`. Caddy still needs the token for DNS certificate validation.

### Moving from the former v3 history

The new `main` branch starts with a clean snapshot. For an existing Pi, back up the checkout and stop any active cook before switching. Preserve `.env`, the SQLite database and uploaded files. The following commands keep the checkout in place. Run as the app owner and resolve any local changes first.

```bash
cd /var/www/alexbbq
git status --short
git fetch origin refs/heads/main:refs/remotes/origin/main
git switch -c main --track origin/main
```

If a shallow clone only tracks `v3`, run `git remote set-branches origin main` before fetching. If a local `main` already exists, rename it first with `git branch -m main previous-main`. Rerun the installer with your original hosting options to generate ignored assets. Keep `HOSTING_MODE=direct` if you still use direct hosting.

### Retry an installation

From the existing checkout, run as the project owner:

```bash
cd /var/www/alexbbq
git switch main
git pull --ff-only origin main
```

If an earlier run stopped before changing ownership and the checkout still belongs to root, run `sudo chown -R "$(id -un)":www-data /var/www/alexbbq` first. Run the installer command for your chosen hosting mode above. Omitting `HOSTING_MODE` selects tunnel mode.

Retries preserve SQLite and a nonempty `APP_KEY`, reuse an active, enabled tunnel connector and check the receiver source, Makefile and linked GPIO library before rebuilding. Composer, migrations and configuration caching still run. Back up data, `.env` and custom service files before updating a live system. A partial pigpio installation can stay in place on Trixie.

### Automatic selection and overrides

| Component | How the installer chooses |
|---|---|
| PHP | Installs the distribution CLI, then matching extensions and FPM. The current lock file requires PHP 8.4.1 or later. If you set `PHP_VERSION` (for example, `8.4`), the default `php` command must use that version. |
| Maverick | Uses libgpiod when apt offers version 2 or newer. Otherwise it tries pigpio packages and then a C library build. Pi 5 requires libgpiod 2. Override with `GPIO_BACKEND=gpiod` or `GPIO_BACKEND=pigpio` on compatible boards. |
| Caddy (tunnel) | Uses distribution Caddy on loopback without the Cloudflare DNS plugin. |
| Caddy (direct) | Uses `dpkg --print-architecture` and `uname -m`. A Zero 2 W uses ARMv7 for 32-bit userspace, even with a 64-bit kernel, and ARM64 for 64-bit userspace. The original Zero W uses ARMv6. |
| App owner | Defaults to the user invoking sudo. Set `APP_USER` to an existing account when running directly as root. |
| DDNS (direct) | Updates the A record matching the hostname. Set `CLOUDFLARE_DNS_RECORD` to target another record or `SKIP_DDNS=1` to skip cron setup. |

Pass options after `sudo`. For example, `sudo SKIP_MAVERICK=1 ./deploy/install-pi-production.sh` skips the receiver build. Use `SKIP_CADDY=1` if you manage the reverse proxy yourself. Direct mode still prompts for the hostname and Cloudflare DNS token.

### Verify the installation

From the project root, substitute your public hostname in the last command:

```bash
php_version="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
sudo systemctl is-active caddy "php${php_version}-fpm" reverb
./deploy/verify-reverb.sh
curl -I https://bbq.example.com
```

Expect three `active` lines. Only direct hosting needs `caddy list-modules | grep -Fx dns.providers.cloudflare`. Reverb listens on `127.0.0.1:8081` behind Caddy. To test the receiver, start a cook from the dashboard with the transmitter on and check `storage/logs/maverick.log`. Maverick starts with a cook.

### Troubleshooting and individual services

| Symptom | Action |
|---|---|
| Hostname does not resolve | Check the proxied CNAME and Tunnel ID in [Publish the hostname](#publish-the-hostname). |
| Tunnel offline or HTTP 502 | Check `sudo journalctl -u cloudflared -n 50 --no-pager` and the local health check. Confirm the service is HTTP on the selected Caddy port and the connector is on the Pi. |
| Direct hosting — Caddy reports `Illegal instruction` or lacks the Cloudflare module | Run `sudo ./deploy/install-caddy-armv6.sh` followed by `sudo systemctl restart caddy`. The historical script name covers all supported architectures. Use the same steps to upgrade the plugin binary. Apt maintains the service files. |
| Direct hosting — Caddy reports an empty API token | Check `/etc/systemd/system/caddy.service.d/cloudflare.conf`. After editing, run `sudo systemctl daemon-reload` and `sudo systemctl restart caddy`. |
| Port 80 or 443 is busy | Identify the listener with `sudo ss -ltnp`. Manage Caddy with systemd to avoid starting a second instance. |
| Backup reports a permission error | Rerun the installer as the original app owner. Check permissions with `getfacl storage/logs/laravel.log database/database.sqlite`. Run Artisan as the app owner. |
| B2 reports `NoSuchBucket` or a likely bucket ID | Use the bucket name and matching region in `.env`, run `php artisan config:cache`, then retry `php artisan bbq:backup`. A successful local snapshot will be skipped on retry. |
| B2 reports access denied | Verify the application key ID, application key and permissions for listing, reading, writing and deleting within the configured bucket and prefix. |
| SQLite is read-only | Check that `www-data` can write both `database/` and `database/database.sqlite`. Preserve the database and its journal files. |
| Uploaded images return 404 | Run `php artisan storage:link` from the project root if `public/storage` is missing. |
| Receiver fails on Trixie | Check that GPIO 15 is free and `apt-cache policy libgpiod-dev` shows a 2.x candidate. Rerun with `sudo GPIO_BACKEND=gpiod ./deploy/install-pi-production.sh`. |
| Legacy pigpio needs repair | On compatible boards, run `sudo FORCE_PIGPIO_BUILD=1 ./deploy/install-pigpio.sh` and then `make -B GPIO_BACKEND=pigpio`. Set `PIGPIO_BUILD_JOBS=1` on the sudo command to limit build parallelism. |

To reinstall only Reverb, run `sudo ./deploy/install-reverb-service.sh`. For direct hosting only, to reinstall the DDNS cron job as the current project owner, run `sudo APP_USER="$(id -un)" ./deploy/install-cloudflare-ddns.sh`.

---

## Artisan commands

| Command | Description |
|---------|-------------|
| `reverb:configure` | Generate `REVERB_APP_*` credentials in `.env` when empty |
| `pwa:generate` | Create or refresh the iOS splash PNGs with PHP GD |
| `storage:link` | Create `public/storage` symlink for cook description images and other public uploads |
| `webpush:configure` | Generate `VAPID_*` keys in `.env` when empty (included in `composer setup`) |
| `maverick:simulate` | Generate fake probe readings (local dev) |
| `app:import-legacy-data` | Import data from Alex.bbq v1 SQLite database |
| `cook:sync-ended-at` | Backfill `ended_at` timestamps from reading data |
| `cook:evaluate-alerts` | Manually evaluate temperature alerts for a reading |
| `alerts:diagnose` | Check alert configuration and VAPID setup |
| `app:normalize-cook-descriptions` | Convert legacy cook descriptions to RichEditor HTML |
| `app:normalize-legacy-reading-times` | Convert legacy local timestamps to UTC |
| `app:prune-cook-description-images` | Remove orphaned cook description image files |
| `webpush:vapid` | Generate VAPID keys for push notifications |

---

## Testing

```bash
composer test   # Pint check + Pest feature tests
npm test        # Vitest unit tests (chart zoom helpers)
```

`composer test` clears config cache, runs Pint in check mode, and executes the Pest test suite.

CI runs lint and test workflows on push (see `.github/workflows/`).

---

## Project origins

Alex.bbq grew out of [eightywon/maverick](https://github.com/eightywon/maverick). The current application is maintained independently.

## License

This project is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
