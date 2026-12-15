#!/usr/bin/env bash
# Phase 1 acceptance - the MagicHand business workflow, end to end over HTTPS against the live stack:
#
#   1  administrator creates / approves a tutor          8  member watches the video (direct MP4 + watch page)
#   2  tutor logs in                                     9  tutor receives the correct earnings
#   3  tutor uploads a video (AVideo Encoder)           10  administrator inspects the financial records
#   4  sales policy configured and published            11  tutor requests a withdrawal
#   5  member registers                                 12  administrator approves it and records the payout
#   6  member purchases the video                       13  ledger reconciliation is clean
#   7  payment verified (signed provider event)
#
# plus the negative paths that matter: unentitled members and anonymous visitors get 403 on the direct MP4, forged / tampered /
# replayed webhooks change nothing, wrong roles, a missing CSRF token and a foreign Origin are refused, a refund ends access at
# once, a membership includes a video, a referral link works through registration, a suspended tutor is read-only.
#
# Everything goes through the real endpoints: AVideo's login, the portals (JSON mode, format=json), the webhook endpoint and
# the direct media URL. The payment "provider" is the development simulator (MH_ENV=development and MH_DEV_PAYMENT_SIMULATOR=1): its events are signed
# INSIDE the Streamer container, so the HMAC secret never leaves it. No payment account is used or needed.
# Accounts are registered through AVideo's official signUp API (the public form has a CAPTCHA that this suite never touches).
# Own rows are prefixed "mhp1" and stay in the database (the ledger is append-only); other data is not edited.
# The hold period stays at its default (7 days) for the first sale and is set to 0 for the second one, so that the script sees
# both a pending and a matured earning; the original value is restored when the script ends.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

ADMIN="$JARS/admin.jar"; TUTOR="$JARS/p1_tutor.jar"; MEMBER="$JARS/p1_member.jar"; OTHER="$JARS/p1_other.jar"
APPLICANT="$JARS/p1_applicant.jar"; REFERRED="$JARS/p1_referred.jar"; ANON="$JARS/p1_anon.jar"; TUTOR_ENC="$JARS/p1_tutor_enc.jar"
RUN="$(date -u +%d%H%M%S)"
P="mhp1$RUN"
MAILDOMAIN="${MH_TEST_MEMBER_EMAIL#*@}"
PORTAL="$BASE/plugin/MagicBusiness/view"
HOOK="$BASE/plugin/MagicBusiness/Controllers"
ENC_WAIT="${ENC_WAIT:-420}"
BROWSER_UA="Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36"
CODE=""; JSON=""
declare -A CSRF=()

# ---------------------------------------------------------------------------------- helpers ----
# jget <json> <dotted.path>  -> value ("true"/"false" for booleans; empty when missing)
jget() { printf '%s' "$1" | docker compose exec -T streamer php -r '$j = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { if (!is_array($j) || !array_key_exists($k, $j)) { exit; } $j = $j[$k]; } echo is_bool($j) ? ($j ? "true" : "false") : (is_scalar($j) ? $j : json_encode($j));' "$2" | tr -d '\r'; }
# jrows <json> <block id> <column>  -> that column of every row of the table block, one per line (links/money/buttons as text)
jrows() { printf '%s' "$1" | docker compose exec -T streamer php -r '$j = json_decode(stream_get_contents(STDIN), true); foreach (($j["data"]["blocks"] ?? []) as $b) { if (($b["id"] ?? null) === $argv[1]) { foreach ($b["rows"] as $r) { $c = $r[$argv[2]] ?? ""; echo is_array($c) ? ($c["display"] ?? $c["text"] ?? $c["button"] ?? json_encode($c)) : $c, "\n"; } } }' "$2" "$3" | tr -d '\r'; }
fact() { jget "$JSON" "data.facts.$1"; }
# redact <text>: no CSRF token in the log
redact() { printf '%s' "$1" | sed -E 's/"csrf":"[^"]*"/"csrf":"<token>"/g'; }

# signin <jar> <user> <pass> -> isLogged (and forgets the cached CSRF token of that jar)
signin() { unset "CSRF[$1]"; login "$@"; }
# pget <jar> <portal> <page> [key=value ...]  -> sets CODE and JSON (JSON mode of the portal)
pget() {
  local jar="$1" portal="$2" page="$3"; shift 3
  local url="$PORTAL/$portal/index.php?section=$page&format=json" kv
  for kv in "$@"; do url+="&$kv"; done
  CODE="$(hc -b "$jar" -c "$jar" -H 'Accept: application/json' -o "$RES/p.json" -w '%{http_code}' "$url")" || CODE=000
  JSON="$(tr -d '\r' < "$RES/p.json")"
}
csrf_ensure() { if [ -z "${CSRF[$1]:-}" ]; then pget "$1" member dashboard; CSRF[$1]="$(jget "$JSON" data.csrf)"; fi; }
# ppost <jar> <portal> <action> [key=value ...]  -> sets CODE and JSON. The token and values travel in a curl config on stdin.
ppost() {
  local jar="$1" portal="$2" action="$3"; shift 3
  csrf_ensure "$jar"
  CODE="$(cfgform "action=$action" "csrf=${CSRF[$jar]}" "format=json" "$@" | hc -K - -b "$jar" -c "$jar" -H 'Accept: application/json' -o "$RES/p.json" -w '%{http_code}' -X POST "$PORTAL/$portal/index.php")" || CODE=000
  JSON="$(tr -d '\r' < "$RES/p.json")"
}
# want <description> <http code> [error code]  : checks the last CODE / JSON
want() {
  local desc="$1" code="$2" ec="${3:-}"
  if [ "$CODE" = "$code" ] && { [ -z "$ec" ] || [ "$(jget "$JSON" code)" = "$ec" ]; }; then ok "$desc (HTTP $CODE${ec:+, $ec})"; else bad "$desc: expected HTTP $code${ec:+ $ec}, got HTTP $CODE: $(redact "${JSON:0:240}")"; fi
}
same() { if [ "$2" = "$3" ]; then ok "$1 ($3)"; else bad "$1: expected '$2', got '$3'"; fi; }
atleast() { if [[ "$3" =~ ^-?[0-9]+$ ]] && [ "$3" -ge "$2" ]; then ok "$1 ($3)"; else bad "$1: expected at least $2, got '$3'"; fi; }

# register <login> <canUpload> [referral code]: AVideo's official signUp API (APISecret from the plugin configuration, never printed)
register() {
  local user="$1" can="$2" ref="${3:-}" secret out attempt
  secret="$(db "SELECT JSON_VALUE(object_data,'\$.APISecret') FROM plugins WHERE name='API'")"
  REG_PASS="$(od -An -N18 -tx1 /dev/urandom | tr -d ' \n')"
  # AVideo's own limit: 10 sign-ups per 10 minutes per address for a browser-like client (2 for clients it takes for a crawler,
  # which is what curl's default User-Agent is). Wait it out rather than fail.
  for attempt in 1 2 3 4 5 6 7 8 9 10 11 12 13 14; do
    out="$( { printf 'header = "Authorization: Bearer %s"\n' "$secret"; cfgform "user=$user" "pass=$REG_PASS" "email=$user@$MAILDOMAIN" "name=$user" "emailVerified=1" "canUpload=$can"
              if [ -n "$ref" ]; then printf 'cookie = "mh_ref=%s"\n' "$ref"; fi; } | hc -A "$BROWSER_UA" -K - -X POST "$BASE/plugin/API/set.json.php?APIName=signUp")" || out=""
    if [[ "$out" == *"Rate limit exceeded"* ]]; then say "  (AVideo's sign-up limit is reached; waiting 45 s, attempt $attempt)"; sleep 45; continue; fi
    break
  done
  [[ "$out" == *'"error":false'* ]] || { say "  signUp($user) -> $(printf '%s' "$out" | head -c 200)"; return 1; }
}
uid_of() { db "SELECT id FROM users WHERE user='$1'"; }

# sign_delivery <type> <order_no> <amount_minor> <currency> <txn_id> <event_id>   -> sets WH_BODY and WH_SIG
# The simulator's own signer, run inside the Streamer container (it reads MH_PAYSIM_SECRET and the marker MH_ENV from its environment;
# without MH_ENV=development the simulator refuses to sign: review fix A1).
sign_delivery() {
  local out
  out="$(docker compose exec -T streamer php -r 'require "/var/www/html/AVideo/plugin/MagicBusiness/Services/bootstrap.php"; $p = new MagicBusiness\Services\Payments\SimulatorProvider(true, (string) getenv("MH_PAYSIM_SECRET"), getenv("MH_ENV") ?: null); echo json_encode($p->signedDelivery($argv[1], $argv[2], (int) $argv[3], $argv[4], $argv[5], $argv[6], time()));' "$@" | tr -d '\r')"
  WH_BODY="$(jget "$out" body)"; WH_SIG="$(jget "$out" headers.x-mh-signature)"
}
# deliver <signature header value or "none"> -> POSTs WH_BODY to the webhook endpoint; sets CODE and JSON
deliver() {
  printf '%s' "$WH_BODY" > "$RES/wh-body.json"
  if [ "$1" = none ]; then
    CODE="$(c -o "$RES/p.json" -w '%{http_code}' -H 'Content-Type: application/json' --data-binary "@$RES/wh-body.json" -X POST "$HOOK/webhook.json.php?provider=simulator")" || CODE=000
  else
    CODE="$(printf 'header = "x-mh-signature: %s"\n' "$1" | c -K - -o "$RES/p.json" -w '%{http_code}' -H 'Content-Type: application/json' --data-binary "@$RES/wh-body.json" -X POST "$HOOK/webhook.json.php?provider=simulator")" || CODE=000
  fi
  JSON="$(tr -d '\r' < "$RES/p.json")"
}
# media <jar|none> <url> -> status code of a ranged request for the first bytes
media() { if [ "$1" = none ]; then code_of -r 0-99 "$2"; else code_of -b "$1" -r 0-99 "$2"; fi; }
# pay_on_simulator <jar> <order_no> : the buyer presses "Pay" on the development payment page
pay_on_simulator() { ppost "$1" member simulate "order_no=$2" outcome=success; }

ORIG_HOLD=""
restore() {
  [ -n "$ORIG_HOLD" ] || return 0
  pget "$ADMIN" admin settings || true
  if [ "$(fact hold_days)" != "$ORIG_HOLD" ]; then ppost "$ADMIN" admin save_settings "s_ledger_hold_days=$ORIG_HOLD" || true; say "  restored ledger.hold_days to $ORIG_HOLD (HTTP $CODE)"; fi
}
trap restore EXIT

# -------------------------------------------------------------------------------- 0. set-up ----
step "0. Stack, plugin, schema and development flags"
expect "the MagicBusiness plugin is active" "active" "$(db "SELECT status FROM plugins WHERE name='MagicBusiness'")"
MIG="$(sx php plugin/MagicBusiness/install/migrate.php up 2>&1 | tail -1)"; say "  migrations: $MIG"
expect "all Phase 1 migrations are applied" "ok" "$MIG"
expect "migration 0006 is recorded" "0006" "$(sx php plugin/MagicBusiness/install/migrate.php status 2>&1 | grep -E 'applied +0006' || true)"
expect "environment marker is development in the Streamer (the simulator is refused otherwise)" "development" "$(sx printenv MH_ENV || true)"
expect "payment simulator flag is on in the Streamer (development only)" "1" "$(sx printenv MH_DEV_PAYMENT_SIMULATOR || true)"
expect "the simulator secret is configured (value not shown)" "set" "$([ -n "$(sx printenv MH_PAYSIM_SECRET || true)" ] && echo set || echo missing)"
[ "$(login "$ADMIN" admin "$SYSTEM_ADMIN_PASSWORD")" = true ] && ok "administrator signed in" || { bad "administrator login failed"; summary; exit 1; }
pget "$ADMIN" admin dashboard; want "admin portal dashboard opens for the administrator" 200
D0_REV="$(fact platform_revenue_minor)"; D0_PAID="$(fact orders_paid)"; D0_LIAB="$(fact tutor_liability_minor)"; D0_WD="$(fact withdrawn_minor)"; D0_REF="$(fact orders_refunded)"
pget "$ADMIN" admin settings; ORIG_HOLD="$(fact hold_days)"; same "default currency is HKD (explicit)" HKD "$(fact currency)"
say "  hold period is $ORIG_HOLD day(s) at the start"
pget "$ADMIN" admin reconciliation; same "ledger reconciliation is clean before the run" true "$(fact ok)"

# ------------------------------------------------------------------ 1. admin creates a tutor ----
step "1. Administrator creates a tutor, and approves an applicant"
TUTOR_U="${P}t"; MEMBER_U="${P}m"; APPL_U="${P}a"
register "$TUTOR_U" 0 && ok "tutor candidate registered (no upload permission yet)" || bad "registration failed"; TUTOR_PASS="$REG_PASS"; TUTOR_ID="$(uid_of "$TUTOR_U")"
[ "$(signin "$TUTOR" "$TUTOR_U" "$TUTOR_PASS")" = true ] && ok "candidate signs in" || bad "candidate login failed"
expect "before approval the candidate may NOT upload" "false" "$(login_info "$TUTOR" canUpload)"
pget "$TUTOR" tutor dashboard; want "tutor portal refuses a member who is not a tutor" 403 forbidden
ppost "$ADMIN" admin create_tutor "users_id=$TUTOR_ID" "display_name=MHP1 Tutor $RUN" "bio=Acceptance test tutor" "payout_instructions=FPS 87654321 (acceptance test, not a real account)"
want "admin creates the tutor" 200; same "tutor status" APPROVED "$(jget "$JSON" data.status)"
expect "tutor role row is ACTIVE" "ACTIVE" "$(db "SELECT status FROM mh_user_roles WHERE users_id=$TUTOR_ID AND role='TUTOR'")"
expect "the creation is in the audit log" "TUTOR_CREATED" "$(db "SELECT action FROM mh_audit_logs WHERE entity_type='tutor' AND entity_id='$TUTOR_ID' AND action='TUTOR_CREATED' ORDER BY id DESC LIMIT 1")"
# application path: a member applies, the administrator reviews
register "$APPL_U" 0 && ok "applicant registered" || bad "applicant registration failed"; APPL_PASS="$REG_PASS"; APPL_ID="$(uid_of "$APPL_U")"
signin "$APPLICANT" "$APPL_U" "$APPL_PASS" >/dev/null
ppost "$APPLICANT" member apply_tutor "display_name=MHP1 Applicant $RUN" "bio=Applies through the portal"; want "member applies to become a tutor" 200
pget "$ADMIN" admin applications; expect "the application is in the administrator's queue" "MHP1 Applicant $RUN" "$(jrows "$JSON" applications name)"
pget "$APPLICANT" tutor dashboard; want "an applicant is not a tutor yet" 403 forbidden
ppost "$ADMIN" admin approve_tutor "users_id=$APPL_ID" "note=Welcome"; want "administrator approves the applicant" 200; same "applicant status" APPROVED "$(jget "$JSON" data.status)"
pget "$APPLICANT" tutor dashboard; want "the approved applicant opens the tutor portal" 200

# ------------------------------------------------------------------------ 2. tutor logs in ----
step "2. Tutor logs in (a fresh session picks up the approval)"
[ "$(signin "$TUTOR" "$TUTOR_U" "$TUTOR_PASS")" = true ] && ok "tutor signed in" || bad "tutor login failed"
expect "an approved tutor may upload (userCanUpload hook)" "true" "$(login_info "$TUTOR" canUpload)"
pget "$TUTOR" tutor dashboard; want "tutor portal dashboard opens" 200; same "tutor status" ACTIVE "$(fact status)"
pget "$TUTOR" admin dashboard; want "the tutor is refused by the admin portal" 403 forbidden

# ---------------------------------------------------------------------- 3. tutor uploads ----
step "3. Tutor uploads a video through the AVideo Encoder (MP4 format)"
CLIP="$RES/mh-clip-p1.mp4"
sx ffmpeg -y -loglevel error -f lavfi -i "testsrc2=size=640x360:rate=15:duration=4" -f lavfi -i "sine=frequency=440:sample_rate=44100:duration=4" -c:v libx264 -preset ultrafast -pix_fmt yuv420p -c:a aac -b:a 64k -shortest -movflags +faststart /tmp/mh-clip-p1.mp4
docker compose exec -T streamer cat /tmp/mh-clip-p1.mp4 > "$CLIP"
rm -f "$TUTOR_ENC"
EL="$(cfgform "user=$TUTOR_U" "pass=$TUTOR_PASS" "siteURL=$BASE/" "encodedPass=false" | hc -K - -c "$TUTOR_ENC" -b "$TUTOR_ENC" -X POST "$BASE/Encoder/objects/login.json.php" 2>/dev/null || true)"
expect "the Encoder accepts the tutor's session (the Streamer says canUpload)" "true" "$(jfield "$EL" canUpload)"
TITLE="MHP1 Lesson $RUN"
UP="$(hc -b "$TUTOR_ENC" -F "upl=@$CLIP;filename=$TITLE.mp4;type=video/mp4" -F inputLow=true "$BASE/Encoder/view/upload.php")"
VID="$(jfield "$UP" videos_id)"; say "  upload response: $(printf '%s' "$UP" | sed -E 's/"video_id_hash":"[^"]*"/"video_id_hash":"<hash>"/' | head -c 160)"
[[ "$VID" =~ ^[1-9][0-9]*$ ]] && ok "upload created videos.id=$VID" || { bad "upload returned no videos_id"; summary; exit 1; }
encoded() { [ "$(db "SELECT status FROM videos WHERE id=$VID")" = a ]; }
if wait_until "videos.id=$VID is encoded and active" "$ENC_WAIT" encoded; then ok "the Encoder processed the upload"; else bad "video not encoded in time"; summary; exit 1; fi
FN="$(db "SELECT filename FROM videos WHERE id=$VID")"
mp4_name() { sx sh -c "ls /var/www/html/AVideo/videos/$FN | grep -m1 '\\.mp4\$'" || true; }
mp4_present() { [ -n "$(mp4_name)" ]; }
# AVideo sets the status to "a" (active) BEFORE it moves the rendition into place, and in between it clears its caches, which asks the Live
# stats service (4 s timeout while nothing answers on this development stack; on a host whose DNS answers unknown names slowly the call
# takes the whole timeout and the gap was measured at about 4 s). Reading the file list at the first moment the status is "a" is a race: wait
# for the file itself, at most 60 s. The check "a progressive MP4 file exists" below still fails when the file never arrives.
wait_until "the progressive MP4 rendition is on disk" 60 mp4_present || true
MP4="$(mp4_name)"
MP4_URL="$BASE/videos/$FN/$MP4"; say "  rendition: $MP4"
expect "the video is owned by the tutor" "$TUTOR_ID" "$(db "SELECT users_id FROM videos WHERE id=$VID")"
expect "a progressive MP4 file exists" ".mp4" "$MP4"
pget "$TUTOR" tutor video "videos_id=$VID"; want "tutor sees the video in the tutor portal" 200; same "no sale policy yet" NONE "$(fact publication_status)"; same "MP4 is available for sale" true "$(fact has_mp4)"

# --------------------------------------------------------------- 4. sales policy and publication ----
step "4. Sales policy configured and published (HKD 100.00, permanent)"
ppost "$TUTOR" tutor save_policy "videos_id=$VID" price=100 purchase_type=PERMANENT; want "tutor saves the sale policy" 200
pget "$TUTOR" tutor video "videos_id=$VID"; same "price stored in minor units" 10000 "$(fact price_minor)"; same "currency" HKD "$(fact currency)"; same "still a draft" DRAFT "$(fact publication_status)"
ppost "$TUTOR" tutor publish "videos_id=$VID"; want "tutor publishes" 200; same "publication status" PUBLISHED "$(jget "$JSON" data.publication_status)"
expect "the publication is audited" "PRODUCT_PUBLISHED" "$(db "SELECT action FROM mh_audit_logs WHERE entity_type='video' AND entity_id='$VID' ORDER BY id DESC LIMIT 1")"
ppost "$TUTOR" tutor save_policy "videos_id=1" price=1 purchase_type=PERMANENT; want "a tutor cannot change a video that is not theirs" 404 not_found

# -------------------------------------------------------------------------- 5. member registers ----
step "5. Member registers (official signUp API) and signs in"
register "$MEMBER_U" 0 && ok "member registered" || bad "member registration failed"; MEMBER_PASS="$REG_PASS"; MEMBER_ID="$(uid_of "$MEMBER_U")"
expect "the sign-up hook gave the new user a member role row" "MEMBER" "$(db "SELECT role FROM mh_user_roles WHERE users_id=$MEMBER_ID AND role='MEMBER'")"
[ "$(signin "$MEMBER" "$MEMBER_U" "$MEMBER_PASS")" = true ] && ok "member signed in" || bad "member login failed"
pget "$MEMBER" member dashboard; want "member portal opens" 200; same "no membership tier" 0 "$(fact membership_tier)"
pget "$MEMBER" tutor dashboard; want "the member is refused by the tutor portal" 403 forbidden
pget "$MEMBER" admin dashboard; want "the member is refused by the admin portal" 403 forbidden
# (AVideo limits sign-ups to 10 per 10 minutes per address, so the second buyer is the long-lived Phase 0 test member.)
[ "$(signin "$OTHER" "$MH_TEST_MEMBER_USER" "$MH_TEST_MEMBER_PASS")" = true ] && ok "second member (the Phase 0 test member) signed in" || bad "second member login failed"
pget "$MEMBER" member catalog; expect "the published video is in the catalogue" "$TITLE" "$(jrows "$JSON" videos video)"

step "5b. Before payment nobody but the owner and administrators can fetch the file"
same "anonymous visitor: direct MP4" 403 "$(media none "$MP4_URL")"
same "member without a purchase: direct MP4" 403 "$(media "$MEMBER" "$MP4_URL")"
same "other member: direct MP4" 403 "$(media "$OTHER" "$MP4_URL")"
same "owner (the tutor): direct MP4" 206 "$(media "$TUTOR" "$MP4_URL")"
same "administrator: direct MP4" 206 "$(media "$ADMIN" "$MP4_URL")"
ppost "$MEMBER" member watch "videos_id=$VID"; want "the watch action refuses an unentitled member" 403 forbidden

# --------------------------------------------------------------------------- 6. member purchases ----
step "6. Member purchases the video (order created, checkout started)"
ppost "$MEMBER" member buy_video "videos_id=$VID" provider=simulator; want "member creates the order and starts the checkout" 200
ORDER="$(jget "$JSON" data.order_no)"; say "  order $ORDER -> $(jget "$JSON" data.redirect_url | sed "s#$BASE##")"
expect "the checkout redirect is the simulator page" "section=simulator" "$(jget "$JSON" data.redirect_url)"
same "order is waiting for payment, HKD 100.00" "PENDING|10000|HKD" "$(db "SELECT CONCAT(status,'|',total_minor,'|',currency) FROM mh_orders WHERE order_no='$ORDER'")"
pget "$MEMBER" member checkout_return "order_no=$ORDER"; same "coming back from the payment page does NOT settle the order" PENDING "$(fact status)"
same "a pending order grants no access" 403 "$(media "$MEMBER" "$MP4_URL")"
same "no entitlement exists yet" 0 "$(db "SELECT COUNT(*) FROM mh_entitlements WHERE users_id=$MEMBER_ID AND videos_id=$VID")"
pget "$OTHER" member order "order_no=$ORDER"; want "another member cannot see this order" 404 not_found

# ----------------------------------------------------------------------- 7. payment verified ----
step "7. Payment is verified: only a correctly signed provider event settles an order"
TXN="sim_txn_${RUN}a"; EVT="evt_p1_${RUN}a"
sign_delivery payment.succeeded "$ORDER" 10000 HKD "$TXN" "$EVT"
CODE="$(c -o "$NULLDEV" -w '%{http_code}' "$HOOK/webhook.json.php?provider=simulator")" || CODE=000; same "webhook: a GET is not allowed" 405 "$CODE"
deliver none; want "webhook: unsigned delivery is rejected" 400 bad_request
deliver "t=$(date -u +%s),v1=$(printf '0%.0s' $(seq 1 64))"; want "webhook: forged signature is rejected" 400 bad_request
sign_delivery payment.succeeded "$ORDER" 1 HKD "sim_txn_${RUN}x" "evt_p1_${RUN}x"; deliver "$WH_SIG"
want "webhook: validly signed event with the wrong amount is recorded, not honoured" 200; same "outcome" failed "$(jget "$JSON" data.status)"
same "order is still waiting after all of that" PENDING "$(db "SELECT status FROM mh_orders WHERE order_no='$ORDER'")"
same "no entitlement and no commission after the refused events" "0|0" "$(db "SELECT CONCAT((SELECT COUNT(*) FROM mh_entitlements WHERE users_id=$MEMBER_ID AND videos_id=$VID),'|',(SELECT COUNT(*) FROM mh_commissions c JOIN mh_orders o ON o.id=c.order_id WHERE o.order_no='$ORDER'))")"
sign_delivery payment.succeeded "$ORDER" 10000 HKD "$TXN" "$EVT"; deliver "$WH_SIG"
want "webhook: the genuine event is accepted" 200; same "event outcome" processed "$(jget "$JSON" data.status)"
FIRST_BODY="$WH_BODY"; FIRST_SIG="$WH_SIG"
same "order is PAID" PAID "$(db "SELECT status FROM mh_orders WHERE order_no='$ORDER'")"
WH_BODY="$FIRST_BODY"; deliver "$FIRST_SIG"; want "webhook: replaying the same event is harmless" 200; same "second delivery" duplicate "$(jget "$JSON" data.status)"
same "exactly one successful payment, one entitlement, one commission" "1|1|1" "$(db "SELECT CONCAT((SELECT COUNT(*) FROM mh_payments p JOIN mh_orders o ON o.id=p.order_id WHERE o.order_no='$ORDER' AND p.status='SUCCEEDED'),'|',(SELECT COUNT(*) FROM mh_entitlements WHERE users_id=$MEMBER_ID AND videos_id=$VID AND status='ACTIVE'),'|',(SELECT COUNT(*) FROM mh_commissions c JOIN mh_orders o ON o.id=c.order_id WHERE o.order_no='$ORDER'))")"
same "commission snapshot: platform 3000 + tutor 7000 = 10000 (30 percent default)" "3000|7000|10000|PENDING" "$(db "SELECT CONCAT(c.platform_minor,'|',c.tutor_minor,'|',c.gross_minor,'|',c.status) FROM mh_commissions c JOIN mh_orders o ON o.id=c.order_id WHERE o.order_no='$ORDER'")"
same "the member sees the order as paid" PAID "$(pget "$MEMBER" member order "order_no=$ORDER"; fact status)"

# ------------------------------------------------------------------------------ 8. member watches ----
step "8. Member watches: direct MP4 (range, content type, full download, decode) and the watch page"
same "entitled member: ranged request" "HTTP 206 video/mp4" "$(http -b "$MEMBER" -r 0-99 "$MP4_URL")"
SZ="$(c -b "$MEMBER" -o "$RES/p1-dl.mp4" -w '%{size_download}' "$MP4_URL")"; FS="$(sx sh -c "stat -c %s /var/www/html/AVideo/videos/$FN/$MP4")"
same "full download equals the file on disk (bytes)" "$FS" "$SZ"
PROBE_OUT="$(docker compose exec -T streamer ffprobe -v error -show_entries stream=codec_name -of csv=p=0 -i pipe:0 < "$RES/p1-dl.mp4" 2>&1 | tr -d '\r' | tr '\n' ' ' || true)"
expect "the file the member received decodes as H.264 video" "h264" "$PROBE_OUT"
same "anonymous visitor still gets 403" 403 "$(media none "$MP4_URL")"
same "other member (no purchase) still gets 403" 403 "$(media "$OTHER" "$MP4_URL")"
ppost "$MEMBER" member watch "videos_id=$VID"; want "watch action allowed" 200; expect "it sends the member to the AVideo player" "/view/modeYoutube.php?v=$VID" "$(jget "$JSON" data.redirect_url)"
same "the AVideo player page loads for the member" 200 "$(code_of -L -b "$MEMBER" "$BASE/view/modeYoutube.php?v=$VID")"
pget "$MEMBER" member purchases; expect "the video is in 'My videos'" "$TITLE" "$(jrows "$JSON" purchases video)"

# ------------------------------------------------------------------------------ 9. tutor earnings ----
step "9. Tutor receives the correct earnings (70 percent of HKD 100.00; pending during the 7-day hold period)"
pget "$TUTOR" tutor sales
same "one sale listed: order | price | platform share | tutor share" "$ORDER|HKD 100.00|HKD 30.00|HKD 70.00" "$(jrows "$JSON" sales order | head -1)|$(jrows "$JSON" sales gross | head -1)|$(jrows "$JSON" sales platform | head -1)|$(jrows "$JSON" sales yours | head -1)"
if [[ "$JSON" == *"$MEMBER_U"* || "$JSON" == *"@$MAILDOMAIN"* ]]; then bad "the tutor's sales list shows the buyer's identity"; else ok "the tutor's sales list shows no buyer identity"; fi
pget "$TUTOR" tutor wallet; same "wallet: pending / available (the sale is inside the hold period)" "7000|0" "$(fact pending_minor)|$(fact available_minor)"
pget "$TUTOR" tutor earnings; same "earnings list: state of the commission" PENDING "$(jrows "$JSON" commissions status | head -1)"
same "the commission snapshot recorded the hold period" "$ORIG_HOLD" "$(db "SELECT c.hold_days FROM mh_commissions c JOIN mh_orders o ON o.id=c.order_id WHERE o.order_no='$ORDER'")"

# --------------------------------------------------------------------------- 10. admin inspects ----
step "10. Administrator inspects the financial records"
pget "$ADMIN" admin dashboard
same "platform revenue grew by exactly 30.00" 3000 "$(( $(fact platform_revenue_minor) - D0_REV ))"
same "paid orders grew by one" 1 "$(( $(fact orders_paid) - D0_PAID ))"
same "owed to tutors grew by exactly 70.00" 7000 "$(( $(fact tutor_liability_minor) - D0_LIAB ))"
pget "$ADMIN" admin order "order_no=$ORDER"; want "order detail opens" 200
atleast "order trail: payment attempts" 1 "$(jrows "$JSON" payments id | grep -c . || true)"
OUTCOMES="$(jrows "$JSON" events outcome | tr '\n' ' ')"
expect "order trail: the genuine event was PROCESSED" "PROCESSED" "$OUTCOMES"
expect "order trail: the amount-mismatch event is on record as FAILED" "FAILED" "$OUTCOMES"
same "order trail: one commission split" 1 "$(jrows "$JSON" commissions item | grep -c . || true)"
expect "order trail: the ledger entry of the sale" "sale:" "$(jrows "$JSON" ledger key)"
pget "$ADMIN" admin transactions "order_no=$ORDER"; expect "ledger page shows the sale lines" "TUTOR_PENDING #$TUTOR_ID +70.00" "$(jrows "$JSON" transactions lines)"
pget "$ADMIN" admin commissions "tutor_users_id=$TUTOR_ID"; same "commission page: platform / tutor share" "HKD 30.00|HKD 70.00" "$(jrows "$JSON" commissions platform | head -1)|$(jrows "$JSON" commissions tutorShare | head -1)"
pget "$ADMIN" admin payments "outcome=PROCESSED"; expect "provider events page lists the processed event" "$EVT" "$(jrows "$JSON" events event)"
pget "$ADMIN" admin audit "action=ORDER_PAID" "entity_type=order"; expect "audit log has ORDER_PAID" "ORDER_PAID" "$(jrows "$JSON" audit action)"
pget "$ADMIN" admin audit "action=PAYMENT_MISMATCH" "entity_type=order"; expect "audit log recorded the tampered amount" "PAYMENT_MISMATCH" "$(jrows "$JSON" audit action)"
pget "$ADMIN" admin member "users_id=$MEMBER_ID"; expect "member page shows the order" "$ORDER" "$(jrows "$JSON" orders order)"; same "member page shows the active access" ACTIVE "$(jrows "$JSON" entitlements status | head -1)"
pget "$ADMIN" admin reconciliation; same "reconciliation after the sale" true "$(fact ok)"

# -------------------------------------------------------------------------- 11. tutor withdraws ----
step "11. Tutor requests a withdrawal (a second sale is made with a 0-day hold so that it matures at once)"
ppost "$TUTOR" tutor request_payout amount=50; want "nothing is available while the first sale is still in its hold period" 409 state
ppost "$ADMIN" admin run_maintenance; want "the maintenance job runs (the Scheduler runs it every minute)" 200
pget "$TUTOR" tutor wallet; same "the first sale is still pending after maintenance" "7000|0" "$(fact pending_minor)|$(fact available_minor)"
ppost "$ADMIN" admin save_settings s_ledger_hold_days=0; want "administrator sets the hold period to 0 days for the rest of the run (restored at the end)" 200
ppost "$OTHER" member buy_video "videos_id=$VID" provider=simulator; want "second member orders the video" 200; ORDER_B="$(jget "$JSON" data.order_no)"
pget "$OTHER" member simulator "order_no=$ORDER_B"; want "the simulator payment page opens for the buyer" 200
pget "$MEMBER" member simulator "order_no=$ORDER_B"; want "...and not for another member" 404 not_found
pay_on_simulator "$OTHER" "$ORDER_B"; want "second member pays on the simulator page" 200; same "settlement" processed "$(jget "$JSON" data.settlement)"
same "second member: direct MP4 is now allowed" 206 "$(media "$OTHER" "$MP4_URL")"
ppost "$ADMIN" admin run_maintenance; want "maintenance matures the second sale" 200
pget "$TUTOR" tutor wallet; same "wallet: pending (first sale) / available (second sale)" "7000|7000" "$(fact pending_minor)|$(fact available_minor)"
ppost "$TUTOR" tutor request_payout amount=10; want "below the minimum (HKD 50.00) is refused" 422 validation
ppost "$TUTOR" tutor request_payout amount=999; want "more than the available balance is refused" 409 state
ppost "$TUTOR" tutor request_payout amount=50; want "tutor requests HKD 50.00" 200; PAYOUT="$(jget "$JSON" data.payout_id)"; same "status" REQUESTED "$(jget "$JSON" data.status)"
pget "$TUTOR" tutor wallet; same "wallet: available / reserved (the requested amount is held back)" "2000|5000" "$(fact available_minor)|$(fact reserved_minor)"
pget "$OTHER" tutor payouts; want "another member cannot see tutor payouts" 403 forbidden
ppost "$TUTOR" admin payout_approve "payout_id=$PAYOUT"; want "the tutor cannot approve payouts" 403 forbidden

# --------------------------------------------------------------------------- 12. admin pays out ----
step "12. Administrator approves the withdrawal and records the payment"
pget "$ADMIN" admin payout "payout_id=$PAYOUT"; want "payout detail opens" 200
expect "the administrator sees the payment instructions" "FPS 87654321" "$JSON"
pget "$TUTOR" tutor payouts
if [[ "$JSON" == *"FPS 87654321"* ]]; then bad "the tutor's withdrawal list repeats the instructions snapshot"; else ok "the tutor's own withdrawal list does not repeat the instructions snapshot"; fi
ppost "$ADMIN" admin payout_complete "payout_id=$PAYOUT" reference=X-1; want "the payment cannot be recorded before approval" 409 state
ppost "$ADMIN" admin payout_approve "payout_id=$PAYOUT" "note=Checked"; want "administrator approves" 200; same "status" APPROVED "$(jget "$JSON" data.status)"
ppost "$ADMIN" admin payout_processing "payout_id=$PAYOUT"; want "marked as being paid" 200; same "status" PROCESSING "$(jget "$JSON" data.status)"
ppost "$ADMIN" admin payout_complete "payout_id=$PAYOUT" "reference=FPS-ACC-$RUN" "note=Paid by FPS (acceptance test)"; want "payment recorded" 200; same "status" COMPLETED "$(jget "$JSON" data.status)"
pget "$TUTOR" tutor wallet; same "wallet: pending / available / reserved / withdrawn" "7000|2000|0|5000" "$(fact pending_minor)|$(fact available_minor)|$(fact reserved_minor)|$(fact withdrawn_minor)"
pget "$TUTOR" tutor payouts; same "tutor sees status and payment reference" "COMPLETED|FPS-ACC-$RUN" "$(jrows "$JSON" payouts status | head -1)|$(jrows "$JSON" payouts reference | head -1)"
same "the ledger has the reserve and the completion entries" 2 "$(db "SELECT COUNT(*) FROM mh_ledger_txns WHERE txn_key IN ('payout:$PAYOUT:reserve','payout:$PAYOUT:complete')")"
ppost "$ADMIN" admin payout_reject "payout_id=$PAYOUT" note=late; want "a completed payout is final" 409 state
pget "$ADMIN" admin dashboard
same "platform revenue: two sales" 6000 "$(( $(fact platform_revenue_minor) - D0_REV ))"
same "owed to tutors: 2 x 70.00 minus 50.00 paid out" 9000 "$(( $(fact tutor_liability_minor) - D0_LIAB ))"
same "paid out to tutors" 5000 "$(( $(fact withdrawn_minor) - D0_WD ))"

# ---------------------------------------------------------------------- 13. reconciliation ----
step "13. Ledger reconciliation"
pget "$ADMIN" admin reconciliation; same "all reconciliation checks pass" true "$(fact ok)"; same "none failed" 0 "$(fact failed)"
same "the ledger sums to zero and every transaction is balanced (SQL)" "0|0" "$(db "SELECT CONCAT((SELECT COALESCE(SUM(amount),0) FROM mh_wallet_ledger),'|',(SELECT COUNT(*) FROM (SELECT t.id FROM mh_ledger_txns t JOIN mh_wallet_ledger l ON l.txn_id=t.id GROUP BY t.id HAVING SUM(l.amount)<>0) x))")"
TAMPER="$(db "UPDATE mh_wallet_ledger SET amount = amount ORDER BY id DESC LIMIT 1" 2>&1 || true)"
expect "the database itself refuses to edit a ledger line (append-only trigger)" "append-only" "$TAMPER"

# ------------------------------------------------------------------------------ refund path ----
step "R. An administrator's refund of the first order ends that member's access at once"
ppost "$OTHER" admin refund_order "order_no=$ORDER" reason=x; want "a member cannot refund" 403 forbidden
same "before the refund the first buyer can watch" 206 "$(media "$MEMBER" "$MP4_URL")"
ppost "$ADMIN" admin refund_order "order_no=$ORDER" "reason=Acceptance test refund"; want "administrator refunds the order in full" 200
same "order is REFUNDED" REFUNDED "$(db "SELECT status FROM mh_orders WHERE order_no='$ORDER'")"
same "the first buyer: direct MP4 is refused again immediately" 403 "$(media "$MEMBER" "$MP4_URL")"
ppost "$MEMBER" member watch "videos_id=$VID"; want "the first buyer: watch action refused" 403 forbidden
same "the second buyer is unaffected" 206 "$(media "$OTHER" "$MP4_URL")"
same "commission of the refunded order is reversed, the other one is untouched" "REVERSED|AVAILABLE" "$(db "SELECT GROUP_CONCAT(c.status ORDER BY o.id SEPARATOR '|') FROM mh_commissions c JOIN mh_orders o ON o.id=c.order_id WHERE o.order_no IN ('$ORDER','$ORDER_B')")"
pget "$TUTOR" tutor wallet; same "tutor wallet: the pending earning is gone, the rest is unchanged" "0|2000|0|5000" "$(fact pending_minor)|$(fact available_minor)|$(fact reserved_minor)|$(fact withdrawn_minor)"
pget "$ADMIN" admin dashboard
same "platform revenue: one sale left" 3000 "$(( $(fact platform_revenue_minor) - D0_REV ))"
same "refunded orders grew by one" 1 "$(( $(fact orders_refunded) - D0_REF ))"
pget "$ADMIN" admin reconciliation; same "reconciliation after the refund" true "$(fact ok)"

# ------------------------------------------------------------------------------ hardening ----
step "H. Request hardening on the portals (anonymous, CSRF, Origin, GET never writes)"
pget "$ANON" member dashboard; want "anonymous: a JSON request gets 401" 401 unauthenticated
same "anonymous: a browser request is redirected to the sign-in page" 302 "$(code_of "$PORTAL/member/index.php?section=dashboard")"
csrf_ensure "$MEMBER"; csrf_ensure "$OTHER"
CODE="$(cfgform "action=buy_video" "videos_id=$VID" "provider=simulator" "format=json" | hc -K - -b "$MEMBER" -H 'Accept: application/json' -o "$RES/p.json" -w '%{http_code}' -X POST "$PORTAL/member/index.php")" || CODE=000; JSON="$(cat "$RES/p.json")"
want "POST without a CSRF token is refused" 403 csrf
CODE="$(cfgform "action=buy_video" "csrf=${CSRF[$MEMBER]}" "videos_id=$VID" "provider=simulator" "format=json" | c -K - -b "$MEMBER" -H 'Origin: https://evil.example' -H 'Accept: application/json' -o "$RES/p.json" -w '%{http_code}' -X POST "$PORTAL/member/index.php")" || CODE=000; JSON="$(cat "$RES/p.json")"
want "POST from a foreign Origin is refused" 403 csrf
CODE="$(cfgform "action=buy_video" "csrf=${CSRF[$MEMBER]}" "videos_id=$VID" "provider=simulator" "format=json" | c -K - -b "$MEMBER" -H 'Accept: application/json' -o "$RES/p.json" -w '%{http_code}' -X POST "$PORTAL/member/index.php")" || CODE=000; JSON="$(cat "$RES/p.json")"
want "POST without any Origin header is refused" 403 csrf
CODE="$(cfgform "action=buy_video" "csrf=${CSRF[$OTHER]}" "videos_id=$VID" "provider=simulator" "format=json" | hc -K - -b "$MEMBER" -H 'Accept: application/json' -o "$RES/p.json" -w '%{http_code}' -X POST "$PORTAL/member/index.php")" || CODE=000; JSON="$(cat "$RES/p.json")"
want "another user's CSRF token is refused" 403 csrf
BEFORE="$(db "SELECT COUNT(*) FROM mh_orders WHERE users_id=$MEMBER_ID")"
CODE="$(hc -b "$MEMBER" -H 'Accept: application/json' -o "$RES/p.json" -w '%{http_code}' "$PORTAL/member/index.php?section=dashboard&action=buy_video&videos_id=$VID&provider=simulator&format=json")" || CODE=000
same "a GET carrying action parameters creates no order" "$BEFORE" "$(db "SELECT COUNT(*) FROM mh_orders WHERE users_id=$MEMBER_ID")"
ppost "$MEMBER" member does_not_exist; want "an unknown action is 404" 404 not_found
pget "$MEMBER" member does_not_exist; want "an unknown page is 404" 404 not_found
expect "portal pages are never cached" "no-store" "$(c -D - -o "$NULLDEV" -b "$MEMBER" "$PORTAL/member/index.php?section=dashboard" | tr -d '\r' | grep -i '^cache-control:' || true)"
pget "$ADMIN" member simulator "order_no=$ORDER"; want "the payment page of someone else's order is 404 even for an administrator" 404 not_found

# ------------------------------------------------------------------------------ suspension ----
step "S. A suspended tutor can look but not change anything"
ppost "$ADMIN" admin suspend_tutor "users_id=$TUTOR_ID" note=acceptance; want "administrator suspends the tutor" 200
pget "$TUTOR" tutor dashboard; want "a suspended tutor can still open the portal (read only)" 200; same "status" SUSPENDED "$(fact status)"
ppost "$TUTOR" tutor unpublish "videos_id=$VID"; want "a suspended tutor cannot change a sale policy" 403 forbidden
ppost "$TUTOR" tutor request_payout amount=50; want "a suspended tutor cannot request a withdrawal" 403 forbidden
ppost "$ADMIN" admin reactivate_tutor "users_id=$TUTOR_ID"; want "administrator reactivates the tutor" 200
ppost "$TUTOR" tutor save_profile "display_name=MHP1 Tutor $RUN" "payout_instructions=FPS 87654321 (acceptance test, not a real account)"; want "the reactivated tutor can change things again" 200

# ------------------------------------------------------------------------------ referrals ----
step "F. Referral link and registration"
pget "$MEMBER" member referral; CODE_REF="$(fact code)"
if [[ "$CODE_REF" =~ ^[A-Z2-9]{8}$ ]]; then ok "the member has an 8-character referral code"; else bad "unexpected referral code shape"; fi
HDRS="$(c -D - -o "$NULLDEV" "$HOOK/ref.php?code=$CODE_REF" | tr -d '\r')"
expect "the referral link redirects to the sign-up page" "signUp" "$(printf '%s' "$HDRS" | grep -i '^location:' || true)"
COOKIE_LINE="$(printf '%s' "$HDRS" | grep -i '^set-cookie: mh_ref=' || true)"
expect "the cookie is HttpOnly" "HttpOnly" "$COOKIE_LINE"
expect "the cookie is SameSite=Lax" "SameSite=Lax" "$COOKIE_LINE"
same "an unknown code sets no cookie" 0 "$(c -D - -o "$NULLDEV" "$HOOK/ref.php?code=ZZZZZZZZ" | tr -d '\r' | grep -ci '^set-cookie: mh_ref=' || true)"
REF_U="${P}r"; register "$REF_U" 0 "$CODE_REF" && ok "a new member registers carrying the referral cookie" || bad "registration with referral failed"; REF_PASS="$REG_PASS"; REF_ID="$(uid_of "$REF_U")"
same "the relationship was recorded at sign-up" "$MEMBER_ID|SIGNUP" "$(db "SELECT CONCAT(referrer_users_id,'|',source) FROM mh_referrals WHERE referred_users_id=$REF_ID")"
pget "$ADMIN" admin referrals "q=$CODE_REF"; expect "the administrator finds it by code" "$REF_U" "$(jrows "$JSON" referrals referred)"
signin "$REFERRED" "$REF_U" "$REF_PASS" >/dev/null; ppost "$REFERRED" member apply_referral "code=$CODE_REF"; want "a referrer cannot be changed afterwards" 409
same "no money moves for referrals (commissions are disabled in Phase 1)" 0 "$(db "SELECT COUNT(*) FROM mh_wallet_accounts WHERE owner_users_id IN ($MEMBER_ID,$REF_ID)")"
expect "the referral relationship cannot be edited (immutable)" "immutable" "$(db "UPDATE mh_referrals SET referrer_users_id = referrer_users_id WHERE referred_users_id=$REF_ID" 2>&1 || true)"

# ------------------------------------------------------------------------------ membership ----
step "M. A membership includes the video (fixed term, bought on the simulator page by the referred member)"
GOLD_PLAN="$(db "SELECT id FROM mh_membership_plans WHERE code='gold'")"
ppost "$TUTOR" tutor save_policy "videos_id=$VID" price=100 purchase_type=PERMANENT required_tier=2; want "tutor includes the video in membership tier 2" 200
same "without the membership: direct MP4 refused" 403 "$(media "$REFERRED" "$MP4_URL")"
pget "$ADMIN" admin dashboard; REV_BEFORE="$(fact platform_revenue_minor)"
ppost "$REFERRED" member buy_plan "plan_id=$GOLD_PLAN" provider=simulator; want "member orders the Gold plan" 200; ORDER_M="$(jget "$JSON" data.order_no)"
pay_on_simulator "$REFERRED" "$ORDER_M"; want "member pays on the simulator page" 200; same "settlement" processed "$(jget "$JSON" data.settlement)"
pget "$REFERRED" member dashboard; same "membership tier" 2 "$(fact membership_tier)"
same "the membership is a fixed term (about one month from now)" "1" "$(db "SELECT (expires_at > UTC_TIMESTAMP() + INTERVAL 27 DAY AND expires_at < UTC_TIMESTAMP() + INTERVAL 33 DAY) FROM mh_memberships WHERE users_id=$REF_ID AND status='ACTIVE'")"
same "with the membership: direct MP4 allowed (no purchase of the video)" 206 "$(media "$REFERRED" "$MP4_URL")"
same "the first buyer (refunded, no membership) is still refused" 403 "$(media "$MEMBER" "$MP4_URL")"
pget "$ADMIN" admin dashboard; same "a membership sale is platform revenue (HKD 98.00)" 9800 "$(( $(fact platform_revenue_minor) - REV_BEFORE ))"
pget "$TUTOR" tutor wallet; same "the tutor earns nothing from the membership" "0|2000|0|5000" "$(fact pending_minor)|$(fact available_minor)|$(fact reserved_minor)|$(fact withdrawn_minor)"
pget "$ADMIN" admin reconciliation; same "reconciliation after the membership sale" true "$(fact ok)"

# ------------------------------------------------------------------------------ final ----
step "Z. Final state"
pget "$ADMIN" admin reconciliation; same "reconciliation at the end of the run" true "$(fact ok)"
say "  run id $RUN: tutor $TUTOR_U (id $TUTOR_ID), video $VID, orders $ORDER (refunded), $ORDER_B and $ORDER_M, payout $PAYOUT"
summary
