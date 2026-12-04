# Phase 0 - Acceptance report (pointer)

Canonical document: `docs/phase-0/ACCEPTANCE-REPORT.md` - the PASS / FAIL / BLOCKED checklist with commands and
trimmed output, resource measurements, the list of what was changed from the earlier work, and the
"Handoff to Phase 1" section (start/stop, tests, credentials location, verified hooks, risks).

Re-run the evidence at any time: `bash tests/acceptance/run-all.sh` (add `FULL=1` for the byte comparison with upstream,
the backup drill and the down/up persistence test).
