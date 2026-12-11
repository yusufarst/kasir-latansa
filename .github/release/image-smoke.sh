#!/usr/bin/env bash
# Image smoke (docs/07 §2 step 2): starts KASIR_IMAGE with PostgreSQL 18 and checks migrations from
# empty (run explicitly: the image never migrates on start; /up is 503 before and 200 after), /version = EXPECTED_VERSION, kasir:integrity, a non-root user and no .env, tests or docs.
# E2E-POS-01 then runs against it from the workflow. Usage: KASIR_IMAGE=… EXPECTED_VERSION=… image-smoke.sh
set -euo pipefail
cd "$(dirname "$0")"
: "${KASIR_IMAGE:?}" "${EXPECTED_VERSION:?}"
export KASIR_IMAGE
SMOKE_APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"
export SMOKE_APP_KEY
compose() { docker compose -f compose.smoke.yaml "$@"; }
fail() { echo "::error::image smoke: $1"; compose logs app | tail -100; exit 1; }

# The app container cannot be healthy yet: /up answers 503 while the database lacks the image's
# migrations (docs/09 §5 step 8). Wait for the web server, check that 503, then migrate.
compose up -d --no-deps db && compose up -d --wait --wait-timeout 120 db || fail 'the database did not start'
compose up -d --no-deps app || fail 'the app container did not start'
code=000
for _ in $(seq 1 60); do
  code=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/up || true)
  [ "$code" = 000 ] || break
  sleep 3
done
[ "$code" = 503 ] || fail "/up before migrations is '$code', expected 503"
[ "$(compose exec -T app php artisan migrate:status 2>&1 | grep -c Ran || true)" = 0 ] || fail 'the container migrated on start'
# No --isolated: its lock lives in the cache_locks table, which an empty database does not have yet.
compose exec -T app php artisan migrate --force || fail 'migrations from empty failed'
compose up -d --wait --wait-timeout 300 app || fail 'the container did not become healthy (/up) after migrating'

[ "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/up)" = 200 ] || fail '/up is not 200'
version=$(curl -sf http://127.0.0.1:8080/version | sed -E 's/.*"version":"([^"]*)".*/\1/')
[ "$version" = "$EXPECTED_VERSION" ] || fail "/version is '$version', expected '$EXPECTED_VERSION'"

[ "$(compose exec -T app php artisan migrate:status --pending 2>&1 | grep -c Pending || true)" = 0 ] || fail 'migrations pending'
compose exec -T app php artisan kasir:integrity || fail 'kasir:integrity failed'

uid=$(compose exec -T app id -u)
[ "$uid" != 0 ] || fail 'the container runs as root'
for path in .env tests docs node_modules; do
  ! compose exec -T app test -e "/var/www/html/$path" || fail "the image contains $path"
done

# The server-side smoke (docs/07 §5) runs scripts/smoke.sh inside the image with curl.
compose exec -T app sh -c 'command -v curl > /dev/null && sh -n /var/www/html/scripts/smoke.sh' || fail 'scripts/smoke.sh or curl missing in the image'

# Synthetic data for E2E-POS-01 and FT-DEPLOY-01 (fictional users; DemoSeeder refuses production).
compose exec -T app php artisan db:seed --class='Database\Seeders\DemoSeeder' --force > /dev/null || fail 'DemoSeeder failed'

# FT-DEPLOY-01 (docs/09 §12): a second deploy of the image over the same database and files volume
# migrates nothing and keeps every row and file.
counts() {
  compose exec -T db psql -U kasir_app -d kasir -tAc "SELECT concat_ws('/', (SELECT count(*) FROM migrations), (SELECT count(*) FROM users),
    (SELECT count(*) FROM products), (SELECT count(*) FROM sales), (SELECT count(*) FROM audit_logs), (SELECT count(*) FROM system_identity))"
}
before=$(counts) || fail 'cannot count rows before the redeploy'
compose exec -T app sh -c 'echo smoke > storage/app/private/deploy-marker.txt' || fail 'cannot write to the files volume'
compose up -d --no-deps --force-recreate --wait --wait-timeout 300 app || fail 'the redeployed container did not become healthy'
after=$(counts) || fail 'cannot count rows after the redeploy'
[ "$before" = "$after" ] || fail "rows changed across the redeploy: $before -> $after"
compose exec -T app test -f storage/app/private/deploy-marker.txt || fail 'the files volume did not survive the redeploy'
compose exec -T app rm storage/app/private/deploy-marker.txt
echo 'image smoke: passed'
