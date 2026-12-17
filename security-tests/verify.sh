#!/usr/bin/env bash
# CISM security verification: one check per issue (I-01 .. I-21) in the remediation doc.
# Run against a LOCAL deployment only, with CISM_TRAINING_ENABLED=true. It changes data:
# resets training fixtures and creates test users, materials and suppliers.
# Run at most once a minute (login and upload rate limits).
#
# Docker (from the project folder, after `docker compose up --build -d`):
#   MODE=docker bash security-tests/verify.sh
#
# Without Docker (PHP and Postgres on this machine; PGUSER/PGPASSWORD = a Postgres admin):
#   PGUSER=postgres PGPASSWORD=... PSQL=psql PHP=php bash security-tests/verify.sh
#   Optional: RACE_APIS="http://127.0.0.1:8000/api http://127.0.0.1:8001/api" spreads the
#   race test over several backend processes (PHP's dev server handles one request at a time).
set -u
API=${API:-http://127.0.0.1:${CISM_HTTP_PORT:-8081}/api}
MODE=${MODE:-local}
ROOT=$(cd "$(dirname "$0")/.." && pwd)
TMP=$(mktemp -d)
PW='CismDemo!2026'
RUN=$RANDOM$RANDOM
P=0; F=0
envval() { grep -E "^$2=" "$1" 2>/dev/null | tail -1 | cut -d= -f2-; }

if [ "$MODE" = docker ]; then
  DC=(docker compose --project-directory "$ROOT")
  LABPW=$(envval "$ROOT/.env" CISM_LAB_PASSWORD); APPUSER=cism_app
  sql()      { "${DC[@]}" exec -T db psql -U cism_admin -d "$1" -tAc "$2" 2>/dev/null; }
  labsql()   { "${DC[@]}" exec -T -e PGPASSWORD="$LABPW" db psql -h 127.0.0.1 -U cism_lab -d "$1" -tAc 'select 1' >/dev/null 2>&1; }
  artisan()  { "${DC[@]}" exec -T backend php artisan "$@"; }
  artisan_off() { "${DC[@]}" exec -T -e CISM_TRAINING_ENABLED=false backend php artisan "$@"; }
  labfiles() { "${DC[@]}" exec -T backend sh -c 'ls storage/app/private/training-lab 2>/dev/null | wc -l'; }
else
  PSQL=${PSQL:-psql}; PHP=${PHP:-php}
  [ -n "${PGPASSWORD:-}" ] || { echo "Set PGUSER and PGPASSWORD to a Postgres admin account (or use MODE=docker)."; exit 2; }
  export PGHOST=${PGHOST:-127.0.0.1}
  LABPW=$(envval "$ROOT/backend/.env" LAB_DB_PASSWORD); APPUSER=$(envval "$ROOT/backend/.env" DB_USERNAME)
  sql()      { "$PSQL" -d "$1" -tAc "$2" 2>/dev/null; }
  labsql()   { PGPASSWORD="$LABPW" "$PSQL" -U cism_lab -d "$1" -tAc 'select 1' >/dev/null 2>&1; }
  artisan()  { "$PHP" "$ROOT/backend/artisan" "$@"; }
  artisan_off() { CISM_TRAINING_ENABLED=false "$PHP" "$ROOT/backend/artisan" "$@"; }
  labfiles() { ls "$ROOT/backend/storage/app/private/training-lab" 2>/dev/null | wc -l; }
fi
lab() { sql cism_training "$1"; }

req() { # req METHOD PATH TOKEN [curl args...] -> CODE, BODY
  local m=$1 p=$2 t=$3; shift 3
  local h=(-H 'Accept: application/json')
  [ -n "$t" ] && h+=(-H "Authorization: Bearer $t")
  local out; out=$(curl -s -w $'\n%{http_code}' -X "$m" "$API$p" "${h[@]}" "$@")
  CODE=${out##*$'\n'}; BODY=${out%$'\n'*}
}
json() { req "$1" "$2" "$3" -H 'Content-Type: application/json' --data "$4" "${@:5}"; }
check() { # check ID DESCRIPTION CONDITION
  if eval "$3"; then echo "PASS $1 $2"; P=$((P+1)); else echo "FAIL $1 $2 (HTTP $CODE: ${BODY:0:140})"; F=$((F+1)); fi
}
login() { json POST /login "" "{\"email\":\"$1\",\"password\":\"$2\"}"; echo "$BODY" | sed -nE 's/.*"token":"([^"]+)".*/\1/p'; }

A=$(login admin@cism.local "$PW"); W=$(login warehouse@cism.local "$PW")
R1=$(login requester1@cism.local "$PW"); R2=$(login requester2@cism.local "$PW")
[ -n "$A" ] && [ -n "$W" ] && [ -n "$R1" ] && [ -n "$R2" ] || { echo "Cannot log in the demo accounts; is the app running?"; exit 2; }
json POST /admin/fixtures/reset "$A" '{}'

# --- Access control and business logic -------------------------------------
json POST /users/access "$R1" '{"id":8,"role":"admin"}'
check I-01 "requester cannot change a role" '[ "$CODE" = 403 ] && [ "$(lab "select role from training_lab where id=8")" = requester ]'

json POST /requests/inspection "$R2" '{"id":6}'; c1=$CODE
json POST /requests/inspection "$R1" '{"id":6}'
check I-04 "requester sees only their own request" '[[ "$c1" =~ ^40[34]$ ]] && [ "$CODE" = 200 ]'

json POST /requests/approval "$R1" '{"id":10}'; c1=$CODE
json POST /requests/approval "$A" '{"id":10}'
check I-05 "approval needs admin and enough stock" '[ "$c1" = 403 ] && [ "$CODE" = 422 ] && [ "$(lab "select status from training_lab where id=10")" = pending ]'

json POST /materials/update-stock "$W" '{"id":9,"stock":9999,"reserved":0}'; c1=$CODE
json POST /materials/update-stock "$A" '{"id":9,"stock":9999}'
check I-06 "stock and reserved cannot be set directly" '[ "$c1" = 403 ] && [ "$CODE" = 422 ] && [ "$(lab "select stock::int from training_lab where id=9")" = 20 ]'

# The PHP dev server on Windows answers one request at a time; RACE_APIS can list several
# backend processes (same DB) so the 20 requests really overlap.
RACE=(${RACE_APIS:-$API}); for i in $(seq 20); do curl -s -o /dev/null -X POST "${RACE[$((i % ${#RACE[@]}))]}/inventory/reservations" -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $W" --data '{"quantity":1}' & done; wait
res=$(lab "select reserved::int from training_lab where id=11")
check I-07 "20 parallel reservations never exceed stock 10 (reserved=$res)" '[ "${res:-99}" -le 10 ]'

# --- Authentication and sessions ---------------------------------------------
json POST /sessions "" '{"email":"training@cism.local","password":"wrong"}'; c1=$CODE
json POST /sessions "" '{"email":"training@cism.local"}'; c2=$CODE
json POST /sessions "" '{"email":"training@cism.local","password":"TrainingOnly!2026"}'
check I-03 "training login needs the right password" '[ "$c1" = 401 ] && [ "$c2" = 401 ] && [ "$CODE" = 200 ]'

json PUT /users/4 "$A" '{"active":false}'
req GET /profile "$R2"; c1=$CODE
json PUT /users/4 "$A" '{"active":true}'
check I-10 "a deactivated user's token stops working" '[ "$c1" = 401 ]'
exp=$(artisan config:show sanctum.expiration 2>/dev/null | grep -oE '[0-9]+|null' | tail -1)
check I-10b "API tokens expire (sanctum.expiration=$exp)" '[[ "$exp" =~ ^[0-9]+$ ]]'

req GET /users "$A"
check I-11 "user list holds no password hashes" '[ "$CODE" = 200 ] && ! grep -q "password\|remember_token" <<<"$BODY"'

json POST /users "$A" "{\"name\":\"Weak $RUN\",\"email\":\"weak$RUN@cism.local\",\"password\":\"Password12\",\"role\":\"requester\"}"; c1=$CODE
json PUT /profile/password "$R1" '{"current_password":"wrong-password","password":"N3w-Passw0rd!x","password_confirmation":"N3w-Passw0rd!x"}'
check I-13 "weak password refused; password change checks the current one" '[ "$c1" = 422 ] && [ "$CODE" = 422 ]'

# --- Input, output and files -------------------------------------------------
json POST /reports/inventory/preview "$W" "{\"search\":\"x' OR 1=1 --\"}"; b1=$BODY
json POST /reports/inventory/preview "$W" "{\"search\":\"x' UNION SELECT 1,current_user,3 --\"}"
check I-02 "report search is not SQL injectable" '! grep -q "\"count\":[1-9]" <<<"$b1" && ! grep -q cism_lab <<<"$BODY"'

json POST /suppliers "$A" "{\"name\":\"XSS $RUN\",\"notes\":\"<img src=x onerror=alert(1)>ok\"}"; b1=$BODY
json POST /suppliers/notes "$A" '{"content":"<script>alert(1)</script>ok"}'
check I-08 "supplier notes keep no HTML tags" '! grep -q "<img\|<script" <<<"$b1$BODY"'

printf '%%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%%%EOF\n' > "$TMP/real.pdf"
printf '<html><script>alert(1)</script></html>' > "$TMP/page.html"
req POST /documents/check "$W" -F "file=@$TMP/page.html"; c1=$CODE
req POST /documents/check "$W" -F "file=@$TMP/real.pdf"
check I-09 "upload check accepts PDF only" '[ "$c1" = 422 ] && [ "$CODE" = 200 ]'

json POST /materials "$A" "{\"sku\":\"CSV-$RUN\",\"name\":\"=HYPERLINK(\\\"http://example.invalid\\\",\\\"x\\\") $RUN\",\"reorder_level\":1,\"unit\":\"L\"}"
req GET "/reports/inventory?search=$RUN" "$A"
check I-15 "CSV export neutralises formulas" 'grep -q "'"'"'=HYPERLINK" <<<"$BODY"'

# --- Logging and configuration -----------------------------------------------
before=$(lab "select count(*) from training_audits where case_key='logging'")
json POST /audit-logs/events "$A" '{"event":"verify-run"}'
after=$(lab "select count(*) from training_audits where case_key='logging'")
check I-14 "security events are recorded ($before -> $after)" '[ "${after:-0}" -gt "${before:-0}" ]'
json POST /login "" '{"email":"nobody@cism.local","password":"x"}' -H 'X-Forwarded-For: 203.0.113.7'
ip=$(sql cism "select ip from audit_logs where event='login_failed' order by id desc limit 1")
if [ "$MODE" = docker ]; then
  # nginx overwrites X-Forwarded-For with the real address, so a forged value must not reach the log.
  check I-14b "audit log ignores a forged client IP (got $ip)" '[ -n "$ip" ] && [ "$ip" != 203.0.113.7 ]'
else
  # Behind the local dev proxy the header passes through: Laravel must read it from a trusted proxy.
  check I-14b "audit log keeps the forwarded client IP (got $ip)" '[ "$ip" = 203.0.113.7 ]'
fi

hdr=$(curl -s -D - -o /dev/null "$API/profile" -H "Authorization: Bearer $A")
check I-16 "API sends security headers" 'grep -qi "^x-content-type-options: nosniff" <<<"$hdr" && grep -qi "^content-security-policy:" <<<"$hdr" && grep -qi "^x-frame-options:" <<<"$hdr" && grep -qi "^referrer-policy:" <<<"$hdr"'
check I-16b "nginx config sends security headers" 'grep -q "Content-Security-Policy" "$ROOT/frontend/nginx.conf"'

check I-17 "no secrets hard-coded in docker-compose.yml" '! grep -qE "APP_KEY: base64|PASSWORD: [^$]" "$ROOT/docker-compose.yml"'

su=$(sql postgres "select rolsuper from pg_roles where rolname='$APPUSER'")
labsql cism_training; labown=$?   # sanity: the lab password itself works
labsql cism; labconn=$?
check I-18 "app is not a DB superuser ($APPUSER=$su); cism_lab can open only its own DB" '[ "$su" = f ] && [ "$labown" = 0 ] && [ "$labconn" != 0 ]'

n=$(artisan_off route:list --path=api --json 2>/dev/null | grep -oE 'users\\?/access|requests\\?/approval|inventory\\?/reservations|preview' | wc -l)
check I-19 "training routes are gone when switched off ($n found)" '[ "$n" = 0 ]'

json PUT /users/1 "$A" '{"active":false}'; c1=$CODE
req DELETE /users/1 "$A"; c2=$CODE
[ "$c1" = 200 ] && sql cism "update users set active=true where id=1" >/dev/null   # undo if it went through
check I-20 "the last admin cannot be disabled or deleted" '[ "$c1" = 422 ] && [ "$c2" = 422 ]'

codes=""; for i in $(seq 12); do req POST /documents/check "$W" -F "file=@$TMP/real.pdf"; codes+="$CODE "; done
stored=$(labfiles | tr -d ' \r')
check I-21 "upload check is rate limited and keeps no files ($codes| $stored stored)" 'grep -q 429 <<<"$codes" && [ "$stored" = 0 ]'

# Brute force last: it locks a throwaway account for a minute.
json POST /users "$A" "{\"name\":\"BF $RUN\",\"email\":\"bf$RUN@cism.local\",\"password\":\"Str0ng-Passw0rd!\",\"role\":\"requester\"}"
codes=""; for i in $(seq 6); do json POST /login "" "{\"email\":\"bf$RUN@cism.local\",\"password\":\"wrong$i\"}" -H "X-Forwarded-For: 198.51.100.$i"; codes+="$CODE "; done
check I-12 "repeated failures lock the account across IPs ($codes)" '[[ "$codes" == *429* ]]'

json POST /admin/fixtures/reset "$A" '{}'
rm -rf "$TMP"
echo "---"; echo "$P passed, $F failed"
[ "$F" = 0 ]
