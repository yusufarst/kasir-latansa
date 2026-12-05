# Preview Codespace image (COMMON-STANDARD §12.6): PHP 8.4 CLI with the app's extensions and Node LTS.
FROM node@sha256:83079001d4ca6bf276035aa1c7b819b9542fc87a858a4fdc52ccc014bbf92143 AS node
# node:24-trixie-slim

FROM serversideup/php@sha256:23b5c440a89451626eaef5e3280506e21790e56f54760a7d6af7fe2e3d550939
# serversideup/php:8.4-cli (Debian trixie)
USER root
RUN install-php-extensions bcmath exif gd intl pdo_pgsql pgsql \
    && apt-get update && apt-get install -y --no-install-recommends git postgresql-client \
    && rm -rf /var/lib/apt/lists/*
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
