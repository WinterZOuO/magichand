#!/usr/bin/env bash
# Phase 0 acceptance 1/6 - the stack runs, is pinned to the recorded versions, uses persistent storage
# and its public URL resolves from the host (browser side) AND from inside both AVideo containers.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

step "Services (docker compose ps)"
for s in db memcached streamer encoder; do
  st="$(docker compose ps --format '{{.Service}} {{.State}} {{.Health}}' "$s" | tr -d '\r')"
  say "  $st"
  case "$s" in
    memcached) expect "$s is running" "running" "$st" ;;
    *)         expect "$s is running and healthy" "running healthy" "$st" ;;
  esac
done
OOM="$(docker inspect -f '{{.Name}} oom={{.State.OOMKilled}} restarts={{.RestartCount}}' $(docker compose ps -q) | tr -d '\r' | tr '\n' ';')"
say "  $OOM"
[[ "$OOM" != *"oom=true"* ]] && ok "no container was OOM-killed" || bad "an OOM kill happened: $OOM"

step "Pinned versions (deployment/versions.env == image labels == source checkouts)"
S_REF="$(docker image inspect "magichand/avideo-streamer:${AVIDEO_VERSION:-v29.10.0}" -f '{{index .Config.Labels "org.magichand.avideo.ref"}} {{index .Config.Labels "org.magichand.avideo.commit"}}' | tr -d '\r')"
E_REF="$(docker image inspect "magichand/avideo-encoder:${ENCODER_VERSION:-v8.7.0}" -f '{{index .Config.Labels "org.magichand.encoder.ref"}} {{index .Config.Labels "org.magichand.encoder.commit"}}' | tr -d '\r')"
say "  Streamer image: $S_REF"; say "  Encoder image : $E_REF"
expect "Streamer image is built from $AVIDEO_REF @ $AVIDEO_COMMIT" "$AVIDEO_REF $AVIDEO_COMMIT" "$S_REF"
expect "Encoder image is built from $ENCODER_REF @ $ENCODER_COMMIT" "$ENCODER_REF $ENCODER_COMMIT" "$E_REF"
for repo in AVideo AVideo-Encoder; do
  d="vendor-src/$repo"
  if [ -d "$d/.git" ]; then
    want="$AVIDEO_COMMIT"; [ "$repo" = AVideo-Encoder ] && want="$ENCODER_COMMIT"
    expect "vendor-src/$repo checkout is at the pinned commit" "$want" "$(git -C "$d" rev-parse HEAD)"
    [ -z "$(git -C "$d" status --porcelain --untracked-files=no)" ] && ok "vendor-src/$repo working tree has no modified tracked file" || bad "vendor-src/$repo has local modifications"
  fi
done
say "  AVideo DB schema marker (configurations.version): $(db 'SELECT version FROM configurations LIMIT 1')"

step "Public URL $BASE/ from the host (browser side), TLS verified with the local dev CA"
say "  $(http "$BASE/robots.txt")"
expect "robots.txt over verified HTTPS" "HTTP 200" "$(http "$BASE/robots.txt")"
say "  certificate: $(echo | openssl s_client -connect "${PUBLIC_HOST:-localhost}:${PUBLIC_HTTPS_PORT:-8443}" -CAfile "$CA" -verify_return_error 2>&1 | grep -E 'Verification|Verify return' | head -1)"
HOME_CODE="$(code_of "$BASE/")"; expect "home page" "200" "$HOME_CODE"
expect "Encoder UI is reachable on the SAME origin ($BASE/Encoder/)" "HTTP 200" "$(http "$BASE/Encoder/")"
# (A credential-less POST to the Encoder's JSON login endpoint is refused politely; GET .../API/submit_video.php
# is NOT used: with no input it dies with a PHP fatal error at line 9 of that script - upstream behaviour.)
API_R="$(hc -X POST -o "$RES/last.bin" -w 'HTTP %{http_code} %{content_type}' "$BASE/Encoder/objects/login.json.php")"; say "  $API_R  $(head -c 120 "$RES/last.bin")"
expect "the Encoder HTTP API answers JSON through the same origin" "HTTP 200 application/json" "$API_R"

step "Same URL from INSIDE the containers (no -k: the dev CA is in their trust store)"
S_IN="$(sx curl -sS -o /dev/null -w 'HTTP %{http_code}' "$BASE/robots.txt" 2>&1 | tail -1)"
E_IN="$(ex curl -sS -o /dev/null -w 'HTTP %{http_code}' "$BASE/robots.txt" 2>&1 | tail -1)"
EE_IN="$(ex curl -sS -o /dev/null -w 'HTTP %{http_code}' "$BASE/Encoder/" 2>&1 | tail -1)"
say "  streamer -> $BASE/robots.txt : $S_IN"; say "  encoder  -> $BASE/robots.txt : $E_IN"; say "  encoder  -> $BASE/Encoder/  : $EE_IN"
expect "Streamer container reaches its own public URL" "HTTP 200" "$S_IN"
expect "Encoder container reaches the Streamer public URL" "HTTP 200" "$E_IN"
expect "Encoder container reaches its own public URL" "HTTP 200" "$EE_IN"
PHP_IN="$(sx php -r '$c=stream_context_create(["http"=>["timeout"=>20]]); echo (file_get_contents("'"$BASE"'/robots.txt",false,$c)!==false)?"php-https-ok":"php-https-FAILED";' 2>&1 | tail -1)"
expect "PHP (file_get_contents, system CA store) reaches the public URL" "php-https-ok" "$PHP_IN"
ER="$(edb 'SELECT CONCAT(siteURL," ",user) FROM streamers ORDER BY id' | tr '\n' ';')"
say "  Encoder knows these Streamer logins: $ER"
expect "Encoder is registered with the Streamer public URL" "$BASE/ admin" "$ER"

step "Persistent storage (named volumes) and background processing"
VOLS="$(docker volume ls --format '{{.Name}}' | grep -E '^magichand_(db_data|streamer_videos|encoder_videos)$' | sort | tr '\n' ' ')"
say "  volumes: $VOLS"
expect "named volumes for DB and media exist" "magichand_db_data magichand_encoder_videos magichand_streamer_videos" "$VOLS"
MOUNTS="$(docker inspect -f '{{range .Mounts}}{{.Type}}:{{.Name}}{{.Destination}} {{end}}' "$(docker compose ps -q streamer)" | tr -d '\r')"
say "  streamer mounts: $MOUNTS"
expect "media directory is a named volume" "volume:magichand_streamer_videos/var/www/html/AVideo/videos" "$MOUNTS"
BINDS="$(docker inspect -f '{{range .Mounts}}{{if eq .Type "bind"}}{{.Destination}} rw={{.RW}};{{end}}{{end}}' "$(docker compose ps -q streamer)" | tr -d '\r')"
say "  streamer bind mounts: $BINDS"
INSIDE="$(printf '%s' "$BINDS" | tr ';' '\n' | grep '^/var/www/html/AVideo' | tr '\n' ';')"
expect "the ONLY bind mount inside the AVideo tree is plugin/MagicBusiness, read-only (no core file is overlaid)" "/var/www/html/AVideo/plugin/MagicBusiness rw=false;" "$INSIDE"
[ "$INSIDE" = "/var/www/html/AVideo/plugin/MagicBusiness rw=false;" ] && ok "no other path of the AVideo tree is bind-mounted" || bad "unexpected bind mounts in the AVideo tree: $INSIDE"
CRON="$(sx sh -c 'pgrep -x cron >/dev/null && echo cron-running || echo cron-MISSING')"
expect "cron daemon runs inside the Streamer (AVideo scheduler/maintenance jobs)" "cron-running" "$CRON"
say "  AVideo scheduler heartbeat: $(sx sh -c 'stat -c "%y" /var/www/html/AVideo/videos/scheduler_run.lock 2>/dev/null || echo none')  (now: $(date -u +%H:%M:%S) UTC)"
ENC_PROC="$(ex sh -c 'ps -eo args | grep -E "[c]ron|[q]ueue|[e]ncoder" | head -3' | tr '\n' ';')"
say "  encoder background processes: ${ENC_PROC:-none listed}"
say "  resource use: $(docker stats --no-stream --format '{{.Name}} {{.MemUsage}}' $(docker compose ps -q) | tr -d '\r' | tr '\n' ';')"

step "Exposure checks (no listings, no secrets or plugin internals served, no PHP version header)"
for p in videos/ plugin/ objects/ videos/configuration.php videos/avideo.log plugin/MagicBusiness/install/install.sql plugin/MagicBusiness/Services/Logger.php .env; do
  R="$(code_of "$BASE/$p")"; say "  GET /$p -> $R"
  case "$R" in 403|404) ok "/$p is not served ($R)";; *) bad "/$p answered $R";; esac
done
HDRS="$(c -D - -o "$NULLDEV" "$BASE/" 2>/dev/null | tr -d '\r')"
printf '%s\n' "$HDRS" | grep -qi '^X-Powered-By:' && bad "X-Powered-By header is present" || ok "no X-Powered-By header (expose_php=Off)"
SRV="$(printf '%s\n' "$HDRS" | grep -i '^Server:' | head -1)"; say "  $SRV"
if [[ "$SRV" == *"("* ]]; then known "the Server header still shows the OS ('$SRV'): the 'ServerTokens Prod' line of magichand-mpm.conf is overridden by Ubuntu's later-loaded security.conf (ServerTokens OS). Cosmetic; fix at the next image rebuild by naming our file so that it sorts after security.conf (docs/architecture/SECURITY-DESIGN.md S13)."; else ok "Server header reveals no version/OS"; fi
COOKIE="$(printf '%s\n' "$HDRS" | grep -i '^Set-Cookie:' | head -1 | tr 'A-Z' 'a-z')"
[[ "$COOKIE" == *"secure"* && "$COOKIE" == *"httponly"* ]] && ok "cookies are set Secure; HttpOnly" || bad "cookie attributes: ${COOKIE:-none}"

summary
