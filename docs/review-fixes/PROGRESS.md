# Review fixes, groups A and B - progress log

Started 2026-12-15 against `main` @ `270ac5c`. Scope: the review issues #1 to #7 of WinterZOuO/magichand, groups A (quick fixes and security
hardening) and B (CI and supply chain) only. No commit, no push, no branch and no repository setting was touched (the parent does that after
review). The mapping of every item to issue numbers, with what changed and how it was verified, is `docs/review-fixes/A-B-REPORT.md`.

## State in one paragraph

A1 to A11 and B1 to B3 are implemented and verified as far as this machine allows: PHP lint, the full plugin suite (398 tests), the
acceptance scripts 10, 15, 30, 51, 80, 90, actionlint, ShellCheck, rehearsals of the CI unit and database jobs, curl and Chromium checks of the
headers. What is open can only happen on GitHub: a real CI run, CodeQL, Dependabot, and the repository settings the owner must switch on
(listed in the report, section 4). Docker Desktop was stopped for the first part of the session; the stack was started afterwards with
`docker compose up -d`, which also recreated the Streamer with the new `MH_ENV` variable and the new vhost template.

## Status per item

| Item | State | Verified how |
|---|---|---|
| A1 simulator and probe guard (`MH_ENV`) | done | `DevFeatureGuardTest` (new), `PluginContractTest`, `PaymentSettlementTest`; full PHPUnit run OK; the live Streamer runs with `MH_ENV=development`; acceptance 51 (probe) and 80 (simulator) pass; script 80 needed one fix of its own (see the log) |
| A2 security headers, `Server:` header | done | curl against the live site on 6 paths (all headers present, `Server: Apache`, also on the 404 and on `/Encoder/`); plain-HTTP internal host has no HSTS; real Chromium: no console message about MIME, framing or CSP, other-origin framing refused, same-origin framing works; script 10 (new checks) 82 passed, twice |
| A3 `SECURITY.md` | done | read-only API: private vulnerability reporting is DISABLED in the repository settings, the owner must enable it |
| A4 badge text through `t()` | done | `HtmlRendererTest::testBadgeTextGoesThroughTheTranslatorAndStaysEscaped` |
| A5 unknown block type logged | done | two tests in `HtmlRendererTest` |
| A6 empty `magicbusiness.css/js` | done | deleted; `git grep` found no reference; script 90: 62 passed |
| A7 four `docs/PHASE-0-*.md` pointers | done | deleted; topic map now in `docs/architecture/AVIDEO-INTEGRATION.md` section 0 |
| A8 documentation numbers | done | `tests/README.md` history table (398 tests, 5272 assertions); `AdminPortalPagesTest` pins the 15 admin tabs; THEME.md names no tab number |
| A9 certificate script | done | the script's openssl block was run offline in a throw-away container of the Streamer image (modes 600/644, 397-day certificate accepted, a 400-day variant rejected by the self-check); the script itself was NOT run (its helper container installs a package from the network; the real certificates were not regenerated); the existing `server.key` got `chmod 600` (mode only) and the Streamer and the Encoder were restarted: both healthy, verified HTTPS answers 200, no key error in the Apache logs; comments corrected: the compose file mounts the whole certs directory, so `ca.key` is visible (mode 600) inside both containers |
| A10 `rotate-secrets.sh` validation | done | validation loop exercised in isolation; script NOT run (as ordered) |
| A11 fake-key fixtures | done | `RedactorTest`, `FoundationTest` pass in the full run |
| B1 `.github/workflows/ci.yml` | done, not yet run on GitHub | actionlint 1.7.12 clean; ShellCheck 0.11.0 clean at level warning; YAML structure checks; unit job rehearsed (186 tests) and database job rehearsed (212 tests); the `config` blocks run in sandboxes with positive and negative cases |
| B2 `dependabot.yml`, `codeql.yml` | done, not yet run on GitHub | actionlint clean; action inputs checked against the pinned `action.yml` files |
| B3 local validation | done | see the report |

## Log (newest last)

- 2026-12-15: read README, DEPLOYMENT, SECURITY-DESIGN, THEME and the seven issues; inspected the code path of every item.
- 2026-12-15: A1, A3 to A11 and A2 coded. Sandbox tests (copies in a temporary directory, never the real `.env`): `gen-secrets.sh` default writes
  development values, `--production` writes production values with an empty simulator secret and no test-account file, a second run skips,
  an unknown option exits 2, no CR in the generated `.env`. The `rotate-secrets.sh` validation loop was exercised in isolation.
- 2026-12-15: local `.env` received `MH_ENV=development` (values never printed; LF only, no duplicate keys). A Streamer container that was
  already running had no `MH_ENV` and would behave as production until it was recreated.
- 2026-12-15: B1/B2 written. Action pins resolved with read-only `gh api` calls: actions/checkout v7.0.1, shivammathur/setup-php 2.40.0,
  github/codeql-action v4.39.7; their `action.yml` inputs checked at those commits. Cone-mode sparse checkout of the pinned AVideo commit
  simulated locally: all 20 files the contract tests read are present, HEAD equals `AVIDEO_COMMIT`.
- 2026-12-15: Docker started (`docker compose up -d`; Streamer and Encoder healthy after about 45 s).
  PHP lint of all 128 plugin files (PHP 8.5.4, all errors and deprecations on): 0 failures, 0 warnings. Unit suite: OK, 186 tests, 1703
  assertions. Full suite (`bash deployment/scripts/run-tests.sh`): OK, 398 tests, 5272 assertions, 9 min 49 s.
- 2026-12-15: actionlint 1.7.12 (official image `rhysd/actionlint`, pulled once, as the brief names it) found only ShellCheck notes (SC2016 in
  the `config` job); fixed by quoting. ShellCheck 0.11.0 over all 32 tracked scripts: 12 findings at warning level (unused loop variables,
  unquoted `$(docker compose ps -q)`, a `cd` without `|| exit`, unused variables); all fixed with trivial edits, then 0 findings. The shell job
  of the CI is therefore a blocking check at level warning. 101 style and info findings (83 are SC2015) are documented and not enforced.
- 2026-12-15: CI unit job rehearsed in the tests image with the rewritten PHPUnit configuration and a sparse checkout of the pinned AVideo
  commit as `AVIDEO_ROOT`, `--fail-on-skipped`: OK, 186 tests, also with `php -n` plus only the extensions `ci.yml` installs. With a wrong
  `AVIDEO_ROOT`: 13 skipped, exit code 1 (skips cannot pass silently).
- 2026-12-15: header checks (A2) with curl and with a real Chromium (the official Playwright image of `tests/visual`, the development CA trusted inside
  that container only): see the report. `Permissions-Policy: browsing-topics=()` and the WebSocket errors to port 2053 on the pages are not
  from this work (our configuration sets no Permissions-Policy; port 2053 is not published).
- 2026-12-15: while verifying A9 it turned out that `docker-compose.yml` mounts the whole `deployment/certs` directory into the Streamer and the
  Encoder, so `ca.key` is visible inside both (mode 600, readable by root only; checked). The comment "NEVER mounted into any container" in
  `make-certs.sh` (older than this work) and the sentence I had added were wrong; both are corrected. The compose change (mount the files
  one by one) is NOT made: it is outside A9 and needs a container recreation; it is a recommendation in the report.
- 2026-12-15: acceptance run `run-all.sh 10 15 30 51 80 90` (07:33 to 07:51 UTC, 17 min): 10 PASS (82 checks, 0 failed), 15 PASS (12), 30 PASS (36),
  51 PASS (43 passed, 1 documented known limitation), 90 PASS (62); **80 FAILED (exit 255)** at step 7: the script's own signing helper
  builds `new SimulatorProvider(true, $secret)` inside the Streamer, without the environment marker, and the guard of A1 correctly refused
  it ("The payment simulator is disabled"). A genuine regression found by the acceptance run, in test tooling, not in the plugin. Fix: the
  helper passes `getenv("MH_ENV")` as third argument.
- 2026-12-15: A9 start test: `chmod 600` on the real `deployment/certs/server.key` (mode only), then `docker compose restart streamer encoder`:
  both healthy again, HTTPS answers 200 with a verified certificate, no key or SSL error in the Apache logs (Apache's master runs as root in both).
- 2026-12-15: the report-only CSP and the framing behaviour were measured in Chromium (see the report); comments in `app-common.conf.tmpl` and
  SECURITY-DESIGN 7.4 now state the measured behaviour instead of UNVERIFIED.
- 2026-12-15: CI database job rehearsed with a throw-away `mariadb:11.4` (the `docker run`, the init directory copy with `chmod 755`, the readiness
  loop and the port lookup of `ci.yml`; PHP with only the extensions of `ci.yml`, no AVideo tree, `--fail-on-skipped`): OK, 212 tests, 3569
  assertions, 8 min 32 s. (A first attempt failed only because the rehearsal loaded `mysqli` without `mysqlnd`, which the CI's package
  installs together; not an issue of the workflow.)
- 2026-12-15: acceptance re-run `run-all.sh 10 80` after the script 80 fix and the restart: 10 PASS (82), 80 PASS (208 passed, 0 failed; was 207 before
  the new `MH_ENV` assertion).

## Verification still open (all of it needs GitHub or a person)

- A real run of `ci.yml` and `codeql.yml` on GitHub, and Dependabot's first pass.
- The repository settings and branch protection listed in the report (section 4): the owner does them.
- Firefox and Safari behaviour of the new headers (only Chromium was run); signed-in pages and video playback in a browser with the new headers.

## If this work is interrupted

Nothing is half-applied: every edit is a complete file change in the working tree and nothing is committed. `docs/review-fixes/A-B-REPORT.md`
is written and complete; the stack is up with the new configuration (`docker compose ps`).
