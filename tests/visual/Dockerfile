# Tooling layer for the visual tests: the OFFICIAL Microsoft Playwright image plus the two things it does not carry.
#   * libnss3-tools (official Ubuntu package): `certutil`, used to trust the development CA inside the container
#   * the Playwright library at the SAME version as the image's browsers (official npm package)
# Built once, locally, by tests/visual/ensure-image.sh (docker build; nothing is pushed anywhere). The browsers, fonts and the
# operating system are the official image's. Without this layer in-container.sh installs both on every run (measured on the development machine: about 20 minutes, almost all of it
# `apt-get update` from a mirror that delivered 28 KB/s). Built and used once under a throw-away tag to verify this file (apt-get 13.5 minutes, npm 24 s).
ARG PW_VERSION=1.65.2
FROM mcr.microsoft.com/playwright:v${PW_VERSION}-noble
ARG PW_VERSION
RUN apt-get update -qq \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends libnss3-tools \
 && rm -rf /var/lib/apt/lists/*
RUN mkdir -p /opt/pw && cd /opt/pw \
 && npm init -y >/dev/null 2>&1 \
 && npm install --no-audit --no-fund --loglevel=error "playwright@${PW_VERSION}"
