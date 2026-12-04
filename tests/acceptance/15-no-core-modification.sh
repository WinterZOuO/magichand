#!/usr/bin/env bash
# Phase 0 acceptance - "no AVideo core modification".
#
# Proves, file by file, that the code running in the Streamer and Encoder containers is byte-identical
# to the pinned upstream tags: git blob hashes of every regular file in the container are compared with
# the blob hashes recorded in the upstream commit. The only accepted differences are listed below with
# the reason; anything else is a FAIL. Runtime data (Streamer videos/, Encoder videos/) and the
# MagicBusiness plugin (our own code, bind-mounted) are outside the comparison on purpose.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

WORK="$RES/core-compare"; mkdir -p "$WORK"

# compare <label> <container-service> <repo-dir> <container-root> <git-pathspec-regex-or-empty> <find-roots> <excludes...>
compare() {
  local label="$1" svc="$2" repo="$3" root="$4" want="$5" roots="$6"; shift 6
  local excl="" e
  for e in "$@"; do excl+=" ! -path './$e/*'"; done

  # upstream: path<TAB>blob, regular files only (modes 100644/100755)
  git -C "$repo" -c core.quotepath=off ls-files -s \
    | awk -F'\t' '{ split($1,a," "); if (a[1]=="100644" || a[1]=="100755") print $2 "\t" a[2] }' \
    | { if [ -n "$want" ]; then grep -P "^($want)(/|\t)" ; else cat; fi; } \
    | LC_ALL=C sort > "$WORK/$label.git.txt"

  # container: same format. git hash-object --no-filters = plain blob hash of the bytes on disk.
  docker compose exec -T "$svc" sh -c "cd '$root' && find $roots -type f $excl 2>/dev/null | sed 's|^\./||' | LC_ALL=C sort > /tmp/mh-files.txt \
      && git hash-object --no-filters --stdin-paths < /tmp/mh-files.txt > /tmp/mh-hashes.txt \
      && paste -d '\t' /tmp/mh-files.txt /tmp/mh-hashes.txt; rm -f /tmp/mh-files.txt /tmp/mh-hashes.txt" \
    | tr -d '\r' | LC_ALL=C sort > "$WORK/$label.img.txt"

  local n_git n_img; n_git=$(wc -l < "$WORK/$label.git.txt"); n_img=$(wc -l < "$WORK/$label.img.txt")
  say "  $label: upstream tracked files compared: $n_git ; files found in the container: $n_img"
  # differences: lines only in one side
  LC_ALL=C comm -23 "$WORK/$label.git.txt" "$WORK/$label.img.txt" | cut -f1 > "$WORK/$label.only-git.txt"   # missing or changed
  LC_ALL=C comm -13 "$WORK/$label.git.txt" "$WORK/$label.img.txt" | cut -f1 > "$WORK/$label.only-img.txt"   # extra or changed
  # a path present on both sides with different hash appears in both lists
  LC_ALL=C comm -12 <(sort "$WORK/$label.only-git.txt") <(sort "$WORK/$label.only-img.txt") > "$WORK/$label.changed.txt"
  LC_ALL=C comm -23 <(sort "$WORK/$label.only-git.txt") <(sort "$WORK/$label.changed.txt") > "$WORK/$label.missing.txt"
  LC_ALL=C comm -23 <(sort "$WORK/$label.only-img.txt") <(sort "$WORK/$label.changed.txt") > "$WORK/$label.extra.txt"
  CHANGED=$(wc -l < "$WORK/$label.changed.txt"); MISSING=$(wc -l < "$WORK/$label.missing.txt"); EXTRA=$(wc -l < "$WORK/$label.extra.txt")
  say "  $label: identical=$((n_git - CHANGED - MISSING))  changed=$CHANGED  missing-in-image=$MISSING  extra-in-image=$EXTRA"
}

step "Streamer: /var/www/html/AVideo vs WWBN/AVideo@$AVIDEO_REF ($AVIDEO_COMMIT)"
[ "$(git -C vendor-src/AVideo rev-parse HEAD)" = "$AVIDEO_COMMIT" ] && ok "reference checkout is the pinned commit" || bad "vendor-src/AVideo is not at the pinned commit"
compare streamer streamer vendor-src/AVideo /var/www/html/AVideo "" "." videos plugin/MagicBusiness .git
[ "$CHANGED" -eq 0 ] && ok "no tracked core file differs from upstream (changed=0)" || { bad "tracked files differ from upstream:"; head -20 "$WORK/streamer.changed.txt" | tee -a "$LOG"; }
[ "$MISSING" -eq 0 ] && ok "no tracked core file is missing from the image" || { bad "tracked files missing from the image:"; head -20 "$WORK/streamer.missing.txt" | tee -a "$LOG"; }
# Accepted extras: compiled by the official Dockerfile (go build of the YPTSocket helper); not tracked in git.
ALLOWED_STREAMER_EXTRA=$'plugin/YPTSocket/nodeSocket/build-info.json\nplugin/YPTSocket/nodeSocket/yptsocket'
UNEXPECTED="$(LC_ALL=C comm -23 "$WORK/streamer.extra.txt" <(printf '%s\n' "$ALLOWED_STREAMER_EXTRA" | LC_ALL=C sort))"
say "  extra files in the image (not in git): $(tr '\n' ' ' < "$WORK/streamer.extra.txt")"
[ -z "$UNEXPECTED" ] && ok "the only untracked files are the 2 build artifacts of the official Dockerfile (YPTSocket helper)" || { bad "unexpected extra files in the image:"; printf '%s\n' "$UNEXPECTED" | head -20 | tee -a "$LOG"; }
SYMS="$(sx sh -c "cd /var/www/html/AVideo && find . -type l ! -path './videos/*' ! -path './.git/*' | sed 's|^\./||' | head -5 | tr '\n' ' '")"
say "  symlinks in the image tree: ${SYMS:-none}  (git tracks 1 symlink: vendor/singpolyma/openpgp-php/README -> README.md; the Windows checkout materialises it as a file)"

step "Encoder: /var/www/html vs WWBN/AVideo-Encoder@$ENCODER_REF ($ENCODER_COMMIT)"
[ "$(git -C vendor-src/AVideo-Encoder rev-parse HEAD)" = "$ENCODER_COMMIT" ] && ok "reference checkout is the pinned commit" || bad "vendor-src/AVideo-Encoder is not at the pinned commit"
# The official Encoder Dockerfile copies only these paths into /var/www/html (see its COPY lines).
ENC_PATHS='install|locale|API|model|nbproject|objects|update|view|\.htaccess|CNAME|index\.php|LICENSE|README\.md'
compare encoder encoder vendor-src/AVideo-Encoder /var/www/html "$ENC_PATHS" "install locale API model nbproject objects update view .htaccess CNAME index.php LICENSE README.md" videos
# Accepted difference: upstream marks objects/encoder-build.json with "export-subst" (.gitattributes), so
# `git archive` (what build-images.sh uses, as upstream's own release process does) expands the
# $Format:%H$ placeholder to the commit id. The expanded value must be exactly the pinned commit.
UNEXPECTED_CH="$(grep -v -x -F 'objects/encoder-build.json' "$WORK/encoder.changed.txt" || true)"
BUILD_JSON="$(ex cat /var/www/html/objects/encoder-build.json)"
say "  objects/encoder-build.json in the image: $BUILD_JSON"
[ -z "$UNEXPECTED_CH" ] && ok "the only differing Encoder file is encoder-build.json (git export-subst expands its commit placeholder)" || { bad "Encoder files differ:"; printf '%s\n' "$UNEXPECTED_CH" | head -20 | tee -a "$LOG"; }
expect "the expanded build record names the pinned Encoder commit" "$ENCODER_COMMIT" "$BUILD_JSON"
[ "$MISSING" -eq 0 ] && ok "no tracked Encoder file is missing from the image" || { bad "Encoder files missing:"; head -20 "$WORK/encoder.missing.txt" | tee -a "$LOG"; }
say "  extra files in the Encoder image (not in git): $(wc -l < "$WORK/encoder.extra.txt") $(head -3 "$WORK/encoder.extra.txt" | tr '\n' ' ')"
UNEXPECTED_E="$(grep -v -E '(^|/)__pycache__/|\.pyc$' "$WORK/encoder.extra.txt" || true)"
[ -z "$UNEXPECTED_E" ] && ok "no unexpected untracked files in the Encoder image" || { bad "unexpected extra Encoder files:"; printf '%s\n' "$UNEXPECTED_E" | head -20 | tee -a "$LOG"; }

step "Our own image layers add nothing inside the AVideo / Encoder code trees"
say "  Streamer layer COPY/ADD destinations: $(grep -E '^(COPY|ADD)' deployment/streamer/Dockerfile | awk '{print $NF}' | tr '\n' ' ')"
BAD_DEST="$(grep -E '^(COPY|ADD)' deployment/streamer/Dockerfile | grep -v 'avideo-src.tar' | awk '{print $NF}' | grep -E '^/var/www/html/AVideo' || true)"
[ -z "$BAD_DEST" ] && ok "Streamer layer copies only config/entrypoint files outside the AVideo tree (the AVideo tree itself is 'git archive' of the pinned tag)" || bad "Streamer layer writes into the AVideo tree: $BAD_DEST"
grep -q "git .* archive --format=tar HEAD" deployment/scripts/build-images.sh && ok "build-images.sh builds the AVideo tree with 'git archive' of the pinned checkout" || bad "build-images.sh no longer uses git archive"
E_COPY="$(grep -cE '^(COPY|ADD)' deployment/encoder/Dockerfile || true)"
[ "$E_COPY" = 0 ] && ok "Encoder layer copies no file at all (it only installs the pcntl PHP extension; config is mounted)" || bad "Encoder layer has $E_COPY COPY/ADD instruction(s)"

summary
