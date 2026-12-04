#!/usr/bin/env bash
# Fetch the pinned, OFFICIAL AVideo Streamer and AVideo Encoder sources into
# vendor-src/ (gitignored) and verify the exact commit SHAs from versions.env.
# The clones are used for (a) the Docker image builds and (b) reconnaissance.
# They are never modified.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
# shellcheck disable=SC1091
source "$ROOT/deployment/versions.env"
DEST="$ROOT/vendor-src"
mkdir -p "$DEST"

fetch() {
  local name="$1" repo="$2" ref="$3" commit="$4" dir="$DEST/$1"
  if [ -d "$dir/.git" ] && [ "$(git -C "$dir" rev-parse HEAD)" = "$commit" ]; then
    echo "[ok]    $name already at $ref ($commit)"
    return 0
  fi
  if [ -e "$dir" ]; then
    echo "[error] $dir exists but is not at the pinned commit $commit. Remove it and re-run." >&2
    exit 1
  fi
  echo "[fetch] $name $ref from $repo (shallow clone, this can take several minutes)"
  git -c core.autocrlf=false -c core.longpaths=true -c advice.detachedHead=false \
      clone --depth 1 --branch "$ref" "$repo" "$dir"
  local got
  got="$(git -C "$dir" rev-parse HEAD)"
  if [ "$got" != "$commit" ]; then
    echo "[error] $name tag $ref resolved to $got, expected $commit. Refusing to continue." >&2
    exit 1
  fi
  echo "[ok]    $name verified at $commit"
}

fetch AVideo         "$AVIDEO_REPO"  "$AVIDEO_REF"  "$AVIDEO_COMMIT"
fetch AVideo-Encoder "$ENCODER_REPO" "$ENCODER_REF" "$ENCODER_COMMIT"
