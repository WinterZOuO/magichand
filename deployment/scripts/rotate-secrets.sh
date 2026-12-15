#!/usr/bin/env bash
# Rotate the generated development secrets of a RUNNING stack, in place, without printing any value:
#   DB_MYSQL_PASSWORD     MariaDB user 'avideo' + the two AVideo configuration.php files (Streamer, Encoder)
#   SYSTEM_ADMIN_PASSWORD AVideo user 'admin' (users.password) + the Encoder's streamer login (streamers.pass)
#   MH_PAYSIM_SECRET      dev payment simulator HMAC key (environment only; skipped when .env has none, as in a production .env)
# Then rewrites .env and recreates streamer + encoder so they read the new environment.
#
# Usage: bash deployment/scripts/rotate-secrets.sh
# Needs: the stack up (db, streamer, encoder). MARIADB_ROOT_PASSWORD and MH_TEST_DB_PASSWORD are not rotated here.
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
export MSYS_NO_PATHCONV=1
[ -f .env ] || { echo "no .env" >&2; exit 1; }
set -a; . ./.env; set +a

rnd() { od -An -N24 -tx1 /dev/urandom | tr -d ' \n'; }
dc() { docker compose "$@"; }
sql() { dc exec -T -e MYSQL_PWD="$MARIADB_ROOT_PASSWORD" db mariadb -uroot -N; }
say() { echo "[rotate] $*"; }

STREAMER_CFG=/var/www/html/AVideo/videos/configuration.php
ENCODER_CFG=/var/www/html/videos/configuration.php

# AVideo's own password hash (encryptPassword, salt settings included); the password arrives on stdin.
avideo_hash() {
  dc exec -T streamer php -r '
    require "/var/www/html/AVideo/plugin/MagicBusiness/install/cli-env.php";
    $_SERVER["HTTP_HOST"] = $_SERVER["HTTP_HOST"] ?? "localhost";
    ob_start(); require "/var/www/html/AVideo/videos/configuration.php"; ob_end_clean();
    echo encryptPassword(trim(stream_get_contents(STDIN)));' 2>/dev/null
}

NEW_DB="$(rnd)"; NEW_ADMIN="$(rnd)"; NEW_SIM="$(rnd)"

# SQL safety (review fix A10): the generated values are interpolated into SQL text below (ALTER USER ... IDENTIFIED BY '%s',
# UPDATE ... SET password='%s'), into sed replacement text and into a PHP str_replace. They are therefore PROVEN to be exactly
# 48 lower-case hex characters (what rnd() produces: 24 random bytes) before any of them is used, so no quote, backslash, '|',
# '&', newline or space can ever reach the SQL or the shell. A malformed value (broken pipe, a changed rnd()) stops the
# script here, before anything is changed. The other interpolated value, the admin hash, is checked as 32 hex below.
for _name in NEW_DB NEW_ADMIN NEW_SIM; do
  [[ "${!_name}" =~ ^[0-9a-f]{48}$ ]] || { echo "generated value $_name is not 48 lower-case hex characters; nothing changed" >&2; exit 1; }
done

# ---- preflight: everything we are about to change is where we expect it ------------------------------------
OLD_HASH="$(printf '%s' "$SYSTEM_ADMIN_PASSWORD" | avideo_hash)"
[[ "$OLD_HASH" =~ ^[0-9a-f]{32}$ ]] || { echo "could not compute the current admin hash" >&2; exit 1; }
[ "$(printf "SELECT COUNT(*) FROM avideo.users WHERE user='admin' AND password='%s';" "$OLD_HASH" | sql)" = 1 ] \
  || { echo "SYSTEM_ADMIN_PASSWORD in .env does not match the admin account; nothing changed" >&2; exit 1; }
for target in "streamer $STREAMER_CFG" "encoder $ENCODER_CFG"; do
  set -- $target
  n="$(dc exec -T -e O="$DB_MYSQL_PASSWORD" "$1" sh -c 'grep -cF -- "$O" "$0"' "$2" || true)"
  [ "$n" = 1 ] || { echo "$1: expected the DB password once in $2 (found ${n:-0}); nothing changed" >&2; exit 1; }
done
NEW_HASH="$(printf '%s' "$NEW_ADMIN" | avideo_hash)"
[[ "$NEW_HASH" =~ ^[0-9a-f]{32}$ ]] || { echo "could not compute the new admin hash" >&2; exit 1; }
say "preflight ok"

# ---- database: DB user password, admin hash in AVideo and in the Encoder --------------------------------------
printf "ALTER USER 'avideo'@'%%' IDENTIFIED BY '%s';
UPDATE avideo.users SET password='%s' WHERE user='admin';
UPDATE avideo_encoder.streamers SET pass='%s' WHERE user='admin' AND pass='%s';\n" \
  "$NEW_DB" "$NEW_HASH" "$NEW_HASH" "$OLD_HASH" | sql
say "database updated (avideo user, admin hash, encoder streamer login)"

# ---- the two configuration.php files --------------------------------------------------------------------------
for target in "streamer $STREAMER_CFG" "encoder $ENCODER_CFG"; do
  set -- $target
  dc exec -T -e O="$DB_MYSQL_PASSWORD" -e N="$NEW_DB" "$1" php -r '
    $f = $argv[1]; $s = file_get_contents($f);
    if (substr_count($s, getenv("O")) !== 1) { exit(3); }
    file_put_contents($f, str_replace(getenv("O"), getenv("N"), $s));' "$2"
done
say "configuration.php updated in streamer and encoder"

# ---- .env ----------------------------------------------------------------------------------------------------
# (the sed replacement text is safe: the values were validated as hex above). A production .env has no simulator secret on
# purpose (gen-secrets.sh --production); do not create one there.
SED_ARGS=(-e "s|^DB_MYSQL_PASSWORD=.*|DB_MYSQL_PASSWORD=$NEW_DB|" -e "s|^SYSTEM_ADMIN_PASSWORD=.*|SYSTEM_ADMIN_PASSWORD=$NEW_ADMIN|")
if [ -n "${MH_PAYSIM_SECRET:-}" ]; then
  SED_ARGS+=(-e "s|^MH_PAYSIM_SECRET=.*|MH_PAYSIM_SECRET=$NEW_SIM|")
fi
sed -i "${SED_ARGS[@]}" .env
say ".env updated"

# ---- recreate the app containers so they read the new environment --------------------------------------------
# (compose output names containers only; keep it visible: with its output discarded it once hung from Git Bash)
dc up -d --no-deps streamer encoder
say "streamer and encoder recreated; waiting for health"
for _ in $(seq 1 90); do
  s="$(docker inspect -f '{{.State.Health.Status}}' "$(dc ps -q streamer)" 2>/dev/null || true)"
  e="$(docker inspect -f '{{.State.Health.Status}}' "$(dc ps -q encoder)" 2>/dev/null || true)"
  [ "$s" = healthy ] && [ "$e" = healthy ] && { say "done: secrets rotated (values not displayed)"; exit 0; }
  sleep 5
done
echo "containers not healthy after 450 s; check 'docker compose ps'" >&2
exit 1
