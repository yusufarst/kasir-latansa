# Release image (COMMON-STANDARD §12.2, docs/07-DEPLOYMENT.md §2). Every base image is pinned by
# digest; release.yml builds it with APP_VERSION set to the commit SHA.

# Node LTS for the asset build, copied into the PHP build stage because the Wayfinder Vite plugin
# runs `php artisan wayfinder:generate` during `npm run build`.
FROM node:24-trixie-slim@sha256:83079001d4ca6bf276035aa1c7b819b9542fc87a858a4fdc52ccc014bbf92143 AS node

# rclone 1.76.0 (MIT), a static binary: the image digest locks the version and the checksum below
# locks the file (§12.5, app:backup-files).
FROM rclone/rclone:1.76.0@sha256:7cbeec24a44f206067597c0368be4de90ae19a64d5113c7d1938bd737a81e466 AS rclone

# PostgreSQL 18 client tools for the ops worker's backups (docs/09 §6.3): pg_dump and pg_restore
# must match the server's major version. Same digest as the postgres service image of ci.yml.
FROM postgres:18-trixie@sha256:64c8b0d31e4ab6ea665e8426ea406a94bf52de3c05b3a4a8bf713704eefa9328 AS pgclient
RUN set -eux; \
    mkdir -p /out/bin /out/lib; \
    for tool in pg_dump pg_restore psql; do cp "/usr/lib/postgresql/18/bin/$tool" /out/bin/; done; \
    for tool in /out/bin/*; do ldd "$tool" | awk '/=> \// {print $3}'; done | sort -u \
        | grep -Ev '/(libc|libm|libdl|libpthread|librt|libresolv)\.so' \
        | while read -r lib; do cp -L "$lib" /out/lib/; done; \
    LD_LIBRARY_PATH=/out/lib ldd /out/bin/pg_dump | { ! grep 'not found'; }; \
    /out/bin/pg_dump --version

# ---- Build: Composer without dev packages, then the Vite build ----
FROM serversideup/php:8.4-cli@sha256:23b5c440a89451626eaef5e3280506e21790e56f54760a7d6af7fe2e3d550939 AS build
USER root
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && node --version && npm --version
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-autoloader --no-scripts
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
# Artisan boots without a .env and without an APP_KEY for the Wayfinder step, so the session is left unencrypted for
# this one command (booting Fortify resolves the session guard, and an encrypted session needs the key); the runtime
# image keeps the encrypted default. Only runtime files go on to the next stage.
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && SESSION_ENCRYPT=false npm run build \
    && rm -rf node_modules resources/js resources/css bootstrap/cache/*.php \
    && test ! -e .env && test ! -e tests && test ! -e docs

# ---- Runtime ----
FROM serversideup/php:8.4-fpm-nginx@sha256:16cdaa48597fbf4d43955737670ae30cd976000ab61a6c73536e0767aec0cf99

ARG APP_VERSION=dev
ARG SOURCE_URL=https://github.com/yusufarst/kasir-latansa

USER root
RUN install-php-extensions gd exif intl bcmath \
    && php -r 'exit(gd_info()["WebP Support"] && gd_info()["JPEG Support"] && gd_info()["PNG Support"] ? 0 : 1);'
COPY --from=rclone /usr/local/bin/rclone /usr/local/bin/rclone
RUN echo "6d70a3da98c5cf2d4d6296d431c2c2ea30f39e16f39add10b96155a526ad87e8  /usr/local/bin/rclone" | sha256sum -c - \
    && rclone version | head -1
# PostgreSQL 18 client: its own libraries live in /opt/pg18/lib and only these three tools see them
# (the image's libpq for pdo_pgsql stays as it is). The checks fail the build if the version is not
# 18 or any library is missing.
COPY --from=pgclient /out/ /opt/pg18/
RUN set -eux; \
    for tool in pg_dump pg_restore psql; do \
        printf '#!/bin/sh\nLD_LIBRARY_PATH=/opt/pg18/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}\nexport LD_LIBRARY_PATH\nexec /opt/pg18/bin/%s "$@"\n' "$tool" > "/usr/local/bin/$tool"; \
        chmod 0755 "/usr/local/bin/$tool"; \
        LD_LIBRARY_PATH=/opt/pg18/lib ldd "/opt/pg18/bin/$tool" | { ! grep 'not found'; }; \
    done; \
    pg_dump --version | grep -q 'PostgreSQL) 18\.' \
    && pg_restore --version | grep -q 'PostgreSQL) 18\.' \
    && psql --version | grep -q 'PostgreSQL) 18\.'
USER www-data

# Start-up links storage and builds caches only. It never migrates: production migrations run only
# through kasir:migrate after the owner authorizes them (docs/09 §5).
ENV APP_VERSION=${APP_VERSION} \
    PHP_OPCACHE_ENABLE=1 \
    HEALTHCHECK_PATH=/up \
    NGINX_LISTEN_IP_PROTOCOL=ipv4 \
    AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION=false \
    LOG_CHANNEL=stderr

LABEL org.opencontainers.image.source=${SOURCE_URL} \
      org.opencontainers.image.revision=${APP_VERSION} \
      org.opencontainers.image.title="Kasir Latansa" \
      org.opencontainers.image.licenses="UNLICENSED"

WORKDIR /var/www/html
COPY --chown=www-data:www-data --from=build /app /var/www/html
RUN mkdir -p storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && test ! -e .env && test ! -e tests && test ! -e docs
