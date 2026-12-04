#!/usr/bin/env bash
# Phase 0 acceptance, kept as a Phase 1 regression test - the MagicBusiness plugin: installed, active, configured, owns only mh_ tables (the ones its own SQL files define),
# survives deactivate/activate, protects its admin page and endpoint, logs without secrets, and has one
# documented test command (run at the end).
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
UUID="bdd6721a-a0ed-4896-bd2d-5a40db0bc742"
ADMIN="$JARS/admin.jar"; MEMBER="$JARS/member.jar"
[ "$(login "$ADMIN" admin "$SYSTEM_ADMIN_PASSWORD")" = true ] || { bad "admin login failed (run 20-accounts.sh)"; summary; exit 1; }
[ "$(login "$MEMBER" "$MH_TEST_MEMBER_USER" "$MH_TEST_MEMBER_PASS")" = true ] || { bad "member login failed (run 20-accounts.sh)"; summary; exit 1; }
mb_status() { db "SELECT status FROM plugins WHERE name='MagicBusiness'"; }
switch_plugin() {  # true|false
  post_form "$ADMIN" "$BASE/objects/pluginSwitch.json.php" "name=MagicBusiness" "uuid=$UUID" "dir=MagicBusiness" "enable=$1" "globalToken=$(token "$ADMIN")"
}

step "1. Installed, active, configured (AVideo plugin registry)"
ROW="$(db "SELECT CONCAT('id=',id,' dir=',dirName,' status=',status,' version=',pluginversion,' uuid=',uuid) FROM plugins WHERE name='MagicBusiness'")"
say "  plugins row: $ROW"
expect "registered under its stable UUID" "uuid=$UUID" "$ROW"
expect "enabled" "status=active" "$ROW"
VJ="$(grep -oP '"version"\s*:\s*"\K[^"]+' plugin/MagicBusiness/version.json | head -1)"
expect "plugins.pluginversion equals plugin/MagicBusiness/version.json ($VJ); after replacing the plugin files run AVideo's update action (admin, Plugins, MagicBusiness, update), see DEPLOYMENT.md section 10" "version=$VJ" "$ROW"
CFG="$(db "SELECT CONCAT('valid=',JSON_VALID(object_data),' logLevel=',JSON_VALUE(object_data,'\$.logLevel.value'),' probe=',JSON_VALUE(object_data,'\$.playbackProbeMode.value')) FROM plugins WHERE name='MagicBusiness'")"
say "  configuration (plugins.object_data): $CFG"
expect "configuration registered through getEmptyDataObject() and stored as valid JSON" "valid=1 logLevel=" "$CFG"
expect "the Phase 0 playback probe is inert by default (mode off)" "probe=off" "$CFG"
FILES="$(sx sh -c 'cd /var/www/html/AVideo/plugin/MagicBusiness && ls MagicBusiness.php version.json install/install.sql index.php 2>&1 | tr "\n" " "')"
expect "plugin files are visible inside the container through the single bind mount" "MagicBusiness.php" "$FILES"

step "2. Database: it created exactly the mh_ tables that its own SQL files define"
# Phase 1: the expectation is computed from the plugin's own files (install.sql + numbered migrations), not hard-coded.
EXPECTED_MH="$(grep -hoiE 'CREATE TABLE( IF NOT EXISTS)? +`?mh_[A-Za-z0-9_]+' plugin/MagicBusiness/install/install.sql plugin/MagicBusiness/install/migrations/[0-9]*.sql | sed -E 's/.*[` ]([A-Za-z0-9_]+)$/\1/' | sort -u)"
TABLES="$(db "SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'mh\\_%'" | sort)"
say "  mh_ tables ($(printf '%s\n' "$TABLES" | wc -l)): $(printf '%s ' $TABLES)"
if [ -n "$EXPECTED_MH" ] && [ "$TABLES" = "$EXPECTED_MH" ]; then ok "the live mh_ tables are exactly the $(printf '%s\n' "$EXPECTED_MH" | wc -l) tables created by the plugin's SQL files"; else bad "mh_ tables differ from the SQL files. expected: $(printf '%s ' $EXPECTED_MH) ; live: $(printf '%s ' $TABLES)"; fi
say "$(dbt "SELECT version, name, LEFT(checksum,16) AS checksum, applied_at, execution_ms FROM mh_schema_migrations ORDER BY version")"
EXPECTED_MIG="$(for f in plugin/MagicBusiness/install/migrations/[0-9]*.sql; do b="${f##*/}"; case "$b" in *.down.sql) continue;; esac; n="${b#*_}"; printf '%s\t%s\n' "$((10#${b%%_*}))" "${n%.sql}"; done)"
if [ "$(db "SELECT version,name FROM mh_schema_migrations ORDER BY version")" = "$EXPECTED_MIG" ]; then ok "every migration file is recorded exactly once ($(printf '%s\n' "$EXPECTED_MIG" | wc -l) migrations)"; else bad "recorded migrations differ from the migration files"; fi
LIVE="$(db "SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'" | sort)"
AV_TABLES="$( (grep -rhoiE 'CREATE TABLE( IF NOT EXISTS)? +`?[A-Za-z0-9_]+' vendor-src/AVideo/install/*.sql vendor-src/AVideo/plugin/*/install/*.sql) | sed -E 's/.*[` ]([A-Za-z0-9_]+)$/\1/' | sort -u)"
EXTRA_TABLES="$(comm -23 <(printf '%s\n' "$LIVE") <(printf '%s\n' "$AV_TABLES") | tr '\n' ' ')"
say "  live tables: $(printf '%s\n' "$LIVE" | wc -l) ; defined by AVideo's own SQL files: $(printf '%s\n' "$AV_TABLES" | wc -l) ; not defined by AVideo: $EXTRA_TABLES"
[ "$EXTRA_TABLES" = "$(printf '%s\n' "$EXPECTED_MH" | tr '\n' ' ')" ] && ok "every table in the database is either defined by AVideo's own SQL or an mh_ table of this plugin" || bad "unexpected tables: $EXTRA_TABLES"
say "  CLI: $(sx php plugin/MagicBusiness/install/migrate.php status | tr '\n' ';')"
expect "CLI migrator reports the schema up to date" "applied  0001 plugin_meta" "$(sx php plugin/MagicBusiness/install/migrate.php status)"
UP="$(sx php plugin/MagicBusiness/install/migrate.php up)"; say "  CLI up: $UP"
expect "re-running migrations is a no-op" "none (up to date)" "$UP"

step "3. Admin page and admin endpoint access control"
page() { code_of -b "$1" "$BASE/plugin/MagicBusiness/"; }
ANON="$(code_of "$BASE/plugin/MagicBusiness/")"
say "  GET plugin/MagicBusiness/ : anonymous=$ANON  member=$(page "$MEMBER")  admin=$(page "$ADMIN")"
if [ "$ANON" = 403 ] || [ "$ANON" = 302 ]; then ok "anonymous is refused (HTTP $ANON: forbidden or redirected to the login page)"; else bad "anonymous got HTTP $ANON"; fi
expect "member is refused" "403" "$(page "$MEMBER")"
hc -b "$ADMIN" -o "$RES/mb_admin.html" "$BASE/plugin/MagicBusiness/"
expect "admin sees the status page" "MagicBusiness" "$(cat "$RES/mb_admin.html")"
expect "status page reports the plugin version" "v$VJ" "$(grep -o 'v[0-9.]* &middot; phase [0-9]*' "$RES/mb_admin.html" | head -1 | sed 's/&middot;/-/')"
expect "status page overall status" 'id="mb-status">OK' "$(grep -o 'id="mb-status">[A-Z]*' "$RES/mb_admin.html" | head -1)"
CSRF="$(grep -oP 'data: \{csrf: "\K[^"]+' "$RES/mb_admin.html" | head -1)"
say "  CSRF token embedded in the page: ${CSRF:+yes (session-bound HMAC)}"
M="$BASE/plugin/MagicBusiness/Controllers/migrate.json.php"
say "  POST migrate.json.php: anonymous=$(code_of -X POST "${H[@]}" "$M")  member=$(code_of -X POST "${H[@]}" -b "$MEMBER" "$M")  admin-without-token=$(code_of -X POST "${H[@]}" -b "$ADMIN" "$M")"
expect "anonymous POST refused" "403" "$(code_of -X POST "${H[@]}" "$M")"
expect "member POST refused" "403" "$(code_of -X POST "${H[@]}" -b "$MEMBER" "$M")"
expect "admin POST without CSRF token refused" "403" "$(code_of -X POST "${H[@]}" -b "$ADMIN" "$M")"
expect "admin POST with a forged token refused" "403" "$(cfgform csrf=forged | c -K - "${H[@]}" -b "$ADMIN" -o "$NULLDEV" -w '%{http_code}' -X POST "$M")"
EVIL="$(cfgform "csrf=$CSRF" | c -K - -H "Origin: https://evil.example" -b "$ADMIN" -o "$NULLDEV" -w '%{http_code}' -X POST "$M")"
expect "admin POST with a valid token but a foreign Origin refused" "403" "$EVIL"
GOOD="$(cfgform "csrf=$CSRF" | hc -K - -b "$ADMIN" -X POST "$M")"
say "  admin POST with valid token + same origin: $GOOD"
expect "admin POST with a valid token succeeds (idempotent: nothing pending)" '"error":false' "$GOOD"
say "  public API: $(hc "$BASE/plugin/API/get.json.php?APIPlugin=MagicBusiness&APIName=status" | head -c 170)"
expect "plugin API route answers (liveness only for non-admins)" '"plugin":"MagicBusiness"' "$(hc "$BASE/plugin/API/get.json.php?APIPlugin=MagicBusiness&APIName=status")"

step "4. Deactivate and re-activate (what the admin Plugins page does)"
BEFORE="$(db "SELECT COUNT(*) FROM mh_schema_migrations")"
R="$(switch_plugin false)"; say "  switch off -> $R ; status now: $(mb_status)"
expect "plugin is inactive" "inactive" "$(mb_status)"
say "  home page while inactive: HTTP $(code_of "$BASE/")"
expect "AVideo keeps working while the plugin is inactive" "200" "$(code_of "$BASE/")"
hc -b "$ADMIN" -o "$RES/mb_off.html" "$BASE/plugin/MagicBusiness/" || true
expect "admin page explains that the plugin is not enabled" "MagicBusiness is not enabled" "$(cat "$RES/mb_off.html")"
expect "the plugin's tables and data are untouched by deactivation" "$BEFORE" "$(db "SELECT COUNT(*) FROM mh_schema_migrations")"
R="$(switch_plugin true)"; say "  switch on  -> $R ; status now: $(mb_status)"
expect "plugin is active again" "active" "$(mb_status)"
expect "status API works again" '"plugin":"MagicBusiness"' "$(hc "$BASE/plugin/API/get.json.php?APIPlugin=MagicBusiness&APIName=status")"
expect "configuration survived the cycle" "valid=1" "$(db "SELECT CONCAT('valid=',JSON_VALID(object_data)) FROM plugins WHERE name='MagicBusiness'")"

step "5. AVideo's own 'update plugin' and 'database script' admin actions"
UPD="$(post_form "$ADMIN" "$BASE/objects/pluginRunUpdateScript.json.php" "name=MagicBusiness" "uuid=$UUID")"; say "  run update script -> $UPD"
expect "updateScript() (migrations) succeeds and is idempotent" '"error":false' "$UPD"
DBS="$(post_form "$ADMIN" "$BASE/objects/pluginRunDatabaseScript.json.php" "name=MagicBusiness" "globalToken=$(token "$ADMIN")")"; say "  run database script (install/install.sql) -> $(printf '%s' "$DBS" | head -c 200)"
expect "install.sql runs through AVideo's own line-based executor" '"error":false' "$DBS"
expect "no migration was added or lost" "$BEFORE" "$(db "SELECT COUNT(*) FROM mh_schema_migrations")"

step "6. Logging never leaks secrets"
LOGOUT="$(sx php -r 'require "/var/www/html/AVideo/videos/configuration.php"; global $global; require_once $global["systemRootPath"]."plugin/AVideoPlugin.php"; AVideoPlugin::loadPlugin("MagicBusiness"); \MagicBusiness\Services\Logger::error("acceptance-probe password=Sup3rSecret-ACCEPT token=tok_ACCEPT_123", ["password"=>"Sup3rSecret-ACCEPT","api_key"=>"sk_live_ACCEPT0000","note"=>"card 4242 4242 4242 4242","Authorization"=>"Bearer abc.def.ghi"]);' 2>&1)"
say "  logged line: $(printf '%s' "$LOGOUT" | grep -o '\[MagicBusiness\].*' | cut -c1-230)"
expect "the log line is written" "[MagicBusiness] acceptance-probe" "$LOGOUT"
LEAK="$(printf '%s' "$LOGOUT" | grep -c -E 'Sup3rSecret-ACCEPT|tok_ACCEPT_123|sk_live_ACCEPT0000|abc\.def\.ghi|4242 4242' || true)"
[ "$LEAK" = 0 ] && ok "none of the secret values (password, token, API key, bearer, card number) appears in the log" || bad "secret material leaked into the log"

step "7. The ONE documented test command: bash deployment/scripts/run-tests.sh"
T="$(bash deployment/scripts/run-tests.sh 2>&1 | tr -d '\r' | sed 's/\x1b\[[0-9;]*m//g')"
say "$(printf '%s\n' "$T" | grep -E '^(PHPUnit|Runtime|OK \(|Tests:|FAILURES|ERRORS)' | sed 's/^/  /')"
expect "PHPUnit unit + integration suites pass" "OK (" "$T"

summary
