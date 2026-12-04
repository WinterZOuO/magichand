#!/usr/bin/env bash
# Back up everything stateful: both databases + the two media/config volumes.
#
#   bash deployment/scripts/backup.sh            # hot backup (DB consistent via --single-transaction)
#   bash deployment/scripts/backup.sh --cold     # stop streamer+encoder first (fully consistent media)
#
# Output (gitignored): deployment/backups/<UTC timestamp>/
#   db.sql.gz                 mariadb-dump of avideo + avideo_encoder (routines, events)
#   streamer_videos.tgz       AVideo videos/ : configuration.php (SECRETS), uploads, encoded media, cache, logs
#   encoder_videos.tgz        Encoder videos/ : configuration.php (SECRETS), work files
#   MANIFEST.txt              sizes + sha256 of the files above
#
# The archives contain secrets (DB password, salts): store them encrypted and off-host.
# .env is NOT copied by this script - back it up separately in a password manager / secret store.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
COLD=0
[ "${1:-}" = "--cold" ] && COLD=1

PROJECT="$(grep -E '^COMPOSE_PROJECT_NAME=' .env 2>/dev/null | cut -d= -f2- | tr -d '\r' || true)"
PROJECT="${PROJECT:-magichand}"
TS="$(date -u +%Y%m%dT%H%M%SZ)"
OUT="$ROOT/deployment/backups/$TS"
umask 077
mkdir -p "$OUT"
hostpath() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

if [ "$COLD" -eq 1 ]; then
  echo "[backup] stopping streamer and encoder (cold backup)"
  docker compose stop encoder streamer
fi

echo "[backup] database dump"
docker compose exec -T db sh -c \
  'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" --single-transaction --quick --routines --events --databases "$MARIADB_DATABASE" "$ENCODER_DB_NAME"' \
  | gzip -9 > "$OUT/db.sql.gz"
gzip -t "$OUT/db.sql.gz"

for vol in streamer_videos encoder_videos; do
  echo "[backup] volume ${vol}"
  MSYS_NO_PATHCONV=1 docker run --rm \
    -v "${PROJECT}_${vol}:/data:ro" -v "$(hostpath "$OUT"):/backup" \
    alpine:3.20 tar czf "/backup/${vol}.tgz" -C /data .
done

if [ "$COLD" -eq 1 ]; then
  echo "[backup] restarting streamer and encoder"
  docker compose start streamer encoder
fi

( cd "$OUT" && for f in db.sql.gz streamer_videos.tgz encoder_videos.tgz; do printf '%s  %s bytes  sha256=%s\n' "$f" "$(wc -c < "$f")" "$(sha256sum "$f" | cut -d' ' -f1)"; done ) | tee "$OUT/MANIFEST.txt"
echo "[ok] backup written to deployment/backups/$TS (contains secrets: protect it)"
