#!/usr/bin/env bash
# Create a local development CA and a server certificate for the public origin
# (PUBLIC_HOST from .env; SAN: localhost, PUBLIC_HOST, 127.0.0.1, ::1).
#
#   deployment/certs/ca.crt      public CA cert  -> mounted into containers, trusted there
#   deployment/certs/ca.key      CA private key  -> NEVER mounted into any container
#   deployment/certs/server.crt  leaf cert       -> Apache (Streamer)
#   deployment/certs/server.key  leaf key        -> Apache (Streamer)
#
# DEV ONLY. In production use real certificates (Let's Encrypt via the
# official AVideo certbot integration, or your own CA) - see
# docs/phase-0/DEPLOYMENT.md. The whole directory is gitignored.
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
    chmod 644 ca.crt server.crt server.key
    chmod 600 ca.key
    openssl x509 -in server.crt -noout -subject -enddate -ext subjectAltName
  '
echo "[ok] certificates written to deployment/certs (gitignored)."
echo "     Trust deployment/certs/ca.crt in your browser/OS to remove TLS warnings (optional, dev only)."
