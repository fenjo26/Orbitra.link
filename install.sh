#!/bin/bash
# Orbitra Tracker Auto-Installer
# Supported OS: Ubuntu 22.04+ / Debian 12+ (20.04 and Debian 11 ship only PHP 7.4)
# Root privileges required (sudo)

set -e

# Leave the caller's directory before anything else. Re-running the installer
# from inside /var/www/orbitra (a natural thing to do) leaves the shell in a
# directory that the previous run deleted and re-created, and git refuses to
# clone from a vanished cwd: "Unable to read current working directory",
# then "Failed to download repository" at step 3/5.
cd / 2>/dev/null || true

echo "======================================================="
echo "       Starting Orbitra Tracker Installation           "
echo "======================================================="

# Check for root
if [ "$EUID" -ne 0 ]; then
  echo "ERROR: Please run this script as root (use sudo)"
  exit
fi

# Pinned Composer. composer.phar is no longer committed to the repository, so
# the installer provisions it itself: it downloads exactly this version from
# getcomposer.org and refuses to continue unless the sha256 matches. Both
# values come from getcomposer.org/download/<ver>/ (the checksum is published
# next to the phar as composer.phar.sha256sum); bump them together.
COMPOSER_VER="2.10.3"
COMPOSER_SHA256="7a2d379d5b8ffdaa028580ef26494c36d2feef4b178d3dd1473a4dbc5e17c8d6"

# ---------------------------------------------------------------------------
# First-boot package-lock guard.
#
# A freshly provisioned image boots straight into its own upgrade: both
# apt-daily.timer and apt-daily-upgrade.timer are Persistent=true, so a machine
# with no previous run stamp fires them within minutes of its first boot, and
# the unattended-upgrade they start holds /var/lib/dpkg/lock-frontend for as
# long as that first full upgrade takes. Waiting is not enough on its own — a
# real install sat through apt's ten-minute wait and still died with "Could not
# get lock /var/lib/dpkg/lock-frontend ... held by process N (unattended-upgr)".
#
# Three details decide whether this works, each one learned from a failed run:
#   * the TIMERS have to be stopped first. Stopping only the service lets the
#     timer start it again a minute later — which is exactly what happened: the
#     wait found nothing to wait for, and apt met the upgrade right afterwards.
#   * apt-daily-upgrade.service is KillMode=process, so `systemctl stop` signals
#     the wrapper script only and leaves the unattended-upgrade child — the
#     process that actually holds the lock — running. It has to be signalled by
#     name, not through the unit.
#   * SIGTERM, never SIGKILL. unattended-upgrade answers SIGTERM by finishing
#     the dpkg call in flight and exiting; killing it outright orphans a dpkg
#     that still holds the inner /var/lib/dpkg/lock (so the lock is not even
#     released) and can leave the package database half-configured.
# ---------------------------------------------------------------------------

# Belt to the braces below: every apt call in this script — and in any re-run —
# waits for the lock instead of failing outright. Understood by apt since
# 1.9.11, which is older than every release this installer supports.
echo 'DPkg::Lock::Timeout "600";' > /etc/apt/apt.conf.d/99orbitra-lock-wait

APT_TIMERS_STOPPED=""

# Automatic security updates are switched off for the length of the install
# only. cleanup_tmp further down calls this too, so the timers come back on
# every exit path, successful or not.
restore_apt_timers() {
    [ -n "$APT_TIMERS_STOPPED" ] || return 0
    systemctl start $APT_TIMERS_STOPPED >/dev/null 2>&1 || true
    APT_TIMERS_STOPPED=""
}
trap restore_apt_timers EXIT

# PID holding any apt/dpkg lock, nothing when all four are free. Reads
# /proc/locks rather than fuser or lsof — minimal images ship neither, and apt,
# the one way to install them, is the very thing that is blocked. Matching the
# lock file's inode also beats guessing process names: it sees whoever holds
# the lock, whatever that process happens to be called.
apt_lock_holder() {
    local f ino pid
    for f in /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock \
             /var/lib/apt/lists/lock /var/cache/apt/archives/lock; do
        [ -e "$f" ] || continue
        ino=$(stat -c %i "$f" 2>/dev/null) || continue
        # "1: POSIX ADVISORY WRITE 2803 fe:00:688134 0 EOF" — the PID is the
        # field before the device:inode one. A blocked lock adds a "->" column,
        # so the fields are found by pattern rather than counted.
        pid=$(awk -v ino="$ino" '{ for (i = 2; i <= NF; i++) if ($i ~ ("^[0-9a-f]+:[0-9a-f]+:" ino "$")) { print $(i-1); exit } }' /proc/locks 2>/dev/null)
        if [ -n "$pid" ] && [ "$pid" != "0" ]; then
            echo "$pid"
            return 0
        fi
    done
    return 1
}

if [ -d /run/systemd/system ] && command -v systemctl >/dev/null 2>&1; then
    for apt_unit in apt-daily.timer apt-daily-upgrade.timer; do
        if systemctl is-active --quiet "$apt_unit" 2>/dev/null; then
            if systemctl stop "$apt_unit" >/dev/null 2>&1; then
                APT_TIMERS_STOPPED="$APT_TIMERS_STOPPED $apt_unit"
            fi
        fi
    done
    # --no-block: apt-daily-upgrade.service is TimeoutStopSec=900, and a plain
    # stop would sit here for up to fifteen minutes waiting for a unit whose
    # child gets signalled below anyway.
    systemctl stop --no-block apt-daily.service apt-daily-upgrade.service unattended-upgrades.service >/dev/null 2>&1 || true
fi

LOCK_PID="$(apt_lock_holder || true)"
if [ -n "$LOCK_PID" ]; then
    echo "  > A first-boot system update is holding the package lock. Asking it to finish (up to 5 minutes)..."
    WAITED=0
    while [ -n "$LOCK_PID" ] && [ "$WAITED" -lt 300 ]; do
        LOCK_NAME="$(cat /proc/$LOCK_PID/comm 2>/dev/null || echo 'a package process')"
        case "$LOCK_NAME" in
            dpkg*)
                # dpkg is never signalled: interrupting it mid-transaction is
                # how a package database ends up broken. A single dpkg call is
                # seconds, so waiting it out costs nothing.
                : ;;
            unattended-upgr*|apt.systemd*)
                # Signalled by PID, and only when the holder is the automatic
                # updater: a lock held by a human's own apt session, or by
                # anything else, is waited out instead of being killed. Re-sent
                # periodically rather than once, so an upgrade that started
                # after the timers were stopped is caught as well.
                # `pkill -f` is deliberately not used here — it matches command
                # lines, and a command line that mentions unattended-upgrade
                # (this installer's own, piped from a shell, for instance) would
                # make the script kill its own parent.
                if [ $((WAITED % 30)) -eq 0 ]; then
                    kill -TERM "$LOCK_PID" 2>/dev/null || true
                    pkill -TERM -x unattended-upgr >/dev/null 2>&1 || true
                fi ;;
            *)
                # A human's apt/apt-get, or something unidentified: never
                # signalled. apt's own lock timeout covers this case.
                : ;;
        esac
        if [ $((WAITED % 15)) -eq 0 ] && [ "$WAITED" -gt 0 ]; then
            echo "  > ...still waiting for $LOCK_NAME (pid $LOCK_PID), ${WAITED}s"
        fi
        sleep 5
        WAITED=$((WAITED + 5))
        LOCK_PID="$(apt_lock_holder || true)"
    done
    if [ -n "$LOCK_PID" ]; then
        echo "  > Still locked after 5 minutes. Carrying on — apt waits as well;"
        echo "    if this run does fail, simply run the installer again."
    else
        echo "  > Package lock released."
    fi
fi

# An upgrade that stopped mid-action can leave dpkg half-configured; a no-op
# when nothing was interrupted, and it unblocks apt when something was.
dpkg --configure -a >/dev/null 2>&1 || true

# --- Third-party PHP repositories: only where they publish this release -------
# ondrej/php and packages.sury.org lag new distribution releases by months
# (Ubuntu 26.04 "resolute" had no ondrej build at release). add-apt-repository
# writes the source anyway, the next `apt-get update` then fails on a 404
# Release file and `set -e` ends the install at step 1/5. So: probe the
# Release file before adding a repository, and drop a source left behind by an
# earlier run once its Release is confirmed missing — otherwise a re-run dies
# at the very first `apt-get update`.
ORBITRA_CODENAME="$( . /etc/os-release 2>/dev/null; echo "${VERSION_CODENAME:-}" )"
ORBITRA_PPA_URL="https://ppa.launchpadcontent.net/ondrej/php/ubuntu"
ORBITRA_SURY_URL="https://packages.sury.org/php"

# 0 = Release published, 1 = confirmed missing (404), 2 = could not tell.
php_repo_state() {
    local code
    [ -n "$ORBITRA_CODENAME" ] || return 2
    command -v curl >/dev/null 2>&1 || return 2
    code="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 -L \
        "$1/dists/${ORBITRA_CODENAME}/Release" 2>/dev/null)" || return 2
    case "$code" in
        200) return 0 ;;
        404) return 1 ;;
        *)   return 2 ;;
    esac
}

remove_php_repo_sources() {
    rm -f /etc/apt/sources.list.d/ondrej-ubuntu-php-*.list \
          /etc/apt/sources.list.d/ondrej-ubuntu-php-*.sources \
          /etc/apt/sources.list.d/php-sury.list
}

ORBITRA_REPO_ST=0
if ls /etc/apt/sources.list.d/ondrej-ubuntu-php-* >/dev/null 2>&1; then
    php_repo_state "$ORBITRA_PPA_URL" || ORBITRA_REPO_ST=$?
    if [ "$ORBITRA_REPO_ST" -eq 1 ]; then
        echo "  > Removing the ondrej/php source: it has no ${ORBITRA_CODENAME} release."
        rm -f /etc/apt/sources.list.d/ondrej-ubuntu-php-*
    fi
fi
ORBITRA_REPO_ST=0
if [ -f /etc/apt/sources.list.d/php-sury.list ]; then
    php_repo_state "$ORBITRA_SURY_URL" || ORBITRA_REPO_ST=$?
    if [ "$ORBITRA_REPO_ST" -eq 1 ]; then
        echo "  > Removing the packages.sury.org source: it has no ${ORBITRA_CODENAME} release."
        rm -f /etc/apt/sources.list.d/php-sury.list
    fi
fi

echo "[1/5] Updating system and installing packages (Nginx, PHP, SQLite)..."
apt-get update -y

# Base packages that do not depend on the PHP version.
apt-get install -y ca-certificates apt-transport-https curl git unzip nginx

# The cron daemon carries every background worker scheduled below (click
# spool, WAL checkpoints, postback/CAPI queue, SSL, geo updates, cost
# aggregation). Minimal images ship without it, and with the package missing
# every crontab block further down silently degrades to a NOTE while NOTHING
# runs — the operator only sees "the checkpoint has not run for 5 minutes"
# in the panel and no background task has worked since installation. So it
# is installed as its own step, started now, and a failure is fatal instead
# of another line in the scroll.
if ! apt-get install -y cron; then
    echo "ERROR: could not install the cron package — background workers (click spool,"
    echo "       WAL checkpoints, postback queue, SSL, geo, aggregator) cannot be scheduled."
    echo "       Fix apt (see the errors above) and run the installer again."
    exit 1
fi
if command -v systemctl >/dev/null 2>&1; then
    systemctl enable --now cron >/dev/null 2>&1 || echo "  > WARNING: could not enable the cron service — background workers will not run."
fi

# --- PHP provisioning ------------------------------------------------------
# The distribution's default PHP is whatever the OS ships: Ubuntu 22.04 → 8.1,
# Debian 12 → 8.2, Ubuntu 24.04 → 8.3 — all past or near end of life. Prefer a
# current PHP (8.5, then 8.4) from the Ondřej Surý repository when it can be
# added, falling back to the distribution's own packages when it cannot
# (offline installs, restricted mirrors). Debian 13's own archive already
# carries 8.4, which the candidate loop below picks up without the repo.
#
# php-intl is optional at runtime — landing slugs fall back to a built-in
# transliteration table without it — but with it installed every alphabet
# transliterates, not just the ones the table covers.
# php-bcmath is NOT optional: ip2location/ip2location-php and ip2location/ip2proxy-php
# both declare "ext-bcmath" as a hard requirement, so without it `composer install`
# refuses the lock file entirely ("Your lock file does not contain a compatible set of
# packages") and every install and in-panel update dies at the dependency step.
ORBITRA_PHP_EXT_PKGS="sqlite3 curl mbstring xml zip intl bcmath"
ORBITRA_PHP_INSTALLED=""

# software-properties-common is an Ubuntu package; Debian 13 dropped it, and
# nothing in this installer needs it there — it must not fail the whole
# package step on a Debian release.
if grep -qi '^ID=ubuntu' /etc/os-release 2>/dev/null; then
    apt-get install -y software-properties-common || true
    ORBITRA_REPO_ST=0
    php_repo_state "$ORBITRA_PPA_URL" || ORBITRA_REPO_ST=$?
    if [ "$ORBITRA_REPO_ST" -eq 1 ]; then
        echo "  > ondrej/php has no build for ${ORBITRA_CODENAME} yet — using the distribution's PHP."
    elif command -v add-apt-repository >/dev/null 2>&1; then
        echo "  > Adding the ondrej/php PPA (current PHP builds)..."
        add-apt-repository -y ppa:ondrej/php >/dev/null 2>&1 \
            || echo "  > NOTE: could not add the PPA — using the distribution's PHP."
    fi
elif grep -qi '^ID=debian' /etc/os-release 2>/dev/null; then
    . /etc/os-release
    ORBITRA_REPO_ST=0
    php_repo_state "$ORBITRA_SURY_URL" || ORBITRA_REPO_ST=$?
    if [ "$ORBITRA_REPO_ST" -eq 1 ]; then
        echo "  > packages.sury.org has no build for ${VERSION_CODENAME:-this release} yet — using the distribution's PHP."
    elif [ -n "${VERSION_CODENAME:-}" ] && [ ! -f /etc/apt/sources.list.d/php-sury.list ]; then
        echo "  > Adding packages.sury.org (current PHP builds for ${VERSION_CODENAME})..."
        apt-get install -y gnupg >/dev/null 2>&1 || true
        if curl -fsSL https://packages.sury.org/php/apt.gpg 2>/dev/null \
            | gpg --dearmor --yes -o /usr/share/keyrings/deb.sury.org-php.gpg 2>/dev/null; then
            echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ ${VERSION_CODENAME} main" \
                > /etc/apt/sources.list.d/php-sury.list
        else
            echo "  > NOTE: could not add packages.sury.org — using the distribution's PHP."
        fi
    fi
fi

# Last line of defence when the probe could not tell (no curl, a proxy): if the
# repository just added breaks `apt-get update`, take it out and carry on with
# the distribution's PHP instead of aborting the install.
if ! apt-get update -y; then
    echo "  > NOTE: apt-get update failed with the third-party PHP repository —"
    echo "    removing it and using the distribution's PHP."
    remove_php_repo_sources
    apt-get update -y
fi

for ORBITRA_PHP_V in 8.5 8.4; do
    ORBITRA_PKGS="php${ORBITRA_PHP_V}-fpm php${ORBITRA_PHP_V}-cli"
    for ORBITRA_EXT in $ORBITRA_PHP_EXT_PKGS; do
        ORBITRA_PKGS="$ORBITRA_PKGS php${ORBITRA_PHP_V}-${ORBITRA_EXT}"
    done
    echo "  > Installing PHP ${ORBITRA_PHP_V}..."
    if apt-get install -y $ORBITRA_PKGS >/dev/null 2>&1; then
        ORBITRA_PHP_INSTALLED=$ORBITRA_PHP_V
        echo "  > PHP ${ORBITRA_PHP_V} installed."
        break
    fi
done

if [ -z "$ORBITRA_PHP_INSTALLED" ]; then
    echo "  > Current PHP builds unavailable — installing the distribution's default PHP."
    apt-get install -y php-fpm php-cli php-sqlite3 php-curl php-mbstring php-xml php-zip php-intl php-bcmath
fi

# Point the bare `php` CLI alternative at the version just installed: cron
# lines and Composer run plain `php`, and a box upgraded from an older distro
# PHP would otherwise keep executing the old binary even though FPM moved on.
if [ -n "$ORBITRA_PHP_INSTALLED" ] && [ -x "/usr/bin/php${ORBITRA_PHP_INSTALLED}" ]; then
    update-alternatives --set php "/usr/bin/php${ORBITRA_PHP_INSTALLED}" >/dev/null 2>&1 || true
fi

# Determine installed PHP-FPM version
PHP_V=$(php -v | head -n 1 | cut -d " " -f 2 | cut -f1-2 -d".")
PHP_FPM_SOCK="/var/run/php/php${PHP_V}-fpm.sock"

# Orbitra needs PHP 8.1+; every supported distro ships at least that, but a
# foreign base image can predate it — fail with the reason, not in Composer.
if [ "$(php -r 'echo PHP_MAJOR_VERSION;')" -lt 8 ] \
   || { [ "$(php -r 'echo PHP_MAJOR_VERSION;')" -eq 8 ] && [ "$(php -r 'echo PHP_MINOR_VERSION;')" -lt 1 ]; }; then
    echo "ERROR: Orbitra requires PHP 8.1+; this server runs PHP ${PHP_V}."
    echo "       Install PHP 8.4/8.5 (ondrej/php on Ubuntu, packages.sury.org on Debian) and re-run."
    exit 1
fi

# The generic "php-bcmath" above resolves to the distribution's default PHP, which
# is not necessarily the version the CLI actually runs (a server with the ondrej
# PPA can have several). Composer checks the CLI's extensions, so verify there and
# install the version-pinned package if the generic one landed somewhere else.
if ! php -m 2>/dev/null | grep -qix 'bcmath'; then
    echo "  > Enabling PHP bcmath for PHP ${PHP_V} (required by the IP2Location readers)..."
    apt-get install -y "php${PHP_V}-bcmath" || apt-get install -y php-bcmath || true
fi

# Node.js is deliberately NOT installed: the frontend bundle ships committed
# in frontend/dist and is built on the release machine, so a server install
# has nothing to build (see the frontend step near the end of this script).
# The optional MCP server is the only remaining npm consumer, and it degrades
# to a NOTE when npm is missing.

# Install Certbot for SSL certificates
echo "[2.5/5] Installing Certbot for automatic SSL certificates..."
if ! command -v certbot &> /dev/null; then
    echo "  > Installing Certbot..."
    apt-get install -y certbot python3-certbot-nginx
else
    echo "  > Certbot already installed - skipping"
fi

# The root-side setup (sudoers rules, the certificate and nginx helpers,
# /etc/letsencrypt permissions, the click-spool cron) lives in
# cli/server_setup.sh and runs once the code is in place, below. It is the same
# script servers installed by an older install.sh run to catch up, so both
# paths end in the same state.
SUDOERS_FILE="/etc/sudoers.d/orbitra-ssl"

echo "[3/5] Downloading Orbitra source code to /var/www/orbitra..."
TMP_SRC_DIR="$(mktemp -d /tmp/orbitra_src.XXXXXX)"
# Runs on EVERY exit, including a failure under `set -e`. The ownership handover at
# the end of the script is what makes the in-panel update button work: every step
# here runs as root, and `git pull` later runs as www-data, which cannot replace a
# root-owned file. When an intermediate step aborted the script (a failed Composer
# install, for instance) the handover never happened, and the panel reported
# "часть каталога принадлежит другому пользователю" for the rest of that install's
# life. Doing it from the trap means a half-finished install is still updatable.
cleanup_tmp() {
    # This trap replaces the earlier `trap restore_apt_timers EXIT`, so the
    # timers stopped by the package-lock guard are restarted from here.
    restore_apt_timers
    rm -rf "$TMP_SRC_DIR"
    if [ -d /var/www/orbitra ]; then
        chown -R www-data:www-data /var/www/orbitra 2>/dev/null || true
    fi
}
trap cleanup_tmp EXIT

# A previous run that died before restoring (a failed clone, for instance) leaves
# these behind, and "cp -r src dst" copies INTO an existing dst — turning the next
# backup into var/var, geo/geo, landings/landings and losing part of the restore.
rm -rf /tmp/orbitra_db_backup.sqlite /tmp/orbitra_db_backup.sqlite-wal /tmp/orbitra_db_backup.sqlite-shm /tmp/orbitra_var_backup /tmp/orbitra_geo_backup /tmp/orbitra_landings_backup /tmp/orbitra_offers_backup /tmp/orbitra_composer_backup.phar

if [ -d "/var/www/orbitra/var" ]; then
    echo "  > Backing up var directory..."
    cp -r /var/www/orbitra/var /tmp/orbitra_var_backup
fi
if [ -d "/var/www/orbitra/geo" ]; then
    echo "  > Backing up geo directory..."
    cp -r /var/www/orbitra/geo /tmp/orbitra_geo_backup
fi
# Uploaded landing pages are user data too — the repository only ships an empty
# landings/ with a .gitkeep, so without this the rm -rf below silently destroys
# every landing the user uploaded.
if [ -d "/var/www/orbitra/landings" ]; then
    echo "  > Backing up landings directory..."
    cp -r /var/www/orbitra/landings /tmp/orbitra_landings_backup
fi
# Local offer archives live in offers/<id>/ — same story as landings/: the fresh
# clone ships an empty offers/, so a reinstall without this backup would delete
# every uploaded local offer's files.
if [ -d "/var/www/orbitra/offers" ]; then
    echo "  > Backing up offers directory..."
    cp -r /var/www/orbitra/offers /tmp/orbitra_offers_backup
fi
# composer.phar left the repository, but an installation that already has one
# (provisioned by an older release) keeps working across a reinstall without
# depending on getcomposer.org: the phar is carried through the re-clone like
# the user data above. A fresh install has none and downloads a pinned copy.
if [ -f "/var/www/orbitra/composer.phar" ]; then
    echo "  > Backing up composer.phar..."
    cp /var/www/orbitra/composer.phar /tmp/orbitra_composer_backup.phar
fi

# Clone the repository into a temporary directory first to avoid downtime on clone failure.
git clone https://github.com/fenjo26/Orbitra.link.git "$TMP_SRC_DIR" || {
    echo "ERROR: Failed to download repository. Please check the github link."
    exit 1
}

# Replace old folder only after successful clone. php-fpm must be STOPPED
# before the tree (and with it the live database file) is replaced: web
# workers hold the SQLite database open across requests (persistent
# connections), and a worker that keeps its handle on the deleted inode
# writes clicks into a file nobody will ever read again. Started again below,
# once the data restores are done, the workers reopen the new file.
if command -v systemctl >/dev/null 2>&1; then
    systemctl stop "php${PHP_V}-fpm" 2>/dev/null || true
fi

# With the writers stopped, fold the WAL into the main database BEFORE the
# backup copy: with persistent connections most commits live in the -wal file,
# and a plain `cp` of the main file would silently drop every click since the
# last checkpoint — redirects were answered, rows vanished (acceptance part 1,
# the reinstall-under-load experiment). The panel's own pre-update backup does
# the same checkpoint first; here it runs as root with php-fpm down, so only
# the every-minute spool cron could still hold the lock — hence the retries.
# Belt and braces: -wal/-shm are copied too when they still exist.
if [ -f "/var/www/orbitra/orbitra_db.sqlite" ]; then
    echo "  > Backing up database (WAL folded in first)..."
    if command -v php >/dev/null 2>&1; then
        php -r '$p = new PDO("sqlite:/var/www/orbitra/orbitra_db.sqlite"); $p->exec("PRAGMA busy_timeout = 5000"); for ($i = 0; $i < 3; $i++) { $r = $p->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetch(PDO::FETCH_NUM); if ((int) $r[0] === 0) { exit(0); } usleep(300000); }' 2>/dev/null || true
    fi
    cp /var/www/orbitra/orbitra_db.sqlite /tmp/orbitra_db_backup.sqlite
    [ -f "/var/www/orbitra/orbitra_db.sqlite-wal" ] && cp /var/www/orbitra/orbitra_db.sqlite-wal /tmp/orbitra_db_backup.sqlite-wal || true
    [ -f "/var/www/orbitra/orbitra_db.sqlite-shm" ] && cp /var/www/orbitra/orbitra_db.sqlite-shm /tmp/orbitra_db_backup.sqlite-shm || true
fi
rm -rf /var/www/orbitra
mv "$TMP_SRC_DIR" /var/www/orbitra

# Restore backups
if [ -f "/tmp/orbitra_db_backup.sqlite" ]; then
    echo "  > Restoring database..."
    mv /tmp/orbitra_db_backup.sqlite /var/www/orbitra/orbitra_db.sqlite
    # Only when the checkpoint could not fold them in (see the backup above).
    [ -f "/tmp/orbitra_db_backup.sqlite-wal" ] && mv /tmp/orbitra_db_backup.sqlite-wal /var/www/orbitra/orbitra_db.sqlite-wal || true
    [ -f "/tmp/orbitra_db_backup.sqlite-shm" ] && mv /tmp/orbitra_db_backup.sqlite-shm /var/www/orbitra/orbitra_db.sqlite-shm || true
fi
if [ -d "/tmp/orbitra_var_backup" ]; then
    echo "  > Restoring var directory..."
    mkdir -p /var/www/orbitra/var
    cp -r /tmp/orbitra_var_backup/* /var/www/orbitra/var/ 2>/dev/null || true
    rm -rf /tmp/orbitra_var_backup
fi
if [ -d "/tmp/orbitra_geo_backup" ]; then
    echo "  > Restoring geo directory..."
    mkdir -p /var/www/orbitra/geo
    cp -r /tmp/orbitra_geo_backup/* /var/www/orbitra/geo/ 2>/dev/null || true
    rm -rf /tmp/orbitra_geo_backup
fi
if [ -d "/tmp/orbitra_landings_backup" ]; then
    echo "  > Restoring landings directory..."
    mkdir -p /var/www/orbitra/landings
    cp -r /tmp/orbitra_landings_backup/. /var/www/orbitra/landings/ 2>/dev/null || true
    rm -rf /tmp/orbitra_landings_backup
fi
if [ -d "/tmp/orbitra_offers_backup" ]; then
    echo "  > Restoring offers directory..."
    mkdir -p /var/www/orbitra/offers
    cp -r /tmp/orbitra_offers_backup/. /var/www/orbitra/offers/ 2>/dev/null || true
    rm -rf /tmp/orbitra_offers_backup
fi
if [ -f "/tmp/orbitra_composer_backup.phar" ]; then
    echo "  > Restoring composer.phar..."
    mv /tmp/orbitra_composer_backup.phar /var/www/orbitra/composer.phar
fi

# Bring the workers back on the restored database (the stop above explains
# why they were down). The php.ini / pool edits further below are applied by
# the restart at the end of the script, exactly as before.
if command -v systemctl >/dev/null 2>&1; then
    systemctl start "php${PHP_V}-fpm" 2>/dev/null || true
fi

# Root-side setup: sudoers rules, the certificate/nginx helpers, the
# /etc/letsencrypt permissions and the click-spool cron. Run from the freshly
# cloned, still root-owned tree — nothing the web user could have edited yet.
echo "  > Configuring sudoers and root helpers for SSL & nginx management..."
ORBITRA_DIR=/var/www/orbitra bash /var/www/orbitra/cli/server_setup.sh \
    || echo "  > WARNING: cli/server_setup.sh failed — automatic SSL and nginx updates from the panel will not work until it succeeds (re-run: sudo bash /var/www/orbitra/cli/server_setup.sh)."


echo "[4/5] Configuring permissions for SQLite Database..."
# Create necessary subdirectories first
mkdir -p /var/www/orbitra/var/geoip/SxGeoCity
# Every cron line below appends its log here. The directory must exist BEFORE
# the first cron tick: the shell opens the >> target before exec'ing php, and
# with the directory missing every worker silently dies until the panel is
# first opened (api.php creates var/logs lazily on first use).
mkdir -p /var/www/orbitra/var/logs
mkdir -p /var/www/orbitra/geo
mkdir -p /var/www/orbitra/core
# Webroot for Let's Encrypt HTTP-01 challenges. Certbot writes here as root;
# nginx serves it for every hostname, including the bare server IP.
mkdir -p /var/www/orbitra/var/acme/.well-known/acme-challenge

# Allow Nginx to write to the folder so SQLite can create the DB
chown -R www-data:www-data /var/www/orbitra
find /var/www/orbitra -type d -exec chmod 775 {} \;
find /var/www/orbitra -type f -exec chmod 664 {} \;
# Deliberately NOT chmod +x on cli/*.php. Those scripts have no shebang and are
# always run as `php /path/script.php`, so the bit buys nothing — but git tracks
# it, so setting it made every one of them look locally modified and aborted the
# next `git pull` with "your local changes would be overwritten". Telling git to
# ignore the mode as well, so a stray chmod from anywhere never blocks an update.
git -C /var/www/orbitra config core.fileMode false 2>/dev/null || true

echo "[5/5] Configuring Nginx web server..."

SERVER_IP=$(curl -s --max-time 5 http://checkip.amazonaws.com || hostname -I | awk '{print $1}')

# Self-signed certificate for the server IP.
#
# Let's Encrypt does not issue certificates for bare IP addresses, so without
# this an https:// request to the IP is answered by whichever parked domain owns
# the first 443 block — the browser shows a name-mismatch error and the panel is
# effectively unreachable over HTTPS. A self-signed certificate still warns, but
# the panel opens, which is the point: access by IP must never depend on domains.
echo "  > Generating self-signed certificate for IP access..."
mkdir -p /etc/orbitra/ssl
if [ ! -f /etc/orbitra/ssl/self-signed.crt ]; then
    openssl req -x509 -nodes -newkey rsa:2048 -days 3650 \
        -keyout /etc/orbitra/ssl/self-signed.key \
        -out /etc/orbitra/ssl/self-signed.crt \
        -subj "/CN=$SERVER_IP" -addext "subjectAltName=IP:$SERVER_IP" >/dev/null 2>&1 \
    || openssl req -x509 -nodes -newkey rsa:2048 -days 3650 \
        -keyout /etc/orbitra/ssl/self-signed.key \
        -out /etc/orbitra/ssl/self-signed.crt \
        -subj "/CN=$SERVER_IP" >/dev/null 2>&1 \
    || echo "  > NOTE: could not generate a self-signed certificate; HTTPS by IP will be unavailable."
    chmod 600 /etc/orbitra/ssl/self-signed.key 2>/dev/null || true
fi

# Baseline config: a single catch-all server block. This alone makes the panel
# reachable at the server IP; cli/nginx_sync.php below adds the parked domains.
write_baseline_nginx_config() {
    cat > /etc/nginx/sites-available/orbitra << EOF
# Auto-generated by Orbitra - DO NOT EDIT MANUALLY
# Regenerate with: sudo php /var/www/orbitra/cli/nginx_sync.php

server {
    listen 80 default_server;
    server_name _;

    root /var/www/orbitra;
    index index.php admin.php index.html;

    # ORB-013: Internal location for X-Accel-Redirect (flattened, no nested regex).
    # PHP resolves landing asset paths with security checks, then hands
    # off to nginx via X-Accel-Redirect. This location serves the file
    # with sendfile (zero-copy) while PHP is freed for the next request.
    # A landing page with 30 assets no longer means 30 PHP processes.
    #
    # CRITICAL: No nested location ~* block! Nginx breaks the location's
    # file mapping when a nested regex location is used, causing redirect
    # loops. PHP handles all security checks and MIME type validation.
    #
    # ORB-016: no alias directive in any generated vhost (October 2026
    # nginx advisory). /_internal_assets/<rel> resolves onto
    # /var/www/orbitra/<rel> via root plus the self-pointing symlink
    # /var/www/orbitra/_internal_assets -> . (ensured below and at runtime).
    location /_internal_assets/ {
        internal;
        root /var/www/orbitra;
        expires 1h;
        add_header Cache-Control "public, immutable";
        # No Service-Worker-Allowed here: it would let any uploaded script
        # control the whole host. index.php streams worker files itself and
        # decides per host (core/panel_isolation.php).
        add_header X-Content-Type-Options "nosniff" always;
    }

    # Let's Encrypt HTTP-01 challenge.
    # Must precede the dotfile deny below, which would otherwise swallow it.
    location ^~ /.well-known/acme-challenge/ {
        root /var/www/orbitra/var/acme;
        default_type "text/plain";
        try_files \$uri =404;
    }

    # /.well-known/traffic-advice - Chrome's prefetch-proxy opt-out, served by
    # index.php when the operator enables it. Same dotfile-deny concern as
    # acme-challenge above; the exact match keeps other dotfiles denied.
    location = /.well-known/traffic-advice {
        rewrite ^ /index.php last;
    }

    # Content-hashed panel build: cached for a year, a missing chunk is a
    # 404 (never the SPA shell). Same block as core/nginx_config.php.
    location ^~ /frontend/dist/assets/ {
        root /var/www/orbitra;
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files \$uri =404;
    }

    # Access to React/Vite static files. ORB-016: root instead of alias —
    # the URI prefix already spells the on-disk path.
    location /frontend/dist/ {
        root /var/www/orbitra;
        try_files \$uri \$uri/ /frontend/dist/index.html;
    }

    # Router handling (API and clicks)
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    # Allow large file uploads for Geo DB
    client_max_body_size 256m;

    # Uploaded landing/offer bundles are content, not tracker code.
    #
    # A LeadForge form posts to a relative order.php, which the browser resolves
    # against the campaign URL ("/pr6sxv41") and therefore sends to /order.php —
    # a path with no file behind it. snippets/fastcgi-php.conf ends in
    # "try_files \$fastcgi_script_name =404", so the PHP handler below answered
    # that POST with nginx's own 404 and index.php's order bridge never ran.
    # These paths go to the front controller instead: it resolves which bundle
    # the visitor is on and runs the handler in-process, gated by the same
    # "Allow PHP landings" switch and execution budget as the rest of an
    # uploaded archive. Keep this before the generic PHP handler — nginx tries
    # regex locations in the order they are written.
    location ~ ^/(?:order|thank_you|success|send|lucky|lemon)\.php\$ {
        rewrite ^ /index.php last;
    }

    # The bundles' own routes, /offers/<id>/... and /lander/<slug>/... . Same
    # reason, plus the one that matters more: without this, any .php a bundle
    # ships is executable straight off disk by URL, outside the switch and the
    # budget that exist precisely because uploaded code is not trusted code.
    location ~ ^/(?:offers|lander)/[^/]+/.*\.php\$ {
        rewrite ^ /index.php last;
    }

    # A local offer's HTML pages (thanks.html, about.html…). offers/<id>/ is a
    # real directory under the web root, so try_files used to hand them out
    # straight off disk: no click macros, no <base>, no browser pixel and no
    # Lead on the thank-you page. index.php serves them (orbitraServeOfferPath).
    location ~ ^/offers/[^/]+/.*\.(?:s?html?|xhtml|svg|xml)\$ {
        rewrite ^ /index.php last;
    }

    # /landings/<id>/ is the storage directory behind /lander/<slug>/, not a
    # public route: a page opened from here would skip index.php.
    location ~ ^/landings/ {
        return 404;
    }

    # Tracker source directories are not public content: cli/ holds operator
    # tools, tests/ and migrations/ ship no web entry points, vendor/ is third-
    # party code, and geo/ holds the MaxMind databases whose licence forbids
    # serving them to visitors. Must stay above the PHP handler below, or a
    # /vendor/acme/pkg/tool.php URL would still execute.
    location ~ ^/(?:cli|tests|core|vendor|migrations|aggregator_engines|var|geo|data)/ {
        return 404;
    }

    # Command-line scripts in the web root (cron workers, one-off tools).
    location ~ ^/(?:[a-z_]+_cron|migrate_archive|check_google_ads_oauth)\.php\$ {
        return 404;
    }

    # PHP processing
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:$PHP_FPM_SOCK;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        include fastcgi_params;
        # A domain save runs DNS sync, an nginx rebuild and the SSL worker
        # (capped at 120 s) in one request; the 60 s default cut it with a 504.
        fastcgi_read_timeout 180s;
    }

    # Deny access to SQLite DB (the live database and its -wal/-shm/-journal
    # side files) and other database files
    location ~ \.(sqlite|sqlite-wal|sqlite-shm|sqlite-journal|db)$ {
        deny all;
    }
    location ~ /\. {
        deny all;
    }

    # Deny access to log files, environment files, and sensitive data
    # (.sh/.md/.phar/.lock keep install.sh, docs, composer.phar/lock off the web)
    location ~* \.(log|txt|json|env|git|bak|sql|sh|md|phar|lock)$ {
        deny all;
        return 404;
    }

    # ORB-013: Compression for static assets.
    # Debian's default gzip_types is text/html only. CSS, JS, SVG, JSON
    # leave uncompressed on Cloudflare cache misses without this.
    gzip on;
    gzip_vary on;
    gzip_proxied any;
    gzip_comp_level 6;
    gzip_types text/plain text/css text/xml text/javascript
               application/json application/javascript application/xml+rss
               application/rss+xml font/truetype font/opentype
               application/vnd.ms-fontobject image/svg+xml;
}
EOF
}

write_baseline_nginx_config

ln -sf /etc/nginx/sites-available/orbitra /etc/nginx/sites-enabled/
rm -f /etc/nginx/sites-enabled/default

# Increase PHP upload limits for Geo databases (approx 30-50MB)
sed -i "s/upload_max_filesize = .*/upload_max_filesize = 256M/" /etc/php/${PHP_V}/fpm/php.ini
sed -i "s/post_max_size = .*/post_max_size = 256M/" /etc/php/${PHP_V}/fpm/php.ini

# Application error_log() must actually land somewhere. The stock www.conf
# ships with `;catch_workers_output = yes` commented out, so every app-level
# error goes to a discarded stderr — hours of silent-failure diagnosis
# (dead proxies, unqueued postbacks, deprecated Graph params) trace back to
# this one line. Enable it in every fpm pool config present.
for POOL_CONF in /etc/php/${PHP_V}/fpm/pool.d/*.conf; do
    [ -f "$POOL_CONF" ] || continue
    sed -i "s/^;[[:space:]]*catch_workers_output[[:space:]]*=.*/catch_workers_output = yes/" "$POOL_CONF"
done

# PHP-FPM pool size. Debian/Ubuntu ship pm.max_children = 5, which a tracker
# outgrows on day one: the panel alone fires 6-8 parallel API calls per page,
# and clicks, postbacks and crons share the same pool. Observed live: one slow
# domain save plus the dashboard polls hit "server reached pm.max_children (5)"
# and nginx answered 504 to everything. Size the pool from RAM (~64 MB per
# worker, clamped to 10-64), and only replace the stock value — a pool someone
# tuned by hand is left alone.
FPM_WWW_CONF="/etc/php/${PHP_V}/fpm/pool.d/www.conf"
if [ -f "$FPM_WWW_CONF" ] && grep -qE '^pm\.max_children[[:space:]]*=[[:space:]]*5[[:space:]]*$' "$FPM_WWW_CONF"; then
    MEM_MB=$(awk '/^MemTotal:/ {print int($2/1024)}' /proc/meminfo 2>/dev/null)
    FPM_CHILDREN=$(( ${MEM_MB:-1024} / 64 ))
    [ "$FPM_CHILDREN" -lt 10 ] && FPM_CHILDREN=10
    [ "$FPM_CHILDREN" -gt 64 ] && FPM_CHILDREN=64
    sed -i -E \
        -e "s/^pm\.max_children[[:space:]]*=.*/pm.max_children = ${FPM_CHILDREN}/" \
        -e "s/^pm\.start_servers[[:space:]]*=.*/pm.start_servers = 4/" \
        -e "s/^pm\.min_spare_servers[[:space:]]*=.*/pm.min_spare_servers = 2/" \
        -e "s/^pm\.max_spare_servers[[:space:]]*=.*/pm.max_spare_servers = 8/" \
        "$FPM_WWW_CONF"
    echo "  > PHP-FPM pool: up to ${FPM_CHILDREN} workers (${MEM_MB:-?} MB RAM)."
fi

systemctl restart php${PHP_V}-fpm
systemctl restart nginx

# A fresh cloud VM often ships with ufw active and only SSH allowed — nginx
# comes up perfectly and the panel is still unreachable from outside
# (ERR_CONNECTION_TIMED_OUT on 80/443 while port 22 answers). install.sh
# owns the web stack, so it opens the web ports too. Hosts without ufw, or
# with it inactive, are left untouched; a provider-level firewall is beyond
# reach and the panel output says so below.
WEB_PORTS_OPENED=0
if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
    ufw allow 80/tcp  >/dev/null 2>&1 && WEB_PORTS_OPENED=1
    ufw allow 443/tcp >/dev/null 2>&1 && WEB_PORTS_OPENED=1
    [ "$WEB_PORTS_OPENED" -eq 1 ] && echo "  > ufw is active — opened 80/tcp and 443/tcp."
fi

# Rebuild the config from the database so a reinstall restores the parked domains
# and their HTTPS server blocks. Never fatal: the baseline config above already
# serves the panel, and the user can re-run this command at any time.
echo "  > Syncing Nginx config with parked domains..."
php /var/www/orbitra/cli/nginx_sync.php || {
    echo "  > NOTE: domain sync failed. The panel is still reachable by IP."
    echo "  >       Retry later with: sudo php /var/www/orbitra/cli/nginx_sync.php"
    write_baseline_nginx_config
    nginx -t && systemctl reload nginx
}

# The sync runs as root and may have created the database on a fresh install,
# which would leave it root-owned and read-only for the web server.
chown -R www-data:www-data /var/www/orbitra/orbitra_db.sqlite /var/www/orbitra/var 2>/dev/null || true


# Provision Composer itself. The phar is no longer committed to the repository
# (a binary in git cannot be re-verified at clone time), so an existing one —
# restored from a previous install above — is reused as-is, and otherwise the
# pinned version is downloaded and its sha256 verified. A failed download or a
# hash mismatch is fatal under `set -e`: an unverified phar is never executed,
# and without Composer a fresh install has no vendor/ at all.
if [ -f /var/www/orbitra/composer.phar ]; then
    echo "  > Using the existing /var/www/orbitra/composer.phar."
else
    echo "  > Downloading Composer ${COMPOSER_VER} (sha256-verified)..."
    if curl -fsSL "https://getcomposer.org/download/${COMPOSER_VER}/composer.phar" \
        -o /var/www/orbitra/composer.phar; then
        if ! echo "${COMPOSER_SHA256}  /var/www/orbitra/composer.phar" | sha256sum -c -; then
            rm -f /var/www/orbitra/composer.phar
            echo "ERROR: the downloaded composer.phar does not match the pinned sha256 for"
            echo "       Composer ${COMPOSER_VER}. Refusing to run an unverified binary."
            exit 1
        fi
        echo "  > Composer ${COMPOSER_VER} verified and installed."
    else
        echo "ERROR: could not download Composer ${COMPOSER_VER} from getcomposer.org."
        exit 1
    fi
fi

# Install locked PHP readers (MaxMind, IP2Location and IP2Proxy). vendor/ is
# intentionally not committed, so both fresh installs and admin updates must
# materialise it from composer.lock.
#
# Never fatal. This step used to run bare under `set -e`, so a single missing PHP
# extension aborted the whole installer here — before the cron jobs and before
# the ownership handover — which is what turned a
# recoverable dependency problem into a permanently un-updatable installation.
echo "  > Installing PHP dependencies..."
cd /var/www/orbitra
# Composer refuses to load plugins when it detects it is running as root, and the
# warning it prints looks like an error in the installer log. We genuinely are root
# here and the packages are locked, so say so explicitly.
export COMPOSER_ALLOW_SUPERUSER=1
if php composer.phar install --no-dev --prefer-dist --no-interaction --optimize-autoloader; then
    echo "  > PHP dependencies installed."
else
    echo "  > NOTE: Composer refused the lock file. Retrying without the bcmath platform check..."
    if php composer.phar install --no-dev --prefer-dist --no-interaction --optimize-autoloader --ignore-platform-req=ext-bcmath; then
        echo "  > NOTE: dependencies installed, but PHP's bcmath extension is missing."
        echo "  >       IPv6 lookups in the IP2Location/IP2Proxy databases need it. Install it with:"
        echo "  >         sudo apt-get install -y php${PHP_V}-bcmath && sudo systemctl restart php${PHP_V}-fpm"
    else
        echo "  > WARNING: Composer dependencies could not be installed."
        echo "  >          The tracker still starts; the IP2Location/IP2Proxy geo readers stay unavailable."
        echo "  >          Retry later with:"
        echo "  >            cd /var/www/orbitra && sudo -u www-data php composer.phar install --no-dev --prefer-dist --no-interaction --optimize-autoloader"
    fi
fi

# The frontend bundle ships committed in frontend/dist and is built on the
# release machine — not here. Building on the server left frontend/dist dirty
# the moment an install finished, and the in-panel updater (git stash → pull →
# stash pop) then hit those local changes on every update, while its
# reset --hard recovery wiped the freshly built bundle. The bundle used below
# is the one committed with the release, so the worktree stays clean.
echo "  > Using the frontend bundle committed with the release."
if [ ! -f /var/www/orbitra/frontend/dist/index.html ]; then
    echo "  > WARNING: frontend/dist/index.html not found in the repository checkout."
    echo "  >          The panel UI will not load until a bundle is provided: build it on a"
    echo "  >          dev machine (cd frontend && npm install && npm run build) and commit it."
fi

# Prepare MCP server (optional AI-assistant integration).
# Runs client-side (e.g. Claude Desktop), but we install deps here so it is ready to use.
# Failures are non-fatal — the tracker works fine without it. Node.js is no
# longer provisioned by this script (nothing else needs it since the frontend
# bundle ships committed), so npm is normally absent on a fresh install and
# the step degrades to a NOTE.
echo "  > Preparing MCP server (AI assistant integration)..."
if [ -d "/var/www/orbitra/mcp" ]; then
    if command -v npm >/dev/null 2>&1; then
        cd /var/www/orbitra/mcp
        if npm install --silent --no-audit --no-fund; then
            echo "  > MCP server ready (see mcp/README.md to connect Claude Desktop)."
        else
            echo "  > NOTE: MCP dependency install failed — run 'cd mcp && npm install' later. Skipping."
        fi
    else
        echo "  > NOTE: npm not found — skipping MCP dependency install. Install Node.js and run"
        echo "  >       'cd /var/www/orbitra/mcp && npm install' later if you want the integration."
    fi
else
    echo "  > NOTE: mcp/ folder not found, skipping MCP setup."
fi

# Ownership, last — every step above ran as root, and the update button later
# runs `git pull` as www-data, which cannot replace a root-owned file: unlinking
# a file needs write permission on its *directory*, so a root-owned
# frontend/dist or .git makes every update fail ("unable to unlink old
# 'frontend/dist/assets/index.js'"). The .git directory matters for the same
# reason — root-owned, git refuses to work with it at all ("dubious ownership").
# Chowning here, after the last root-run step, is what makes in-panel updates
# work at all.
# Certificate worker. Issuance is not a one-shot: a domain pointed at this server
# minutes ago has DNS that has not propagated yet, so the first attempt fails and
# something has to try again. The certificate is requested immediately when the
# domain is added; this hourly pass only picks up what could not be issued then.
# Hourly on purpose — Let's Encrypt rate-limits failed validations, and a lockout
# costs far more than the minutes a tighter schedule would save.
echo "  > Scheduling the SSL certificate worker..."
SSL_CRON_MARKER="# orbitra-ssl-renew"
# Every 5 minutes: the queue gates every certbot call on DNS and the retry
# ladder, so a tight cadence cannot burn Let's Encrypt's failure budget — it
# only shortens the wait for a domain whose DNS landed a minute after save.
# An existing hourly line from an older install is upgraded in place.
if crontab -u www-data -l 2>/dev/null | grep -qF "$SSL_CRON_MARKER"; then
    crontab -u www-data -l 2>/dev/null | grep -vF "$SSL_CRON_MARKER" | { cat; echo "*/5 * * * * php /var/www/orbitra/cli/ssl_installer.php >> /var/www/orbitra/var/logs/ssl_installer.log 2>&1 $SSL_CRON_MARKER"; } | crontab -u www-data - 2>/dev/null \
      && echo "  > Worker schedule upgraded to every 5 minutes." \
      || echo "  > NOTE: could not rewrite the crontab."
else
    {
        crontab -u www-data -l 2>/dev/null
        echo "*/5 * * * * php /var/www/orbitra/cli/ssl_installer.php >> /var/www/orbitra/var/logs/ssl_installer.log 2>&1 $SSL_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Worker scheduled (every 5 minutes)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: */5 * * * * php /var/www/orbitra/cli/ssl_installer.php"
fi

# Cloaking feed. lord-alfred/ipranges refreshes its datacenter/crawler lists
# daily; this cron mirrors them into var/ipranges/ for CloakDetector. The job
# exits on its own when the files are younger than a day, so the exact minute
# does not matter.
echo "  > Scheduling the IP-ranges updater (cloaking feed)..."
IPRANGES_CRON_MARKER="# orbitra-ipranges"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$IPRANGES_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "23 4 * * * php /var/www/orbitra/ipranges_cron.php >> /var/www/orbitra/var/logs/ipranges.log 2>&1 $IPRANGES_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Updater scheduled (daily)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: 23 4 * * * php /var/www/orbitra/ipranges_cron.php"
fi

# Geo databases. The free Sypex Geo City base is refreshed by its vendor
# roughly monthly, so a monthly pull keeps it fresh without hammering
# sypexgeo.net; the MaxMind / IP2Location editions download only when their
# account keys are saved in the panel (the CLI skips them otherwise).
echo "  > Scheduling the geo database updater (monthly)..."
GEO_CRON_MARKER="# orbitra-geo"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$GEO_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "17 4 1 * * php /var/www/orbitra/cli/geo_update.php >> /var/www/orbitra/var/logs/geo_update.log 2>&1 $GEO_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Geo updater scheduled (monthly)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: 17 4 1 * * php /var/www/orbitra/cli/geo_update.php"
fi

# Stream rotation auto-optimiser. Recomputes landing/offer rotation weights
# from report metrics; every stream carries its own re-evaluation interval,
# and non-due streams are skipped cheaply, so a per-minute cadence is safe.
# Streams without auto enabled never match the prefilter — this is a no-op
# for them. Every minute (not */5): a stream set to a 5-minute re-check
# interval must actually be re-checked every 5 minutes.
echo "  > Scheduling the rotation optimiser..."
ROTATION_CRON_MARKER="# orbitra-rotation"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$ROTATION_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "* * * * * php /var/www/orbitra/rotation_optimiser_cron.php >> /var/www/orbitra/var/logs/rotation_optimiser.log 2>&1 $ROTATION_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Optimiser scheduled (every minute)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: * * * * * php /var/www/orbitra/rotation_optimiser_cron.php"
fi

# Click spool drain. When SQLite is locked (a long panel transaction or cron)
# the click path retries, then spills the click row into var/spool/clicks.log
# so the redirect never costs a click; this worker replays those lines into
# the database and trims the file. Cheap when the spool is empty — one
# stat() — so every minute is fine.
echo "  > Scheduling the click spool worker..."
SPOOL_CRON_MARKER="# orbitra-click-spool"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$SPOOL_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "* * * * * php /var/www/orbitra/cli/click_spool_cron.php >> /var/www/orbitra/var/logs/click_spool.log 2>&1 $SPOOL_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Click spool worker scheduled (every minute)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: * * * * * php /var/www/orbitra/cli/click_spool_cron.php"
fi

# Retention windows. The SystemSettings "log retention" and "archive
# retention" fields are only words until cli/cleanup_cron.php runs — a fresh
# install without this line saved the windows but never purged anything, and
# the database grew forever. Daily is enough: the windows are in days.
echo "  > Scheduling the retention cleanup worker (daily)..."
CLEANUP_CRON_MARKER="# orbitra-cleanup"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$CLEANUP_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "41 3 * * * php /var/www/orbitra/cli/cleanup_cron.php >> /var/www/orbitra/var/logs/cleanup.log 2>&1 $CLEANUP_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Retention cleanup scheduled (daily)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: 41 3 * * * php /var/www/orbitra/cli/cleanup_cron.php"
fi

# Outbound postback / CAPI queue worker. Every server-side conversion -- affiliate
# postbacks and Facebook/TikTok Conversions API events alike -- is written to
# s2s_postbacks_log as 'pending' and delivered from there. Without this worker the
# queue never drains and nothing sends, while the Pixel Vault test button (which
# posts directly) keeps reporting healthy. Every minute: the worker takes a lock,
# so overlapping runs are free.
echo "  > Scheduling the postback / CAPI queue worker..."
QUEUE_CRON_MARKER="# orbitra-postback-queue"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$QUEUE_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "* * * * * php /var/www/orbitra/postback_queue_cron.php >> /var/www/orbitra/var/logs/postback_queue.log 2>&1 $QUEUE_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Queue worker scheduled (every minute)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: * * * * * php /var/www/orbitra/postback_queue_cron.php"
fi
LINK_CHECKS_CRON_MARKER="# orbitra-link-checks"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$LINK_CHECKS_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "* * * * * php /var/www/orbitra/link_checks_cron.php >> /var/www/orbitra/var/logs/link_checks.log 2>&1 $LINK_CHECKS_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Link checks worker scheduled (every minute; idle until switched on in the panel)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: * * * * * php /var/www/orbitra/link_checks_cron.php"
fi

# Push delivery worker. Every push -- "send now" from the Messages tab and the
# event triggers alike -- is written to push_queue as 'pending' and delivered from
# there. Without this worker the queue never drains: the panel happily reports
# "queued: 1" and the phone never rings, which reads as "push is broken". Every
# minute (the worker takes a flock and exits immediately on an empty queue), so a
# test send lands within a minute instead of within five.
echo "  > Scheduling the push delivery worker..."
PUSH_CRON_MARKER="# orbitra-push"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$PUSH_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "* * * * * php /var/www/orbitra/cli/push_cron.php --quiet >> /var/www/orbitra/var/logs/push.log 2>&1 $PUSH_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Push worker scheduled (every minute)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: * * * * * php /var/www/orbitra/cli/push_cron.php"
fi

# Comment cleaner. Reads new comments under ad posts (discovered by the
# creative sync) and hides/deletes them per the operator's rule sets. Dry-run
# by default; pauses itself on a Graph rate limit or a >30% error rate.
echo "  > Scheduling the comment cleaner..."
COMMENT_CRON_MARKER="# orbitra-comments"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$COMMENT_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "*/10 * * * * php /var/www/orbitra/cli/comment_cleaner_cron.php --quiet >> /var/www/orbitra/var/logs/comments.log 2>&1 $COMMENT_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Comment cleaner scheduled (every 10 minutes)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: */10 * * * * php /var/www/orbitra/cli/comment_cleaner_cron.php"
fi

# Creative fetch worker. The creative library's metadata sync (inside the cost
# aggregator) only queues platform files; the bytes arrive through this worker --
# original Facebook images/covers and videos, TikTok covers. Without it the
# library shows ads with metrics but no previews, which reads as "sync broken".
echo "  > Scheduling the creative fetch worker..."
CREATIVE_FETCH_CRON_MARKER="# orbitra-creative-fetch"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$CREATIVE_FETCH_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "*/5 * * * * php /var/www/orbitra/cli/creative_fetch_cron.php --quiet >> /var/www/orbitra/var/logs/creative_fetch.log 2>&1 $CREATIVE_FETCH_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Creative fetch worker scheduled (every 5 minutes)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: */5 * * * * php /var/www/orbitra/cli/creative_fetch_cron.php"
fi

# Cost aggregator. Pulls spend from the connected ad platforms and attributes it to
# clicks. Not scheduled, spend only moves when someone presses Sync -- and nothing
# in the panel says so, which reads as "the integration is broken".
echo "  > Scheduling the cost aggregator..."
AGGREGATOR_CRON_MARKER="# orbitra-aggregator"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$AGGREGATOR_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "*/15 * * * * php /var/www/orbitra/aggregator_cron.php >> /var/www/orbitra/var/logs/aggregator.log 2>&1 $AGGREGATOR_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Aggregator scheduled (every 15 minutes)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: */15 * * * * php /var/www/orbitra/aggregator_cron.php"
fi

# Telegram bot poller. Telegram only calls a webhook back over HTTPS on a real
# domain, and this installer hands out http://<ip>/admin.php -- so on a fresh
# box setWebhook is refused and no /start ever reaches the bot. The poller asks
# Telegram for updates instead, which needs no inbound connection. It exits
# immediately unless the panel put the bot in polling mode, so this costs a
# fork a minute on installs that use a webhook.
echo "  > Scheduling the Telegram bot poller..."
TELEGRAM_CRON_MARKER="# orbitra-telegram-poll"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$TELEGRAM_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "* * * * * php /var/www/orbitra/telegram_poll_cron.php --quiet >> /var/www/orbitra/var/logs/telegram_poll.log 2>&1 $TELEGRAM_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Telegram poller scheduled (every minute)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: * * * * * php /var/www/orbitra/telegram_poll_cron.php --quiet"
fi

# Telegram AD-FUNNEL poller. The "Telegram channel" offer runs on its own bots,
# never the admin bot (strangers from an ad must not reach the bot that reads the
# panel's statistics). This polls every funnel bot in parallel; it exits at once
# when none is configured, so the line is free on installs without the funnel.
echo "  > Scheduling the Telegram funnel poller..."
TG_FUNNEL_CRON_MARKER="# orbitra-tg-funnel"
if ! crontab -u www-data -l 2>/dev/null | grep -qF "$TG_FUNNEL_CRON_MARKER"; then
    {
        crontab -u www-data -l 2>/dev/null
        echo "* * * * * php /var/www/orbitra/cli/tg_funnel_poll_cron.php --quiet >> /var/www/orbitra/var/logs/tg_funnel_poll.log 2>&1 $TG_FUNNEL_CRON_MARKER"
    } | crontab -u www-data - 2>/dev/null \
      && echo "  > Telegram funnel poller scheduled (every minute)." \
      || echo "  > NOTE: could not write the crontab. Add this line manually: * * * * * php /var/www/orbitra/cli/tg_funnel_poll_cron.php --quiet"
fi

# Verification for everything scheduled above: the web user's crontab must
# actually contain the spool worker. The scheduling blocks print a NOTE when
# their crontab write fails, but a NOTE in a wall of installer output is how
# a server ends up with every background task silently dead (the exact bug
# this check exists for: no cron package, "crontab: command not found", zero
# workers from day one). The line is present on any healthy install, so
# failing here means the install is broken and must be re-run.
if crontab -u www-data -l 2>/dev/null | grep -qF "click_spool_cron.php"; then
    echo "  > ✓ Background workers are scheduled (crontab lists the click spool)."
else
    echo "ERROR: the web user's crontab does not contain the click-spool worker —"
    echo "       background tasks (spool, WAL checkpoints, postback queue, SSL, geo,"
    echo "       aggregator) would never run. Inspect the scheduling output above,"
    echo "       check 'systemctl status cron', and run the installer again."
    exit 1
fi

echo "  > Handing the installation over to www-data..."
chown -R www-data:www-data /var/www/orbitra
# ORB-016: the alias-free X-Accel location resolves through this self-pointing
# symlink. It normally arrives with the git checkout; -sfn re-points it if an
# exotic filesystem turned it into something else (a zip extract stores it as
# a plain file, which the -f here replaces).
ln -sfn . /var/www/orbitra/_internal_assets 2>/dev/null \
  && chown -h www-data:www-data /var/www/orbitra/_internal_assets 2>/dev/null \
  || echo "  > NOTE: could not create /var/www/orbitra/_internal_assets — landing assets will be served by PHP."
# Permissions are re-applied only where a root step created files. The MCP
# server's node_modules (when npm was available) is deliberately left alone:
# a blanket chmod 664 would strip the executable bit from the binaries npm
# installed and break them.
find /var/www/orbitra/frontend/dist -type d -exec chmod 775 {} \; 2>/dev/null || true
find /var/www/orbitra/frontend/dist -type f -exec chmod 664 {} \; 2>/dev/null || true

# Postback key. The default that ships in the repository is public — anyone
# can read fd12e72 in the open repo — so a fresh install must not keep it:
# /fd12e72/postback accepts forged conversions from anyone who knows the
# install is unmodified. The CLI below boots the database (a fresh install has
# none until the first request) and swaps the default for a random key; a key
# the operator already changed is kept, so re-running the installer never
# breaks live postback URLs. Runs as www-data so a database created here is
# owned by the web server, not root.
echo "  > Generating a private postback key..."
PB_KEY=$(sudo -u www-data php /var/www/orbitra/cli/generate_postback_key.php 2>/dev/null || true)
if [[ "$PB_KEY" =~ ^[0-9a-f]{24}$ ]]; then
    echo "  > ✓ Postback key generated (printed in the summary below)"
else
    PB_KEY=""
    echo "  > NOTE: could not generate a postback key automatically. Change it"
    echo "  >       manually in Settings -> Postback after setup."
fi

# Geo databases. A fresh install ships none, and a tracker that cannot resolve
# a country looks broken: empty geo columns, geo filters matching nothing,
# cloaking-by-country seeing everyone as Unknown. Download the free Sypex base
# right here so a fresh install works out of the box; a server that cannot
# reach sypexgeo.net just gets a NOTE — the tracker itself runs fine, and the
# panel banner plus Settings → Geo databases offer the install later. Runs as
# www-data (after the final chown) so the database file is web-owned.
echo "  > Downloading the free Sypex Geo database (country/city, ~50 MB)..."
if sudo -u www-data php /var/www/orbitra/cli/geo_update.php --quiet \
   && sudo -u www-data test -s /var/www/orbitra/var/geoip/SxGeoCity/SxGeoCity.dat; then
    echo "  > ✓ Geo database installed — country/city detection active"
else
    echo "  > NOTE: Sypex Geo could not be downloaded (no outbound access to"
    echo "  >       sypexgeo.net?). Install it later: Settings -> Geo databases."
fi

# Smoke tests to verify installation
echo "  > Running smoke tests..."
# Test 1: Verify _internal_assets location
if grep -q "location /_internal_assets/" /etc/nginx/sites-available/orbitra; then
    echo "  > ✓ Nginx config contains _internal_assets location"
else
    echo "  > ⚠ WARNING: _internal_assets location missing in nginx config"
fi

# Test 2: Verify ACME webroot is writable
if [ -w /var/www/orbitra/var/acme/.well-known/acme-challenge ]; then
    echo "  > ✓ ACME webroot is writable"
else
    echo "  > ⚠ WARNING: ACME webroot may not be writable"
fi

# Test 3: Check self-signed certificate exists
if [ -f /etc/orbitra/ssl/self-signed.crt ] && [ -f /etc/orbitra/ssl/self-signed.key ]; then
    echo "  > ✓ Self-signed certificate exists"
else
    echo "  > ⚠ WARNING: Self-signed certificate may be missing"
fi

# Test 4: Test nginx config syntax
if nginx -t 2>&1 | grep -q "successful"; then
    echo "  > ✓ Nginx configuration is valid"
else
    echo "  > ⚠ WARNING: Nginx configuration may have errors"
fi

# Test 5: the sudoers file this installer just wrote actually parses. A rule
# rejected here is dropped silently and the panel loses a privilege it believes
# it has — this is exactly how the wildcard `cat` rules died on Ubuntu 25.10,
# where the default sudo is sudo-rs and rejects wildcards in command arguments.
if command -v visudo >/dev/null 2>&1; then
    if visudo -c -f "$SUDOERS_FILE" >/dev/null 2>&1; then
        echo "  > ✓ sudo rules for the panel are valid"
    else
        echo "  > ⚠ WARNING: $SUDOERS_FILE has rules this sudo rejects:"
        visudo -c -f "$SUDOERS_FILE" 2>&1 | sed 's/^/      /'
    fi
fi

# Test 6: the web user can reach certbot through the fixed-argument wrapper.
# Everything about automatic SSL depends on this one answer. An invalid domain
# is passed on purpose: the wrapper must refuse it with exit 2, which proves
# the sudoers rule works and the script runs — without touching certbot state.
RC=0
sudo -u www-data sudo -n /usr/local/bin/orbitra-issue-cert 'not-a-valid-domain' >/dev/null 2>&1 || RC=$?
if [ "$RC" -eq 2 ]; then
    echo "  > ✓ The panel can issue certificates (orbitra-issue-cert reachable)"
else
    echo "  > ⚠ WARNING: the panel cannot run the certificate wrapper without a password."
    echo "      Automatic SSL will not work until $SUDOERS_FILE is fixed."
fi

# Test 6b: the web user can hand nginx a config through the validating
# wrapper. --check validates only and writes nothing.
RC=0
printf 'server {\n    listen 80;\n    root /var/www/orbitra;\n}\n' \
    | sudo -u www-data sudo -n /usr/local/bin/orbitra-install-nginx-conf --check >/dev/null 2>&1 || RC=$?
if [ "$RC" -eq 0 ]; then
    echo "  > ✓ The panel can update nginx (orbitra-install-nginx-conf reachable)"
else
    echo "  > ⚠ WARNING: the panel cannot run orbitra-install-nginx-conf (exit $RC)."
    echo "      Domain changes will not reach nginx until $SUDOERS_FILE is fixed."
fi

# Test 7: the web user can read a certificate once one exists. Tested on the
# directories, because that is where it fails: certbot makes them 0700 root,
# and an unreadable certificate is reported by the panel as a broken one.
if [ -d /etc/letsencrypt/live ]; then
    if sudo -u www-data test -x /etc/letsencrypt/live; then
        echo "  > ✓ The panel can read issued certificates"
    else
        echo "  > ⚠ WARNING: /etc/letsencrypt/live is closed to the web user —"
        echo "      certificates would be reported as broken. Fix:"
        echo "      sudo chmod 0755 /etc/letsencrypt /etc/letsencrypt/live /etc/letsencrypt/archive"
    fi
fi

# Test 8: the panel answers over HTTP on this machine. Everything above can be
# green while PHP-FPM is not actually serving, and the operator finds out only
# when the browser shows a blank page.
LOCAL_CODE="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 http://127.0.0.1/admin.php || echo 000)"
case "$LOCAL_CODE" in
    200|302) echo "  > ✓ The panel answers on this server (HTTP $LOCAL_CODE)" ;;
    000)     echo "  > ⚠ WARNING: the panel did not answer on 127.0.0.1 — check: systemctl status nginx php${PHP_V}-fpm" ;;
    *)       echo "  > ⚠ WARNING: the panel answered HTTP $LOCAL_CODE on 127.0.0.1 — check /var/www/orbitra/var/logs/php_errors.log" ;;
esac

echo "  > Smoke tests completed."

# Get public IP for output
SERVER_IP=${SERVER_IP:-$(curl -s http://checkip.amazonaws.com || echo "your_server_ip")}

echo "======================================================="
echo " ✅ INSTALLATION COMPLETED SUCCESSFULLY!                "
echo "======================================================="
echo " Complete the setup and create the first administrator:"
echo " 🔗 http://$SERVER_IP/admin.php                        "
echo ""
echo " This address keeps working after you park domains."
echo ""
echo " Once a domain points here and has a certificate (Domains section),"
echo " use https://your-domain/admin.php instead. A few integrations need it:"
echo " Telegram, for one, only calls a bot webhook back over HTTPS on a real"
echo " domain, never to an IP. Over the IP the bot falls back to polling."
echo ""
if [ -n "$PB_KEY" ]; then
echo " Your postback endpoint — give this URL to your ad network:"
echo " 🔗 http://$SERVER_IP/$PB_KEY/postback?subid={subid}&status={status}&payout={payout}"
echo "    Your own parked domains (https) work the same way, and the key"
echo "    stays changeable any time in Settings -> Postback."
fi
echo ""
echo " If the address does not open from outside (times out):"
echo "   - a provider-level firewall must allow inbound 80 and 443;"
echo "   - with ufw active this installer opened them already."
echo ""
echo " If the panel ever stops responding, rebuild the"
echo " web-server config from the database:"
echo "   sudo php /var/www/orbitra/cli/nginx_sync.php"
echo "======================================================="
echo " 🤖 AI assistant (MCP): connect Claude Desktop to your"
echo "    tracker to analyse & manage campaigns in plain text."
echo "    1) In the UI: Users -> API Keys -> generate a key."
echo "    2) See mcp/README.md for the Claude Desktop config."
echo "======================================================="
