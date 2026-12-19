#!/bin/bash
# Orbitra container start: wire the /data volume into the code tree, bring the
# database schema up to date, write the nginx config for the parked domains,
# then hand over to supervisord (nginx + php-fpm + cron).
set -euo pipefail

APP=/var/www/orbitra
DATA=${ORBITRA_DATA:-/data}
WEB=www-data

log() { echo "[orbitra] $*"; }
as_web() { su -s /bin/sh "$WEB" -c "$*"; }

mkdir -p "$DATA"/{db,var,landings,offers,uploads,geo,popup-images,letsencrypt,ssl} \
         "$DATA"/data/{leadforge_staging,leadforge_downloads,leadforge_tmp} \
         /run/php

# link <path inside the app> <path in the volume>: the app keeps its own paths,
# the bytes live in the volume. A real directory shipped in the image (an empty
# landings/ with .gitkeep) is merged into the volume once, then replaced.
link() {
    local src="$1" dst="$2"
    if [ -L "$src" ]; then
        [ "$(readlink "$src")" = "$dst" ] && return 0
        rm -f "$src"
    elif [ -d "$src" ]; then
        cp -an "$src"/. "$dst"/ 2>/dev/null || true
        rm -rf "$src"
    elif [ -e "$src" ]; then
        rm -f "$src"
    fi
    ln -s "$dst" "$src"
}

for d in var landings offers uploads geo popup-images; do
    link "$APP/$d" "$DATA/$d"
done
for d in leadforge_staging leadforge_downloads leadforge_tmp; do
    link "$APP/data/$d" "$DATA/data/$d"
done
# SQLite resolves the symlink to the real file, so its -wal / -shm companions
# are created next to it in the volume, not in the image.
link "$APP/orbitra_db.sqlite" "$DATA/db/orbitra_db.sqlite"
link /etc/letsencrypt "$DATA/letsencrypt"
link /etc/orbitra/ssl "$DATA/ssl"

mkdir -p "$DATA"/var/{logs,locks,cache,geoip/SxGeoCity,acme/.well-known/acme-challenge}
mkdir -p /etc/letsencrypt/live /etc/letsencrypt/archive /etc/letsencrypt/renewal-hooks/deploy
chmod 0755 /etc/letsencrypt /etc/letsencrypt/live /etc/letsencrypt/archive
if [ ! -f /etc/letsencrypt/renewal-hooks/deploy/00-orbitra-readable.sh ]; then
    printf '#!/bin/sh\nchmod 0755 /etc/letsencrypt /etc/letsencrypt/live /etc/letsencrypt/archive 2>/dev/null || true\n' \
        > /etc/letsencrypt/renewal-hooks/deploy/00-orbitra-readable.sh
    chmod 0755 /etc/letsencrypt/renewal-hooks/deploy/00-orbitra-readable.sh
fi

# Everything in the volume except the certificates belongs to the web user.
# Only what is not already theirs is touched, so a big volume starts fast.
find "$DATA" -path "$DATA/letsencrypt" -prune -o -path "$DATA/ssl" -prune -o \
    ! -user "$WEB" -print0 | xargs -0 -r chown -h "$WEB:$WEB"

# Schema migrations run on the first connection; do it as the web user so the
# database files are theirs, not root's.
log "database: $DATA/db/orbitra_db.sqlite"
as_web "php -r 'require \"$APP/config.php\";'" >/dev/null

if [ ! -f "$DATA/.initialized" ]; then
    log "first start: generating a private postback key"
    PB_KEY=$(as_web "php $APP/cli/generate_postback_key.php" 2>/dev/null || true)
    [ -n "$PB_KEY" ] && log "postback key: $PB_KEY (also in Settings -> Postback)"
    touch "$DATA/.initialized"
fi

# The free Sypex Geo database (~50 MB) is fetched in the background so the
# panel comes up at once; the monthly cron keeps it current afterwards.
if [ ! -s "$DATA/var/geoip/SxGeoCity/SxGeoCity.dat" ]; then
    log "geo database missing — downloading in the background"
    ( as_web "php $APP/cli/geo_update.php --quiet >> $APP/var/logs/geo_update.log 2>&1" || true ) &
fi

# nginx config for every parked domain (plus the self-signed catch-all), the
# same generator the panel uses after a domain change.
log "writing the nginx config"
if ! php "$APP/cli/nginx_sync.php" > "$DATA/var/logs/nginx_sync.log" 2>&1; then
    log "nginx_sync failed (see var/logs/nginx_sync.log) — keeping the previous config"
fi
# nginx_sync ran as root and opened the database: hand the files back.
chown -h "$WEB:$WEB" "$DATA"/db/* 2>/dev/null || true
nginx -t

log "starting nginx, php-fpm and cron"
exec "$@"
