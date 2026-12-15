#!/usr/bin/env bash
# Create a local development CA and a server certificate for the public origin
# (PUBLIC_HOST from .env; SAN: localhost, PUBLIC_HOST, 127.0.0.1, ::1).
#
#   deployment/certs/ca.crt      public CA cert  -> mounted into containers, trusted there
#   deployment/certs/ca.key      CA private key  -> stays on the host (but see "CA key and the directory mount" below)
#   deployment/certs/server.crt  leaf cert       -> Apache (Streamer)
#   deployment/certs/server.key  leaf key        -> Apache (Streamer)
#
# DEV ONLY. In production use real certificates (Let's Encrypt via the
# official AVideo certbot integration, or your own CA) - see
# docs/phase-0/DEPLOYMENT.md. The whole directory is gitignored.
#
# Modes (review fix A9): the PRIVATE keys, ca.key and server.key, are mode 600 (owner only); certificates are public: 644. The files
# are created by root inside the helper container and every consumer reads the keys as root: Apache's master process in the Streamer
# and in the Encoder opens server.key at start, before it drops privileges, so the web-server user (www-data) cannot read a key.
# (Docker Desktop for Windows keeps these modes on its bind mounts: checked on 2026-12-15 inside the Streamer and the Encoder, where
# the 600 ca.key made by the previous version of this script is readable for root and not for www-data.)
#
# CA key and the directory mount: docker-compose.yml mounts the whole directory (./deployment/certs:/certs:ro) into the Streamer and
# the Encoder, because their entrypoints read /certs/ca.crt (and the Streamer's vhost reads /certs/server.crt and /certs/server.key).
# So ca.key is visible inside both containers, protected only by its mode 600: root in a container can read it, the web-server user
# cannot. Mounting the files one by one instead of the directory would keep ca.key out of the containers altogether; that is a compose
# change outside review fix A9 and is recorded as a recommendation in docs/review-fixes/A-B-REPORT.md.
#
# Validity: the SERVER certificate is valid 397 days (browsers reject publicly trusted TLS certificates valid longer than 398 days, so
# the development certificate stays inside that limit and behaves like a real one). The script fails if that ever changes. The CA
# certificate is valid 10 years on purpose: it only signs this one local certificate and exists on the developer machine only (its
# key is protected as described above); a short-lived CA would force everybody to trust a new ca.crt every year. Renew the server
# certificate with
#   bash deployment/scripts/make-certs.sh --force   and   docker compose restart streamer encoder
# (--force replaces the CA too: trust the new ca.crt again if you had installed it). This script never touches the operating system or
# browser trust store.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
OUT="$ROOT/deployment/certs"
FORCE=0
[ "${1:-}" = "--force" ] && FORCE=1

PUBLIC_HOST="localhost"
if [ -f "$ROOT/.env" ]; then
  PUBLIC_HOST="$(grep -E '^PUBLIC_HOST=' "$ROOT/.env" | head -1 | cut -d= -f2- | tr -d '\r' || true)"
  PUBLIC_HOST="${PUBLIC_HOST:-localhost}"
fi

mkdir -p "$OUT"
if [ "$FORCE" -ne 1 ] && [ -s "$OUT/server.crt" ] && [ -s "$OUT/server.key" ] && [ -s "$OUT/ca.crt" ]; then
  echo "[skip] certificates already exist in deployment/certs (use --force to regenerate)"
  exit 0
fi

# Docker Desktop on Windows needs a Windows-style host path for -v.
hostpath() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

echo "[make-certs] generating dev CA + server certificate for: localhost, ${PUBLIC_HOST}, 127.0.0.1, ::1"
MSYS_NO_PATHCONV=1 docker run --rm \
  -e PUBLIC_HOST="$PUBLIC_HOST" \
  -v "$(hostpath "$OUT"):/out" \
  alpine:3.20 sh -eu -c '
    apk add --no-cache openssl >/dev/null
    cd /out
    rm -f ca.key ca.crt ca.srl server.key server.crt server.csr ext.cnf
    openssl genrsa -out ca.key 2048 2>/dev/null
    openssl req -x509 -new -nodes -key ca.key -sha256 -days 3650 \
      -subj "/O=MagicHand Local Dev/CN=MagicHand Local Dev CA" \
      -addext "basicConstraints=critical,CA:TRUE" \
      -addext "keyUsage=critical,keyCertSign,cRLSign" \
      -out ca.crt
    openssl genrsa -out server.key 2048 2>/dev/null
    openssl req -new -key server.key -subj "/O=MagicHand Local Dev/CN=${PUBLIC_HOST}" -out server.csr
    SAN="DNS:localhost,IP:127.0.0.1,IP:::1"
    [ "$PUBLIC_HOST" != "localhost" ] && SAN="DNS:${PUBLIC_HOST},${SAN}"
    cat > ext.cnf <<EOF
authorityKeyIdentifier=keyid,issuer
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectAltName=${SAN}
EOF
    openssl x509 -req -in server.csr -CA ca.crt -CAkey ca.key -CAcreateserial \
      -out server.crt -days 397 -sha256 -extfile ext.cnf 2>/dev/null
    rm -f server.csr ext.cnf ca.srl
    chmod 644 ca.crt server.crt
    chmod 600 ca.key server.key
    # self-check: the server certificate must expire within 398 days (-checkend succeeds when it does NOT expire within that time)
    if openssl x509 -in server.crt -noout -checkend 34387200 >/dev/null; then
      echo "server certificate is valid longer than 398 days" >&2
      exit 1
    fi
    openssl x509 -in server.crt -noout -subject -enddate -ext subjectAltName
  '
echo "[ok] certificates written to deployment/certs (gitignored)."
echo "     Trust deployment/certs/ca.crt in your browser/OS to remove TLS warnings (optional, dev only)."
