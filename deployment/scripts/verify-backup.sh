#!/usr/bin/env bash
# Prove that a backup made by backup.sh is restorable WITHOUT touching the running stack.
#
#   bash deployment/scripts/verify-backup.sh deployment/backups/<timestamp>
#
# It (1) checks the sha256 sums in MANIFEST.txt, (2) loads db.sql.gz into a throw-away MariaDB container
# (random password, no published port, removed at the end), (3) compares row counts of the stable tables
# with the live database (3b: and checks that the Phase 1 money tables, their row counts and the append-only
# triggers came back and still refuse an edit), and (4) restores one media file out of streamer_videos.tgz and
# compares its sha256 with the live file. restore.sh itself is destructive and is therefore NOT run by this script;
# step (2) is exactly the database part of what restore.sh does.
set -Eeuo pipefail
export MSYS_NO_PATHCONV=1

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
DIR="${1:-}"
[ -n "$DIR" ] && [ -d "$DIR" ] || { echo "usage: verify-backup.sh <backup dir>" >&2; exit 2; }
DIR="$(cd "$DIR" && pwd)"
IMAGE="$(grep -E '^MARIADB_IMAGE=' .env 2>/dev/null | cut -d= -f2- | tr -d '\r' || true)"; IMAGE="${IMAGE:-mariadb:11.4}"
NAME="mh-verify-db-$$"
FAILED=0
ok()  { echo "  PASS  $*"; }
bad() { echo "  FAIL  $*"; FAILED=1; }
cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT

echo "[verify] 1. archive checksums"
( cd "$DIR" && while read -r f _ _ sum; do
    want="${sum#sha256=}"; got="$(sha256sum "$f" | cut -d' ' -f1)"
    [ "$want" = "$got" ] && echo "  PASS  $f sha256 matches MANIFEST.txt" || { echo "  FAIL  $f checksum differs"; exit 1; }
  done < MANIFEST.txt ) || FAILED=1
gzip -t "$DIR/db.sql.gz" && ok "db.sql.gz is a valid gzip stream" || bad "db.sql.gz corrupt"
tar tzf "$DIR/streamer_videos.tgz" >/dev/null && ok "streamer_videos.tgz is a readable tar.gz" || bad "streamer_videos.tgz corrupt"
tar tzf "$DIR/encoder_videos.tgz" >/dev/null && ok "encoder_videos.tgz is a readable tar.gz" || bad "encoder_videos.tgz corrupt"
# grep -c (not -q): -q exits at the first match and tar then dies of SIGPIPE, which pipefail reports as a failure.
[ "$(tar tzf "$DIR/streamer_videos.tgz" | grep -c '^\./configuration.php$' || true)" -ge 1 ] && ok "streamer archive contains configuration.php (restoring it restores salts + DB settings)" || bad "configuration.php missing from the streamer archive"

echo "[verify] 2. restore the SQL dump into a scratch MariaDB ($NAME, removed afterwards)"
PW="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
# Start the scratch server, with up to 3 attempts. Two properties of the official image matter here:
#  * its entrypoint first runs a temporary server (--skip-networking, socket only) and then restarts, so "ready" must mean
#    "answers over TCP"; a socket probe could succeed against the temporary server that is about to stop;
#  * the entrypoint waits only 30 s for that temporary server and then exits 1 ("Unable to start server"). On a busy Docker VM
#    (observed: 38 s) that is a problem of the host, not of the backup, so a start that died is retried.
READY=0
for attempt in 1 2 3; do
  docker rm -f "$NAME" >/dev/null 2>&1 || true
  docker run -d --name "$NAME" -m 400m -e MARIADB_ROOT_PASSWORD="$PW" "$IMAGE" >/dev/null
  for _ in $(seq 1 60); do
    [ "$(docker inspect -f '{{.State.Running}}' "$NAME" 2>/dev/null || echo false)" = true ] || break    # the entrypoint gave up
    docker exec -e MYSQL_PWD="$PW" "$NAME" mariadb -h127.0.0.1 -uroot -e 'SELECT 1' >/dev/null 2>&1 && { READY=1; break 2; }
    sleep 2
  done
  echo "  scratch MariaDB attempt $attempt did not come up: $(docker logs --tail 1 "$NAME" 2>&1 | tr -d '\r' | cut -c1-120)"
done
if [ "$READY" -ne 1 ]; then
  bad "scratch MariaDB could not be started in 3 attempts (busy Docker VM?); nothing was compared"
  echo "[FAILED] environment problem, not a verdict on the backup: retry when the Docker VM is idle" >&2; exit 1
fi
ok "scratch MariaDB accepts connections over TCP (attempt $attempt)"
gzip -dc "$DIR/db.sql.gz" | docker exec -i -e MYSQL_PWD="$PW" "$NAME" mariadb -uroot && ok "dump loaded without errors" || bad "dump failed to load"
scratch() { docker exec -e MYSQL_PWD="$PW" "$NAME" mariadb -N -B -uroot "$1" -e "$2" | tr -d '\r'; }
live()    { docker compose exec -T db sh -c 'exec mariadb -N -B -uroot -p"$MARIADB_ROOT_PASSWORD" "$0" -e "$1"' "$1" "$2" | tr -d '\r'; }
echo "  scratch databases: $(scratch mysql "SELECT GROUP_CONCAT(schema_name) FROM information_schema.schemata WHERE schema_name LIKE 'avideo%'")"

echo "[verify] 3. row counts, restored copy vs live database"
compare() {  # db table
  local a b; a="$(scratch "$1" "SELECT COUNT(*) FROM \`$2\`")"; b="$(live "$1" "SELECT COUNT(*) FROM \`$2\`")"
  [ "$a" = "$b" ] && ok "$1.$2: $a rows in the backup, $b live" || bad "$1.$2: backup has $a rows, live has $b (changed since the backup?)"
}
for t in users videos categories plugins configurations mh_schema_migrations mh_plugin_meta; do compare avideo "$t"; done
for t in streamers formats; do compare avideo_encoder "$t"; done
[ "$(scratch avideo "SELECT status FROM plugins WHERE name='MagicBusiness'")" = active ] && ok "MagicBusiness is active in the restored copy" || bad "MagicBusiness state differs"

echo "[verify] 3b. Phase 1 business data: money tables, row counts and append-only triggers in the restored copy"
for t in mh_orders mh_payments mh_commissions mh_entitlements mh_ledger_txns mh_wallet_ledger mh_payout_requests; do compare avideo "$t"; done
SQL_TABLES="SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='avideo' AND table_name LIKE 'mh\\_%'"
SQL_TRIGGERS="SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='avideo' AND trigger_name LIKE 'mh\\_%'"
A="$(scratch avideo "$SQL_TABLES")"; B="$(live avideo "$SQL_TABLES")"
[ "$A" = "$B" ] && [ "$A" -gt 0 ] && ok "all $B mh_ tables are in the restored copy" || bad "mh_ tables: $A in the backup, $B live"
A="$(scratch avideo "$SQL_TRIGGERS")"; B="$(live avideo "$SQL_TRIGGERS")"
[ "$A" = "$B" ] && [ "$A" -gt 0 ] && ok "all $B append-only triggers are in the restored copy" || bad "mh_ triggers: $A in the backup, $B live"
# The triggers run with the rights of the account that created them (the application account). A real restore happens into a server
# whose entrypoint has created that account (MARIADB_USER, all rights on its database); the scratch server only has root, so the
# account is created first with the same rights (MariaDB checks the TRIGGER privilege of the definer whenever a trigger fires),
# otherwise every statement on the append-only tables would fail with error 1449 or 1142 and the probe below would prove nothing.
DEFINER="$(scratch avideo "SELECT definer FROM information_schema.triggers WHERE trigger_schema='avideo' AND trigger_name LIKE 'mh\\_%' LIMIT 1")"
[ -n "$DEFINER" ] && scratch mysql "CREATE USER IF NOT EXISTS '${DEFINER%@*}'@'${DEFINER#*@}' IDENTIFIED BY '$PW'; GRANT ALL PRIVILEGES ON avideo.* TO '${DEFINER%@*}'@'${DEFINER#*@}'" >/dev/null 2>&1 || true
TAMPER="$(scratch avideo "UPDATE mh_wallet_ledger SET amount = amount ORDER BY id DESC LIMIT 1" 2>&1 || true)"
case "$TAMPER" in
  *append-only*) ok "the restored ledger still refuses an edit (the triggers work in the restored copy)";;
  *) bad "the restored ledger did not refuse an edit: $(printf '%s' "$TAMPER" | tail -n 1 | cut -c1-160)";;
esac

echo "[verify] 4. media file restored from the archive equals the live file"
PROJECT="$(grep -E '^COMPOSE_PROJECT_NAME=' .env 2>/dev/null | cut -d= -f2- | tr -d '\r' || true)"; PROJECT="${PROJECT:-magichand}"
# "|| true": with pipefail, "head -1" closing the pipe early makes tar/grep die of SIGPIPE (status 141) as soon as the
# archive holds more than one .mp4, which would abort the whole script under "set -e".
REL="$(tar tzf "$DIR/streamer_videos.tgz" | grep -E '\.mp4$' | head -1 || true)"
if [ -n "$REL" ]; then
  A="$(tar xzOf "$DIR/streamer_videos.tgz" "$REL" | sha256sum | cut -d' ' -f1)"
  B="$(docker compose exec -T streamer sha256sum "/var/www/html/AVideo/videos/${REL#./}" | cut -d' ' -f1)"
  [ "$A" = "$B" ] && ok "${REL#./}: sha256 identical (archive vs live volume)" || bad "${REL#./}: sha256 differs"
else
  bad "no .mp4 found in the streamer archive"
fi
[ "$FAILED" -eq 0 ] && echo "[ok] backup $DIR is restorable (drilled into a scratch database; the live stack was not touched)" || { echo "[FAILED] see the lines above" >&2; exit 1; }
