#!/usr/bin/env bash
# CISM security regression tests (black-box, via HTTP).
# Usage: BASE=http://127.0.0.1:8081 DEMO_PASSWORD='...' [LAB=1] ./scripts/security-tests.sh
# LAB=1 also runs the training-endpoint tests (requires LAB_ENABLED=true on the server).
# Exit code = number of failed tests.
BASE="${BASE:-http://127.0.0.1:8081}"
PW="${DEMO_PASSWORD:-CismDemo!2026}"
LAB="${LAB:-0}"
pass=0; fail=0
ok(){ echo "PASS  $1"; pass=$((pass+1)); }
ko(){ echo "FAIL  $1  -> $2"; fail=$((fail+1)); }
check(){ if [ "$2" = "$3" ]; then ok "$1"; else ko "$1" "expected '$3' got '$2'"; fi; }

JSON=(-H 'Content-Type: application/json' -H 'Accept: application/json')
code(){ curl -s -o /dev/null -w '%{http_code}' "$@"; }
login_token(){ curl -s -X POST "$BASE/api/login" "${JSON[@]}" -d "{\"email\":\"$1\",\"password\":\"$2\"}" | sed -n 's/.*"token":"\([^"]*\)".*/\1/p'; }
auth(){ echo "Authorization: Bearer $1"; }

ADMIN=$(login_token admin@cism.local "$PW"); WH=$(login_token warehouse@cism.local "$PW")
R1=$(login_token requester1@cism.local "$PW"); R2=$(login_token requester2@cism.local "$PW")
[ -n "$ADMIN" ] && [ -n "$WH" ] && [ -n "$R1" ] && [ -n "$R2" ] || { echo "Cannot log in demo accounts (check DEMO_PASSWORD/BASE)"; exit 99; }

echo "== Authentication & session =="
check "TC-AUTH-01 wrong password rejected" "$(code -X POST $BASE/api/login "${JSON[@]}" -d '{"email":"admin@cism.local","password":"wrong-password"}')" 422
n429=0; for i in 1 2 3 4 5 6 7 8; do c=$(code -X POST $BASE/api/login "${JSON[@]}" -d '{"email":"bruteforce-probe@cism.local","password":"x'$i'"}'); [ "$c" = 429 ] && n429=$((n429+1)); done
[ "$n429" -ge 1 ] && ok "TC-AUTH-02 brute force locked out (429)" || ko "TC-AUTH-02 brute force locked out (429)" "no 429 after 8 failed attempts"
check "TC-AUTH-03 unauthenticated request w/o Accept header -> 401 (no 500)" "$(code $BASE/api/profile)" 401
check "TC-AUTH-04 garbage bearer token -> 401" "$(code $BASE/api/profile -H 'Authorization: Bearer 1|garbage' -H 'Accept: application/json')" 401
# disabled user token revocation
EMAIL="sectest-$RANDOM@cism.local"
UID_=$(curl -s -X POST $BASE/api/users "${JSON[@]}" -H "$(auth $ADMIN)" -d "{\"name\":\"Sec Test\",\"email\":\"$EMAIL\",\"password\":\"Str0ng-Passw0rd!\",\"role\":\"requester\"}" | sed -n 's/.*"id":\([0-9]*\).*/\1/p')
T=$(login_token "$EMAIL" 'Str0ng-Passw0rd!')
check "TC-AUTH-05a new user can use own token" "$(code $BASE/api/profile -H "$(auth $T)" -H 'Accept: application/json')" 200
curl -s -o /dev/null -X PUT $BASE/api/users/$UID_ "${JSON[@]}" -H "$(auth $ADMIN)" -d '{"active":false}'
check "TC-AUTH-05b token of disabled user is rejected" "$(code $BASE/api/profile -H "$(auth $T)" -H 'Accept: application/json')" 401
check "TC-AUTH-05c disabled user cannot log in again" "$(code -X POST $BASE/api/login "${JSON[@]}" -d "{\"email\":\"$EMAIL\",\"password\":\"Str0ng-Passw0rd!\"}")" 422
check "TC-AUTH-06 weak password rejected on user creation" "$(code -X POST $BASE/api/users "${JSON[@]}" -H "$(auth $ADMIN)" -d '{"name":"W","email":"weak@cism.local","password":"aaaaaaaaaa","role":"requester"}')" 422

echo "== Authorization / data exposure =="
check "TC-AUTHZ-01 requester cannot list users" "$(code $BASE/api/users -H "$(auth $R1)" -H 'Accept: application/json')" 403
check "TC-AUTHZ-02 requester cannot read audit logs" "$(code $BASE/api/audit_logs -H "$(auth $R1)" -H 'Accept: application/json')" 403
check "TC-AUTHZ-03 warehouse cannot create user" "$(code -X POST $BASE/api/users "${JSON[@]}" -H "$(auth $WH)" -d '{"name":"X","email":"x@cism.local","password":"Str0ng-Passw0rd!","role":"admin"}')" 403
check "TC-AUTHZ-04 requester cannot approve" "$(code -X POST $BASE/api/requests/1/decision "${JSON[@]}" -H "$(auth $R1)" -d '{"decision":"approved"}')" 403
check "TC-AUTHZ-05 admin cannot issue stock" "$(code -X POST $BASE/api/requests/1/issue "${JSON[@]}" -H "$(auth $ADMIN)")" 403
if curl -s $BASE/api/users -H "$(auth $ADMIN)" -H 'Accept: application/json' | grep -qiE '"password"|remember_token|\$2y\$'; then ko "TC-DATA-01 user list leaks password hash" "password field present"; else ok "TC-DATA-01 user list does not leak password hash"; fi
if curl -s $BASE/api/documents -H "$(auth $WH)" -H 'Accept: application/json' | grep -q '"path"'; then ko "TC-DATA-02 documents list leaks storage path" "path present"; else ok "TC-DATA-02 documents list hides storage path"; fi
ADMIN_ID=$(curl -s $BASE/api/profile -H "$(auth $ADMIN)" -H 'Accept: application/json' | sed -n 's/.*"id":\([0-9]*\).*/\1/p')
check "TC-AUTHZ-06 admin cannot disable own account" "$(code -X PUT $BASE/api/users/$ADMIN_ID "${JSON[@]}" -H "$(auth $ADMIN)" -d '{"active":false}')" 422
check "TC-AUTHZ-07 admin cannot demote own account" "$(code -X PUT $BASE/api/users/$ADMIN_ID "${JSON[@]}" -H "$(auth $ADMIN)" -d '{"role":"requester"}')" 422
check "TC-AUTHZ-08 admin cannot delete own account" "$(code -X DELETE $BASE/api/users/$ADMIN_ID "${JSON[@]}" -H "$(auth $ADMIN)")" 422
if curl -s -X PUT $BASE/api/users/$UID_ "${JSON[@]}" -H "$(auth $ADMIN)" -d '{"name":"Sec Test 2"}' | grep -qiE '"password"|\$2y\$'; then ko "TC-DATA-03 user update response leaks hash" "hash present"; else ok "TC-DATA-03 user update response hides hash"; fi
curl -s -o /dev/null -X DELETE $BASE/api/users/$UID_ "${JSON[@]}" -H "$(auth $ADMIN)"

echo "== Business logic / input validation =="
M=$(curl -s $BASE/api/materials -H "$(auth $R1)" -H 'Accept: application/json' | sed -n 's/.*"data":\[{"id":\([0-9]*\).*/\1/p')
check "TC-VAL-01 absurd quantity rejected (no 500)" "$(code -X POST $BASE/api/requests "${JSON[@]}" -H "$(auth $R1)" -d "{\"material_id\":$M,\"quantity\":999999999999999,\"purpose\":\"x\"}")" 422
check "TC-VAL-02 search param as array -> 422 (no 500)" "$(code "$BASE/api/materials?search[]=a" -H "$(auth $ADMIN)" -H 'Accept: application/json')" 422
check "TC-VAL-03 material without hazard_class can be created (no 500)" "$(code -X POST $BASE/api/materials "${JSON[@]}" -H "$(auth $ADMIN)" -d "{\"sku\":\"SEC-$RANDOM\",\"name\":\"NoHazard\",\"hazard_class\":\"\",\"reorder_level\":1,\"unit\":\"L\"}")" 200
RID=$(curl -s -X POST $BASE/api/requests "${JSON[@]}" -H "$(auth $R1)" -d "{\"material_id\":$M,\"quantity\":0.5,\"purpose\":\"sec test\"}" | sed -n 's/.*"id":\([0-9]*\).*/\1/p')
check "TC-IDOR-01 requester2 cannot read requester1 request" "$(code $BASE/api/requests/$RID -H "$(auth $R2)" -H 'Accept: application/json')" 404
check "TC-IDOR-02 owner can read own request" "$(code $BASE/api/requests/$RID -H "$(auth $R1)" -H 'Accept: application/json')" 200
check "TC-IDOR-03 requester2 list excludes requester1 request" "$(curl -s $BASE/api/requests -H "$(auth $R2)" -H 'Accept: application/json' | grep -c "\"id\":$RID,")" 0

echo "== File upload & export =="
printf 'MZ\x90\x00 not a pdf <script>alert(1)</script>' > /tmp/evil.pdf
check "TC-UP-01 fake PDF (wrong magic bytes) rejected" "$(code -X POST $BASE/api/documents -H "$(auth $WH)" -H 'Accept: application/json' -F "material_id=$M" -F 'file=@/tmp/evil.pdf;type=application/pdf')" 422
printf '%%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%%%EOF\n' > /tmp/ok.pdf
check "TC-UP-02 valid PDF accepted" "$(code -X POST $BASE/api/documents -H "$(auth $WH)" -H 'Accept: application/json' -F "material_id=$M" -F 'file=@/tmp/ok.pdf;type=application/pdf')" 200
check "TC-UP-03 requester cannot upload" "$(code -X POST $BASE/api/documents -H "$(auth $R1)" -H 'Accept: application/json' -F "material_id=$M" -F 'file=@/tmp/ok.pdf;type=application/pdf')" 403
SKU="CSV-$RANDOM"
MID=$(curl -s -X POST $BASE/api/materials "${JSON[@]}" -H "$(auth $ADMIN)" -d "{\"sku\":\"$SKU\",\"name\":\"=HYPERLINK(\\\"http://evil.test\\\",\\\"x\\\")\",\"reorder_level\":1,\"unit\":\"L\"}" | sed -n 's/.*"id":\([0-9]*\).*/\1/p')
if curl -s "$BASE/api/reports/inventory?type=inventory" -H "$(auth $WH)" | grep "$SKU" | grep -q ',"=HYPERLINK\|,=HYPERLINK'; then ko "TC-CSV-01 CSV formula injection neutralised" "cell starts with ="; else ok "TC-CSV-01 CSV formula injection neutralised"; fi
curl -s -o /dev/null -X DELETE $BASE/api/materials/$MID "${JSON[@]}" -H "$(auth $ADMIN)"

echo "== Transport / headers =="
H=$(curl -s -D - -o /dev/null $BASE/)
for h in 'x-content-type-options: nosniff' 'x-frame-options' 'content-security-policy' 'referrer-policy'; do echo "$H" | grep -qi "^$h" && ok "TC-HDR frontend sends $h" || ko "TC-HDR frontend sends $h" "missing"; done
echo "$H" | grep -qiE '^server: nginx/[0-9]' && ko "TC-HDR nginx version hidden" "$(echo "$H" | grep -i '^server')" || ok "TC-HDR nginx version hidden"
HA=$(curl -s -D - -o /dev/null $BASE/api/profile -H 'Accept: application/json')
echo "$HA" | grep -qi '^x-powered-by' && ko "TC-HDR X-Powered-By hidden" "present" || ok "TC-HDR X-Powered-By hidden"
echo "$HA" | grep -qiE '^server: Apache/[0-9]' && ko "TC-HDR Apache version hidden" "$(echo "$HA" | grep -i '^server')" || ok "TC-HDR Apache version hidden"
echo "$HA" | grep -qi '^cache-control:.*no-store' && ok "TC-HDR API responses not cacheable" || ko "TC-HDR API responses not cacheable" "no-store missing"
check "TC-HDR dotfiles not served" "$(code $BASE/.env)" 404
check "TC-HDR docs not served" "$(code $BASE/README.md)" 404

if [ "$LAB" = 1 ]; then
echo "== Training endpoints (LAB_ENABLED=true) =="
P='-H Content-Type:application/json -H Accept:application/json'
cnt(){ sed -n 's/.*"count":\([0-9]*\).*/\1/p'; }
check "TC-LAB-01 SQL injection in report preview" "$(curl -s -X POST $BASE/api/reports/inventory/preview $P -H "$(auth $ADMIN)" -d "{\"search\":\"zzz' OR '1'='1\"}" | cnt)" 0
check "TC-LAB-02 requester cannot use report preview" "$(code -X POST $BASE/api/reports/inventory/preview $P -H "$(auth $R1)" -d '{"search":"a"}')" 403
check "TC-LAB-03 IDOR on request inspection (r1 reads r2 row)" "$(code -X POST $BASE/api/requests/inspection $P -H "$(auth $R1)" -d '{"id":7}')" 404
check "TC-LAB-04 owner can inspect own row" "$(code -X POST $BASE/api/requests/inspection $P -H "$(auth $R1)" -d '{"id":6}')" 200
check "TC-LAB-05 requester cannot change roles" "$(code -X POST $BASE/api/users/access $P -H "$(auth $R1)" -d '{"id":8,"role":"admin"}')" 403
check "TC-LAB-06 requester cannot approve workflow" "$(code -X POST $BASE/api/requests/approval $P -H "$(auth $R1)" -d '{"id":10}')" 403
check "TC-LAB-07 approval blocked when stock insufficient" "$(code -X POST $BASE/api/requests/approval $P -H "$(auth $ADMIN)" -d '{"id":10}')" 422
check "TC-LAB-08 requester cannot overwrite stock" "$(code -X POST $BASE/api/materials/update-stock $P -H "$(auth $R1)" -d '{"id":9,"stock":999999}')" 403
check "TC-LAB-09 supplier note: r2 cannot edit r1 row" "$(code -X POST $BASE/api/suppliers/notes $P -H "$(auth $R2)" -d '{"id":4,"content":"pwn"}')" 404
check "TC-LAB-10 /sessions rejects wrong password" "$(code -X POST $BASE/api/sessions $P -d '{"email":"training@cism.local","password":"anything"}')" 401
check "TC-LAB-11 upload check rejects non-PDF" "$(code -X POST $BASE/api/documents/check -H "$(auth $R1)" -H 'Accept: application/json' -F 'file=@/tmp/evil.pdf;type=application/pdf')" 422
curl -s -o /dev/null -X POST $BASE/api/admin/fixtures/reset $P -H "$(auth $ADMIN)"
for i in $(seq 1 20); do curl -s -o /dev/null -X POST $BASE/api/inventory/reservations $P -H "$(auth $R1)" -d '{"quantity":1}' & done; wait
RES=$(curl -s -X POST $BASE/api/inventory/reservations $P -H "$(auth $R1)" -d '{"quantity":0.01}' | sed -n 's/.*"reserved":\([0-9.]*\).*/\1/p')
awk -v r="${RES:-99}" 'BEGIN{exit !(r<=10)}' && ok "TC-LAB-12 concurrent reservations never exceed stock (reserved=$RES)" || ko "TC-LAB-12 concurrent reservations never exceed stock" "reserved=$RES > stock 10"
check "TC-LAB-13 reset restricted to admin" "$(code -X POST $BASE/api/admin/fixtures/reset $P -H "$(auth $R1)")" 403
curl -s -o /dev/null -X POST $BASE/api/admin/fixtures/reset $P -H "$(auth $ADMIN)"
fi

echo; echo "Result: $pass passed, $fail failed"; exit $fail
