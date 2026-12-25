# syntax=docker/dockerfile:1
# WAFFRLI backend — PRODUCTION images (build context: repository root).
#
#   target "app": PHP 8.3 FPM + CLI with the Laravel code baked in. The same
#                 image runs php-fpm, the queue worker, the scheduler and Reverb.
#   target "web": nginx serving backend/public and passing PHP to "app".
#
# Ubuntu 24.04's own PHP 8.3 packages are used (as in the dev image). The one
# compiled extension is ext-uv, for Reverb (see the "uv" stage). No secrets are
# baked in: configuration comes from the environment at runtime; config/route/view
# caches are built at container start.

ARG UBUNTU_VERSION=24.04
ARG NODE_VERSION=22
ARG NGINX_VERSION=1.27

# ---------------------------------------------------------------- php base ---
FROM ubuntu:${UBUNTU_VERSION} AS php-base
ENV DEBIAN_FRONTEND=noninteractive
# Optional extra CA certificates (corporate TLS inspection): docker/certs/*.crt (git-ignored).
COPY docker/certs/ /usr/local/share/ca-certificates/extra/
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates tini procps \
    && update-ca-certificates \
    && apt-get install -y --no-install-recommends \
        php8.3-fpm php8.3-cli php8.3-mysql php8.3-bcmath php8.3-intl php8.3-gd php8.3-zip \
        php8.3-mbstring php8.3-xml php8.3-curl php8.3-redis php8.3-opcache libuv1t64 \
    && rm -rf /var/lib/apt/lists/* \
    && ln -s /usr/sbin/php-fpm8.3 /usr/local/bin/php-fpm \
    && mkdir -p /var/www/html /run/php && chown -R www-data:www-data /var/www /run/php \
    && sed -i -e 's|^error_log = .*|error_log = /proc/self/fd/2|' -e 's|^pid = .*|pid = /run/php/php-fpm.pid|' /etc/php/8.3/fpm/php-fpm.conf
# 2026-12-23: dashboard image uploads are converted to WebP (GD) with EXIF orientation:
# fail the build early if the PHP image lacks either encoder/reader.
RUN php -r 'exit(function_exists("imagewebp") && function_exists("imagecreatefromstring") && function_exists("exif_read_data") ? 0 : 1);' \
    || (echo "php8.3-gd with WebP and the exif extension are required" >&2; exit 1)
COPY docker/backend/php.ini /etc/php/8.3/fpm/conf.d/99-waffrli.ini
COPY docker/backend/php.ini /etc/php/8.3/cli/conf.d/99-waffrli.ini
COPY docker/backend/www.conf /etc/php/8.3/fpm/pool.d/www.conf
WORKDIR /var/www/html

# ---------------------------------------------------------------------- uv ---
# 2026-12-24: without an event loop extension Reverb falls back to stream_select(),
# which cannot watch file descriptors above 1,024: at about 1,000 connected apps it
# exits and disconnects everyone (docs/performance/2000-user-capacity-audit.md).
# ext-uv is the loop Reverb's documentation recommends; Ubuntu has no package for it.
FROM php-base AS uv
ADD --checksum=sha256:f220353c12ea5745283f4d901845f5c12708a7f40b2b08d0329cc9c50a756c7a \
    https://github.com/amphp/ext-uv/archive/refs/tags/v0.3.0.tar.gz /tmp/ext-uv.tar.gz
RUN apt-get update && apt-get install -y --no-install-recommends php8.3-dev libuv1-dev gcc make && rm -rf /var/lib/apt/lists/* \
    && mkdir /tmp/ext-uv && tar -xzf /tmp/ext-uv.tar.gz -C /tmp/ext-uv --strip-components=1 \
    && cd /tmp/ext-uv && phpize && ./configure && make -j"$(nproc)" \
    && install -D -m 0644 modules/uv.so /out/uv.so

# ------------------------------------------------------------------ vendor ---
FROM php-base AS vendor
RUN apt-get update && apt-get install -y --no-install-recommends git unzip && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
COPY backend/ ./
# post-autoload-dump runs package:discover and filament:upgrade (publishes Filament assets into public/).
RUN CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync DB_CONNECTION=sqlite DB_DATABASE=:memory: \
    composer dump-autoload --no-dev --optimize \
    && rm -rf tests e2e api-tests docs scripts compose.yaml phpunit.xml .env* storage/logs/* \
    && rm -f bootstrap/cache/*.php

# ------------------------------------------------------------------ assets ---
FROM node:${NODE_VERSION}-alpine AS assets
WORKDIR /var/www/html
COPY backend/package.json backend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY --from=vendor /var/www/html ./
# Build tools (the Tailwind CLI included) can write files that only their owner may read
# (0600). The web image runs nginx as an unprivileged user, so every public asset is made
# world-readable here, once, for both images: directories 0755, files 0644. Symlinks are
# not followed; public/storage is created later, in the app and web stages.
RUN npm run build && npm run build:admin-theme && rm -rf node_modules \
    && find public -type d -exec chmod 0755 {} + \
    && find public -type f -exec chmod 0644 {} +

# --------------------------------------------------------------------- app ---
FROM php-base AS app
COPY --from=assets --chown=www-data:www-data /var/www/html /var/www/html
COPY --chmod=0755 docker/backend/entrypoint.sh /usr/local/bin/waffrli-entrypoint
# CLI only: Reverb needs it, PHP-FPM does not. Fail the build if Reverb would not use it.
COPY --from=uv /out/uv.so /tmp/uv.so
RUN mv /tmp/uv.so "$(php -r 'echo ini_get("extension_dir");')/uv.so" \
    && echo 'extension=uv.so' > /etc/php/8.3/cli/conf.d/30-uv.ini \
    && php -r 'require "vendor/autoload.php"; $loop = get_class(React\EventLoop\Loop::get()); echo $loop, PHP_EOL; exit($loop === "React\EventLoop\ExtUvLoop" ? 0 : 1);'
RUN mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs bootstrap/cache \
    && ln -sfn ../storage/app/public public/storage \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
EXPOSE 9000 8080
ENTRYPOINT ["tini", "--", "waffrli-entrypoint"]
CMD ["php-fpm", "--nodaemonize", "--force-stderr"]

# --------------------------------------------------------------------- web ---
FROM nginxinc/nginx-unprivileged:${NGINX_VERSION}-alpine AS web
COPY docker/backend/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=assets /var/www/html/public /var/www/html/public
# public/storage points at the shared storage volume, mounted read-only at the same path.
USER root
RUN ln -sfn ../storage/app/public /var/www/html/public/storage && rm -f /var/www/html/public/hot
USER nginx
# Build-time guard, as the nginx user that serves the files: the key Filament and Vite
# assets must exist and be readable, and no public file or directory may be unreadable.
# A failure stops the build, so an unreadable asset never reaches production (HTTP 403).
RUN set -eu; cd /var/www/html/public; \
    for f in css/filament/admin/theme.css css/filament/filament/app.css js/filament/filament/app.js build/manifest.json; do \
        test -f "$f" || { echo "missing public asset: $f" >&2; exit 1; }; \
        test -r "$f" || { echo "nginx cannot read: $f" >&2; exit 1; }; \
    done; \
    bad=$(find . -path ./storage -prune -o -type d -print | while read -r d; do { test -r "$d" && test -x "$d"; } || echo "$d"; done; \
          find . -path ./storage -prune -o -type f -print | while read -r f; do test -r "$f" || echo "$f"; done); \
    if [ -n "$bad" ]; then echo "nginx cannot read these public paths:" >&2; echo "$bad" | head -n 50 >&2; exit 1; fi
EXPOSE 8080
