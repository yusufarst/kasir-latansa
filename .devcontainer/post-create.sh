#!/usr/bin/env bash
# Preview Codespace setup (COMMON-STANDARD §12.6): dependencies, migrations and synthetic demo data.
# DemoSeeder generates the demo password for this codespace and prints it; it refuses production.
set -euo pipefail

composer install --no-interaction --prefer-dist --no-progress
npm ci
if [ ! -f .env ]; then
    cp .env.example .env
    sed -i 's/^APP_ENV=.*/APP_ENV=local/; s/^DB_HOST=.*/DB_HOST=db/; s/^DB_DATABASE=.*/DB_DATABASE=kasir/; s/^DB_USERNAME=.*/DB_USERNAME=kasir/; s/^DB_PASSWORD=.*/DB_PASSWORD=preview-only/' .env
    php artisan key:generate
fi
npm run build
php artisan migrate --force
php artisan db:seed --class='Database\Seeders\DemoSeeder' --force | tee storage/logs/demo-accounts.txt
echo "Pratinjau siap di port 8000. Akun demo ada di storage/logs/demo-accounts.txt (data sintetis)."
