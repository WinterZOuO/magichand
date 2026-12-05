#!/usr/bin/env bash
# Visual evidence for the frontend branding: screenshots of the LIVE stack, desktop (1440 wide) and mobile (390 wide), taken
# with the OFFICIAL Microsoft Playwright image (plus certutil and the Playwright library, tests/visual/Dockerfile) on the stack's own Docker network.
#
#   bash tests/visual/run-capture.sh before        # PNG files into docs/frontend/screenshots/before/
#   bash tests/visual/run-capture.sh after         # ... /after/
#   ONLY=06-member-dashboard,10-admin-dashboard VIEWPORTS=desktop bash tests/visual/run-capture.sh after   # a subset
#   CAPTURE_SCRIPT=export-brand.mjs ...            # other scripts in this folder run the same way (brand-asset export)
#
# What it does and does not do:
#   * The container joins the compose network (the service name "streamer" resolves there); Chromium is told to map the public
#     name localhost:8443 to it, so the page URLs, cookies and TLS names are exactly the ones of the real site.
#   * The development CA (deployment/certs/ca.crt) is trusted INSIDE the container only (in-container.sh). Nothing on the host
#     changes: no Windows trust store, no host setting. Certificate warnings are not bypassed.
#   * Passwords are handed to the container by NAME (docker run -e NAME): they are never on a command line, in a file or in a log.
#   * The container is removed when it exits (--rm); the cached image stays (remove it with `docker rmi` when no longer needed).
#   * Heavy tasks (the PHPUnit run, the encoder) and this container must not overlap on the 2.8 GiB Docker VM: the script refuses
#     to start while a test container is running.
set -Eeuo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

PHASE="${1:-after}"
case "$PHASE" in before|after) ;; *) echo "usage: bash tests/visual/run-capture.sh before|after" >&2; exit 2;; esac
PW_VERSION="${PW_VERSION:-1.65.2}"
NAME="magichand-playwright-capture"

hp() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

[ -f .env ] || { echo "no .env: run deployment/scripts/gen-secrets.sh" >&2; exit 2; }
set -a
# shellcheck disable=SC1091
source .env
# shellcheck disable=SC1091
[ -f deployment/local-credentials.env ] && source deployment/local-credentials.env
set +a
: "${SYSTEM_ADMIN_PASSWORD:?missing in .env}" "${MH_TEST_TUTOR_USER:?missing}" "${MH_TEST_TUTOR_PASS:?missing}" "${MH_TEST_MEMBER_USER:?missing}" "${MH_TEST_MEMBER_PASS:?missing}"

streamer="$(docker compose ps -q streamer)"
[ -n "$streamer" ] || { echo "the stack is not running: docker compose up -d" >&2; exit 2; }
if docker ps --format '{{.Names}}' | grep -Eq -- '-tests-run-|phpunit'; then
  echo "a PHPUnit container is running: wait for it (the Docker VM has about 2.8 GiB)" >&2; exit 2
fi
network="$(docker inspect -f '{{range $k,$v := .NetworkSettings.Networks}}{{$k}}{{end}}' "$streamer")"
PORT="${PUBLIC_HTTPS_PORT:-8443}"; HOST="${PUBLIC_HOST:-localhost}"

# IMAGE = the local tooling image: the OFFICIAL Playwright image + certutil + the Playwright library (tests/visual/Dockerfile),
# built once on first use
# shellcheck disable=SC1091
source "$ROOT/tests/visual/ensure-image.sh"

mkdir -p "$ROOT/docs/frontend/screenshots"
trap 'docker rm -f "$NAME" >/dev/null 2>&1 || true' EXIT
docker rm -f "$NAME" >/dev/null 2>&1 || true

fonts_mount=()
if [ -n "${FONTS_DIR:-}" ]; then fonts_mount=(-v "$(hp "$FONTS_DIR"):/fonts:ro"); fi
out_mount="$(hp "$ROOT/docs/frontend/screenshots")"
[ -n "${OUT_HOST_DIR:-}" ] && out_mount="$(hp "$OUT_HOST_DIR")"

echo "== Playwright ${PW_VERSION} (${IMAGE}, based on mcr.microsoft.com/playwright:v${PW_VERSION}-noble) on network ${network}, phase ${PHASE}"
docker run --rm --name "$NAME" --init --ipc=host --memory=1200m --network "$network" \
  -e PW_VERSION="$PW_VERSION" -e PHASE="$PHASE" -e OUT_DIR=/out \
  -e BASE_URL="https://${HOST}:${PORT}" -e HOST_RULES="MAP ${HOST}:${PORT} streamer:${PORT}" \
  -e CAPTURE_SCRIPT="${CAPTURE_SCRIPT:-capture.mjs}" -e ONLY="${ONLY:-}" -e VIEWPORTS="${VIEWPORTS:-desktop,mobile}" \
  -e SYSTEM_ADMIN_PASSWORD -e MH_TEST_TUTOR_USER -e MH_TEST_TUTOR_PASS -e MH_TEST_MEMBER_USER -e MH_TEST_MEMBER_PASS \
  -v "$(hp "$ROOT/tests/visual"):/work:ro" \
  -v "$(hp "$ROOT/deployment/certs/ca.crt"):/certs/ca.crt:ro" \
  -v "${out_mount}:/out" \
  "${fonts_mount[@]}" \
  "$IMAGE" bash /work/in-container.sh
echo "== done; the container has been removed"
