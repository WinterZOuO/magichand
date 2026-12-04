#!/usr/bin/env bash
# Phase 0 acceptance - accounts: admin login, test member registers + logs in, test tutor (uploader)
# registers + logs in. Idempotent: an account that already exists is not registered again.
#
# Registration uses AVideo's official programmatic route (plugin API, "signUp" authorised by the
# APISecret). The public sign-up form is protected by a CAPTCHA; this suite never solves or bypasses
# CAPTCHAs, so the form itself is not exercised here.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
ADMIN="$JARS/admin.jar"; MEMBER="$JARS/member.jar"; TUTOR="$JARS/tutor.jar"

step "Administrator login (user 'admin', password from .env)"
R="$(login "$ADMIN" admin "$SYSTEM_ADMIN_PASSWORD")"
say "  admin session: $(cat "$ADMIN.info")"
expect "admin logs in" "true" "$R"
expect "admin has the isAdmin flag" "true" "$(login_info "$ADMIN" isAdmin)"
BAD="$(login "$JARS/bad.jar" admin "definitely-not-the-password")"
say "  wrong password -> isLogged=${BAD:-empty}"
[ "$BAD" != "true" ] && ok "a wrong password does not log in" || bad "wrong password was accepted"
rm -f "$JARS/bad.jar" "$JARS/bad.jar.info"

# Session cookie attributes AVideo sets (evidence for docs/architecture/SECURITY-DESIGN.md)
say "  session cookie attributes (login response): $(grep -i '^Set-Cookie: PHPSESSID=[0-9a-f]' "$ADMIN.headers" | tail -1 | sed -E 's/PHPSESSID=[0-9a-f]+/PHPSESSID=<id>/' | tr -d '\r')"

register() {   # user email canUpload password
  local user="$1" email="$2" can="$3" pass="$4" secret out
  secret="$(db "SELECT JSON_VALUE(object_data,'\$.APISecret') FROM plugins WHERE name='API'")"
  [ -n "$secret" ] || { bad "API plugin APISecret not found"; return 1; }
  out="$(printf 'header = "Authorization: Bearer %s"\ndata-urlencode = "user=%s"\ndata-urlencode = "pass=%s"\ndata-urlencode = "email=%s"\ndata-urlencode = "name=%s"\ndata-urlencode = "emailVerified=1"\ndata-urlencode = "canUpload=%s"\n' \
        "$secret" "$user" "$pass" "$email" "$user" "$can" | hc -K - -X POST "$BASE/plugin/API/set.json.php?APIName=signUp")"
  say "  signUp($user) -> $(printf '%s' "$out" | head -c 160)"
  [[ "$out" == *'"error":false'* ]]
}

for role in member tutor; do
  if [ "$role" = member ]; then U="$MH_TEST_MEMBER_USER"; P="$MH_TEST_MEMBER_PASS"; E="$MH_TEST_MEMBER_EMAIL"; CAN=0; JAR="$MEMBER"
  else U="$MH_TEST_TUTOR_USER"; P="$MH_TEST_TUTOR_PASS"; E="$MH_TEST_TUTOR_EMAIL"; CAN=1; JAR="$TUTOR"; fi

  step "Test $role '$U': registration + login"
  ROW="$(db "SELECT CONCAT('users.id=',id,' created=',created,' status=',status,' canUpload=',canUpload,' isAdmin=',isAdmin) FROM users WHERE user='$U'")"
  if [ -z "$ROW" ]; then
    register "$U" "$E" "$CAN" "$P" && ok "$role registered through the official API" || bad "$role registration failed"
    ROW="$(db "SELECT CONCAT('users.id=',id,' created=',created,' status=',status,' canUpload=',canUpload,' isAdmin=',isAdmin) FROM users WHERE user='$U'")"
  else
    say "  already registered earlier: $ROW"
  fi
  say "  DB row: $ROW"
  expect "$role row exists and is active (status=a)" "status=a" "$ROW"
  R="$(login "$JAR" "$U" "$P")"
  say "  $role session: $(cat "$JAR.info")"
  expect "$role logs in with the generated test credentials" "true" "$R"
  expect "$role is not an administrator" "false" "$(login_info "$JAR" isAdmin)"
  if [ "$role" = tutor ]; then
    expect "tutor may upload (canUpload)" "true" "$(login_info "$JAR" canUpload)"
  else
    expect "member may not upload (canUpload)" "false" "$(login_info "$JAR" canUpload)"
  fi
done

step "Fresh registration: a throw-away member is registered through the same official route, logs in, and is removed again"
# The two long-lived test accounts above are created once and re-used, so this step proves that the sign-up
# route works NOW. The password is random, used only for this login check, and never printed or stored.
RC_USER="mh_regcheck_$(date -u +%H%M%S)"
RC_PASS="$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"
RC_EMAIL="${RC_USER}@${MH_TEST_MEMBER_EMAIL#*@}"
RC_JAR="$JARS/regcheck.jar"
before="$(db "SELECT COUNT(*) FROM users")"
if register "$RC_USER" "$RC_EMAIL" 0 "$RC_PASS"; then ok "throw-away member registered through the official sign-up API"; else bad "registration of a fresh member failed"; fi
RC_ROW="$(db "SELECT CONCAT('users.id=',id,' status=',status,' canUpload=',canUpload,' isAdmin=',isAdmin,' emailVerified=',emailVerified) FROM users WHERE user='$RC_USER'")"
say "  DB row: $RC_ROW"
expect "the new row is an active account without upload or admin rights" "status=a canUpload=0 isAdmin=0" "$RC_ROW"
RC_LOGIN="$(login "$RC_JAR" "$RC_USER" "$RC_PASS")"
say "  fresh member session: $(cat "$RC_JAR.info" 2>/dev/null)"
expect "the freshly registered member logs in" "true" "$RC_LOGIN"
RC_ID="$(db "SELECT id FROM users WHERE user='$RC_USER'")"
if [[ "$RC_ID" =~ ^[0-9]+$ ]]; then
  # Removal through AVideo's own User::delete() (command-line context): no test data piles up.
  RC_DEL="$(sx php -r 'require "/var/www/html/AVideo/videos/configuration.php"; $u = new User((int) $argv[1]); echo $u->delete() ? "deleted" : "NOT deleted";' "$RC_ID" 2>&1 | tail -1)"
  say "  removal through User::delete(): $RC_DEL"
fi
rm -f "$RC_JAR" "$RC_JAR.info" "$RC_JAR.headers"
after="$(db "SELECT COUNT(*) FROM users")"
[ "$after" = "$before" ] && ok "the throw-away account is gone: user count is back to $before" || bad "user count is $after, expected $before (the throw-away account was not removed)"
left="$(db "SELECT COUNT(*) FROM users WHERE user='$RC_USER'")"
[ "$left" = 0 ] && ok "no row of that user name is left" || bad "$left row(s) of $RC_USER remain"

step "Authorization boundaries of the accounts (read-only probes)"
# pluginSwitch.json.php checks User::isAdmin() first -> a non-admin gets 403 and nothing is changed.
for who in MEMBER TUTOR; do
  jar="${!who}"
  code="$(hc -b "$jar" -o "$NULLDEV" -w '%{http_code}' -X POST "$BASE/objects/pluginSwitch.json.php" --data-urlencode "name=MagicBusiness" --data-urlencode "uuid=bdd6721a-a0ed-4896-bd2d-5a40db0bc742" --data-urlencode "dir=MagicBusiness" --data-urlencode "enable=true")"
  say "  $who -> admin endpoint objects/pluginSwitch.json.php : HTTP $code"
  expect "$who is refused by an admin-only endpoint" "403" "$code"
done
code="$(hc -o "$NULLDEV" -w '%{http_code}' -X POST "$BASE/objects/pluginSwitch.json.php" --data-urlencode "name=MagicBusiness" --data-urlencode "uuid=x" --data-urlencode "dir=MagicBusiness" --data-urlencode "enable=true")"
say "  anonymous -> admin endpoint : HTTP $code"
expect "anonymous is refused by an admin-only endpoint" "403" "$code"
PL="$(db "SELECT status FROM plugins WHERE name='MagicBusiness'")"
expect "the refused calls changed nothing (MagicBusiness still active)" "active" "$PL"

summary
