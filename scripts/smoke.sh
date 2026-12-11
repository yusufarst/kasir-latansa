#!/bin/sh
# Post-deploy smoke of G-07 (docs/06, docs/07 §5). Read-only; never prints or passes credentials on the
# command line.
#
#   smoke.sh edge  Public checks from outside (smoke.yml in GitHub Actions): HTTP to HTTPS redirect and
#                  the TLS certificate. While HTTP Basic Auth restricts the app (pre-acceptance,
#                  COMMON-STANDARD §0.2 item 3) it checks that the restriction holds and reports the
#                  application checks as NOT VERIFIED; otherwise it runs them too.
#   smoke.sh app   Application checks through the proxy. On the server this is the Coolify scheduled task
#                  "smoke" of kasir-latansa-ops, authenticated with SMOKE_BASIC_AUTH from Coolify.
#
# Environment:
#   APP_URL           https origin (default https://kasir.latansajogja.co.id)
#   EXPECT_VERSION    /version must return it (default: APP_VERSION, baked into the image)
#   SMOKE_WAIT        seconds to wait for the deployment to answer (default 0)
#   SMOKE_BASIC_AUTH  user:password of the Basic Auth, only from Coolify; never in GitHub
#   SMOKE_CONNECT_TO  host:port to reach the proxy instead of DNS (server: coolify-proxy:443). TLS, SNI and
#                     the Host header stay those of APP_URL.
set -u

mode=${1:-edge}
APP_URL=${APP_URL:-https://kasir.latansajogja.co.id}
APP_URL=${APP_URL%/}
host=${APP_URL#https://}
host=${host%%/*}
expect=${EXPECT_VERSION:-${APP_VERSION:-}}
wait=${SMOKE_WAIT:-0}
fail=0

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT INT TERM

note() { if [ "${GITHUB_ACTIONS:-}" = true ]; then echo "::$1::$2"; else echo "$2"; fi; }
check() { if eval "$2"; then echo "PASS $1"; else note error "FAIL $1"; fail=1; fi; }

# Credentials reach curl through a private config file, never argv (visible in the process list) or output.
cfg="$tmp/curl.cfg"
(umask 077 && : > "$cfg")
if [ -n "${SMOKE_BASIC_AUTH:-}" ]; then
  esc=$(printf '%s' "$SMOKE_BASIC_AUTH" | sed 's/\\/\\\\/g; s/"/\\"/g')
  printf 'user = "%s"\n' "$esc" > "$cfg"
  unset esc
fi

# req <path> [curl options]: one request to APP_URL, through SMOKE_CONNECT_TO when set.
req() {
  path=$1
  shift
  if [ -n "${SMOKE_CONNECT_TO:-}" ]; then
    curl -s --max-time 15 -K "$cfg" --connect-to "$host:443:$SMOKE_CONNECT_TO" "$@" "$APP_URL$path"
  else
    curl -s --max-time 15 -K "$cfg" "$@" "$APP_URL$path"
  fi
}

code_of() { req "$1" -o /dev/null -w '%{http_code}'; }

# Wait until the deployment answers with one of the given codes (the router exists), at most SMOKE_WAIT s.
wait_for() {
  waited=0
  while :; do
    code=$(code_of /up)
    for ok in "$@"; do [ "$code" = "$ok" ] && return 0; done
    [ "$waited" -ge "$wait" ] && return 0
    echo "waiting: /up answered $code"
    sleep 10
    waited=$((waited + 10))
  done
}

app_checks() {
  if [ -n "$expect" ]; then
    waited=0
    while :; do
      got=$(req /version | sed -nE 's/.*"version":"([^"]*)".*/\1/p')
      [ "$got" = "$expect" ] && break
      [ "$waited" -ge "$wait" ] && break
      echo "waiting: /version = '${got}'"
      sleep 10
      waited=$((waited + 10))
    done
    check "/version is the released SHA (got '${got}')" '[ "$got" = "$expect" ]'
  else
    note warning "SKIP /version: no EXPECT_VERSION or APP_VERSION"
  fi

  up=$(code_of /up)
  check "/up 200 (got $up)" '[ "$up" = 200 ]'

  login=$(req /login -D "$tmp/headers" -o "$tmp/login.html" -w '%{http_code}')
  check "sign-in page renders (got $login)" '[ "$login" = 200 ] && grep -q "id=\"app\"" "$tmp/login.html"'
  # The app sends HSTS only for a request it sees as HTTPS, i.e. through a trusted proxy (TRUSTED_PROXIES).
  check "HSTS header (request seen as HTTPS through the trusted proxy)" 'grep -qi "^strict-transport-security: max-age=" "$tmp/headers"'
  cookie=$(grep -i "^set-cookie: kasir_latansa_session=" "$tmp/headers" || true)
  check "session cookie kasir_latansa_session" '[ -n "$cookie" ]'
  check "cookie Secure" 'echo "$cookie" | grep -qi "; secure"'
  check "cookie HttpOnly" 'echo "$cookie" | grep -qi "; httponly"'
  check "cookie SameSite=Lax" 'echo "$cookie" | grep -qi "; samesite=lax"'
  check "cookie host-only (no Domain)" '[ -n "$cookie" ] && ! echo "$cookie" | grep -qi "; domain="'

  # An absolute redirect built by the app keeps https and the public host only behind a trusted proxy.
  location=$(req / -o /dev/null -w '%{redirect_url}')
  check "app redirects stay on https://$host (got '$location')" 'case "$location" in "https://$host/"*) true ;; *) false ;; esac'

  req /this-page-does-not-exist-smoke -o "$tmp/404.html"
  check "no debug output on errors" '[ -s "$tmp/404.html" ] && ! grep -qiE "whoops|stack trace|vendor/laravel" "$tmp/404.html"'
}

edge_checks() {
  wait_for 200 401

  redirect=$(curl -s -o /dev/null --max-time 15 -w '%{http_code} %{redirect_url}' "http://$host/")
  check "HTTP redirects to HTTPS (got $redirect)" 'echo "$redirect" | grep -qE "^30[178] https://$host/"'

  expiry=$(echo | openssl s_client -servername "$host" -connect "$host:443" 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)
  if [ -n "$expiry" ]; then
    days=$(( ( $(date -d "$expiry" +%s) - $(date +%s) ) / 86400 ))
  else
    days=-1
  fi
  check "TLS certificate valid for at least 14 days (got $days)" '[ "$days" -ge 14 ]'
  check "TLS certificate trusted for $host" 'curl -s -o /dev/null --max-time 15 "https://$host/up"'

  req /up -o /dev/null -D "$tmp/edge"
  if grep -qi "^www-authenticate: basic" "$tmp/edge"; then
    for path in /up /version /login /; do
      restricted=$(code_of "$path")
      check "$path restricted by Basic Auth (got $restricted)" '[ "$restricted" = 401 ]'
    done
    note warning "NOT VERIFIED: G-07 application checks. Basic Auth restricts the app (pre-acceptance); run the authenticated smoke on the server (docs/07 §5)."
  else
    app_checks
  fi
}

case "$mode" in
  edge) edge_checks ;;
  app)
    wait_for 200
    app_checks
    ;;
  *) echo "usage: smoke.sh edge|app" >&2; exit 2 ;;
esac

if [ "$fail" = 0 ]; then echo "smoke $mode: passed"; else echo "smoke $mode: FAILED"; fi
exit "$fail"
