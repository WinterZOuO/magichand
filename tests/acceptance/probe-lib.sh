#!/usr/bin/env bash
# Helpers shared by the playback experiments (50-*, 51-*). Source it; do not execute it.
# Uses the MagicBusiness "playback probe" (Services/PlaybackProbe.php; inert unless switched on) and the
# fixtures created by 40-upload-encode-play.sh ("MH Acceptance MP4/HLS" videos owned by the test tutor).
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

ADMIN="$JARS/x_admin.jar"; MEMBER="$JARS/x_member.jar"; TUTOR="$JARS/x_tutor.jar"

# MP4_URL, HLS_BASE, KEYFILE and MP4_SLUG are read by the scripts that source this file (50, 51).
# shellcheck disable=SC2034
load_fixtures() {
  MP4_ID="$(db "SELECT id FROM videos WHERE title LIKE 'MH Acceptance MP4%' AND status='a' ORDER BY id DESC LIMIT 1")"
  HLS_ID="$(db "SELECT id FROM videos WHERE title LIKE 'MH Acceptance HLS%' AND status='a' ORDER BY id DESC LIMIT 1")"
  if [ -z "$MP4_ID" ] || [ -z "$HLS_ID" ]; then bad "fixture videos missing: run tests/acceptance/40-upload-encode-play.sh first"; summary; exit 1; fi
  MP4_FN="$(db "SELECT filename FROM videos WHERE id=$MP4_ID")"; HLS_FN="$(db "SELECT filename FROM videos WHERE id=$HLS_ID")"
  # The Encoder format "MP4 Low SD" writes <name>_Low.mp4 (360p) and <name>_SD.mp4; use the first .mp4 found.
  MP4_FILE="$(sx sh -c "ls /var/www/html/AVideo/videos/$MP4_FN | grep '\.mp4\$' | head -1")"
  if [ -z "$MP4_FILE" ]; then bad "no .mp4 rendition in the MP4 fixture directory ($MP4_FN)"; summary; exit 1; fi
  MP4_URL="$BASE/videos/$MP4_FN/$MP4_FILE"
  HLS_BASE="$BASE/videos/$HLS_FN"
  KEYFILE="$(sx sh -c "ls /var/www/html/AVideo/videos/$HLS_FN | grep -m1 '\.key\$'")"
  MP4_SLUG="$(db "SELECT clean_title FROM videos WHERE id=$MP4_ID")"
}

# probe_setup: sessions + ids + guaranteed cleanup (probe off, videos back to public) on exit.
probe_setup() {
  step "Setup: sessions and fixtures"
  [ "$(login "$ADMIN" admin "$SYSTEM_ADMIN_PASSWORD")" = true ] && ok "admin logged in" || { bad "admin login"; summary; exit 1; }
  [ "$(login "$MEMBER" "$MH_TEST_MEMBER_USER" "$MH_TEST_MEMBER_PASS")" = true ] && ok "member logged in" || { bad "member login"; summary; exit 1; }
  [ "$(login "$TUTOR" "$MH_TEST_TUTOR_USER" "$MH_TEST_TUTOR_PASS")" = true ] && ok "tutor logged in" || { bad "tutor login"; summary; exit 1; }
  MEMBER_ID="$(login_info "$MEMBER" id)"; TUTOR_ID="$(login_info "$TUTOR" id)"
  PLUGIN_ID="$(db "SELECT id FROM plugins WHERE name='MagicBusiness' AND status='active'")"
  [ -n "$PLUGIN_ID" ] && ok "MagicBusiness active (plugins.id=$PLUGIN_ID; member=$MEMBER_ID tutor=$TUTOR_ID)" || { bad "MagicBusiness not active"; summary; exit 1; }
  load_fixtures
  say "  fixtures: MP4 videos.id=$MP4_ID ($MP4_FN), HLS videos.id=$HLS_ID ($HLS_FN)"
  trap probe_cleanup EXIT
}
probe_cleanup() { set_probe off "" "" >/dev/null 2>&1 || true; set_paid "$MP4_ID" 0 >/dev/null 2>&1 || true; set_paid "$HLS_ID" 0 >/dev/null 2>&1 || true; }

# set_probe <off|deny|grant> <videoIds csv> <userIds csv>   (admin saves the plugin configuration, as in the Plugins page)
set_probe() {
  local json
  json="{\"logLevel\":{\"type\":{\"error\":\"error\",\"warning\":\"warning\",\"info\":\"info\",\"debug\":\"debug\"},\"value\":\"warning\"},\"playbackProbeMode\":{\"type\":{\"off\":\"off\",\"deny\":\"deny\",\"grant\":\"grant\"},\"value\":\"$1\"},\"playbackProbeVideoIds\":\"$2\",\"playbackProbeUserIds\":\"$3\"}"
  post_form "$ADMIN" "$BASE/objects/pluginAddDataObject.json.php" "id=$PLUGIN_ID" "object_data=$json" >/dev/null
}
# set_paid <videos_id> <0|1>   (the OWNER edits through AVideo's own video manager endpoint)
set_paid() {
  local title clean
  title="$(db "SELECT title FROM videos WHERE id=$1")"; clean="$(db "SELECT clean_title FROM videos WHERE id=$1")"
  post_form "$TUTOR" "$BASE/objects/videoAddNew.json.php" "id=$1" "title=$title" "clean_title=$clean" "categories_id=1" "public=1" "only_for_paid=$2" >/dev/null
}
# can_watch <users_id> <videos_id> -> 1/0 (AVideo's own API; a fresh session per call, so no session cache)
can_watch() {
  local r; r="$(hc "$BASE/plugin/API/get.json.php?APIName=user_can_watch_video&videos_id=$2&users_id=$1")"
  [ "$(jfield "$r" userCanWatchVideo)" = true ] && echo 1 || echo 0
}
# status_of <url> [jar] [extra curl args...] -> "HTTP 200 video/mp4"
status_of() {
  local url="$1" jar="${2:-}"; shift; [ $# -gt 0 ] && shift
  local jarargs=(); [ -n "$jar" ] && jarargs=(-b "$jar")
  http "${H[@]}" "${jarargs[@]}" "$@" "$url"
}
