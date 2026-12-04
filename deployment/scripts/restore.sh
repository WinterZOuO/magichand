#!/usr/bin/env bash
# Restore a backup made by backup.sh. DESTRUCTIVE: replaces the databases and both volumes.
#
#   bash deployment/scripts/restore.sh deployment/backups/<timestamp> --yes
#
# Steps: stop streamer+encoder -> reload the SQL dump -> replace volume contents -> start the stack.
# Restore into a fresh checkout by first running gen-secrets/.env with the SAME DB passwords the
# backup was taken with (the passwords live in .env, which backup.sh deliberately does not copy)
# and `docker compose up -d db`.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
DIR="${1:-}"
[ -n "$DIR" ] && [ -d "$DIR" ] || { echo "usage: restore.sh <backup dir> --yes" >&2; exit 2; }
[ "${2:-}" = "--yes" ] || { echo "refusing to overwrite data without --yes" >&2; exit 2; }
for f in db.sql.gz streamer_videos.tgz encoder_videos.tgz; do [ -s "$DIR/$f" ] || { echo "missing $DIR/$f" >&2; exit 2; }; done
DIR="$(cd "$DIR" && pwd)"

PROJECT="$(grep -E '^COMPOSE_PROJECT_NAME=' .env 2>/dev/null | cut -d= -f2- | tr -d '\r' || true)"
PROJECT="${PROJECT:-magichand}"
hostpath() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

echo "[restore] stopping streamer and encoder"
docker compose stop encoder streamer || true
docker compose up -d db
echo "[restore] waiting for the database"
until docker compose exec -T db healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do sleep 2; done

echo "[restore] loading SQL dump (drops and recreates avideo and avideo_encoder)"
gzip -dc "$DIR/db.sql.gz" | docker compose exec -T db sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD"'

for vol in streamer_videos encoder_videos; do
  echo "[restore] volume ${vol}"
  docker volume create "${PROJECT}_${vol}" >/dev/null
  MSYS_NO_PATHCONV=1 docker run --rm \
    -v "${PROJECT}_${vol}:/data" -v "$(hostpath "$DIR"):/backup:ro" \
    alpine:3.20 sh -c "find /data -mindepth 1 -delete && tar xzf /backup/${vol}.tgz -C /data"
done

echo "[restore] starting the stack"
docker compose up -d
echo "[ok] restore finished. Verify: log in as admin, play a video, run: bash deployment/scripts/run-tests.sh --testsuite unit"
