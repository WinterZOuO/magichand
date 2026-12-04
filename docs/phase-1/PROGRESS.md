# Phase 1 progress log (resume point)

Updated after every module. If a session is interrupted, resume from "Where things stand". Never claim a module
done without the test evidence in the "Verified" column. **State: all modules done and accepted; only follow-ups remain.**

Commands:
- plugin tests: `bash deployment/scripts/run-tests.sh` (about 4 to 10 minutes; `--filter 'A|B'` for some classes)
- stack: `docker compose up -d` (about 3.5 min to healthy from scratch; seconds if volumes exist)
- one acceptance script: `bash tests/acceptance/80-phase1-workflow.sh` (about 5 to 10 minutes; it waits for an encode)
- all acceptance scripts: `bash tests/acceptance/run-all.sh` (about 20 minutes: script 30 runs the plugin suite, script 80 encodes a clip);
  `FULL=1` adds 15, 70 and 60 (about 3 minutes more)

## Status

| # | Module | State | Verified (evidence) |
|---|---|---|---|
| 0 | Infra: Apache rules K3-K6, env flags, compose | done; Phase 1 added a `Cache-Control: no-store` rule for the portal paths (module 14) | configtest "Syntax OK"; curl matrix: bypass/download/ts/convertedMP4/spoofed UA all 403, control paths 200; script 51 |
| 1 | Specs (PRD, TDD, DATABASE-DESIGN, API-SPECIFICATION, TEST-SPECIFICATION) | done | files exist under docs/phase-1/ |
| 2 | Migrations 0002-0006 (+ .down.sql), version.json schemaVersion 6 | done; applied to the live `avideo` database by `migrate.php up` at the start of the acceptance run (pre-migration dump in `deployment/backups/`, gitignored) | MigrationsPhase1Test (up, down, up; triggers; unique keys; seeds) + SchemaFilesTest; script 80 section 0 |
| 3 | Identity and roles (RoleService, Roles, Actor) | done | IdentityTest |
| 4 | Tutor management and commission rules | done | TutorServiceTest, CommissionRulesTest |
| 5 | Video products and plans (CatalogService) | done | CatalogServiceTest |
| 6a | Entitlement Service + MediaGuard (services) | done | EntitlementServiceTest, MediaGuardTest, MediaGuardCandidatesTest |
| 6b | Plugin hooks (userCanWatchVideo, xsendfilePreVideoPlay, userCanUpload, onUserSignup) wired to the services, fail closed | done | PluginContractTest, HooksTest, AvideoContractTest |
| 7 | Orders and payments: OrderService, MembershipService, providers (simulator, Stripe own verifier, PayPal stub), PaymentService (webhook settlement, idempotency, refunds) | done; webhook endpoint `Controllers/webhook.json.php`, simulator payment page in the member portal | OrderServiceTest, PaymentSettlementTest, StripeProviderTest, WebhookControllerTest, PortalFlowTest |
| 8 | Ledger, commission allocation, maturity, reconciliation | done | LedgerTest |
| 9 | Payouts (REQUESTED, APPROVED, REJECTED, PROCESSING, COMPLETED, FAILED) | done | PayoutServiceTest |
| 10 | Referrals (ReferralService, signup hook with cookie `mh_ref`, `Controllers/ref.php`) | done | ReferralServiceTest, RefControllerTest, PortalFlowTest |
| 11 | Audit log + rate limits | done | FoundationTest |
| 11b | Maintenance (`executeEveryMinute`, `install/job.php`, `API_get_entitlement`, `API_get_reconciliation`) | done | MaintenanceTest, AvideoContractTest |
| 12 | Controllers and portals (member, tutor, admin) | done; first exercised over HTTP in module 14 (which found two real defects, see "Lessons") | PortalAuthzTest, PortalFlowTest, HtmlRendererTest, AvideoRequestFilterTest |
| 13 | Dashboards and reports (`Services/Reports.php`) | done | ReportsTest, PortalFlowTest |
| 14 | Acceptance scripts: `80-phase1-workflow.sh` (13 steps + refund, hardening, suspension, referrals, membership), scripts 40/50/51 rewritten to Phase 1 semantics, `run-all.sh` | done: `run-all.sh` (default list 10 20 30 40 50 51 80) was run complete against the live stack: 80 = 207 passed, 0 failed; 40, 50, 51 green with Phase 1 semantics; scripts 60 and 70 (FULL) extended for the business tables | `tests/.results/p1-runall-1.out` (complete run), `p1-runall-2.out` (30, 15, 70, 60), `p1-run-5.out` (first complete pass of 80) |
| 15 | Docs (acceptance report, architecture updates, README) | done | `ACCEPTANCE-REPORT.md` (13 steps, section 4 list, defects, UNVERIFIED items), SYSTEM-ARCHITECTURE / AVIDEO-INTEGRATION / SECURITY-DESIGN Phase 1 sections, DATABASE-SCHEMA, README, tests/README, DEPLOYMENT section 10 |

## Lessons from the first live runs (module 14)

These were invisible to the unit and integration tests, which build requests directly and never pass through AVideo:

1. AVideo's `objects/security.php` rewrites request parameters on EVERY request, before any plugin code runs. `page` becomes an
   integer, which destroyed the portals' page names (every page was "not found" and every POST failed the CSRF check, because the
   form's return page was lost). Fix: the page parameter is now `section` (`Request::PAGE_PARAM`); the audit filter parameter
   `entity_id` became `entity`. `AvideoRequestFilterTest` scans the portals for parameter names that core rewrites.
2. The same file turns every parameter whose name ends in `_id` into a PHP INTEGER (`users_id=12` arrives as `int 12`, empty or
   non-numeric as `0`). `Request::str()` accepted strings only, so every admin and tutor action that takes an id answered
   "Invalid user" (found by script 80: admin `create_tutor` -> HTTP 422). Fix: `Request::str()` reads an int as its decimal text
   (0 as "not given"); the portal test helper `PortalTestCase::request()` now delivers `*_id` parameters as integers, like AVideo
   does, so every portal test exercises the real shape. `AvideoRequestFilterTest::testRequestReadsIdsThatAvideoHasAlreadyTurnedIntoIntegers`.
3. AVideo's `.htaccess` runs `Header set Cache-Control "max-age=1, private, must-revalidate"` on every `.php` response, which
   replaces the `no-store` that the portal sends from PHP. Fix in our own deployment configuration (not core):
   `<LocationMatch "^/plugin/MagicBusiness/(view|Controllers)/">` with `Header set Cache-Control "no-store"` in
   `deployment/streamer/apache/app-common.conf.tmpl` (needs `docker compose restart streamer`; verified: one header, `no-store`).
4. AVideo rate-limits the sign-up API (`plugin/API/API.php::checkRateLimit`): 10 per 600 s per IP, and only 2 when the User-Agent
   looks like a crawler (curl's default does). Script 80 uses a browser-like User-Agent, registers only a few fresh users per run,
   reuses the persistent Phase 0 test member as the second buyer, and waits and retries when the limit answers
   "Rate limit exceeded". The limit is never lowered, and the CAPTCHA is never involved (the official signUp API with the API
   secret, as in Phase 0).
5. `Edit`/`Write` tools can write CRLF line endings; `SchemaFilesTest::testShippedFilesUseLfLineEndings` catches it. Check with
   `file <path>` (Git Bash `grep` hides the CR) and repair with `sed -i 's/\r$//' <path>`.
6. After `docker compose restart streamer` also run `docker compose restart encoder`: the Encoder shares the Streamer's network
   namespace and answers 503 until it is restarted (script 80 run 4).
7. AVideo records the plugin version in its `plugins` table only when an administrator runs its update action
   (`AVideoPlugin::updatePlugin`). The live site was migrated with `migrate.php up`, so script 30 reported 0.1.0 against `version.json`
   0.2.0 in the first complete run; its section 5 runs the update action and the re-run passed (`DEPLOYMENT.md` section 10 says so).
8. The backup drill (script 70) picked "the last directory by name" and met my hand-named pre-migration dump; it now uses the directory
   that `backup.sh` reports. Triggers run with the rights of their definer (the application account): a restore into a server without
   that account fails closed (error 1449 / 1142), so `verify-backup.sh` creates the account in the scratch server before the probe
   that the restored ledger still refuses an edit.

## Live-stack runs of script 80

| Run | Result | Cause of the failures |
|---|---|---|
| 1, 2 | aborted | page parameter rewritten by AVideo (lesson 1); sign-up rate limit (lesson 4) |
| 3 | 19 passed, 12 failed | `_id` parameters arrive as integers (lesson 2): tutor creation and approval refused, so no upload permission |
| 4 | 29 passed, 2 failed | the Encoder returned 503: restarting the Streamer (for the new Apache rule) left the Encoder, which shares its network namespace, attached to the dead one. Restart both (`docker compose restart streamer encoder`) |
| 5 | **207 passed, 0 failed, 0 KNOWN** | all 13 steps and the refund, hardening, suspension, referral and membership sections pass (`tests/.results/p1-run-5.out`) |
| 6 (inside `run-all.sh`) | **207 passed, 0 failed, 0 KNOWN**, 328 s | the final complete run (`tests/.results/p1-runall-1.out`) |

## Complete acceptance runs

| Run | Command | Result |
|---|---|---|
| `p1-runall-1` | `bash tests/acceptance/run-all.sh` (10 20 30 40 50 51 80), 1163 s | 10: 35 passed, 1 known; 20: 20 passed; 30: 35 passed, **1 failed** (registry version, lesson 7); 40: 34 passed, 2 known (HLS); 50: 30 passed; 51: 43 passed, 1 known (cached verdict); 80: 207 passed. PHPUnit inside script 30: `OK (314 tests, 4651 assertions)` |
| `p1-runall-2` | `bash tests/acceptance/run-all.sh 30 15 70 60` | 30: 36 passed (PHPUnit again 314 tests, 4651 assertions); 15: 12 passed (no core file modified); 60: 13 passed (down/up, business tables identical, anonymous still 403); 70: failed on test-side defects (lesson 8) |
| `p1-runall-3` to `-5` | `bash tests/acceptance/run-all.sh 70` | two more test-side fixes (lesson 8), then 70: **10 passed, 0 failed** (23 `mh_` tables, 8 triggers, money-table row counts, restored ledger refuses an edit) |

## Where things stand (nothing is left half done)

Phase 1 is complete and accepted on the development stack with the payment simulator: see `ACCEPTANCE-REPORT.md`. Nothing is in progress.
Follow-ups, in the order this log recommends (each needs an owner decision or an input that this work could not obtain):

1. Stripe (and PayPal) against the real services: the owner supplies TEST keys (`MH_STRIPE_SECRET_KEY`, `MH_STRIPE_WEBHOOK_SECRET`), then run the
   go-live checklist in `docs/phase-0/DEPLOYMENT.md` section 10 (test-mode purchase and refund, compare the ledger). Until then UNVERIFIED.
2. HLS delivery with an own key endpoint (owner decision D1), including the web-server rule ordering for it (UNVERIFIED).
3. Auto-renewing memberships (D4), partial refunds (D13), anonymous free previews (D11), referral commissions (D9).
4. Links to the three portals in AVideo's menus; a tutor-facing "subscribers" figure.
5. Production hardening that is not Phase 1 work: separate Encoder database account (S7), the stock plugin recommendations
   (`docs/architecture/AVIDEO-INTEGRATION.md` 9.5), a penetration test and a dependency scan, a `restore.sh` rehearsal on a spare host.

## Test evidence (final)

- Plugin suite, `bash deployment/scripts/run-tests.sh`: `OK (314 tests, 4651 assertions)` (PHPUnit 12.5.45, PHP 8.5.4), twice in the
  complete acceptance runs (script 30 step 7).
- Acceptance: see "Complete acceptance runs" above and `ACCEPTANCE-REPORT.md` sections 1, 2, 7.
- Earlier milestones, for the record: 308 tests before the `section` rename and the `_id` fix (one CRLF failure, repaired); the portal related
  classes passed again right after the fixes (42 tests, 1908 assertions).

## Environment notes (verified)

- Stack: db, encoder, memcached, streamer healthy; Phase 0 data intact. Live `avideo` carries migrations 0002-0006 of the plugin.
- Apache rules K3-K6 and the portal `no-store` rule are live (rendered from the bind-mounted template when the Streamer starts).
- `.env` (gitignored) validated: complete, LF only, no duplicate keys, generated secrets are 48 hex characters, Stripe keys
  intentionally empty, dev flags `MH_DEV_PAYMENT_SIMULATOR=1` and `MH_DEV_PLAYBACK_PROBE=1` (dev only; `.env.example` keeps both 0).
  No secret value occurs in any other file; acceptance scripts never print one (the simulator webhooks are signed INSIDE the
  Streamer container, so `MH_PAYSIM_SECRET` never leaves it).
- Phase 0 data in the live DB: users admin(1), mh_member(2), mh_tutor(3, canUpload=1); videos 2, 3, 7, 8 owned by user 3.
  Phase 1 acceptance creates its own rows (prefix `mhp1`) and does not edit these. The ledger is append-only, so the rows of an
  acceptance run stay in the live database (reconciliation is checked before and after each run); `ledger.hold_days` is restored
  by an EXIT trap.
- DB trigger creation needs the TRIGGER privilege (the `avideo` and `mh_test` accounts have it). With binary logging enabled and a
  non-SUPER account MariaDB also needs `log_bin_trust_function_creators=1` (document in deployment notes).
- The stock Live plugin logs "RTMP Server ... OFFLINE" when AVideo's page layout renders a portal page (no RTMP server in this
  deployment). It is harmless; recommendation in docs/architecture/AVIDEO-INTEGRATION.md.

## Decisions taken (all owner-changeable, see PRD section 3)

See `docs/phase-1/PRD.md` section 3. Technical decisions are recorded in `TDD.md` section 2. Added during implementation:
- Services trust the `Actor` they are given; the portals build every Actor from `Roles::actor()` (database-resolved roles). A static
  test limits where `new Actor(` may appear in production code.
- Payout request checks, in order: active tutor (resolved from the database), amount rules, payout instructions present, open-request
  cap, balance (locking read under the account row lock). An administrator can never review their own payout.
- Referral applications are serialised by a row lock on a settings row, so two concurrent requests cannot create a referral loop.
- GET requests never write: maturity of commissions runs from the cron hook `executeEveryMinute` or from the admin action
  `run_maintenance`.
- Portal page parameter `section` (not `page`); `*_id` parameters are integers by the time the plugin sees them.
