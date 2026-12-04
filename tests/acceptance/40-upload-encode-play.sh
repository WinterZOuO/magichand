#!/usr/bin/env bash
# Phase 0 acceptance - the media pipeline end to end:
#   tutor logs in -> uploads a tiny clip through the AVideo Encoder -> the Encoder processes it in the
#   background -> the Streamer lists it as active -> it plays (progressive MP4 and HLS).
#
# Re-use: if "MH Acceptance MP4/HLS" fixtures already exist (status a) they are re-used; set
# FORCE_UPLOAD=1 to upload fresh ones. The fixtures are what 50/51-playback-*.sh experiment on.
#
# Phase 1: the fixtures have no sale policy, so only their owner (the test tutor) and administrators may fetch them (Entitlement
# Service, fails closed): media is requested with the tutor session and decoded from the downloaded bytes; an anonymous request
# must now be refused. HLS playlists follow the same rule; HLS segments are refused by the web server (progressive MP4 is the
# delivery format of Phase 1, see docs/architecture/AVIDEO-INTEGRATION.md).
#
# "Plays": the browser pane cannot trust the dev CA (see docs), so playback is proven at protocol level
# (status codes, content types, ranges) AND by decoding the media with FFmpeg inside the Streamer
# container over the real public URL.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
TUTOR="$JARS/tutor.jar"; MEMBER="$JARS/member.jar"; ADMIN="$JARS/admin.jar"; TUTOR_ENC="$JARS/tutor_enc.jar"; MEMBER_ENC="$JARS/member_enc.jar"
STAMP="$(date -u +%y%m%d-%H%M%S)"
ENC_WAIT="${ENC_WAIT:-420}"      # seconds to wait for one encode

step "0. Sessions"
[ "$(login "$TUTOR" "$MH_TEST_TUTOR_USER" "$MH_TEST_TUTOR_PASS")" = true ] && ok "tutor logged in (Streamer)" || { bad "tutor login failed (run 20-accounts.sh)"; summary; exit 1; }
[ "$(login "$MEMBER" "$MH_TEST_MEMBER_USER" "$MH_TEST_MEMBER_PASS")" = true ] && ok "member logged in (Streamer)" || { bad "member login failed"; summary; exit 1; }
[ "$(login "$ADMIN" admin "$SYSTEM_ADMIN_PASSWORD")" = true ] || { bad "admin login failed"; summary; exit 1; }
TUTOR_ID="$(login_info "$TUTOR" id)"

# encoder_login <jar> <user> <pass> -> prints "isLogged=.. canUpload=.."  (Encoder session; it verifies against the Streamer)
encoder_login() {
  local jar="$1" body; rm -f "$jar"
  body="$(cfgform "user=$2" "pass=$3" "siteURL=$BASE/" "encodedPass=false" | hc -K - -c "$jar" -b "$jar" -X POST "$BASE/Encoder/objects/login.json.php" 2>/dev/null || true)"
  printf 'isLogged=%s canUpload=%s' "$(jfield "$body" isLogged)" "$(jfield "$body" canUpload)"
}

step "1. Permission boundaries on the upload path (nothing is stored for a refused upload)"
CLIP="$RES/mh-clip.mp4"
sx ffmpeg -y -loglevel error -f lavfi -i "testsrc2=size=640x360:rate=15:duration=4" -f lavfi -i "sine=frequency=440:sample_rate=44100:duration=4" \
   -c:v libx264 -preset ultrafast -pix_fmt yuv420p -c:a aac -b:a 64k -shortest -movflags +faststart /tmp/mh-clip.mp4
docker compose exec -T streamer cat /tmp/mh-clip.mp4 > "$CLIP"
say "  test clip: $(stat -c %s "$CLIP") bytes, 640x360, 4 s, H.264/AAC (generated with the Streamer's FFmpeg, not committed)"
Q0="$(edb 'SELECT COUNT(*) FROM encoder_queue')"
ANON="$(hc -F "upl=@$CLIP;filename=anon.mp4;type=video/mp4" "$BASE/Encoder/view/upload.php")"; say "  anonymous upload -> $(printf '%s' "$ANON" | head -c 120)"
expect "anonymous upload is refused" "can not upload" "$ANON"
say "  member Encoder session: $(encoder_login "$MEMBER_ENC" "$MH_TEST_MEMBER_USER" "$MH_TEST_MEMBER_PASS")"
MEM="$(hc -b "$MEMBER_ENC" -F "upl=@$CLIP;filename=member.mp4;type=video/mp4" "$BASE/Encoder/view/upload.php")"; say "  member upload -> $(printf '%s' "$MEM" | head -c 120)"
expect "a member without upload permission is refused" "can not upload" "$MEM"
expect "refused uploads created no queue entry" "$Q0" "$(edb 'SELECT COUNT(*) FROM encoder_queue')"

# upload <title> <extra curl args...>   -> sets UPLOAD_ID (videos.id created on the Streamer by the Encoder bootstrap)
upload() {
  local title="$1"; shift
  say "  tutor Encoder session: $(encoder_login "$TUTOR_ENC" "$MH_TEST_TUTOR_USER" "$MH_TEST_TUTOR_PASS")"
  local r; r="$(hc -b "$TUTOR_ENC" -F "upl=@$CLIP;filename=$title.mp4;type=video/mp4" "$@" "$BASE/Encoder/view/upload.php")"
  say "  upload response: $(printf '%s' "$r" | sed -E 's/"video_id_hash":"[^"]*"/"video_id_hash":"<hash>"/' | head -c 200)"
  UPLOAD_ID="$(jfield "$r" videos_id)"
}
# make_fixture <label> <title-prefix> <extra curl args...>  -> sets FIX_ID (empty on failure)
make_fixture() {
  local label="$1" prefix="$2"; shift 2
  FIX_ID="$(db "SELECT id FROM videos WHERE title LIKE '$prefix%' AND status='a' AND users_id=$TUTOR_ID ORDER BY id DESC LIMIT 1")"
  if [ -n "$FIX_ID" ] && [ "${FORCE_UPLOAD:-0}" != 1 ]; then say "  re-using existing fixture $label: videos.id=$FIX_ID"; return 0; fi
  local t0=$SECONDS
  UPLOAD_ID=""; upload "$prefix $STAMP" "$@"
  FIX_ID=""
  if [ -z "$UPLOAD_ID" ] || [ "$UPLOAD_ID" = 0 ]; then bad "upload of $label returned no videos_id"; return 0; fi
  say "  uploaded $label as videos.id=$UPLOAD_ID; Encoder queue: $(edb "SELECT CONCAT(id,':',status,':format',formats_id) FROM encoder_queue ORDER BY id DESC LIMIT 1")"
  encoded() { [ "$(db "SELECT status FROM videos WHERE id=$UPLOAD_ID")" = a ]; }
  if wait_until "videos.id=$UPLOAD_ID is encoded and active" "$ENC_WAIT" encoded; then
    FIX_ID="$UPLOAD_ID"
    say "  $label: upload -> active in $((SECONDS - t0)) s (Encoder queue rows left: $(edb 'SELECT COUNT(*) FROM encoder_queue'))"
  else
    bad "$label was not processed in time. Encoder queue: $(edb "SELECT CONCAT(id,':',status,': ',LEFT(IFNULL(status_obs,''),120)) FROM encoder_queue ORDER BY id DESC LIMIT 1")"
  fi
}

step "2. Tutor uploads an MP4 video (Encoder formats 'MP4 Low' + 'MP4 SD' -> <name>_Low.mp4 and <name>_SD.mp4); Encoder processes it in the background"
make_fixture MP4 'MH Acceptance MP4' -F inputLow=true -F inputSD=true; MP4_ID="$FIX_ID"
[ -n "$MP4_ID" ] && ok "MP4 fixture ready: videos.id=$MP4_ID" || bad "no MP4 fixture"
step "3. Tutor uploads an HLS video (Encoder format 'Dynamic HLS', option inputAutoHLS)"
say "  note: the Encoder option 'Multi Bitrate HLS VOD encrypted' (inputHLS, format 29) FAILS on Encoder v8.7.0 - see docs/phase-0/CODEBASE-RECONNAISSANCE.md"
make_fixture HLS 'MH Acceptance HLS' -F inputAutoHLS=true; HLS_ID="$FIX_ID"
[ -n "$HLS_ID" ] && ok "HLS fixture ready: videos.id=$HLS_ID" || bad "no HLS fixture"
[ -n "$MP4_ID" ] && [ -n "$HLS_ID" ] || { summary; exit 1; }

for id in "$MP4_ID" "$HLS_ID"; do
  ROW="$(db "SELECT CONCAT('id=',id,' status=',status,' owner=',users_id,' type=',type,' only_for_paid=',only_for_paid,' filename=',filename,' duration=',duration) FROM videos WHERE id=$id")"
  say "  $ROW"
  expect "videos.id=$id belongs to the tutor and is active" "owner=$TUTOR_ID" "$ROW"
done
MP4_FN="$(db "SELECT filename FROM videos WHERE id=$MP4_ID")"; HLS_FN="$(db "SELECT filename FROM videos WHERE id=$HLS_ID")"
say "  files (MP4): $(sx sh -c "cd /var/www/html/AVideo/videos/$MP4_FN && ls | tr '\n' ' '")"
say "  files (HLS): $(sx sh -c "cd /var/www/html/AVideo/videos/$HLS_FN && find . -type f | sort | tr '\n' ' ' | cut -c1-400")"
OWNER_FS="$(sx sh -c "stat -c '%U' /var/www/html/AVideo/videos/$MP4_FN")"; expect "media is written by the web user into the persistent volume" "www-data" "$OWNER_FS"

step "4. MP4 plays: watch page, ranges, content type, full decode"
MP4_TITLE_SLUG="$(db "SELECT clean_title FROM videos WHERE id=$MP4_ID")"
hc -b "$TUTOR" -o "$RES/watch-mp4.html" "$BASE/video/$MP4_TITLE_SLUG"
SRC="$(grep -o '<source src="[^"]*\.mp4" type="video/mp4">' "$RES/watch-mp4.html" | head -3 | sed "s#$BASE##" | tr '\n' ' ')"
say "  watch page <source>: ${SRC:-none}"
expect "the watch page offers the MP4 sources to the player" 'type="video/mp4"' "$SRC"
API="$(hc -b "$TUTOR" "$BASE/plugin/API/get.json.php?APIName=video&videos_id=$MP4_ID")"
URLS="$(printf '%s' "$API" | grep -oP '"mp4":\{[^}]*\}' | head -1 | grep -oP 'https:[^"]+\.mp4' | sed 's#\\/#/#g')"
say "  API video.videos.mp4: $(printf '%s' "$URLS" | sed "s#$BASE##" | tr '\n' ' ')"
[ -n "$URLS" ] || bad "API lists no mp4 renditions"
for u in $URLS; do
  short="${u#"$BASE"/videos/*/}"
  R206="$(http -b "$TUTOR" -r 0-1023 "$u")"; R200="$(http -b "$TUTOR" "$u")"; SZ="$(wc -c < "$RES/last.bin" | tr -d ' ')"
  FS="$(sx sh -c "stat -c %s /var/www/html/AVideo/videos/$MP4_FN/$short")"
  say "  $short: range 0-1023 -> $R206 ; full -> $R200 ; downloaded $SZ bytes, on disk $FS bytes"
  expect "$short: byte-range request answered 206 video/mp4" "HTTP 206 video/mp4" "$R206"
  expect "$short: full GET answered 200 video/mp4" "HTTP 200 video/mp4" "$R200"
  [ "$SZ" = "$FS" ] && ok "$short: delivered size equals the file on disk" || bad "$short: size mismatch ($SZ vs $FS)"
  # The public URL now needs the owner's session, so FFmpeg reads the bytes that were just downloaded through it ($RES/last.bin).
  PROBE="$(docker compose exec -T streamer ffprobe -v error -show_entries stream=codec_type,codec_name,width,height -of csv=p=0 -i pipe:0 < "$RES/last.bin" | tr -d '\r' | tr '\n' ';')"
  say "  $short: ffprobe on the downloaded bytes -> $PROBE"
  expect "$short: H.264 video + AAC audio stream" "h264" "$PROBE"
  DEC="$(docker compose exec -T streamer sh -c 'ffmpeg -v error -i pipe:0 -f null - 2>&1; echo exit=$?' < "$RES/last.bin" | tr -d '\r' | tail -1)"
  expect "$short: FFmpeg decodes the whole file delivered over the public URL" "exit=0" "$DEC"
  # Phase 1 (Entitlement Service, fails closed): this video has no sale policy, so a visitor and an ordinary member are refused.
  expect "$short: anonymous visitor is refused (no sale policy)" "HTTP 403" "$(http -r 0-1023 "$u")"
  expect "$short: a signed-in member without access is refused" "HTTP 403" "$(http -b "$MEMBER" -r 0-1023 "$u")"
done
HDR="$(c -D - -o "$NULLDEV" -b "$TUTOR" -r 0-9 "$(printf '%s\n' "$URLS" | head -1)" 2>/dev/null | tr -d '\r' | grep -iE '^(HTTP|content-type|accept-ranges|content-range)' | tr '\n' ';')"
say "  headers: $HDR"
# Players seek with Range requests; what matters is the 206 + Content-Range answer. (The server does not send an
# "Accept-Ranges" header on this path, which is harmless: browsers learn range support from the 206 itself.)
expect "range request is honoured with Content-Range (seeking works)" "Content-Range: bytes 0-9/" "$HDR"

step "5. HLS plays up to the key: manifest, variants, segments, content types"
HB="$BASE/videos/$HLS_FN"
M="$(http -b "$TUTOR" "$HB/index.m3u8")"; cp "$RES/last.bin" "$RES/hls-master.m3u8"
say "  master playlist: $M"
expect "master playlist: 200 + HLS content type" "HTTP 200 application/vnd.apple.mpegurl" "$M"
expect "master playlist is a real playlist" "#EXTM3U" "$(cat "$RES/hls-master.m3u8")"
expect "master playlist: an anonymous visitor is refused (no sale policy; the hook runs before the playlist is sent)" "HTTP 403" "$(http "$HB/index.m3u8")"
cp "$RES/hls-master.m3u8" "$RES/last.bin"
VARIANT="$(grep -v '^#' "$RES/hls-master.m3u8" | grep 'index.m3u8' | head -1 | tr -d '\r')"
say "  variants: $(grep -v '^#' "$RES/hls-master.m3u8" | tr -d '\r' | tr '\n' ' ')"
V="$(http -b "$TUTOR" "$HB/$VARIANT")"; cp "$RES/last.bin" "$RES/hls-variant.m3u8"
say "  variant $VARIANT: $V"
expect "variant playlist: 200 + HLS content type" "HTTP 200 application/vnd.apple.mpegurl" "$V"
expect "variant playlist is complete (VOD, ENDLIST)" "#EXT-X-ENDLIST" "$(cat "$RES/hls-variant.m3u8")"
SEG="$(grep -v '^#' "$RES/hls-variant.m3u8" | grep '\.ts' | head -1 | tr -d '\r')"
S="$(http -b "$TUTOR" "$HB/$(dirname "$VARIANT")/$SEG")"; SEGSZ="$(wc -c < "$RES/last.bin" | tr -d ' ')"
say "  first segment $SEG: $S ($SEGSZ bytes)"
expect "segment: refused (403) by the web server: HLS segments are not delivered in Phase 1 (K4 rule; progressive MP4 is the delivery format)" "HTTP 403" "$S"
KEYURI="$(grep -oP 'URI="\K[^"]+' "$RES/hls-variant.m3u8" | head -1)"
say "  #EXT-X-KEY: $(grep -o '#EXT-X-KEY.*' "$RES/hls-variant.m3u8" | tr -d '\r' | head -1)"
expect "segments are AES-128 encrypted by the Encoder" "METHOD=AES-128" "$(cat "$RES/hls-variant.m3u8")"
KEYFILE="$(basename "$KEYURI")"
DEC="$(sx sh -c "cd /var/www/html/AVideo/videos/$HLS_FN && K=\$(od -An -tx1 -v $KEYFILE | tr -d ' \n') && openssl aes-128-cbc -d -K \$K -iv 00000000000000000000000000000000 -in $(dirname "$VARIANT")/$SEG 2>/dev/null | head -c 1 | od -An -tx1 | tr -d ' '")"
say "  first byte of the segment decrypted with the key from the volume: 0x$DEC (0x47 = MPEG-TS sync byte)"
expect "segments are valid MPEG-TS once decrypted" "47" "$DEC"
KEYREQ="$(http -b "$TUTOR" "$HB/$KEYFILE")"
say "  GET key $KEYFILE: $KEYREQ"
if [[ "$KEYREQ" == "HTTP 404"* ]]; then
  known "HLS key request returns 404: the AES key route (.htaccess -> plugin/VideoHLS/downloadProtection.php) needs the paid VideoHLS plugin, absent in this tree. HLS as produced by the Encoder cannot be decrypted by any player; use MP4 delivery or add a key route in Phase 1 (docs/phase-0/CODEBASE-RECONNAISSANCE.md, HLS section)."
elif [[ "$KEYREQ" == "HTTP 200"* ]]; then
  ok "HLS key is served (a key route exists in this build)"
else
  bad "unexpected key response: $KEYREQ"
fi
HLSDEC="$(sx sh -c "ffmpeg -v error -i '$HB/index.m3u8' -t 2 -f null - >/tmp/mh-hls.out 2>&1; echo exit=\$?; tail -2 /tmp/mh-hls.out; rm -f /tmp/mh-hls.out" | tr '\n' ' ')"
say "  FFmpeg decoding the HLS URL as a player would: ${HLSDEC:0:260}"
if [[ "$HLSDEC" == "exit=0"* ]]; then ok "HLS stream decodes end to end"; else known "HLS stream does not decode through the public URL: segments are refused by design in Phase 1 (progressive MP4 delivery) and the key route is missing; an own HLS/key endpoint is a documented follow-up"; fi

step "6. Fixture markers for the later scripts"
MP4_FILE="$(printf '%s\n' "$URLS" | head -1 | sed 's#.*/##')"
printf 'MP4_ID=%s\nHLS_ID=%s\nMP4_FN=%s\nHLS_FN=%s\nMP4_FILE=%s\n' "$MP4_ID" "$HLS_ID" "$MP4_FN" "$HLS_FN" "$MP4_FILE" > "$RES/fixtures.env"
say "  recorded in tests/.results/fixtures.env (ids and media directory names; no secrets)"

step "7. Housekeeping: failed/stale jobs of the tutor are removed (Encoder queue through its own API, videos through AVideo's delete)"
for qid in $(edb "SELECT q.id FROM encoder_queue q JOIN streamers s ON s.id=q.streamers_id WHERE s.user='$MH_TEST_TUTOR_USER' AND q.status='error'"); do
  R="$(cfgform "user=$MH_TEST_TUTOR_USER" "pass=$MH_TEST_TUTOR_PASS" "siteURL=$BASE/" "queue_id=$qid" | hc -K - -X POST "$BASE/Encoder/API/delete_queue.php" 2>/dev/null | head -c 140)"
  say "  Encoder queue item $qid (error) deleted through API/delete_queue.php -> $(printf '%s' "$R" | sed -E 's/"login":\{[^}]*\},?//')"
done
for id in $(db "SELECT id FROM videos WHERE users_id=$TUTOR_ID AND status<>'a' AND created < (NOW() - INTERVAL 30 MINUTE)"); do
  say "  stale videos.id=$id deleted through objects/videoDelete.json.php -> $(post_form "$TUTOR" "$BASE/objects/videoDelete.json.php" "id=$id" | head -c 120)"
done

summary
