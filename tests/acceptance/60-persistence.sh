#!/usr/bin/env bash
# Phase 0 acceptance (extended in Phase 1) - persistence: `docker compose down` (containers removed, named volumes kept) followed
# by `docker compose up -d` must bring back the same users, videos, business tables of MagicBusiness (orders, payments,
# entitlements, ledger, payouts) and byte-identical media, the playback guard must still refuse an anonymous visitor, and the
# stack must come up healthy on its own. DISRUPTIVE (restarts every service, ~2-5 minutes); not part of the default run-all.sh
# (use FULL=1).
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
# shellcheck disable=SC1091
source "$RES/fixtures.env" 2>/dev/null || { bad "run 40-upload-encode-play.sh first (no fixtures.env)"; summary; exit 1; }
[ -n "${MP4_FILE:-}" ] || MP4_FILE="$(sx sh -c "ls /var/www/html/AVideo/videos/$MP4_FN | grep '\.mp4\$' | head -1")"
[ -n "$MP4_FILE" ] || { bad "no .mp4 file in the MP4 fixture directory"; summary; exit 1; }
ADMIN="$JARS/admin.jar"

snapshot() {   # prints a stable fingerprint of the persistent state (Phase 1: including the business tables of MagicBusiness)
  printf 'users=%s videos=%s plugins_active=%s mh_rows=%s/%s/%s/%s/%s/%s mp4_sha=%s hls_key_sha=%s master_sha=%s\n' \
    "$(db 'SELECT COUNT(*) FROM users')" "$(db 'SELECT COUNT(*) FROM videos')" "$(db "SELECT COUNT(*) FROM plugins WHERE status='active'")" \
    "$(db 'SELECT COUNT(*) FROM mh_orders')" "$(db 'SELECT COUNT(*) FROM mh_payments')" "$(db 'SELECT COUNT(*) FROM mh_entitlements')" \
    "$(db 'SELECT COUNT(*) FROM mh_ledger_txns')" "$(db 'SELECT COUNT(*) FROM mh_wallet_ledger')" "$(db 'SELECT COUNT(*) FROM mh_payout_requests')" \
    "$(sx sh -c "sha256sum /var/www/html/AVideo/videos/$MP4_FN/$MP4_FILE" | cut -c1-16)" \
    "$(sx sh -c "cd /var/www/html/AVideo/videos/$HLS_FN && sha256sum enc_*.key" | cut -c1-16)" \
    "$(sx sh -c "sha256sum /var/www/html/AVideo/videos/$HLS_FN/index.m3u8" | cut -c1-16)"
}
vol_created() { docker volume inspect -f '{{.Name}}={{.CreatedAt}}' magichand_db_data magichand_streamer_videos magichand_encoder_videos | tr -d '\r' | tr '\n' ' '; }

step "1. State before"
B_SNAP="$(snapshot)"; B_VOL="$(vol_created)"; B_IDS="$(docker compose ps -q | sort | tr '\n' ' ')"
say "  $B_SNAP"; say "  volumes: $B_VOL"

step "2. docker compose down (volumes are kept) and up again"
T0=$SECONDS
docker compose down 2>&1 | tr -d '\r' | sed 's/^/  /' | tee -a "$LOG" >/dev/null
say "  after down: $(docker compose ps -q | wc -l | tr -d ' ') containers; volumes still present: $(docker volume ls -q | grep -c '^magichand_')"
docker compose up -d --wait --wait-timeout 600 2>&1 | tr -d '\r' | tail -8 | sed 's/^/  /' | tee -a "$LOG" >/dev/null
say "  stack healthy again after $((SECONDS - T0)) s"
A_IDS="$(docker compose ps -q | sort | tr '\n' ' ')"
[ "$A_IDS" != "$B_IDS" ] && ok "containers were re-created (new container ids)" || bad "containers were not re-created"

step "3. State after"
for s in db streamer encoder; do expect "$s healthy" "healthy" "$(docker compose ps --format '{{.Health}}' "$s" | tr -d '\r')"; done
A_SNAP="$(snapshot)"; A_VOL="$(vol_created)"
say "  $A_SNAP"; say "  volumes: $A_VOL"
[ "$A_SNAP" = "$B_SNAP" ] && ok "users, videos, plugin state and media/key/playlist checksums are identical" || bad "state differs after restart"
[ "$A_VOL" = "$B_VOL" ] && ok "the same named volumes (same creation timestamps) were re-attached" || bad "volumes differ"
[ "$(login "$ADMIN" admin "$SYSTEM_ADMIN_PASSWORD")" = true ] && ok "admin can log in again" || bad "admin login failed after restart"
# Phase 1: the fixture has no sale policy, so the Entitlement Service serves it to its owner (the test tutor) and to administrators only.
# After a restart the media must be served again to the owner AND still be refused to everybody else.
TUTOR="$JARS/tutor60.jar"
[ "$(login "$TUTOR" "$MH_TEST_TUTOR_USER" "$MH_TEST_TUTOR_PASS")" = true ] && ok "the test tutor can log in again" || bad "tutor login failed after restart"
R="$(http "${H[@]}" -b "$TUTOR" "$BASE/videos/$MP4_FN/$MP4_FILE")"; say "  MP4 over HTTPS, owner's session: $R"
expect "media is served again over the public URL to its owner" "HTTP 200 video/mp4" "$R"
R="$(http "$BASE/videos/$MP4_FN/$MP4_FILE")"; say "  MP4 over HTTPS, anonymous: $R"
expect "an anonymous visitor is still refused after the restart (the playback guard and the web-server rules came back)" "HTTP 403" "$R"
RJSON="$(hc -b "$ADMIN" -H 'Accept: application/json' "$BASE/plugin/MagicBusiness/view/admin/index.php?section=reconciliation&format=json" | tr -d '\r')"
RECON="$(printf '%s' "$RJSON" | docker compose exec -T streamer php -r '$j = json_decode(stream_get_contents(STDIN), true); echo (($j["data"]["facts"]["ok"] ?? false) === true) ? "true" : "false";' | tr -d '\r')"
expect "the business ledger came back and reconciles (all checks true)" "true" "$RECON"
expect "MagicBusiness is still active with its tables" "active" "$(db "SELECT status FROM plugins WHERE name='MagicBusiness'")"
expect "Encoder reachable and registered again" "$BASE/ admin" "$(edb 'SELECT CONCAT(siteURL," ",user) FROM streamers' | tr '\n' ';')"

summary
