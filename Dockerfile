# Release image (COMMON-STANDARD §12.2, docs/07-DEPLOYMENT.md §2). Every base image is pinned by
# digest; release.yml builds it with APP_VERSION set to the commit SHA.

# Node LTS for the asset build, copied into the PHP build stage because the Wayfinder Vite plugin
# runs `php artisan wayfinder:generate` during `npm run build`.
FROM node:24-trixie-slim@sha256:83079001d4ca6bf276035aa1c7b819b9542fc87a858a4fdc52ccc014bbf92143 AS node

# rclone 1.76.0 (MIT), a static binary: the image digest locks the version and the checksum below
# locks the file (§12.5, app:backup-files).
FROM rclone/rclone:1.76.0@sha256:7cbeec24a44f206067597c0368be4de90ae19a64d5113c7d1938bd737a81e466 AS rclone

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
# Artisan boots without a .env for the Wayfinder step; only runtime files go on to the next stage.
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && npm run build \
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
