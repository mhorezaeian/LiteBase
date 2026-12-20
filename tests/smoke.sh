#!/usr/bin/env bash
# Minimal black-box checks against a running LiteBase. Usage: tests/smoke.sh http://127.0.0.1:8080
set -u
BASE="${1:-http://127.0.0.1:8080}"; fail=0
ok()  { echo "ok   - $1"; }
bad() { echo "FAIL - $1"; fail=1; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
check() { local want="$1" name="$2"; shift 2; local got; got=$(code "$@"); [ "$got" = "$want" ] && ok "$name ($got)" || bad "$name (expected $want, got $got)"; }

check 200 "health"                         "$BASE/api/health"
curl -s "$BASE/api/health" | grep -q '"version"' && ok "health reports version" || bad "health reports version"
check 404 "unknown API route"              "$BASE/api/nope"
check 401 "collections list needs auth"    "$BASE/api/collections"
check 403 ".htaccess is not downloadable"  "$BASE/.htaccess"
check 403 "hidden data dir is blocked"     "$BASE/.lbdata-0000/app.db"
check 403 "legacy data/ is blocked"        "$BASE/data/app.db"
check 400 "wrong superuser login is rejected" -X POST -H 'Content-Type: application/json' \
      -d '{"identity":"nobody@example.com","password":"wrong-password"}' "$BASE/api/collections/_superusers/auth-with-password"
check 401 "superuser records need auth" -X POST -H 'Content-Type: application/json' -d '{}' "$BASE/api/collections/_superusers/records"
curl -sI "$BASE/" | grep -qi '^content-security-policy:' && ok "CSP header on the panel" || bad "CSP header on the panel"
curl -sI "$BASE/api/health" | grep -qi '^x-content-type-options: nosniff' && ok "nosniff on API" || bad "nosniff on API"
exit $fail
