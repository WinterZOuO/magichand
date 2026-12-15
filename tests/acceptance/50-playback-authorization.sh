#!/usr/bin/env bash
# Playback authorization: which AVideo playback paths does MagicBusiness control, and does it fail closed?
#
# Phase 0 used this script as an EXPERIMENT (what can a plugin control?). In Phase 1 the Entitlement Service decides
# behind both hooks, so it is now a WIRING REGRESSION TEST of the answers:
#   Q1  userCanWatchVideo() (+1 / -1) decides the watch page and the API. With the dev probe OFF the Entitlement Service
#       answers; a video that is not on sale is visible to its owner and to administrators only.
#   Q2  xsendfilePreVideoPlay() protects DIRECT media URLs (/videos/<dir>/<file>.mp4 and HLS playlists), uncached.
#   Q3  What the web-server rules (deployment/streamer/apache/app-common.conf.tmpl, K4) add: HLS segments and audio
#       playlists are static files that no hook sees; they are refused at the web server (HLS is not delivered in Phase 1).
#
# The dev "playback probe" (Services/PlaybackProbe.php; effective only with MH_ENV=development, MH_DEV_PLAYBACK_PROBE=1 and a mode other than
# off) overrides the decision for the videos it lists, which is what makes the hook wiring observable here.
# The full business flow (purchase -> access -> refund -> no access) is tests/acceptance/80-phase1-workflow.sh.
#
# Needs the stack up, MagicBusiness active and the fixtures of 40-upload-encode-play.sh. Restores every setting on exit.
# Findings: docs/architecture/AVIDEO-INTEGRATION.md ("Playback authorization").
source "$(dirname "${BASH_SOURCE[0]}")/probe-lib.sh"
probe_setup
ADMIN_ID="$(login_info "$ADMIN" id)"

row() { printf '  %-44s %s\n' "$1" "$(status_of "$HLS_BASE/$1" "${2:-}")" | tee -a "$LOG"; }

step "Q1 baseline, probe OFF: the Entitlement Service decides and fails closed"
set_probe off "" ""; set_paid "$MP4_ID" 0
say "  API user_can_watch_video  anonymous=$(can_watch 0 "$MP4_ID") member=$(can_watch "$MEMBER_ID" "$MP4_ID") tutor(owner)=$(can_watch "$TUTOR_ID" "$MP4_ID") admin=$(can_watch "$ADMIN_ID" "$MP4_ID")"
[ "$(can_watch 0 "$MP4_ID")" = 0 ] && ok "a video that is not on sale is denied to anonymous visitors (even though AVideo itself would show it)" || bad "anonymous must be denied"
[ "$(can_watch "$MEMBER_ID" "$MP4_ID")" = 0 ] && ok "...and to an ordinary member" || bad "member must be denied"
[ "$(can_watch "$TUTOR_ID" "$MP4_ID")" = 1 ] && ok "...but not to its owner (the uploader)" || bad "owner must be allowed"
[ "$(can_watch "$ADMIN_ID" "$MP4_ID")" = 1 ] && ok "...nor to an administrator" || bad "administrator must be allowed"
say "  direct MP4 URL: anonymous $(status_of "$MP4_URL") | member $(status_of "$MP4_URL" "$MEMBER") | owner $(status_of "$MP4_URL" "$TUTOR") | admin $(status_of "$MP4_URL" "$ADMIN")"
expect "direct MP4, anonymous: refused by the file hook" "HTTP 403" "$(status_of "$MP4_URL")"
expect "direct MP4, member without access: refused" "HTTP 403" "$(status_of "$MP4_URL" "$MEMBER")"
expect "direct MP4, ranged request (what players send) is guarded too" "HTTP 403" "$(status_of "$MP4_URL" "" -r 0-99)"
expect "direct MP4, owner: served" "HTTP 200 video/mp4" "$(status_of "$MP4_URL" "$TUTOR")"
expect "direct MP4, administrator: served" "HTTP 200 video/mp4" "$(status_of "$MP4_URL" "$ADMIN")"

step "Q1 AVideo's own paid-only flag (only_for_paid=1) is irrelevant to the decision"
set_paid "$MP4_ID" 1
PAID="$(db "SELECT only_for_paid FROM videos WHERE id=$MP4_ID")"; [ "$PAID" = 1 ] && ok "only_for_paid=1 set by the owner through videoAddNew.json.php" || bad "could not set only_for_paid"
say "  API: anonymous=$(can_watch 0 "$MP4_ID") member=$(can_watch "$MEMBER_ID" "$MP4_ID") owner=$(can_watch "$TUTOR_ID" "$MP4_ID")"
[ "$(can_watch "$MEMBER_ID" "$MP4_ID")" = 0 ] && [ "$(can_watch "$TUTOR_ID" "$MP4_ID")" = 1 ] && ok "same answers: access comes from the sale policy and entitlements, not from AVideo's flag" || bad "decision changed with the core flag"
expect "direct MP4 of a flagged video, anonymous: refused (Phase 0 observed HTTP 200 here: core serves media without a per-request ACL)" "HTTP 403" "$(status_of "$MP4_URL")"
set_paid "$MP4_ID" 0

step "Q1 GRANT via userCanWatchVideo hook (probe=grant for the member only)"
set_probe grant "$MP4_ID" "$MEMBER_ID"
G_M="$(can_watch "$MEMBER_ID" "$MP4_ID")"; G_A="$(can_watch 0 "$MP4_ID")"; G_T="$(can_watch "$TUTOR_ID" "$MP4_ID")"
say "  member=$G_M anonymous=$G_A tutor(owner)=$G_T"
[ "$G_M" = 1 ] && ok "hook +1 grants the listed video to the listed member" || bad "grant did not work"
[ "$G_A" = 0 ] && [ "$G_T" = 0 ] && ok "everybody else stays denied (the probe overrides the owner rule for the videos it lists)" || bad "others must be denied"

step "Q2/Q3 direct MP4 URL under probe=grant (xsendfilePreVideoPlay hook)"
A="$(status_of "$MP4_URL")"; M="$(status_of "$MP4_URL" "$MEMBER")"; T="$(status_of "$MP4_URL" "$TUTOR")"
say "  anonymous: $A | member (granted): $M | tutor (not granted): $T"
expect "anonymous is refused on the direct MP4 URL by the hook" "HTTP 403" "$A"
expect "the granted member gets the file" "HTTP 200 video/mp4" "$M"
expect "a signed-in user that is not granted is refused" "HTTP 403" "$T"
say "  admin: $(status_of "$MP4_URL" "$ADMIN")"
expect "ranged request (what players send) is guarded too" "HTTP 403" "$(status_of "$MP4_URL" "" -r 0-99)"

step "Q1 DENY via hook (probe=deny on the listed video)"
set_probe deny "$MP4_ID" ""
say "  API: anonymous=$(can_watch 0 "$MP4_ID") member=$(can_watch "$MEMBER_ID" "$MP4_ID")"
[ "$(can_watch "$MEMBER_ID" "$MP4_ID")" = 0 ] && ok "hook -1 denies the listed video" || bad "deny should win here"
say "  direct MP4 anonymous: $(status_of "$MP4_URL")"
expect "direct MP4 of a denied video is refused by the hook" "HTTP 403" "$(status_of "$MP4_URL")"

step "Q3 HLS surface under probe=deny for the HLS video (id $HLS_ID)"
set_probe deny "$HLS_ID" ""
row index.m3u8; row res360/index.m3u8; row audio_tracks/Default/audio.m3u8; row res360/index0.ts; row "$KEYFILE"
M1="$(status_of "$HLS_BASE/index.m3u8")"; S1="$(status_of "$HLS_BASE/res360/index0.ts")"; P1="$(status_of "$HLS_BASE/res360/index.m3u8")"; AU="$(status_of "$HLS_BASE/audio_tracks/Default/audio.m3u8")"
expect "master playlist (view/hls.php) is protected by the hook" "HTTP 403" "$M1"
expect "variant playlist (view/hls.php) is protected by the hook" "HTTP 403" "$P1"
expect "TS segments are refused by the web server (K4: static files that no hook sees; Phase 0 observed HTTP 200)" "HTTP 403" "$S1"
expect "the audio playlist at depth 3 is refused by the web server too (K4; Phase 0 observed HTTP 200)" "HTTP 403" "$AU"
set_probe off "" ""
expect "with the probe off an anonymous visitor is still refused the playlist (no sale policy)" "HTTP 403" "$(status_of "$HLS_BASE/index.m3u8")"
expect "segments stay refused for everybody, owner included (HLS is not delivered in Phase 1)" "HTTP 403" "$(status_of "$HLS_BASE/res360/index0.ts" "$TUTOR")"

step "Result summary (see docs/architecture/AVIDEO-INTEGRATION.md 'Playback authorization')"
summary
