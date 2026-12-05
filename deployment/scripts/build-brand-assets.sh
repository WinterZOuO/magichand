#!/usr/bin/env bash
# Rebuild plugin/MagicBusiness/assets/brand/ from the artwork in docs/brand/ (logo.png, logo-dark.png, favicon.png, favicon.ico).
#
#   bash deployment/scripts/build-brand-assets.sh
#
# The result is committed, so you only run this when docs/brand/*.svg changes. The SVG lettering is live text (Poppins), so
# the official Poppins files (SIL Open Font License) are needed once to rasterise it; they are cached in tests/.results/
# (git-ignored) and never become part of the repository or of the site:
#   Poppins-Bold.ttf, Poppins-SemiBold.ttf, OFL.txt  from  https://github.com/google/fonts/tree/main/ofl/poppins
# Rasterising happens in a throw-away container of the local tooling image (tests/visual/Dockerfile: the OFFICIAL Playwright image, same tag as the visual tests) with no
# access to the stack and no secrets. Nothing on the host changes except the files in assets/brand/.
set -Eeuo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

PW_VERSION="${PW_VERSION:-1.65.2}"
FONTS_DIR="${FONTS_DIR:-$ROOT/tests/.results/brand-fonts}"
OUT="$ROOT/plugin/MagicBusiness/assets/brand"
NAME="magichand-brand-export"
hp() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

if docker ps --format '{{.Names}}' | grep -Eq -- '-tests-run-|phpunit'; then
  echo "a PHPUnit container is running: wait for it (the Docker VM has about 2.8 GiB)" >&2; exit 2
fi

mkdir -p "$FONTS_DIR" "$OUT"
for f in Poppins-Bold.ttf Poppins-SemiBold.ttf OFL.txt; do
  if [ ! -s "$FONTS_DIR/$f" ]; then
    echo "== fetching $f from the official google/fonts repository (SIL OFL)"
    curl -fsSL -o "$FONTS_DIR/$f" "https://github.com/google/fonts/raw/main/ofl/poppins/$f"
  fi
done

# IMAGE = the local tooling image (official Playwright image + certutil + the Playwright library), built once on first use
# shellcheck disable=SC1091
source "$ROOT/tests/visual/ensure-image.sh"

trap 'docker rm -f "$NAME" >/dev/null 2>&1 || true' EXIT
docker rm -f "$NAME" >/dev/null 2>&1 || true
echo "== rasterising the brand artwork in ${IMAGE}"
docker run --rm --name "$NAME" --init --ipc=host --memory=1200m \
  -e PW_VERSION="$PW_VERSION" -e CAPTURE_SCRIPT=export-brand.mjs -e SKIP_CA=1 -e OUT_DIR=/out -e BRAND_SRC=/brand \
  -v "$(hp "$ROOT/tests/visual"):/work:ro" \
  -v "$(hp "$ROOT/docs/brand"):/brand:ro" \
  -v "$(hp "$FONTS_DIR"):/fonts:ro" \
  -v "$(hp "$OUT"):/out" \
  "$IMAGE" bash /work/in-container.sh

echo "== done: $(ls "$OUT" | tr '\n' ' ')"
echo "   next: bash deployment/scripts/apply-branding.sh   (installs them into AVideo)"
