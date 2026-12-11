#!/usr/bin/env bash
# Writes the preview's public origin into .env (REV-14), on create and on every start, so a codespace
# whose variables arrive late still gets it. Codespaces provides CODESPACE_NAME and
# GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN; outside a codespace the preview stays on localhost.
set -euo pipefail
cd "$(dirname "$0")/.."

set_env() {
    local key="$1" value="$2"
    if grep -q "^${key}=" .env; then
        sed -i "s|^${key}=.*|${key}=${value}|" .env
    else
        printf '%s=%s\n' "$key" "$value" >> .env
    fi
}

name="${CODESPACE_NAME:-}"
domain="${GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN:-}"
if [ -n "$name" ] && [ -n "$domain" ]; then
    origin="https://${name}-8000.${domain}"
    set_env APP_URL "$origin"
    set_env KASIR_PREVIEW_ORIGIN "$origin"
    set_env SESSION_SECURE_COOKIE true
elif grep -q '^KASIR_PREVIEW_ORIGIN=https://' .env; then
    # Set earlier (by an earlier start or by hand): keep it.
    origin="$(sed -n 's/^KASIR_PREVIEW_ORIGIN=//p' .env)"
else
    origin="http://localhost:8000"
    set_env APP_URL "$origin"
    set_env KASIR_PREVIEW_ORIGIN ""
    set_env SESSION_SECURE_COOKIE false
fi
php artisan config:clear >/dev/null
echo "$origin"
