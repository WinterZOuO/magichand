#!/usr/bin/env bash
# Acceptance suite (Phase 0 checks kept as regressions, Phase 1 workflow in 80). Runs the numbered scripts in order into ONE log and prints a table.
#
#   bash tests/acceptance/run-all.sh            # default: 10, 20, 30, 40, 50, 51, 80   (about 20 minutes: 30 runs the plugin suite, 80 encodes a clip)
#   FULL=1 bash tests/acceptance/run-all.sh     # + 15 (byte comparison with upstream, ~4 min), 70 (backup drill, 3-5 min),
#                                               #   60 (down/up persistence, ~5 min, restarts the stack, last)
#   FORCE_UPLOAD=1 ...                          # upload fresh MP4/HLS fixtures instead of re-using them (+6 min)
#   bash tests/acceptance/run-all.sh 20 30      # only the named scripts (by number prefix)
#
# Requires the stack to be up (docker compose up -d). Results: tests/.results/acceptance-<UTC>.log
set -u
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
cd "$ROOT" || exit 1
mkdir -p tests/.results
export ACCEPT_LOG="${ACCEPT_LOG:-$ROOT/tests/.results/acceptance-$(date -u +%Y%m%dT%H%M%SZ).log}"
: > "$ACCEPT_LOG"

if [ "$#" -gt 0 ]; then
  WANT=("$@")
elif [ "${FULL:-0}" = 1 ]; then
  WANT=(10 15 20 30 40 50 51 80 70 60)
else
  WANT=(10 20 30 40 50 51 80)
fi

declare -a NAMES CODES SECS
for n in "${WANT[@]}"; do
  f="$(ls "$HERE"/"$n"-*.sh 2>/dev/null | head -1)"
  [ -n "$f" ] || { echo "no script $n-*.sh" >&2; continue; }
  echo; echo "################ $(basename "$f") ################" | tee -a "$ACCEPT_LOG"
  t0=$SECONDS
  bash "$f"; code=$?
  NAMES+=("$(basename "$f")"); CODES+=("$code"); SECS+=("$((SECONDS - t0))")
done

echo | tee -a "$ACCEPT_LOG"
echo "================ acceptance summary ================" | tee -a "$ACCEPT_LOG"
rc=0
for i in "${!NAMES[@]}"; do
  if [ "${CODES[$i]}" -eq 0 ]; then s=PASS; else s="FAIL(${CODES[$i]})"; rc=1; fi
  printf '  %-34s %-8s %5s s\n' "${NAMES[$i]}" "$s" "${SECS[$i]}" | tee -a "$ACCEPT_LOG"
done
echo "  log: ${ACCEPT_LOG#"$ROOT"/}" | tee -a "$ACCEPT_LOG"
echo "  KNOWN lines are documented upstream limitations (docs/phase-0/ACCEPTANCE-REPORT.md, docs/phase-1/ACCEPTANCE-REPORT.md), not failures." | tee -a "$ACCEPT_LOG"
exit $rc
