#!/usr/bin/env bash
# Shared helpers for the acceptance scripts. Source it; do not execute it.
#
# Secrets: passwords, tokens and cookies are only ever handed to curl through a cookie jar
# (tests/.results/jars, gitignored) or a curl config read from stdin - never on a command line and
# never into the log. Login responses are parsed and deleted immediately (AVideo returns the user's
# own password hash in them).
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
[ -f .env ] || { echo "no .env: run deployment/scripts/gen-secrets.sh" >&2; exit 2; }
set -a
# shellcheck disable=SC1091
source .env
# shellcheck disable=SC1091
[ -f deployment/local-credentials.env ] && source deployment/local-credentials.env
# shellcheck disable=SC1091
source deployment/versions.env
set +a
# Git Bash on Windows must not rewrite /paths handed to docker or curl (harmless elsewhere).
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

BASE="https://${PUBLIC_HOST:-localhost}:${PUBLIC_HTTPS_PORT:-8443}"
# hp <path>: host path in the form native Windows programs (curl.exe, docker.exe) understand.
hp() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }
CA="$(hp "$ROOT/deployment/certs/ca.crt")"
RES="$(hp "$ROOT/tests/.results")"
JARS="$RES/jars"
mkdir -p "$JARS"
LOG="${ACCEPT_LOG:-$RES/acceptance-$(date -u +%Y%m%dT%H%M%SZ).log}"
PASS=0; FAIL=0; KNOWN=0

# curl against the stack, verifying TLS with the local dev CA ("--ssl-no-revoke": a local CA has
# no CRL/OCSP; needed for curl+Schannel on Windows, harmless elsewhere).
c() { curl -sS --max-time "${CURL_TIMEOUT:-90}" --connect-timeout 10 --cacert "$CA" --ssl-no-revoke "$@"; }
# Same-origin headers, like the AVideo UI sends (AVideo's CSRF guard looks at Origin/Referer).
H=(-H "Origin: $BASE" -H "Referer: $BASE/")
hc() { c "${H[@]}" "$@"; }
# http <curl args...> -> "HTTP <code> <content-type>"; the body goes to $RES/last.bin
http() { c -o "$RES/last.bin" -w 'HTTP %{http_code} %{content_type}' "$@"; }
# code_of <curl args...> -> bare status code
NULLDEV=/dev/null; command -v cygpath >/dev/null 2>&1 && NULLDEV=NUL   # native curl.exe cannot open /dev/null
code_of() { c -o "$NULLDEV" -w '%{http_code}' "$@"; }

# --- containers ---------------------------------------------------------------------------
sx() { docker compose exec -T streamer "$@" | tr -d '\r'; }          # command in the Streamer container
ex() { docker compose exec -T encoder "$@" | tr -d '\r'; }           # command in the Encoder container
# db "<sql>" [database]: tab-separated rows, no header. SQL goes through stdin (no quoting games).
db()  { docker compose exec -T db sh -c 'exec mariadb -N -B -uroot -p"$MARIADB_ROOT_PASSWORD" "$0"' "${2:-avideo}" <<<"$1" | tr -d '\r'; }
dbt() { docker compose exec -T db sh -c 'exec mariadb -t -uroot -p"$MARIADB_ROOT_PASSWORD" "$0"' "${2:-avideo}" <<<"$1" | tr -d '\r'; }
edb() { db "$1" "${ENCODER_DB_NAME:-avideo_encoder}"; }

# --- reporting ----------------------------------------------------------------------------
say()  { printf '%s\n' "$*" | tee -a "$LOG"; }
ok()   { PASS=$((PASS+1)); say "  PASS  $*"; }
bad()  { FAIL=$((FAIL+1)); say "  FAIL  $*"; }
# known "<description>": an observed upstream limitation that is documented and must not be mistaken for a pass.
known() { KNOWN=$((KNOWN+1)); say "  KNOWN $*"; }
step() { say ""; say "== $*"; }
# expect <description> <expected-substring> <actual>
expect() { if [[ "$3" == *"$2"* ]]; then ok "$1"; else bad "$1 (expected to contain '$2', got: ${3:0:200})"; fi; }
# jfield <json> <key>  -> first scalar value of "key" (flat grep; good enough for evidence)
jfield() { printf '%s' "$1" | grep -oP "\"$2\"\s*:\s*\"?\K[^\",}\]]*" | head -1 || true; }
summary() {
  say ""
  say "RESULT: ${PASS} passed, ${FAIL} failed, ${KNOWN} known-limitation(s) recorded  (log: ${LOG#"$ROOT"/})"
  [ "$FAIL" -eq 0 ]
}

# --- AVideo sessions ----------------------------------------------------------------------
# cfgform key=value...  -> curl config text (one data-urlencode line per field). Piped into "curl -K -",
# the values (passwords, secrets) never appear in a process list or in the log.
cfgform() { local kv bs='\'; for kv in "$@"; do kv=${kv//"$bs"/"$bs$bs"}; kv=${kv//\"/"$bs\""}; printf 'data-urlencode = "%s"\n' "$kv"; done; }
# post_form <jar> <url> key=value...   POST x-www-form-urlencoded with the session jar; body on stdout.
post_form() { local jar="$1" url="$2"; shift 2; cfgform "$@" | hc -K - -c "$jar" -b "$jar" -X POST "$url"; }
# login <jar> <user> <pass>: AVideo's own login endpoint. Leaves the session cookie in <jar>, the response
# headers in <jar>.headers and a secret-free summary in <jar>.info (isLogged / isAdmin / canUpload / id).
# Prints isLogged.
login() {
  local jar="$1" tmp="$RES/.login.$$.json"
  rm -f "$jar"
  cfgform "user=$2" "pass=$3" | hc -K - -c "$jar" -b "$jar" -D "$jar.headers" -X POST "$BASE/objects/login.json.php" -o "$tmp" 2>/dev/null || true
  local body; body="$(cat "$tmp" 2>/dev/null || true)"; rm -f "$tmp"
  printf 'isLogged=%s isAdmin=%s canUpload=%s id=%s\n' \
    "$(jfield "$body" isLogged)" "$(jfield "$body" isAdmin)" "$(jfield "$body" canUpload)" "$(jfield "$body" id)" > "$jar.info"
  jfield "$body" isLogged
}
# login_info <jar> <field>
login_info() { grep -oP "(^| )$2=\K[^ ]*" "$1.info" | head -1; }
# token <jar>: AVideo's globalToken (needed by admin endpoints that call isGlobalTokenValid()).
token() { hc -c "$1" -b "$1" "$BASE/" | grep -oP 'var globalToken = "\K[^"]+' | head -1; }

# wait_until <description> <timeout-seconds> <command...>  (polls every 5 s)
wait_until() {
  local desc="$1" limit="$2" t=0; shift 2
  while ! "$@" >/dev/null 2>&1; do
    t=$((t+5)); [ "$t" -gt "$limit" ] && { say "  ...timed out after ${limit}s waiting for: $desc"; return 1; }
    sleep 5
  done
  say "  ...$desc (after ~${t}s)"
}
