#!/usr/bin/env bash
# Source it (do not execute): makes sure the local tooling image exists and sets IMAGE to its name.
#   PW_VERSION   Playwright version = the tag of the official image (default 1.65.2)
# The tooling image is the official Playwright image + certutil + the matching Playwright library (tests/visual/Dockerfile).
# The first build downloads the official base image (about 2 GB) when it is not present, then the Ubuntu package lists and one npm package
# (on the slow development link: 13.5 minutes for apt-get, 24 s for npm); later runs are instant. Verified once: `docker build` of
# tests/visual/Dockerfile under a throw-away tag, then in-container.sh on that image (CA import, library found in /opt/pw, Chromium started).
PW_VERSION="${PW_VERSION:-1.65.2}"
IMAGE="magichand/playwright-tools:${PW_VERSION}"
if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
  echo "== building the local tooling image ${IMAGE} (once): official mcr.microsoft.com/playwright:v${PW_VERSION}-noble + libnss3-tools + playwright@${PW_VERSION}"
  docker build -t "$IMAGE" --build-arg "PW_VERSION=${PW_VERSION}" -f "${ROOT:?}/tests/visual/Dockerfile" "$ROOT/tests/visual"
fi
