#!/usr/bin/env bash
# End-to-end test on THIS machine: boots a throwaway CiviCRM (a Docker Compose file you supply, with
# services `db` (MariaDB, database and user `civicrm`), `app` (CiviCRM with `cv`) and `caddy`; Caddy is
# switched off, app on 127.0.0.1:$E2E_PORT), installs this extension from the working tree,
# starts the stub receiver inside the app container, runs tests/e2e/run.php, checks the settings
# page and a clean uninstall, then removes every container, volume and network it made.
#
#   CIVICRM_COMPOSE_FILE=/path/to/compose.yaml bash extension/org.amalfination.webhook/tests/e2e/run-local.sh
#
# Needs Docker. Uses no AWS and no real secret: every password is generated for the run.
set -euo pipefail

EXT_DIR=$(cd "$(dirname "$0")/../.." && pwd)
COMPOSE_FILE_IN=${CIVICRM_COMPOSE_FILE:-}
[ -n "$COMPOSE_FILE_IN" ] && [ -f "$COMPOSE_FILE_IN" ] \
  || { echo "ABORT: set CIVICRM_COMPOSE_FILE to a Docker Compose file for CiviCRM (services db, app and caddy; see the README)" >&2; exit 2; }
PORT=${E2E_PORT:-18780}
PROJECT=amalfiwebhook-e2e-$$
WORK=$(mktemp -d "${TMPDIR:-/tmp}/amalfiwebhook-e2e.XXXXXX")
EXT_IN=/var/www/html/ext/org.amalfination.webhook

umask 077
cat > "$WORK/.env" <<EOF
CIVICRM_VERSION=${CIVICRM_VERSION:-6.20.0}
PHP_VERSION=8.3
MARIADB_VERSION=10.11
CADDY_VERSION=2.10
CIVICRM_HOST=localhost:$PORT
MYSQL_PASSWORD=$(openssl rand -hex 16)
MYSQL_ROOT_PASSWORD=$(openssl rand -hex 16)
EOF
cat > "$WORK/override.yaml" <<EOF
services:
  caddy:
    profiles: ["disabled"]
  app:
    ports: ["127.0.0.1:$PORT:80"]
    environment:
      CIVICRM_UF_BASEURL: http://localhost:$PORT
    volumes:
      - $EXT_DIR:$EXT_IN:ro
EOF

dc() { docker compose -p "$PROJECT" --env-file "$WORK/.env" -f "$COMPOSE_FILE_IN" -f "$WORK/override.yaml" "$@"; }
cleanup() {
  echo "== teardown ($PROJECT)"
  dc down -v --remove-orphans >/dev/null 2>&1 || true
  rm -rf "$WORK"
}
trap cleanup EXIT

echo "== up ($PROJECT, port $PORT)"
dc up -d db app
for i in $(seq 1 60); do dc exec -T app true 2>/dev/null && break; sleep 2; done

echo "== cv core:install (generated sample data)"
DB_PW=$(sed -n 's/^MYSQL_PASSWORD=//p' "$WORK/.env")
ADMIN_PW=$(openssl rand -hex 12)
export DB_PW ADMIN_PW PORT
dc exec -T -u www-data -w /var/www/html -e DB_PW -e ADMIN_PW -e PORT app bash -c \
  'cv core:install --no-interaction --db="mysql://civicrm:${DB_PW}@db:3306/civicrm" --url="http://localhost:${PORT}" \
     -m extras.adminUser=admin -m extras.adminPass="${ADMIN_PW}" -m extras.adminEmail=e2e@example.invalid -m loadGenerated=1' \
  2>&1 | sed -e "s/${DB_PW}/[redacted]/g" -e "s/${ADMIN_PW}/[redacted]/g" | tail -3

cv() { dc exec -T -u www-data -w /var/www/html app cv "$@"; }
echo "== version"; cv ev 'echo CRM_Utils_System::version(), PHP_EOL;'

echo "== install the extension"
cv ext:enable org.amalfination.webhook 2>&1 | tail -2
cv ev 'echo "table: ", CRM_Core_DAO::checkTableExists("civicrm_amalfi_webhook_outbox") ? "yes" : "no", PHP_EOL;
       echo "job: ", civicrm_api4("Job", "get", ["checkPermissions" => FALSE, "where" => [["api_action", "=", "amalfi_webhook_send"]]])->count(), PHP_EOL;
       echo "api4 actions: ", implode(",", array_column((array) civicrm_api4("AmalfiWebhook", "getActions", ["checkPermissions" => FALSE]), "name")), PHP_EOL;'

echo "== stub receiver on 127.0.0.1:8099 (inside the app container)"
dc exec -T -d -u www-data app php -S 127.0.0.1:8099 "$EXT_IN/tests/e2e/stub_receiver.php"
sleep 1

echo "== run.php"
cv scr "$EXT_IN/tests/e2e/run.php" | tee "$WORK/run.out"

echo "== settings and queue pages as admin (from this machine, through the published port)"
ui() {
  local name=$1 ok=$2
  if [ "$ok" = 1 ]; then echo "PASS $name"; else echo "FAIL $name" | tee -a "$WORK/run.out"; fi
}
JAR="$WORK/cookies"
LOGIN=$(cv url --login --user=admin 'civicrm/admin/amalfiwebhook?reset=1' 2>/dev/null | tr -d '\r"' | tail -1)
curl -s -L -c "$JAR" -b "$JAR" -o "$WORK/page.html" "$LOGIN"
# Does the page hold the stored secret? Compared inside the container, which holds the secret file.
in_page() { dc exec -T app sh -c "grep -F -c -f $1 || true" < "$2" | tr -d '\r'; }
ui "settings page renders for an admin" "$(grep -c 'name="secret"' "$WORK/page.html" | awk '{print ($1>0)}')"
ui "settings page does not contain the stored secret" "$(in_page /tmp/amalfiwebhook-stub/secret "$WORK/page.html" | awk '{print ($1==0)}')"
ui "a page that did contain it would be caught" "$( (cat "$WORK/page.html"; dc exec -T app cat /tmp/amalfiwebhook-stub/secret) > "$WORK/control.html"; in_page /tmp/amalfiwebhook-stub/secret "$WORK/control.html" | awk '{print ($1>0)}')"
QF=$(grep -o 'name="qfKey"[^>]*value="[^"]*"' "$WORK/page.html" | head -1 | sed 's/.*value="//;s/"$//')
NEW=$(openssl rand -hex 20); printf %s "$NEW" > "$WORK/new.secret"
dc cp "$WORK/new.secret" app:/tmp/new.secret >/dev/null 2>&1
dc exec -T app chmod 644 /tmp/new.secret   # throwaway container: cv runs as www-data
submit() {
  curl -s -L -b "$JAR" -c "$JAR" -o "$1" "http://localhost:$PORT/civicrm/admin/amalfiwebhook" \
    --data-urlencode "qfKey=$QF" --data-urlencode "_qf_default=Settings:submit" --data-urlencode "_qf_Settings_submit=Save" \
    --data-urlencode "enabled=1" --data-urlencode "url=$2" --data-urlencode "secret@$WORK/new.secret" --data-urlencode "entities[Individual]=1"
}
submit "$WORK/bad.html" "http://example.com/hook"
ui "an http URL that is not localhost is refused" "$(grep -c 'must start with https' "$WORK/bad.html" | awk '{print ($1>0)}')"
ui "a refused form does not print the typed secret back" "$(in_page /tmp/new.secret "$WORK/bad.html" | awk '{print ($1==0)}')"
QF=$(grep -o 'name="qfKey"[^>]*value="[^"]*"' "$WORK/bad.html" | head -1 | sed 's/.*value="//;s/"$//')
submit "$WORK/good.html" "https://receiver.example/hook"
ui "a valid form saves" "$(grep -c 'Settings saved' "$WORK/good.html" | awk '{print ($1>0)}')"
ui "a saved form does not print the secret back" "$(in_page /tmp/new.secret "$WORK/good.html" | awk '{print ($1==0)}')"
ui "the saved secret is stored encrypted and decrypts to what was typed" "$(cv ev '$n = trim(file_get_contents("/tmp/new.secret")); $raw = (string) Civi::settings()->get("amalfiwebhook_secret"); echo (strlen($n) === 40 && \Civi\AmalfiWebhook\Settings::secret() === $n && strpos($raw, $n) === FALSE) ? 1 : 0;' | tr -d '\r')"
curl -s -b "$JAR" -o "$WORK/queue.html" "http://localhost:$PORT/civicrm/admin/amalfiwebhook/queue?reset=1"
ui "queue page renders" "$(grep -c 'pending, ' "$WORK/queue.html" | awk '{print ($1>0)}')"
ui "no environment notice in Production" "$(grep -c 'crm-amalfiwebhook-nonproduction' "$WORK/queue.html" | awk '{print ($1==0)}')"
cv ev 'Civi::settings()->set("environment", "Staging");' >/dev/null
curl -s -b "$JAR" -o "$WORK/queue-staging.html" "http://localhost:$PORT/civicrm/admin/amalfiwebhook/queue?reset=1"
curl -s -b "$JAR" -o "$WORK/settings-staging.html" "http://localhost:$PORT/civicrm/admin/amalfiwebhook?reset=1"
cv ev 'Civi::settings()->set("environment", "Production");' >/dev/null
ui "queue page warns that the job does not run outside Production" "$(grep -c 'environment is &quot;Staging&quot;\|environment is "Staging"' "$WORK/queue-staging.html" | awk '{print ($1>0)}')"
ui "settings page warns too" "$(grep -c 'crm-amalfiwebhook-nonproduction' "$WORK/settings-staging.html" | awk '{print ($1>0)}')"

echo "== the cv command forms the README shows"
for args in "AmalfiWebhook.getQueue status=failed" "AmalfiWebhook.backfill entity=Individual" "AmalfiWebhook.run" "AmalfiWebhook.retry" "AmalfiWebhook.purge"; do
  # shellcheck disable=SC2086
  if cv api4 $args >"$WORK/cv.err" 2>&1; then echo "PASS cv api4 $args"; else echo "FAIL cv api4 $args: $(head -c 200 "$WORK/cv.err")" | tee -a "$WORK/run.out"; fi
done

echo "== stored secret at rest"
cv ev 'echo "CIVICRM_CRED_KEYS ", (defined("CIVICRM_CRED_KEYS") && CIVICRM_CRED_KEYS !== "" ? "defined by the installer" : "NOT defined"), "; stored setting starts ", substr((string) Civi::settings()->get("amalfiwebhook_secret"), 0, 4), PHP_EOL;'

echo "== uninstall"
cv ext:disable org.amalfination.webhook 2>&1 | tail -1
cv ext:uninstall org.amalfination.webhook 2>&1 | tail -1
cv ev 'echo "table after uninstall: ", CRM_Core_DAO::checkTableExists("civicrm_amalfi_webhook_outbox") ? "STILL THERE" : "gone", PHP_EOL;
       echo "settings after uninstall: ", CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM civicrm_setting WHERE name LIKE \"amalfiwebhook%\""), PHP_EOL;
       echo "job after uninstall: ", CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM civicrm_job WHERE api_action = \"amalfi_webhook_send\""), PHP_EOL;'

grep -q '^E2E: [0-9]* passed, 0 failed' "$WORK/run.out" && ! grep -q '^FAIL' "$WORK/run.out"
