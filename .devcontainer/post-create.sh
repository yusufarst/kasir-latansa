#!/usr/bin/env bash
# Preview Codespace setup (COMMON-STANDARD §12.6, docs/PREVIEW-GUIDE.md): dependencies, migrations and
# synthetic demo data. Safe to run again: .env keeps its key, migrations are additive, and PreviewSeeder
# leaves an already seeded database unchanged (REV-13). Never connected to production.
set -euo pipefail

# KEY=VALUE in .env, replaced when present, appended otherwise.
set_env() {
    local key="$1" value="$2"
    if grep -q "^${key}=" .env; then
        sed -i "s|^${key}=.*|${key}=${value}|" .env
    else
        printf '%s=%s\n' "$key" "$value" >> .env
    fi
}

composer install --no-interaction --prefer-dist --no-progress
npm ci
if [ ! -f .env ]; then
    cp .env.example .env
    php artisan key:generate
fi
set_env APP_ENV local
set_env DB_HOST db
set_env DB_DATABASE kasir
set_env DB_USERNAME kasir
set_env DB_PASSWORD preview-only

# REV-14: absolute URLs use the codespace's public origin, never the forwarder's localhost.
origin="$(bash .devcontainer/preview-origin.sh)"

npm run build
php artisan migrate --force
# An already seeded preview is kept as it is (db:seed itself refuses a database that holds sales).
if [ "$(PGPASSWORD=preview-only psql -h db -U kasir -d kasir -tAc 'SELECT EXISTS (SELECT 1 FROM sales)')" = "t" ]; then
    echo "Data demo sudah ada; tidak diubah."
else
    php artisan db:seed --class='Database\Seeders\PreviewSeeder' --force | tee -a storage/logs/demo-accounts.txt
fi
touch storage/logs/demo-accounts.txt
chmod 600 storage/logs/demo-accounts.txt
echo "Pratinjau siap: $origin (port 8000, privat). Akun demo ada di storage/logs/demo-accounts.txt (data sintetis)."
