#!/usr/bin/env bash
# Runs INSIDE the Playwright container (started by tests/visual/run-capture.sh or deployment/scripts/build-brand-assets.sh).
# Nothing in here touches the host: the development CA is trusted for Chromium in this throw-away container only.
#
# The container normally comes from the local tooling image (tests/visual/Dockerfile = the OFFICIAL Playwright image + certutil +
# the Playwright library), in which steps 1 and 3 have nothing left to install. With the plain official image the missing pieces
# are installed here instead (slow on a slow link: the Ubuntu package lists are downloaded on every run).
set -Eeuo pipefail
PW_VERSION="${PW_VERSION:?set by the caller}"
export HOME="${HOME:-/root}"

# 1. Trust the development CA (deployment/certs/ca.crt, mounted read-only). Chromium on Linux reads the user's NSS database,
#    which needs the tool certutil (official Ubuntu package libnss3-tools).
#    SKIP_CA=1 (brand-asset export: no site is visited) skips this step.
if [ "${SKIP_CA:-0}" != 1 ]; then
  if ! command -v certutil >/dev/null 2>&1; then
    apt-get update -qq >/dev/null
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends libnss3-tools >/dev/null
  fi
  NSS="sql:$HOME/.pki/nssdb"
  mkdir -p "$HOME/.pki/nssdb"
  # Create the database only when it is new: certutil -N on an existing one spins forever. Then (re)import the CA under one nickname,
  # so a regenerated deployment/certs/ca.crt is picked up. "timeout": a stuck certutil must not hang the run.
  [ -f "$HOME/.pki/nssdb/cert9.db" ] || timeout 60 certutil -d "$NSS" -N --empty-password
  timeout 60 certutil -d "$NSS" -D -n magichand-dev-ca >/dev/null 2>&1 || true
  timeout 60 certutil -d "$NSS" -A -t "C,," -n magichand-dev-ca -i /certs/ca.crt
fi

# 2. Extra fonts for this run only (optional mount at /fonts, used by the brand-asset export; never part of the repository).
if [ -d /fonts ] && [ -n "$(ls -A /fonts 2>/dev/null)" ]; then
  mkdir -p "$HOME/.fonts" && cp /fonts/*.ttf "$HOME/.fonts/" && fc-cache -f >/dev/null 2>&1 || true
fi

# 3. The Playwright library must be the same version as the image's browsers: /opt/pw in the tooling image, else installed now.
PWDIR=""
for d in /opt/pw /tmp/pw; do
  if [ -d "$d/node_modules/playwright" ]; then PWDIR="$d"; break; fi
done
if [ -z "$PWDIR" ]; then
  PWDIR=/tmp/pw
  mkdir -p "$PWDIR" && cd "$PWDIR"
  [ -f package.json ] || npm init -y >/dev/null 2>&1
  npm install --no-audit --no-fund --loglevel=error "playwright@${PW_VERSION}" >/dev/null
fi
cp /work/*.mjs "$PWDIR/"
cd "$PWDIR"

exec node "${CAPTURE_SCRIPT:-capture.mjs}"
