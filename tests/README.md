# Tests

Two layers, one command each.

| What | Command | Needs |
|---|---|---|
| **Plugin unit + DB integration tests** (PHPUnit 12.5, PHP 8.5, in a throw-away container) | `bash deployment/scripts/run-tests.sh` | built images; the `db` service (started automatically) |
| Unit tests only (no database) | `bash deployment/scripts/run-tests.sh --testsuite unit` | built images |
| **Acceptance run** (Phase 0 regressions + the Phase 1 workflow) against the live stack (curl/FFmpeg black-box checks, evidence log) | `bash tests/acceptance/run-all.sh` | stack up (`docker compose up -d`) |
| Acceptance run including the heavy / disruptive scripts | `FULL=1 bash tests/acceptance/run-all.sh` | same; restarts the stack at the end |
| **Screenshots** of the live site (1440 and 390 px wide) with the official Playwright image | `bash tests/visual/run-capture.sh before` / `after` | stack up; Docker; the first run builds the local tooling image (official Playwright image, about 2 GB, plus two small packages) |

## Plugin tests
* Location: `plugin/MagicBusiness/tests/` (`Unit/`, `Integration/`, `stubs/`, `bootstrap.php`); configuration: `tests/phpunit.xml.dist`. Expected result today: `OK (353 tests, 5063 assertions)` (about 8 minutes; the frontend-branding step added 34 tests).
* The runner image `magichand/avideo-tests` = the Streamer image + a locked PHPUnit 12.5 installed in `/opt/phpunit` from `deployment/tests/composer.lock`. (AVideo's own `vendor/phpunit` is unusable: a `.gitignore` pattern removes a PHPUnit source file.)
* **Safety:** integration tests connect as the restricted DB user `mh_test`, which can only create/use/drop databases named `mh_test_*` (see `deployment/db/initdb/10-extra-databases.sh`). Each test creates its own random scratch schema and drops it. The real `avideo` / `avideo_encoder` databases are unreachable, so no test can modify real records.
* `AvideoContractTest` reads the REAL AVideo source of the pinned release and fails if an extension point MagicBusiness relies on (plugin base class, `userCanWatchVideo` aggregator, `xsendfilePreVideoPlay` call sites, API dispatch naming) changes. Run it after every AVideo upgrade.
* Integration tests that touch a portal build the request through `PortalTestCase::request()`, which delivers parameters the way AVideo does (`*_id` as integers; see `AvideoRequestFilterTest`). Add new tests next to these: pure logic in `Unit/`, anything touching MariaDB extends `DbTestCase` or `CommerceTestCase` (`Integration/`). Every shipped file must have LF line endings (`SchemaFilesTest`); check with `file <path>` after using an editor that writes CRLF.

## Acceptance scripts (`tests/acceptance/`)
Black-box checks against `https://localhost:8443` that produce the evidence in `docs/phase-0/ACCEPTANCE-REPORT.md`.
They read secrets from `.env` and `deployment/local-credentials.env` but never print them. Output goes to `tests/.results/` (gitignored).
Each script can be run alone (`bash tests/acceptance/<script>`); `run-all.sh` runs them in order into one log
(`tests/.results/acceptance-<UTC>.log`) and prints a table. `KNOWN` lines are documented upstream limitations, not failures.

| Script | Proves | Time |
|---|---|---|
| `10-stack.sh` | services healthy, no OOM, pinned versions == image labels == checkouts, HTTPS over the local CA from host and both containers (no `-k`), Encoder same-origin and registered, named volumes, only `plugin/MagicBusiness` bind-mounted into the AVideo tree, cron, exposure checks | ~2.5 min |
| `15-no-core-modification.sh` (FULL) | every tracked upstream file in the running containers is byte-identical to the pinned checkout (git blob hashes) | ~4 min |
| `20-accounts.sh` | admin login, test member/tutor registration (secret-authenticated API; CAPTCHA never bypassed) and login, role flags, a fresh throw-away member is registered, logs in and is removed again (proves the sign-up route works now), admin-only endpoints refuse non-admins | ~1.5 min |
| `30-plugin-lifecycle.sh` | MagicBusiness registered/active, config JSON, the live `mh_` tables and recorded migrations equal what the plugin's own SQL files define, only `mh_` tables beyond AVideo's, migrations idempotent, admin page + CSRF/origin checks, deactivate/reactivate, update/database scripts, log redaction, runs `run-tests.sh` | ~7 min |
| `40-upload-encode-play.sh` | negative upload checks, tutor uploads MP4 and HLS, Encoder processes in the background, owner playback: ranges, content types, FFmpeg decode; anonymous and member requests are refused (403); HLS segments refused by the web server; two `KNOWN` HLS limitations | ~2 min with fixtures re-used (`FORCE_UPLOAD=1`: ~8 min) |
| `50-playback-authorization.sh` | wiring regression test of both playback hooks with the Entitlement Service (probe off) and the development probe (grant / deny), direct MP4, HLS surface | ~2 min |
| `51-playback-gaps.sh` | regression test of the closed Phase 0 gaps K3, K4, K6 (all must answer 403) and of the verdict-cache limitation (`KNOWN` when core serves a stale verdict) | ~3.5 min |
| `80-phase1-workflow.sh` | **Phase 1**: the 13-step workflow over HTTP through the portals (admin creates and approves tutors, tutor uploads and sells, member buys on the simulator, signed webhooks incl. invalid, duplicate and wrong-amount, entitlement, earnings, admin inspection, withdrawal, payout approval and completion), refund revokes access, request hardening, suspension, referral cookie, membership access, ledger reconciliation; signs webhooks inside the Streamer container; restores the settings it changes; after the upload it waits for the MP4 file as well as for the status "active" (see the timing note below) | ~6-8 min |
| `90-branding.sh` | **Frontend branding**: `apply-branding.sh` is idempotent (second run: 0 changes) and `check` agrees; the logo, favicon, title and Gallery/CustomizeAdvanced/MobileManager options hold the planned values; every page head carries exactly one `mh-theme` stylesheet link (no other plugin link added) and the footer replaces the stock one; the manifest shows the MagicHand name and colours; the three portals answer with `Cache-Control: no-store`, brand markup, CSRF tokens, role-dependent sidebar links and a JSON mode, and a member is refused the admin portal; the kill switch (`branding.php theme-off`) removes the link and the footer and `theme-on` restores them | ~2 min |
| `60-persistence.sh` (FULL) | `docker compose down` + `up`: same DB state (Phase 1: including orders, payments, entitlements, ledger and payouts), same media bytes, same volumes; the owner is served again, an anonymous visitor is still refused, the ledger reconciles | ~5 min (the stack needs 203 s to become healthy again) |
| `70-backup-drill.sh` (FULL) | `backup.sh`, then non-destructive restore drill into a scratch MariaDB (`verify-backup.sh`; Phase 1: also the money tables, the `mh_` tables and the append-only triggers, which must still refuse an edit in the restored copy; the scratch start is retried up to 3 times because the MariaDB image gives up after 30 s on a busy Docker VM) | ~2.5 min idle, 5 min or more when the VM is busy |

Fixtures: `40` leaves two tutor-owned videos titled `MH Acceptance MP4 ...` / `MH Acceptance HLS ...` (ids in `tests/.results/fixtures.env`) that `50`, `51`, `60` re-use; `FORCE_UPLOAD=1` uploads new ones (the older ones are not deleted automatically; delete them as the tutor through `objects/videoDelete.json.php` or the AVideo UI). `run-all.sh` prints the elapsed time of every script in its summary table. The probe settings and the `only_for_paid` flag changed by `50`/`51` are restored on exit.

Timing note (upload to playable): AVideo marks an uploaded video `active` and then runs its `clearCache()`, whose last step asks the Live plugin's stats service. This stack has no streaming
server, so that call waits for its 4-second timeout (and a host whose DNS is slow to answer for unknown names makes it take exactly that long): the Encoder's MP4 is in place about 4 seconds AFTER
the status turns `a`. A script that reads a video's file list must wait for the file as well as for the status; `80` does (seen failing without it: 197 passed, 10 failed, all from the missing file).
`40` lists the files right after the status in the same way; it was not changed (it re-uses the fixtures that already exist) and is UNVERIFIED for a fresh upload on such a host.

## Visual evidence (`tests/visual/`)
Not a pass/fail suite: a repeatable way to LOOK at the site. `bash tests/visual/run-capture.sh before|after` starts a throw-away container of the local tooling image
(`tests/visual/Dockerfile`: the OFFICIAL `mcr.microsoft.com/playwright` image of a pinned tag + `libnss3-tools` + the matching Playwright library; built once, locally) on the stack's Docker network,
trusts the development CA (`deployment/certs/ca.crt`) inside that container only, signs in as the test member, tutor and administrator, and writes PNG files to `docs/frontend/screenshots/<phase>/`
(`desktop-*` 1440 px wide, `mobile-*` 390 px wide): home page signed out, a watch page, the sidebar for each role, and a dashboard plus one list page for each portal.
Passwords are passed to the container by name (never on a command line, never written to a file or a picture); a request for a subset: `ONLY=06-member-dashboard VIEWPORTS=desktop`.
The script refuses to start while a PHPUnit container runs (the Docker VM has about 2.8 GiB). Chromium in the image cannot decode H.264, so a video player may show its error state in a picture.
`bash deployment/scripts/build-brand-assets.sh` uses the same image to render the logo and favicon files from `docs/brand/*.svg`.
