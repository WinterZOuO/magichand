#!/usr/bin/env bash
# Where AVideo's playback authorization is bypassable or stale, and what Phase 1 does about each gap.
#
# Phase 0 recorded these as EXPERIMENT results: a gap that was open was reported as KNOWN (upstream behaviour, no core edits).
# Phase 1 closed the bypasses (owner decision 1) with web-server rules in our own deployment configuration
# (deployment/streamer/apache/app-common.conf.tmpl, K3-K6) and put the Entitlement Service behind both hooks, so this script is
# now a REGRESSION TEST: each closed gap must answer HTTP 403 (PASS), and each limitation that core still has stays KNOWN.
#
# A client that the hook would ALLOW (the video's owner, probe off) is used to prove the web-server rules: if a bypass
# parameter still produced the file for such a client, the rule would not be doing its job. The full purchase/refund flow
# is tests/acceptance/80-phase1-workflow.sh.
source "$(dirname "${BASH_SOURCE[0]}")/probe-lib.sh"
probe_setup

body_kind() {  # classify $RES/last.bin
  local head; head="$(head -c 60 "$RES/last.bin" | tr -d '\r\n\0' | tr -c '[:print:]' '?')"
  case "$head" in
    '#EXTM3U'*) echo "real playlist" ;;
    'HLS.php Can not see video'*) echo "core's denial text served as the playlist" ;;
    Forbidden*) echo "plain 'Forbidden' text" ;;
    *) echo "other (${#head} chars: ${head:0:30})" ;;
  esac
}
size_of() { wc -c < "$RES/last.bin" | tr -d ' '; }

step "A. How a refusal looks on the wire"
set_probe deny "$HLS_ID" ""
R="$(status_of "$HLS_BASE/index.m3u8")"; say "  via the hook, probe=deny: $R  body: $(head -c 60 "$RES/last.bin")"
expect "hook refusal is a real HTTP 403" "HTTP 403" "$R"
set_probe off "" ""; set_paid "$HLS_ID" 0
BUA=(-A "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36")
R="$(status_of "$HLS_BASE/index.m3u8" "" "${BUA[@]}")"; K="$(body_kind)"
say "  probe off, no sale policy, anonymous browser: $R -> $K"
expect "without a sale policy the Entitlement Service refuses with a real 403 (Phase 0: core answered HTTP 200 with a denial text, or served the playlist for up to 60 s)" "HTTP 403" "$R"
expect "the body is not a playlist" "plain 'Forbidden' text" "$K"
set_paid "$HLS_ID" 1
R="$(status_of "$HLS_BASE/index.m3u8" "" "${BUA[@]}")"
expect "flagging the video paid-only in AVideo changes nothing: still 403, immediately, no cache window" "HTTP 403" "$R"
set_paid "$HLS_ID" 0

step "B. Client-controlled trust signals in view/hls.php and view/xsendfile.php (K6: spoofed User-Agent, ?download=1, CDN-Host)"
set_probe off "" ""
OWN="$(status_of "$MP4_URL" "$TUTOR")"
say "  baseline: the owner fetches the MP4 normally: $OWN"
expect "baseline: the hook allows the owner" "HTTP 200 video/mp4" "$OWN"
for case in "download=1" "download=1&x=1" "playHLSasMP4=1" "cacheDownload=1" "forceIndex=1"; do
  R="$(status_of "$MP4_URL?$case" "$TUTOR")"; say "  owner + ?$case -> $R"
  expect "?$case is refused by the web server (K6), even for a client the hook would allow" "HTTP 403" "$R"
done
for ua in AVideoMobileApp AVideoEncoder AVideoStreamer AVideoStorage AVideoRestreamer; do
  R="$(status_of "$MP4_URL" "$TUTOR" -A "$ua")"; say "  owner + User-Agent '$ua' -> $R"
  expect "User-Agent '$ua' from outside the host is refused on media routes (K6)" "HTTP 403" "$R"
done
R="$(status_of "$MP4_URL" "$TUTOR" -H "CDN-Host: cdn.example")"; say "  owner + CDN-Host header -> $R"
expect "a CDN-Host header from outside the host is refused on media routes (K6)" "HTTP 403" "$R"
set_probe deny "$HLS_ID" ""
R="$(status_of "$HLS_BASE/index.m3u8?download=1" "" -A "AVideoMobileApp")"; SZ2="$(size_of)"
say "  anonymous + ?download=1 + spoofed User-Agent on a denied video -> $R ($SZ2 bytes)"
expect "the combination that delivered the whole video to an anonymous client in Phase 0 now answers 403" "HTTP 403" "$R"
[ "$SZ2" -lt 1024 ] && ok "and nothing but a short refusal page was sent ($SZ2 bytes; Apache's own 403 page is about 300 bytes, a video is hundreds of kilobytes)" || bad "$SZ2 bytes were sent"

step "C. ?ignoreXsendfilePreVideoPlay=1 (view/xsendfile.php skips the hook) and ways of hiding the parameter (K3)"
set_probe off "" ""
for q in "ignoreXsendfilePreVideoPlay=1" "ignoreXsendfilePreVideoPlay=1&download=0" "IgnoreXsendfilePreVideoPlay=1" "x=1&ignoreXsendfilePreVideoPlay=1"; do
  R="$(status_of "$MP4_URL?$q" "$TUTOR")"; say "  owner + ?$q -> $R"
  expect "?$q is refused (K3)" "HTTP 403" "$R"
done
# Characters that PHP decodes or ignores in a parameter NAME must never reach the application at all.
for q in "%69gnoreXsendfilePreVideoPlay=1" "ignoreXsendfilePreVideoPlay%3D1" "+ignoreXsendfilePreVideoPlay=1" "ignoreXsendfilePreVideoPlay.x=1" "a=1;ignoreXsendfilePreVideoPlay=1" "ignoreXsendfilePreVideoPlay%00=1"; do
  R="$(status_of "$MP4_URL?$q" "$TUTOR")"; say "  owner + ?$q -> $R"
  expect "?$q is refused (K3: odd characters in the query string of a media route)" "HTTP 403" "$R"
done
R="$(status_of "$MP4_URL?ignoreXsendfilePreVideoPlay[]=1" "$TUTOR" -g)"; say "  owner + ?ignoreXsendfilePreVideoPlay[]=1 -> $R"
expect "an array-style parameter is refused (K3)" "HTTP 403" "$R"
R="$(status_of "$BASE/view/xsendfile.php?file=$MP4_FN&ignoreXsendfilePreVideoPlay=1" "$TUTOR")"; say "  owner + view/xsendfile.php directly -> $R"
expect "the internal script is guarded the same way as the public URL" "HTTP 403" "$R"
R="$(status_of "$MP4_URL?cb=12345" "$TUTOR")"; say "  owner + harmless cache-busting parameter ?cb=12345 -> $R"
expect "a harmless query string still works (the rules do not break normal players)" "HTTP 200 video/mp4" "$R"
set_probe deny "$MP4_ID" ""
R0="$(status_of "$MP4_URL")"; R="$(status_of "$MP4_URL?ignoreXsendfilePreVideoPlay=1")"
say "  anonymous under probe=deny: plain URL $R0 ; with the bypass parameter $R"
expect "plain URL is refused by the hook" "HTTP 403" "$R0"
expect "the bypass parameter does not turn the refusal into a file (Phase 0: HTTP 200, KNOWN)" "HTTP 403" "$R"

step "D. Revocation latency: userCanWatchVideo() decisions are cached per PHP session for 600 s (core), direct media is not"
set_probe off "" ""; set_paid "$MP4_ID" 1
set_probe grant "$MP4_ID" "$MEMBER_ID"
JAR="$JARS/stale.jar"; rm -f "$JAR"
api_jar() { hc -c "$JAR" -b "$JAR" "$BASE/plugin/API/get.json.php?APIName=user_can_watch_video&videos_id=$MP4_ID&users_id=$MEMBER_ID"; }
# Core keeps the verdict only when the session is open at that moment (ObjectYPT::setSessionCache skips the cache otherwise, and
# the first request of a cookie-less client does not reliably have one): an experiment without a warm-up flipped between stale and
# fresh. After one request that opens the session the stale verdict was reproducible (3 of 3). A browsing member always has an open
# session, so the first request below only opens it.
api_jar >/dev/null
V1="$(jfield "$(api_jar)" userCanWatchVideo)"
say "  1. granted, session S asks (second request of S): userCanWatchVideo=$V1"
set_probe deny "$MP4_ID" ""
V2="$(jfield "$(api_jar)" userCanWatchVideo)"
say "  2. REVOKED, same session S asks again:              userCanWatchVideo=$V2"
V3="$(can_watch "$MEMBER_ID" "$MP4_ID")"
say "  3. REVOKED, a brand-new session asks:               userCanWatchVideo=$( [ "$V3" = 1 ] && echo true || echo false )"
[ "$V1" = true ] && ok "grant is visible immediately" || bad "grant not visible ($V1)"
[ "$V3" = 0 ] && ok "a new session sees the revocation immediately" || bad "new session still sees access"
if [ "$V2" = true ]; then
  known "revocation is NOT immediate on the watch-page / API path for a session that already asked: AVideoPlugin::userCanWatchVideo() caches the answer in the session for 600 s (core code, not changeable). Phase 1 enforces revocation on the uncached direct-media hook (below) and the portal's watch action purges the cached verdict."
else
  ok "revocation is immediate even inside an old session"
fi
R="$(status_of "$MP4_URL" "$MEMBER")"; say "  4. REVOKED, member's logged-in session on the direct MP4 URL: $R"
expect "the direct-media hook (own uncached decision) denies at once" "HTTP 403" "$R"
set_paid "$MP4_ID" 0

step "E. Same experiment through the real HLS playlist path (view/hls.php intends to run the hook once per session; observed below)"
set_paid "$HLS_ID" 1
set_probe grant "$HLS_ID" "$MEMBER_ID"
[ "$(login "$MEMBER" "$MH_TEST_MEMBER_USER" "$MH_TEST_MEMBER_PASS")" = true ] || bad "member re-login"
R1="$(status_of "$HLS_BASE/index.m3u8" "$MEMBER")"; K1="$(body_kind)"
say "  1. entitled member, first playlist request:         $R1 -> $K1"
set_probe deny "$HLS_ID" ""
R2="$(status_of "$HLS_BASE/index.m3u8" "$MEMBER")"; K2="$(body_kind)"
say "  2. REVOKED, same login session, playlist again:     $R2 -> $K2"
login "$MEMBER" "$MH_TEST_MEMBER_USER" "$MH_TEST_MEMBER_PASS" >/dev/null
R3="$(status_of "$HLS_BASE/index.m3u8" "$MEMBER")"
say "  3. REVOKED, after a fresh login (new session):      $R3"
expect "entitled member gets the real playlist" "real playlist" "$K1"
expect "a new session is refused after revocation" "HTTP 403" "$R3"
if [[ "$R2" == "HTTP 200"* && "$K2" == "real playlist" ]]; then
  known "an already-authorised session keeps receiving the HLS playlist after revocation (view/hls.php runs the hook once per session). Not exploitable for media in Phase 1: HLS segments are refused by the web server, so a playlist alone plays nothing; direct MP4 is checked on every request."
else
  ok "revocation also stops a live session on the playlist path ($R2 / $K2)"
fi
set_paid "$HLS_ID" 0

step "F. Summary of what is controlled now (observed)"
say "  watch page + API + embeds : userCanWatchVideo (Entitlement Service; AVideo caches the answer 60 s anonymous / 600 s per session -> KNOWN above)"
say "  direct MP4/WebM/MP3 + HLS playlists : xsendfilePreVideoPlay (uncached; refund/revocation effective on the next request)"
say "  closed at the web server  : K3 ?ignoreXsendfilePreVideoPlay (and encodings of it), K4 HLS segments / audio playlists / sub-directory files, K6 ?download=1, spoofed AVideo User-Agent / CDN-Host from outside the host"
say "  deliberately public       : thumbnails and posters (catalogue previews)"
say "  follow-up                 : an own HLS endpoint with key delivery (HLS is not delivered in Phase 1)"

summary
