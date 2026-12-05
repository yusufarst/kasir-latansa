#!/usr/bin/env bash
# Idempotent toolchain setup for Claude Code Cloud sessions (docs/08 §1): PHP 8.4 with the app's
# extensions, Composer, Node LTS and PostgreSQL 18, then the app's dependencies and a test database.
#
#   scripts/cloud-setup.sh            native packages when the session's network allows them
#   scripts/cloud-setup.sh --docker   PHP 8.4 and PostgreSQL 18 in Docker (when PPAs are blocked)
#
# Synthetic data only. Never point this at production. If neither path can install, run the tests
# through GitHub Actions and read the results with `gh`.
set -euo pipefail

MODE="${1:-native}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DB_USER=kasir
DB_PASSWORD=postgres # local test database only
PHP_EXT="bcmath exif gd intl pdo_pgsql pgsql"

have() { command -v "$1" > /dev/null 2>&1; }
php_ok() { have php && php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);'; }

native_php() {
    php_ok && return
    . /etc/os-release
    sudo_() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo "$@"; fi; }
    sudo_ apt-get update -y
    sudo_ apt-get install -y ca-certificates curl gnupg lsb-release software-properties-common unzip
    if [ "$ID" = ubuntu ]; then
        sudo_ add-apt-repository -y ppa:ondrej/php
    else
        curl -fsSL https://packages.sury.org/php/apt.gpg | sudo_ gpg --dearmor -o /usr/share/keyrings/sury-php.gpg
        echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ $VERSION_CODENAME main" \
            | sudo_ tee /etc/apt/sources.list.d/sury-php.list > /dev/null
    fi
    sudo_ apt-get update -y
    sudo_ apt-get install -y php8.4-cli php8.4-bcmath php8.4-gd php8.4-intl php8.4-pgsql php8.4-mbstring php8.4-xml php8.4-curl php8.4-zip
}

native_postgres() {
    have psql && psql --version | grep -q ' 18' && return
    . /etc/os-release
    sudo_() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo "$@"; fi; }
    curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc | sudo_ gpg --dearmor -o /usr/share/keyrings/pgdg.gpg
    echo "deb [signed-by=/usr/share/keyrings/pgdg.gpg] https://apt.postgresql.org/pub/repos/apt $VERSION_CODENAME-pgdg main" \
        | sudo_ tee /etc/apt/sources.list.d/pgdg.list > /dev/null
    sudo_ apt-get update -y
    sudo_ apt-get install -y postgresql-18
    sudo_ service postgresql start
    sudo_ -u postgres psql -tc "SELECT 1 FROM pg_roles WHERE rolname='$DB_USER'" | grep -q 1 \
        || sudo_ -u postgres psql -c "CREATE ROLE $DB_USER LOGIN SUPERUSER PASSWORD '$DB_PASSWORD'"
}

docker_toolchain() {
    have docker || { echo "Docker is not available" >&2; exit 1; }
    docker info > /dev/null 2>&1 || { (dockerd > /tmp/dockerd.log 2>&1 &) ; sleep 5; }
    if ! docker image inspect kasir-php:8.4 > /dev/null 2>&1; then
        docker build -t kasir-php:8.4 - <<DOCKERFILE
FROM serversideup/php:8.4-cli
USER root
RUN install-php-extensions $PHP_EXT
DOCKERFILE
    fi
    if [ ! -x /usr/local/bin/php84 ]; then
        cat > /usr/local/bin/php84 <<'WRAPPER'
#!/bin/sh
exec docker run --rm -i --network host -u 0 -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer -v "$PWD":"$PWD" -w "$PWD" --entrypoint php kasir-php:8.4 "$@"
WRAPPER
        chmod +x /usr/local/bin/php84
    fi
    if ! docker ps --format '{{.Names}}' | grep -qx pg18; then
        docker rm -f pg18 > /dev/null 2>&1 || true
        docker run -d --name pg18 -p 5432:5432 -e POSTGRES_USER=$DB_USER -e POSTGRES_PASSWORD=$DB_PASSWORD \
            -e POSTGRES_DB=kasir_test postgres:18 > /dev/null
        for _ in $(seq 1 30); do docker exec pg18 pg_isready -U $DB_USER > /dev/null 2>&1 && break; sleep 1; done
    fi
}

node_lts() {
    have node && [ "$(node -p 'process.versions.node.split(".")[0]')" -ge 22 ] && return
    curl -fsSL https://deb.nodesource.com/setup_lts.x | bash -
    apt-get install -y nodejs
}

if [ "$MODE" = "--docker" ]; then
    docker_toolchain
    PHP=php84
    COMPOSER="php84 /tmp/composer.phar"
    [ -f /tmp/composer.phar ] || curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o /tmp/composer.phar
else
    native_php
    native_postgres
    PHP=php
    have composer || { curl -fsSL https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer; }
    COMPOSER=composer
fi
node_lts

cd "$ROOT"
$COMPOSER install --no-interaction --prefer-dist --no-progress
npm ci
if [ ! -f .env ]; then
    cp .env.example .env
    sed -i "s/^DB_DATABASE=.*/DB_DATABASE=kasir_e2e/; s/^DB_USERNAME=.*/DB_USERNAME=$DB_USER/; s/^DB_PASSWORD=.*/DB_PASSWORD=$DB_PASSWORD/" .env
    $PHP artisan key:generate
fi
for db in kasir_test kasir_e2e; do
    PGPASSWORD=$DB_PASSWORD psql -h 127.0.0.1 -U $DB_USER -d postgres -tc "SELECT 1 FROM pg_database WHERE datname='$db'" 2> /dev/null | grep -q 1 \
        || PGPASSWORD=$DB_PASSWORD psql -h 127.0.0.1 -U $DB_USER -d postgres -c "CREATE DATABASE $db" 2> /dev/null \
        || docker exec pg18 psql -U $DB_USER -d kasir_test -c "CREATE DATABASE $db" > /dev/null 2>&1 || true
done
$PHP artisan wayfinder:generate --with-form
echo "Ready. Tests: $PHP vendor/bin/pest · npx vitest run · npm run lint · npm run types · npm run build"
