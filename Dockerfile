# Orbitra — everything in one container: nginx + PHP-FPM 8.4 + cron + certbot,
# the same stack install.sh puts on a bare Debian/Ubuntu server, supervised by
# supervisord. User data (database, landings, offers, uploads, geo databases,
# logs, Let's Encrypt certificates) lives in the /data volume; the image only
# carries code, so an update is `docker compose pull && docker compose up -d`.
#
#   docker compose up -d          # see docker-compose.yml
#
# Build locally:  docker build -t orbitra .

FROM debian:trixie-slim

ARG COMPOSER_VER=2.10.3
ARG COMPOSER_SHA256=7a2d379d5b8ffdaa028580ef26494c36d2feef4b178d3dd1473a4dbc5e17c8d6

ENV DEBIAN_FRONTEND=noninteractive \
    ORBITRA_DIR=/var/www/orbitra

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
        ca-certificates curl git unzip openssl sudo cron supervisor tini \
        nginx certbot \
        php8.4-fpm php8.4-cli php8.4-sqlite3 php8.4-curl php8.4-mbstring \
        php8.4-xml php8.4-zip php8.4-intl php8.4-bcmath \
 && rm -rf /var/lib/apt/lists/* \
 && rm -f /etc/nginx/sites-enabled/default /etc/cron.d/certbot

# systemctl stand-in: the panel reloads nginx through `sudo systemctl reload nginx`.
COPY docker/systemctl /usr/local/bin/systemctl
RUN chmod 0755 /usr/local/bin/systemctl

COPY . /var/www/orbitra
WORKDIR /var/www/orbitra

# PHP dependencies with the same pinned, checksum-verified Composer install.sh uses.
RUN curl -fsSL "https://getcomposer.org/download/${COMPOSER_VER}/composer.phar" -o /tmp/composer.phar \
 && echo "${COMPOSER_SHA256}  /tmp/composer.phar" | sha256sum -c - \
 && COMPOSER_ALLOW_SUPERUSER=1 php /tmp/composer.phar install --no-dev --prefer-dist --no-interaction --optimize-autoloader \
 && rm -f /tmp/composer.phar

# PHP limits as install.sh sets them: 256 MB uploads (landing / offer ZIPs),
# worker output in the log, a pool sized for a tracker rather than the stock 5.
RUN sed -i "s/^upload_max_filesize = .*/upload_max_filesize = 256M/; s/^post_max_size = .*/post_max_size = 256M/" /etc/php/8.4/fpm/php.ini \
 && sed -i -E \
        -e "s/^;?[[:space:]]*catch_workers_output[[:space:]]*=.*/catch_workers_output = yes/" \
        -e "s/^pm\.max_children[[:space:]]*=.*/pm.max_children = 24/" \
        -e "s/^pm\.start_servers[[:space:]]*=.*/pm.start_servers = 4/" \
        -e "s/^pm\.min_spare_servers[[:space:]]*=.*/pm.min_spare_servers = 2/" \
        -e "s/^pm\.max_spare_servers[[:space:]]*=.*/pm.max_spare_servers = 8/" \
        /etc/php/8.4/fpm/pool.d/www.conf \
 && sed -i "s#^;\?error_log = .*#error_log = /proc/self/fd/2#" /etc/php/8.4/fpm/php-fpm.conf

# Root helpers, sudo rules and nginx limits — the very script bare servers run
# (swap is the host's business here, hence ORBITRA_SKIP_SWAP).
RUN mkdir -p /run/php var/logs \
 && ORBITRA_SKIP_SWAP=1 ORBITRA_DIR=/var/www/orbitra bash cli/server_setup.sh \
 && crontab -u www-data docker/crontab \
 && mkdir -p /etc/orbitra && touch /etc/orbitra/docker \
 && ln -sfn . /var/www/orbitra/_internal_assets \
 && rm -rf .git tests docs remote_leadforge_backup "Claude outputs" \
 && chown -R www-data:www-data /var/www/orbitra

COPY docker/supervisord.conf /etc/orbitra/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/orbitra-entrypoint
RUN chmod 0755 /usr/local/bin/orbitra-entrypoint

VOLUME ["/data"]
EXPOSE 80 443

HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
  CMD curl -fsS -o /dev/null -w '%{http_code}' http://127.0.0.1/admin.php | grep -qE '^(200|302)$' || exit 1

ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/orbitra-entrypoint"]
CMD ["/usr/bin/supervisord", "-c", "/etc/orbitra/supervisord.conf"]
