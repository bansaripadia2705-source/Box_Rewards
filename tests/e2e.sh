#!/bin/sh
# Self-contained end-to-end HTTP test: creates a throwaway DB, starts PHP's built-in server, runs, cleans up.
# Usage: sh tests/e2e.sh
cd "$(dirname "$0")/.."
PORT=8099; BASE=http://127.0.0.1:$PORT
J=$(mktemp -d); PASS=0; FAIL=0
export DB_PATH="$J/e2e.sqlite" CODE_PEPPER=e2e-pepper-0123456789abcdef0123456789 \
       ADMIN_EMAIL=owner@example.com ADMIN_PASSWORD=Sup3rSecretPass! LOCKOUT_MINUTES=15
# Never touch the real database: force a throwaway SQLite file unless E2E_USE_MYSQL=1 with a *_test DB.
if [ "$E2E_USE_MYSQL" = 1 ]; then
  case "$DB_NAME" in *_test) ;; *) echo "REFUSING: DB_NAME must end in _test"; exit 2;; esac
else
  export DB_DRIVER=sqlite
fi
php bin/migrate.php --seed >/dev/null || exit 1
# The test DB may already contain the starter admin, so (re)set the admin login used below.
php bin/set_admin.php "$ADMIN_EMAIL" "$ADMIN_PASSWORD" >/dev/null || exit 1
php -S 127.0.0.1:$PORT -t public public/index.php >"$J/server.log" 2>&1 &
SERVER=$!; sleep 1
trap 'kill $SERVER 2>/dev/null; rm -rf "$J"' EXIT
ok(){ if [ "$2" = "1" ]; then PASS=$((PASS+1)); echo "  PASS  $1"; else FAIL=$((FAIL+1)); echo "  FAIL  $1"; fi; }
tok(){ curl -s -b $1 -c $1 "$BASE$2" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'; }
EMAIL="cust$(date +%s)@example.com"

# admin login
T=$(tok $J/a /login)
curl -s -b $J/a -c $J/a -o /dev/null -d "_csrf=$T&email=${ADMIN_EMAIL:-owner@example.com}&password=${ADMIN_PASSWORD:-Sup3rSecretPass!}" $BASE/login
T=$(tok $J/a /admin/batches)
curl -s -b $J/a -c $J/a -d "_csrf=$T&product_id=1&quantity=3&note=e2e" $BASE/admin/batches > $J/codes.csv
CODE=$(sed -n 2p $J/codes.csv | cut -d, -f2); CODE2=$(sed -n 3p $J/codes.csv | cut -d, -f2)
ok "admin can generate batch and get CSV" "$([ -n "$CODE" ] && echo 1 || echo 0)"

# customer register
T=$(tok $J/c /register)
curl -s -b $J/c -c $J/c -o /dev/null -d "_csrf=$T&name=%3Cscript%3Ealert(1)%3C%2Fscript%3E&email=$EMAIL&password=password123" $BASE/register
T=$(tok $J/c /dashboard)
R=$(curl -s -b $J/c -c $J/c -L -d "_csrf=$T&code=$CODE" $BASE/redeem)
ok "customer redeems valid code" "$(echo "$R" | grep -q 'You earned' && echo 1 || echo 0)"
T=$(tok $J/c /dashboard)
R=$(curl -s -b $J/c -c $J/c -L -d "_csrf=$T&code=$CODE" $BASE/redeem)
ok "second use of the same code refused" "$(echo "$R" | grep -q 'already been used' && echo 1 || echo 0)"
R=$(curl -s -b $J/c -c $J/c -o /dev/null -w '%{http_code}' -d "code=$CODE2" $BASE/redeem)
ok "POST without CSRF token rejected (403)" "$([ "$R" = 403 ] && echo 1 || echo 0)"
R=$(curl -s -b $J/c -o /dev/null -w '%{http_code}' $BASE/admin)
ok "customer cannot open /admin (403)" "$([ "$R" = 403 ] && echo 1 || echo 0)"
R=$(curl -s -o /dev/null -w '%{http_code}' $BASE/admin/batches)
ok "anonymous cannot open admin (redirect)" "$([ "$R" = 302 ] && echo 1 || echo 0)"
R=$(curl -s -b $J/c -L $BASE/dashboard)
ok "XSS: <script> in name is escaped, not executed" "$(echo "$R" | grep -q '<script>alert' && echo 0 || (echo "$R" | grep -q '&lt;script&gt;' && echo 1 || echo 0))"
CID=$(curl -s -b $J/a "$BASE/admin/customers" | grep -o "<td>[0-9]*</td><td>[^<]*</td><td>$EMAIL</td>" | head -1 | sed 's/<td>\([0-9]*\)<.*/\1/')
ok "admin customer list shows the new customer (id=$CID)" "$([ -n "$CID" ] && echo 1 || echo 0)"
for P in /admin /admin/batches /admin/products /admin/rewards /admin/claims /admin/customers /admin/customer?id=$CID; do
  C=$(curl -s -b $J/a -o /dev/null -w '%{http_code}' "$BASE$P"); ok "admin page $P loads (200)" "$([ "$C" = 200 ] && echo 1 || echo 0)"
done
R=$(curl -s -b $J/a "$BASE/admin"); ok "admin overview shows redemption chart" "$(echo "$R" | grep -q 'class="chart"' && echo 1 || echo 0)"
R=$(curl -s -b $J/a "$BASE/admin/customers?q=$EMAIL"); ok "customer search finds the customer" "$(echo "$R" | grep -q "$EMAIL" && echo 1 || echo 0)"
R=$(curl -s -b $J/a "$BASE/admin/customers?q=zzz-nobody"); ok "customer search with no match shows empty state" "$(echo "$R" | grep -q 'No customers found' && echo 1 || echo 0)"
R=$(curl -s "$BASE/"); ok "landing page shows rewards + FAQ" "$(echo "$R" | grep -q 'What your points can get you' && echo "$R" | grep -q '<details>' && echo 1 || echo 0)"
R=$(curl -s -b $J/a "$BASE/admin/customer?id=$CID"); ok "admin sees escaped customer name" "$(echo "$R" | grep -q '&lt;script&gt;' && echo 1 || echo 0)"
R=$(curl -s -D - -o /dev/null $BASE/ | tr -d '\r')
ok "security headers present" "$(echo "$R" | grep -qi 'x-frame-options: DENY' && echo 1 || echo 0)"
ok "no PHP errors in server log" "$(grep -qiE 'fatal|warning|notice' "$J/server.log" && echo 0 || echo 1)"
echo "$PASS passed, $FAIL failed"; [ $FAIL -eq 0 ]
