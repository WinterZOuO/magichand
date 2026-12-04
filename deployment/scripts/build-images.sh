#!/usr/bin/env bash
# Build the images used by docker-compose.yml from the PINNED official sources.
#
#   1. magichand/avideo-streamer-base:<AVIDEO_REF>  <- official WWBN/AVideo Dockerfile, UNMODIFIED
#   2. magichand/avideo-streamer:<AVIDEO_REF>       <- base + pinned source tree + MagicHand entrypoint/Apache
#   3. magichand/avideo-encoder-base:<ENCODER_REF>  <- official WWBN/AVideo-Encoder Dockerfile, UNMODIFIED
#   4. magichand/avideo-encoder:<ENCODER_REF>       <- base + PHP pcntl extension (see deployment/encoder/Dockerfile)
#   5. magichand/avideo-tests:<AVIDEO_REF>          <- Streamer image + locked PHPUnit 12 (see deployment/tests/Dockerfile)
#
# Usage:  bash deployment/scripts/build-images.sh [--no-cache]
# First run takes ~10-20 minutes on a 4-CPU VM (apt packages, FFmpeg, PHP extensions).
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
# shellcheck disable=SC1091
source deployment/versions.env
NOCACHE=""
[ "${1:-}" = "--no-cache" ] && NOCACHE="--no-cache"

bash deployment/scripts/fetch-sources.sh

BASE_TAG="magichand/avideo-streamer-base:${AVIDEO_REF}"
APP_TAG="magichand/avideo-streamer:${AVIDEO_REF}"
ENC_BASE_TAG="magichand/avideo-encoder-base:${ENCODER_REF}"
ENC_TAG="magichand/avideo-encoder:${ENCODER_REF}"
mkdir -p deployment/build-logs

echo "[1/5] official AVideo Streamer Dockerfile -> ${BASE_TAG}"
# The official Dockerfile declares build ARGs that feed EXPOSE; they must be non-empty.
docker build $NOCACHE -t "$BASE_TAG" -f vendor-src/AVideo/Dockerfile \
  --build-arg SERVER_NAME=localhost \
  --build-arg SOCKET_PORT=2053 --build-arg HTTP_PORT=80 --build-arg HTTPS_PORT=443 \
  --build-arg PHPMYADMIN_PORT=8081 --build-arg PHPMYADMIN_ENCODER_PORT=8082 \
  --build-arg NGINX_RTMP_PORT=1935 --build-arg NGINX_HTTP_PORT=8080 --build-arg NGINX_HTTPS_PORT=8443 \
  --label "org.magichand.source=WWBN/AVideo@${AVIDEO_REF}" \
  vendor-src/AVideo

echo "[2/5] MagicHand layer (pinned source tree + entrypoint) -> ${APP_TAG}"
# core.autocrlf=false/core.eol=lf: guarantee LF endings in the archive even on Windows
# (a CR at the end of an .htaccess directive breaks Apache).
git -c core.autocrlf=false -c core.eol=lf -C vendor-src/AVideo archive --format=tar HEAD > deployment/streamer/avideo-src.tar
trap 'rm -f deployment/streamer/avideo-src.tar' EXIT
docker build $NOCACHE -t "$APP_TAG" \
  --build-arg "BASE_IMAGE=${BASE_TAG}" \
  --build-arg "AVIDEO_REF=${AVIDEO_REF}" --build-arg "AVIDEO_COMMIT=${AVIDEO_COMMIT}" \
  deployment/streamer
rm -f deployment/streamer/avideo-src.tar

echo "[3/5] official AVideo-Encoder Dockerfile -> ${ENC_BASE_TAG}"
docker build $NOCACHE -t "$ENC_BASE_TAG" \
  --build-arg "ENCODER_COMMIT=${ENCODER_COMMIT}" \
  --label "org.magichand.source=WWBN/AVideo-Encoder@${ENCODER_REF}" \
  vendor-src/AVideo-Encoder

echo "[4/5] MagicHand layer (pcntl extension) -> ${ENC_TAG}"
docker build $NOCACHE -t "$ENC_TAG" \
  --build-arg "BASE_IMAGE=${ENC_BASE_TAG}" \
  --build-arg "ENCODER_REF=${ENCODER_REF}" --build-arg "ENCODER_COMMIT=${ENCODER_COMMIT}" \
  deployment/encoder

echo "[5/5] test runner (locked PHPUnit) -> magichand/avideo-tests:${AVIDEO_REF}"
docker build $NOCACHE -t "magichand/avideo-tests:${AVIDEO_REF}" \
  --build-arg "BASE_IMAGE=${APP_TAG}" \
  deployment/tests

echo "[ok] images built:"
docker images --format '  {{.Repository}}:{{.Tag}}  {{.Size}}' | grep magichand/ || true
