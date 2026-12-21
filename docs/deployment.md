# Installation and update

Orbitra is optimized for a quick start without complex environment setup. It is built on a lightweight **PHP + SQLite + Nginx** stack — no separate DB server (no ClickHouse, Redis or MySQL).

## System requirements

Orbitra stores everything in a single SQLite file, so it needs significantly less RAM than ClickHouse-based trackers and runs on the cheapest VPS plans.

**Basic (required):**

- **CPU:** 1 vCPU (x86_64)
- **RAM:** 1 GB (2 GB recommended)
- **Disk:** 20 GB SSD
- **OS:** Ubuntu 22.04 through 26.04, or Debian 12 / 13
- A clean server without a control panel; root/sudo access

**Sizing by traffic volume (a guideline):**

| Clicks per day | RAM | CPU | Disk |
|---|---|---|---|
| up to ~1,000,000 | 1–2 GB | 1–2 vCPU | 20 GB SSD |
| ~1,000,000 – 5,000,000 | 2–4 GB | 2 vCPU | 40–80 GB SSD |
| 5,000,000+ or heavy reporting during peaks | 4 GB+ | 4 vCPU | 80 GB+ SSD |

The CPU column follows from the load test (~2.5 ms of CPU per click). Disk depends mostly on how much click history you keep, not on the click rate.

> ✅ **Verified in practice:** Orbitra runs stably on a **2 vCPU / 2 GB RAM / 20 GB SSD** VPS (Ubuntu 24.04) with light traffic — a convenient and inexpensive starting point. The upper rows of the table are headroom for higher traffic, not a hard requirement.

> 📈 **Measured, not guessed.** In our [load test](https://orbitra.link/blog/load-test/) on a **2 vCPU / 7 GB** server with a **3.9-million-click** database, Orbitra handled **480 clicks per second with zero errors** (p99 182 ms), and no click was lost. That is roughly **40 million clicks per day at peak rate**. One million clicks a day averages about 12 clicks per second, so even a 10× spike uses a quarter of that capacity. The ceiling on 2 vCPU is ~550–600 clicks/s, and it is set by CPU, not by SQLite locks: a write spool queue absorbs lock contention, so overload slows responses down but does not drop clicks.

> 💡 **Why lower requirements than Keitaro?** Keitaro stores clicks in ClickHouse + Redis + MySQL, and its RAM requirements grow steeply with volume (up to 64 GB). Orbitra keeps everything in one SQLite file in WAL mode, with no separate database server to feed. **Where a ClickHouse-based tracker is genuinely stronger:** a cluster of several tracker servers writing to one database, and very heavy reports over months of tens of millions of rows while peak traffic is running. Heavy reports share the server with click processing (in the test, a reports page refreshed every 2 s lowered the ceiling to ~320 clicks/s).

> 💡 When installing on a 1 GB RAM server, add 1–2 GB of swap: building the frontend (Vite) is the most memory-hungry step. The tracker itself runs fine on 1 GB.

## Quick Automatic Installation (Production)

The fastest and proper way to launch the project on a server is the built-in installer.

1. Make sure you have a "clean" Linux server (Ubuntu 22.04+ or Debian 12+).
2. Run the command as root/sudo:
   ```bash
   wget -O orbitra-install.sh https://raw.githubusercontent.com/fenjo26/Orbitra.link/main/install.sh && bash orbitra-install.sh
   ```
   The download is a separate step on purpose: with `wget -qO- … | bash`, a failed
   download silently pipes emptiness into bash, and the installation "completes"
   without a single line of output. This way it stops at `&&`, and wget reports the reason.
3. The script installs Nginx, a current PHP (8.5, falling back to 8.4 from the Ondřej Surý repository; if that is unavailable too — the distro one), SQLite, downloads the frontend code and sets up HTTPS certificates.

> **First sign-in:** there is no "default" account. After installation, open `http://<your-domain>/admin.php` — on first run Orbitra starts the initial setup wizard, where you create your own administrator (login ≥ 3 characters, password ≥ 8 characters, time zone and language).

### Panel access by IP

The panel is always available at the server address — `http://<ip>/admin.php` — no matter how many domains you bind and which of them you later delete. This is handled by a catch-all block that Orbitra puts first in the Nginx config; certificates are issued via `certbot certonly --webroot`, so Certbot does not rewrite the config.

`https://<ip>/admin.php` works too, but with a browser warning: Let's Encrypt does not issue certificates for bare IPs, so a self-signed one is used.

If the panel still stops responding — for example, the Nginx config was edited by hand — rebuild it from the database:

```bash
sudo php /var/www/orbitra/cli/nginx_sync.php
```

The command also repairs Certbot renewal configs left over from the previous issuing method and generates a self-signed certificate. **After updating from a version below 0.9.6.4, run it once.**

### What the installer sets up

- Nginx, PHP-FPM (the pool is sized from the amount of RAM, `fastcgi_read_timeout 180s`), SQLite, Composer with SHA-256 verification.
- The code in `/var/www/orbitra`, owned by `www-data`.
- Its own postback key.
- The Sypex Geo City database (free, no key). If the server could not reach sypexgeo.net, the installation still completes, and the database can be added later in **⚙ → Geo Databases**.
- SSL and nginx helpers with argument validation (`cli/server_setup.sh`).
- Crons: click spool, postback queue, Web Push, rotation auto-optimization, Telegram polling, SSL issuance, cost import, IP ranges, geo databases. Full table in [Architecture](architecture.md#background-tasks).
- MCP server dependencies, if npm is present on the server.
- Opens 80/443 in ufw if it is enabled.

Not installed automatically: retention-based cleanup (`cli/cleanup_cron.php`, see [Administration](administration.md#retention-periods)), the postback monitor, and source URL checks.

Re-running the installer on a live server is safe: it updates PHP, configs and crons without touching data.

Panel security settings after installation — a custom panel path, access by IP, two-factor sign-in — are covered in [Administration](administration.md).

## Docker (all in one container)

The image `ghcr.io/fenjo26/orbitra` carries the same stack the installer puts on a server — nginx, PHP-FPM 8.4, cron with every background worker, Certbot — supervised inside one container. Needs a Linux server with Docker and the Compose plugin, ports 80 and 443 free.

```bash
mkdir orbitra && cd orbitra
curl -fsSLO https://raw.githubusercontent.com/fenjo26/Orbitra.link/main/docker-compose.yml
docker compose up -d
docker compose logs orbitra | grep "postback key"   # your private postback key
```

Then open `http://<server-ip>/admin.php` and create the first administrator, as after the installer.

- **Data** — database, landings, offers, uploads, geo databases, logs and Let's Encrypt certificates — lives in the `orbitra-data` volume (`/data` in the container). The image holds only code: removing and recreating the container loses nothing.
- **Updating**: `docker compose pull && docker compose up -d`. The *Update* button in the panel does not apply in Docker and says so. Database migrations run on start.
- **Domains and SSL** work as on a bare server: park a domain in the panel, the container rewrites its nginx config and issues the certificate itself.
- **Visitor IPs**: the compose file uses host networking (`network_mode: host`), so the tracker sees the real visitor IP. Published ports instead of host networking can make every click look like it comes from the Docker gateway (`172.17.0.1`) — then geo, cloaking and uniqueness stop working. On Docker Desktop (macOS / Windows), for a look around only, swap `network_mode` for the commented `ports:` block.
- **Backup**: stop the container and copy the volume, e.g. `docker run --rm -v orbitra_orbitra-data:/data -v "$PWD":/b debian tar czf /b/orbitra-data.tgz -C /data .`
- **Tags**: `latest` and the version (`2.5.8`, `2.5`) follow releases; `main` follows every push to the main branch.
- Build it yourself from the repository: `docker build -t orbitra .`

## Updating PHP

### Security advisory: CVE-2026-109618 / CVE-2026-109619 (October 2026)

Two critical unauthenticated RCE vulnerabilities in PHP itself ("php2shell", CVSS v4.0 9.2, public exploit) were patched upstream on 2026-10-21. Fixed releases: **8.5.12, 8.4.27, 8.3.36, 8.2.35**. A tracker is an internet-facing PHP app, so every web-facing interpreter must be patched. The panel shows a red banner on the dashboard until the running PHP reports one of these versions (or newer).

- **PHP 8.2–8.5, unpatched:** `NEEDRESTART_MODE=a apt install -y --only-upgrade 'php8.X-*'` (replace X with your branch), then restart PHP-FPM and the web server (`systemctl restart php8.X-fpm nginx`). Paste-safe by design: the `-y` flag removes the `Continue? [Y/n]` confirmation (paste a multi-line block and the NEXT line gets read as the answer — apt aborts), and `NEEDRESTART_MODE=a` answers the Ubuntu 22.04+ "which services to restart" dialog automatically. Do **not** use a bare `apt upgrade 'php*'`: apt expands the glob to every php-named package in the archive and aborts on conflicts before upgrading anything. Distro builds may carry the fix backported without reaching the version number — check `apt changelog php8.X-fpm | grep 109618` before assuming you are exposed.
- **PHP 8.1 or older:** the branch is EOL and will never receive the fix. Upgrade via the installer path below (`sudo bash install.sh` installs PHP 8.5 alongside and switches everything over).
- If PHP was installed by a hosting panel (ispmanager etc.), update it from that panel.

### Routine upgrade

Ubuntu 22.04 / Debian 12 / Ubuntu 24.04 ship PHP 8.1 / 8.2 / 8.3 out of the box — these versions no longer receive security updates (8.1 and 8.2 are EOL; 8.3 gets only security fixes until the end of 2027). Orbitra v1.5.10 runs on all of them, but a fresh install or a server upgrade should start from PHP 8.4+.

**The simplest path is to re-run the installer** (it is idempotent and supports upgrading over an existing installation):

```bash
sudo bash /var/www/orbitra/install.sh
```

The installer adds the current PHP builds repository (ondrej/php on Ubuntu, packages.sury.org on Debian), installs PHP 8.5 (falling back to 8.4) alongside the old one, switches the `php` CLI alternative (used by crons and Composer), rewrites the Nginx config to the new FPM socket, applies the pool settings and restarts the services. The old PHP version stays installed but stops serving traffic; you can remove it after checking, if you like.

**Manual (Ubuntu):**

```bash
sudo add-apt-repository -y ppa:ondrej/php && sudo apt-get update
sudo apt-get install -y php8.5-fpm php8.5-cli php8.5-sqlite3 php8.5-curl php8.5-mbstring php8.5-xml php8.5-zip php8.5-intl php8.5-bcmath
sudo update-alternatives --set php /usr/bin/php8.5
sudo bash /var/www/orbitra/install.sh   # switches nginx/FPM/crons to the new version
```

**Manual (Debian):**

```bash
. /etc/os-release
curl -fsSL https://packages.sury.org/php/apt.gpg | sudo gpg --dearmor --yes -o /usr/share/keyrings/deb.sury.org-php.gpg
echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ ${VERSION_CODENAME} main" | sudo tee /etc/apt/sources.list.d/php-sury.list
sudo apt-get update
sudo apt-get install -y php8.5-fpm php8.5-cli php8.5-sqlite3 php8.5-curl php8.5-mbstring php8.5-xml php8.5-zip php8.5-intl php8.5-bcmath
sudo update-alternatives --set php /usr/bin/php8.5
sudo bash /var/www/orbitra/install.sh
```

After the update, check: `php -v` shows 8.4/8.5, the panel opens, *Logs → System log* has no `postback.php database error` entries, and the worker ping in the postback queue settings is fresh. When updating via the button, the panel will warn by itself if the server stays on PHP < 8.4.

## One-time server step after updating (1.6.0+)

The "Update" button in the panel runs as the web user and cannot modify
sudoers. Servers installed before 1.6.0 need a single run of
`cli/server_setup.sh` as root after updating — the panel will show a banner with the command:

```bash
curl -fsSL https://raw.githubusercontent.com/fenjo26/Orbitra.link/main/cli/server_setup.sh -o /tmp/orbitra-server-setup.sh \
  && sudo ORBITRA_REF=main bash /tmp/orbitra-server-setup.sh
```

The banner's own command pins your version's release tag and falls back to `main`
when that tag is not on GitHub; the command above is the same thing straight from `main`.

The script is downloaded from the release tag, not from `/var/www/orbitra` (that directory
belongs to the web user, and root must not execute files the web user
can rewrite). It replaces the old sudo rules (`certbot` with any
arguments, and `cp` into `sites-available` — either one could let the web user
gain root) with helpers that validate arguments, installs the click queue
cron and writes the version to `/etc/orbitra/server-setup-version`. Running it
again is safe. `install.sh` calls the same script, so new
installations get the same thing.

## Server setup v3: the cron package (background workers)

Minimal cloud images can ship **without the cron package**, and every
background worker — click spool, WAL checkpoints, postback/CAPI queue, SSL,
geo updates, cost aggregation — is a line in the web user's crontab. The
field report behind this step was a standard install where
`crontab: command not found` had silently left every scheduling step a NOTE,
and not a single background task had run since installation; the panel could
only say "the checkpoint has not run for over 5 minutes".

Since the release carrying `SERVER_SETUP_VERSION=3`, `install.sh` installs
`cron` itself (a failure there is fatal, and the web user's crontab is
verified to contain the spool worker before the install reports success).
Existing servers get the same through the banner: the panel re-shows the
one-time server-setup command until the script (now also installing cron,
enabling the service and verifying the crontab) reports v3. The update
button can never do this part — it runs as the web user and cannot install
packages.

To check a server by hand: `command -v crontab` must answer,
`crontab -u www-data -l` must list `cli/click_spool_cron.php`, and
`systemctl is-active cron` must say `active`. The panel's *System status*
shows all three (the "Background tasks (cron)" row), and the
`var/cache/wal_checkpoint.json` heartbeat appears within a minute of the
cron actually running.

The banner is not a one-shot either: it comes BACK whenever the panel can
prove the background tasks are broken — the cron package gone, the spool
line missing from the crontab, the service down, or a heartbeat that never
appeared past a 15-minute grace window after the last setup run — even on a
server whose setup marker already says v3, because the in-panel update can
never reinstall a package. A server that merely rebooted (heartbeat briefly
stale, cron healthy) does not trigger it.

## Long sustained load: when the database log compacts (2.0.2)

Under a sustained write burst the write-ahead log (WAL) grows **on purpose**:
during load the writes are almost pure log appends, and folding a
gigabyte-scale log mid-load is exactly what stalls clicks — the mon201 load
stand caught a ~10 s writer pause that way. The checkpoint loop is three
tiers (`core/wal_policy.php`):

1. While the log is ≤ 1 GB — cheap zero-wait restarts, the everyday behavior
   that keeps the log small at moderate traffic.
2. Past 1 GB the log folds only at a **quiet moment**: growth under 2 MB/s on
   average over the last 10 s. The `-wal` file itself shrinks (TRUNCATE)
   only when the log is nearly still — under 0.2 MB/s.
3. A **forced fold** exists for disk-space safety alone: when the log passes
   50% of the partition's free space, or free space drops below 2 GB. Web
   requests never truncate the log — only the cron worker does.
4. A **disk-space divert** (2.1): when the same risk condition fires and the
   forced fold cannot converge under sustained load, the cron worker creates
   `var/cache/wal_divert`. Clicks go to the spool file instead of the
   database — the log stops growing, folds in one passive pass, the flag
   lifts and the spool replays in chunks (gated by the WAL size, so a large
   backlog drains over multiple ticks without re-triggering the divert).
   Postbacks for spooled clicks do not expire while the spool is non-empty.
   **Known degradation:** while clicks are in the spool, uniqueness and
   debounce checks cannot see them — a returning visitor during the divert
   is counted as unique. This is deliberate: the alternative is losing the
   disk and every click with it.

**Limitation:** with a background above ~50 unique clicks/s (≈ 2 MB/s of log
growth) after a peak, the log compacts only when traffic subsides or when
the space guard fires — until then the `-wal` file keeps the peak's size on
disk. While traffic continues the file is simply reused from the start, so
it costs no extra space; it is only disk *occupancy* that stays high.

*System status* shows the log size against free disk space, warns once the
log passes 10% of free space, and marks a big log that is waiting for a
quiet moment to fold.

## After updating to 1.8.4: nginx hardening (October 2026 advisories)

Nothing to run on the server: the update itself regenerates the nginx vhost
without the `alias` directive and reloads nginx (through the same verified
path a domain save uses). What remains is the **operating system** half of
the October 2026 advisories — the nginx package itself (rated up to CVSS
9.2), the kernel and the CA trust store — which only the operator can
update:

```bash
apt update && NEEDRESTART_MODE=a apt upgrade -y   # Debian/Ubuntu; dnf upgrade on the RHEL family
systemctl reload nginx
reboot                                             # loads the fixed kernel
nginx -v                                           # fixed: 1.31.7+ mainline / 1.30.6+ stable
```

Distro builds may backport the fix without bumping the version — check with
`apt changelog nginx`. The dashboard shows a dismissible banner until the
running nginx reports a fixed version (when a shell is available to read it).
The tracker is not affected by the PostgreSQL / Redis / Node.js items of the
same digest: it runs PHP + SQLite and ships no Node.js on the server.

## After updating to 1.8.3: session recordings for whole sites

Nothing to run on the server. The update adds the [campaign-level session recordings](session-recordings.md) with the *One click per visit* visit gluing and the consent mode, all **off by default** — click statistics and recordings change only where you switch them on yourself. No cron to add: cleanup still rides the incoming recordings.

## After updating to 1.8.2: browser check

Nothing to run on the server. The update adds the [browser check](browser-check.md) but leaves it **off** on an existing install, so routing doesn't change by itself. Admins see a one-time banner on the dashboard: *Turn on soft mode* switches it on, *Learn more* opens Settings → Bots, *Not now* hides the banner (the mode can be changed in Settings → Bots at any time). A fresh installation starts in soft mode.

## Update integrity

- `composer.phar` is not kept in the repository: the installer downloads the version pinned in `install.sh` (`COMPOSER_VER`) and verifies `COMPOSER_SHA256`; a mismatch stops the installation. An already existing `/var/www/orbitra/composer.phar` is used as is.
- The panel (`frontend/dist`) is built on the release machine and committed: the server never runs `npm install` / `npm run build`, and the working copy stays clean after installation.
- Release tags should be signed (`git tag -s`) so that updating from the panel pulls verifiable code.

## Local Development (React & PHP Server)

If you plan to modify the frontend source code (`React`) and the tracker's visual part, you will need a local PHP + Vite setup.

### Part 1: Starting the Backend API
Open a first terminal and start the built-in PHP server with the router:

```bash
cd Orbitra
php -S localhost:8080 router.php
```
*This server will handle API requests and redirects.*

### Part 2: Starting the Frontend (Vite)
Open a second terminal, install the npm packages and start the dev server:

```bash
cd Orbitra/frontend
npm install
npm run dev
```

Then open `http://localhost:5173` in your browser. All API requests from the frontend are automatically proxied (via the `vite.config.js` proxy) to `http://localhost:8080/api.php`, which avoids CORS and session issues in development mode.

## Building the panel

Only needed if you change the panel code:

```bash
cd Orbitra/frontend
npm run build
```

The build lands in `frontend/dist/`, which is committed to the repository — the server takes the ready-made panel via `git pull` or an update from the panel and builds nothing itself.

## Telegram bot

Connecting and operating modes — [Telegram bot](telegram.md).
