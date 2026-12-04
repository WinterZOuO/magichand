#!/bin/bash
# Thin wrapper around the OFFICIAL AVideo-Encoder entrypoint (/usr/local/bin/docker-entrypoint,
# unmodified). It only prepares container-level trust/DNS, then hands over.
set -Eeuo pipefail

if [ -s /certs/ca.crt ]; then
  # Trust the dev CA so TLS verification of https://<PUBLIC_HOST>:<port>/ succeeds in PHP/curl.
  cp /certs/ca.crt /usr/local/share/ca-certificates/magichand-dev-ca.crt
  update-ca-certificates >/dev/null 2>&1 || echo "magichand-encoder -- WARN: update-ca-certificates failed"
fi

# This container shares the Streamer's network namespace, so 127.0.0.1 is the Streamer's Apache.
# A public FQDN must resolve to it as well ("localhost" needs nothing).
if [ -n "${PUBLIC_HOST:-}" ] && [ "$PUBLIC_HOST" != "localhost" ] && ! grep -q " ${PUBLIC_HOST}\$" /etc/hosts; then
  echo "127.0.0.1 ${PUBLIC_HOST}" >> /etc/hosts
fi

exec /usr/local/bin/docker-entrypoint "$@"
