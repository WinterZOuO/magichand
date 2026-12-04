#!/usr/bin/env bash
# Phase 0 acceptance - backup and (non-destructive) restore drill.
#   1. deployment/scripts/backup.sh takes a hot backup of both databases and both volumes.
#   2. deployment/scripts/verify-backup.sh restores the SQL dump into a throw-away MariaDB container,
#      compares row counts with the live database (Phase 1: also the money tables of MagicBusiness, its tables and append-only triggers) and compares a restored media file with the live one.
# The destructive restore.sh is NOT executed here (it replaces live data); see docs/phase-0/DEPLOYMENT.md.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

step "1. Hot backup (deployment/scripts/backup.sh)"
OUT="$(bash deployment/scripts/backup.sh 2>&1 | tr -d '\r')"
say "$(printf '%s\n' "$OUT" | sed 's/^/  /')"
expect "backup finished" "[ok] backup written to deployment/backups/" "$OUT"
# The directory is the one backup.sh just reported, not "the last one in the folder": a hand-named directory (for example
# the dump taken before the Phase 1 migrations) can sort after the timestamped ones.
DIR="$(printf '%s\n' "$OUT" | sed -n 's|^\[ok\] backup written to \(deployment/backups/[^ ]*\) .*|\1|p' | tail -1)"
[ -n "$DIR" ] && [ -d "$DIR" ] && ok "backup directory: $DIR" || { bad "no backup directory"; summary; exit 1; }
for f in db.sql.gz streamer_videos.tgz encoder_videos.tgz MANIFEST.txt; do [ -s "$DIR/$f" ] && ok "$f present ($(wc -c < "$DIR/$f") bytes)" || bad "$f missing"; done

step "2. Restore drill into a scratch database (live stack untouched)"
# A failing drill must be REPORTED (with its output), not abort this script silently under "set -e".
VRC=0
V="$(bash deployment/scripts/verify-backup.sh "$DIR" 2>&1 | tr -d '\r'; exit "${PIPESTATUS[0]}")" || VRC=$?
say "$(printf '%s\n' "$V" | sed 's/^/  /')"
[ "$VRC" -eq 0 ] && ok "the restore drill exited 0" || bad "the restore drill exited with status $VRC"
expect "backup is restorable" "[ok] backup" "$V"
[[ "$V" != *"FAIL"* ]] && ok "no failed check in the drill" || bad "the drill reported failures"
LEFT="$(docker ps -a --format '{{.Names}}' | grep -c '^mh-verify-db' || true)"
[ "$LEFT" = 0 ] && ok "the scratch container was removed" || bad "scratch container left behind"

summary
