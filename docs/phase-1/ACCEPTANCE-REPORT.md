# Phase 1 - Acceptance report (member and business core)

> **Which numbers are which (note 2026-12-15).** This report is the snapshot of the Phase 1 acceptance of **2026-12-04**: the plugin suite
> had **314 tests, 4651 assertions** then, and every count below is from that day. The suite has grown since: the frontend-branding step of
> 2026-12-05 added 34 tests (**353 tests, 5063 assertions**, `docs/frontend/PROGRESS.md`) and the review fixes of 2026-12-15 added more.
> The README and `tests/README.md` quote the newest recorded run; the history is the table "Size of the plugin suite over time" in
> `tests/README.md`. The figures here are not corrected on purpose: they are what was measured at acceptance.

**Verdict: Phase 1 is accepted on the development stack with the payment simulator.** All 13 steps of MASTER-PROMPT section 7 pass
against the live stack (script 80: 207 checks, none failed), the plugin suite passes (314 tests, 4651 assertions), the 29 required
tests of MASTER-PROMPT section 4 exist and pass, and every Phase 0 regression script passes. Three things need the reader's attention:

* **UNVERIFIED:** Stripe and PayPal. No test keys were supplied and no provider account was created; the Stripe adapter (own signature
  verification) is tested with self-signed fixtures only, PayPal is a documented stub. Only the development simulator ran end to end.
* **Not delivered:** HLS delivery (owner decision D1: progressive MP4, protected by both AVideo hooks and by web-server rules),
  auto-renewing memberships, partial refunds, anonymous previews and referral commissions (section 9).
* **Known core limitation:** the watch page and API of AVideo cache the "may watch" verdict for 600 s per session. Revocation is
  immediate on the direct media URL (uncached hook), but a stale verdict can survive in an old session on the watch page (section 9).

Status words used below: **PASS** = executed and passed; **FAIL**; **BLOCKED** = cannot be executed in this environment;
**UNVERIFIED** = written and tested against fixtures, but never exercised against the real external service; **not delivered** =
deliberately outside Phase 1 (owner decision or follow-up, listed in section 9).

## 1. Method, environment, commands

* **Evidence** = the plugin's own PHPUnit suite (unit tests plus integration tests on private scratch schemas, never the live
  `avideo` data) and black-box scripts in `tests/acceptance/` run against the live stack with the development payment simulator.
  Result files are written to `tests/.results/` (gitignored, they contain no secrets) and the tables below quote them.
* **Environment (all runs of 2026-12-04):** AVideo Streamer v29.10.0 and Encoder v8.7.0 (unmodified), MariaDB 11.4, memcached 1.6, Docker Compose,
  `https://localhost:8443/`; plugin tests in a container with PHP 8.5.4 and PHPUnit 12.5.45; Docker VM about 2.8 GiB RAM and 4 CPUs.
  No AVideo core or third-party plugin file is modified (byte-for-byte check: script `15`).
* **Payments:** the only provider exercised end to end is the development simulator (a fake provider whose webhooks are signed with
  `MH_PAYSIM_SECRET`; the scripts sign them inside the Streamer container, so the secret never leaves it). No payment-provider
  account was created and no credential was entered into any provider.

| What | Command (repository root, Docker running) | Result |
|---|---|---|
| Plugin suite | `bash deployment/scripts/run-tests.sh` | **PASS**: `OK (314 tests, 4651 assertions)` |
| Complete acceptance run (scripts 10 20 30 40 50 51 80), 1163 s | `bash tests/acceptance/run-all.sh` | 6 of 7 scripts PASS; script 30 reported one FAIL (the AVideo plugin registry still recorded the previous plugin version, section 8, item 8); after AVideo's update action its re-run is **PASS** (36 passed, 0 failed) |
| Phase 1 workflow only (inside the complete run, 328 s) | `bash tests/acceptance/80-phase1-workflow.sh` | **PASS**: 207 passed, 0 failed, 0 known limitations |
| Heavy and disruptive scripts 15, 60, 70 (the `FULL=1` set) | `bash tests/acceptance/run-all.sh 30 15 70 60`, then `run-all.sh 70` twice after two test-side fixes | all **PASS** (section 7: 12, 13 and 10 checks) |

Result files (`tests/.results/`, each as `.out` console copy and `.log`): `p1-runall-1` is the complete run, `p1-runall-2` the run of
scripts 30, 15, 70 and 60, `p1-runall-3` to `-5` the re-runs of script 70 (`-5` is the passing one). Earlier runs of script 80 and what
each one found are in `PROGRESS.md` ("Live-stack runs of script 80"); run 5 (`p1-run-5.out`) was the first complete pass. The values
quoted in section 2 are those printed by the script in the complete run (run 5 printed the same ones).

## 2. The 13-step workflow of MASTER-PROMPT section 7

Script `80-phase1-workflow.sh` (section numbers in the right column are the script's own headings). All 13 steps pass.

| # | Step | Status | What was observed (live stack) | Script section |
|---|---|---|---|---|
| 1 | Administrator creates or approves a tutor | **PASS** | a registered member may not upload and is refused by the tutor portal (403); the admin portal action `create_tutor` makes the tutor APPROVED with an ACTIVE role row and writes `TUTOR_CREATED` to the audit log; a second member applies (`apply_tutor`), appears in the administrator's queue, is refused the tutor portal until the administrator approves, then opens it | 1 |
| 2 | Tutor logs in | **PASS** | in a fresh session the `userCanUpload` hook now allows the upload (it did not before the approval), the tutor dashboard shows ACTIVE, the admin portal refuses the tutor (403) | 2 |
| 3 | Tutor uploads a magic tutorial video | **PASS** | through the real Encoder with the tutor's session: `videos.id` created, encoded and active after 45 to 55 s (two runs), owned by the tutor, a progressive MP4 rendition exists, listed in the tutor portal and marked available for sale | 3 |
| 4 | Sales policy configured | **PASS** | the tutor saves HKD 100.00, permanent (stored as `10000` minor units, currency `HKD`, DRAFT), publishes it (PUBLISHED, audited); a tutor cannot change another tutor's video (404) | 4 |
| 5 | Member registers | **PASS** | through AVideo's official `signUp` API; the sign-up hook creates the MEMBER role row; the member signs in and opens the member portal; the tutor and admin portals refuse the member (403); the published video is in the catalogue. Before any payment the direct MP4 URL answers 403 to an anonymous visitor, to this member and to another member, and 206 to the owner and to the administrator; the `watch` action is refused (403) | 5, 5b |
| 6 | Member purchases a video or a membership | **PASS** | video: order PENDING `10000 HKD`, checkout redirect to the simulator page, returning from that page does not settle the order, a pending order grants nothing (403), no entitlement row, another member gets 404 for the order. Membership: the Gold plan is bought the same way (section M below) | 6, M |
| 7 | Payment is verified | **PASS** | GET refused (405); unsigned (400) and forged-signature (400) deliveries rejected; a correctly signed event with the wrong amount is recorded as `failed`, audited as `PAYMENT_MISMATCH`, the order stays PENDING with no entitlement and no commission; the genuine signed event is `processed` and the order becomes PAID; replaying it answers `duplicate`; afterwards there is exactly one payment, one entitlement and one commission | 7 |
| 8 | MagicBusiness creates the entitlement | **PASS** | exactly one entitlement per paid item (count 1, none before the genuine event); the member's page shows the access as ACTIVE | 7, 10 |
| 9 | Member can watch the authorized video | **PASS** | the entitled member gets 206 `video/mp4` on a ranged request; the full download is 402038 bytes, equal to the file on disk, and `ffprobe` reports `h264`; an anonymous visitor and another member still get 403; the `watch` action sends the member to the AVideo player, the player page loads (200) and the video is listed in "My videos" | 8 |
| 10 | Tutor receives the correct earnings allocation | **PASS** | the tutor's sales list shows the order with HKD 100.00 / platform HKD 30.00 / tutor HKD 70.00 and no buyer identity; wallet pending 7000, available 0 (the sale is inside the 7-day hold recorded in the commission snapshot); the commission is PENDING | 9 |
| 11 | Administrator can inspect the financial records | **PASS** | dashboard: platform revenue +3000, paid orders +1, owed to tutors +7000; the order page shows the payment attempt, the PROCESSED and the FAILED provider events, the commission split and the ledger line `TUTOR_PENDING +70.00`; the ledger, commission, provider-event and audit pages show the records; reconciliation is true | 10, 13 |
| 12 | Tutor can request a withdrawal | **PASS** | refused (409) while nothing is available; a second sale made with a 0-day hold matures through the maintenance job; below the minimum (HKD 50.00) 422; above the balance 409; HKD 50.00 requested: REQUESTED, available 2000, reserved 5000; another member cannot see tutor payouts (403) and the tutor cannot approve payouts (403) | 11 |
| 13 | Administrator can approve and record the payout | **PASS** | the payment cannot be recorded before approval (409); APPROVED, PROCESSING, COMPLETED with a payment reference the tutor then sees; wallet pending 7000 / available 2000 / reserved 0 / withdrawn 5000; the ledger holds the reserve and the completion entries; a completed payout is final (409); dashboard: paid out to tutors 5000, owed to tutors 9000 | 12 |

Closing criteria of MASTER-PROMPT section 7:

| Criterion | Status | Evidence |
|---|---|---|
| All financial records must be auditable | **PASS** | every financial and privileged action writes the append-only audit log (`TUTOR_CREATED`, `ORDER_PAID`, `PAYMENT_MISMATCH`, publication, refunds, payout reviews); the ledger is append-only (a database trigger refuses an UPDATE, checked live) and balanced (SQL: sum 0, no unbalanced transaction); the 8 reconciliation checks are true before the run, after the sale, after the payout, after the refund, after the membership sale and at the end |
| All video access must be authorized server-side | **PASS** | the Entitlement Service decides behind both AVideo hooks and fails closed; live: 403 for anonymous, unentitled and other members, 206 for the entitled member, 403 again on the very next request after a refund (sections 5b, 8, R, M); scripts 50 and 51 show the hook wiring and the closed bypasses. One core limitation remains, see section 9 (cached verdict of the watch page and API) |
| All three portals must enforce role-based access control | **PASS** | sections 1, 2, 5, 11 and H: each portal refuses the other roles (403), anonymous requests get 401 or a redirect to sign-in, objects of other tutors and members are 404, a suspended tutor is read-only (section S); plugin suite: `PortalAuthzTest` |

## 3. Additional checks in the same script (all PASS)

| Section | What was proved |
|---|---|
| R. Refund | a member cannot refund (403); the administrator refunds the first order in full: order REFUNDED, the buyer is refused again on the very next request (direct MP4 and `watch` action), the second buyer is unaffected (206); the commission is REVERSED (the other stays AVAILABLE), the tutor's pending earning is gone and nothing else moved, platform revenue is back to one sale, refunded orders +1, reconciliation true |
| H. Request hardening | anonymous JSON request 401 `unauthenticated`, anonymous browser request 302 to the sign-in page; POST without CSRF token, from a foreign Origin, without any Origin, and with another user's token: 403 `csrf`; a GET carrying action parameters creates no order; unknown action and unknown page 404; portal pages are never cached (`Cache-Control: no-store`); the payment page of someone else's order is 404 even for an administrator |
| S. Suspension | a suspended tutor can still open the portal (read only) but cannot change a sale policy or request a withdrawal (403); reactivation restores write access |
| F. Referrals | the member has an 8-character code; the referral link redirects to sign-up and sets a cookie that is HttpOnly and SameSite=Lax; an unknown code sets none; a registration that carries the cookie records the relationship (`SIGNUP`); the administrator finds it by code; a second referrer is refused (409); the table refuses edits (trigger); no money moves (commissions are disabled in Phase 1) |
| M. Membership | the tutor includes the video in tier 2; without the membership the direct MP4 is refused (403); the Gold plan is ordered and paid on the simulator page; tier 2, fixed term of about one month; the direct MP4 is allowed (206) without buying the video; HKD 98.00 is platform revenue, the tutor earns nothing from it; the refunded first buyer is still refused; reconciliation true |
| Z. Final state | reconciliation true at the end; the script restores `ledger.hold_days` to 7 (it set 0 for the second sale) |

## 4. Plugin suite

`bash deployment/scripts/run-tests.sh`: **`OK (314 tests, 4651 assertions)`** (PHPUnit 12.5.45, PHP 8.5.4; 12 unit and 23 integration test classes).
The same result came out of both complete acceptance runs, because script 30 calls this command as its last step.

Unit tests touch nothing; integration tests create and drop a private schema `mh_test_<random>` per test with the restricted account
`mh_test` (it can only touch schemas named `mh_test_%`), so a test run cannot change a financial record of the live database.
Time is injected, so expiry, hold periods and replay windows are deterministic. Test classes and their mapping to requirements:
`TEST-SPECIFICATION.md` section 2. `AvideoContractTest` reads the real source of the pinned AVideo release and fails if an extension
point the plugin relies on changes.

## 5. MASTER-PROMPT section 4 (required tests)

All 29 items have automated tests and pass. "Live" names the script section that shows the same behaviour on the real stack;
"-" means the live script does not repeat it (the plugin suite covers it).

| Group | Item | Status | Main plugin tests (class::method) | Live |
|---|---|---|---|---|
| Identity | Member registration | PASS | `IdentityTest::EnsureMemberIsIdempotentAndOnlyForExistingUsers`, `HooksTest::SignupCreatesTheMemberRoleOnce` | 5 |
| | Tutor role assignment | PASS | `TutorServiceTest::ApplicationApprovalFlowKeepsProfileAndRoleInSync`, `AdminCreatesTutorDirectly`, `IdentityTest::UploadVoteFollowsTutorStatus` | 1, 2, S |
| | Unauthorized access rejection | PASS | `PortalAuthzTest::EveryPageAndActionIsRefusedToTheWrongRole`, `AnonymousVisitorsAreSentToLoginOrRefused`, `PlainRequestsCannotClaimARoleOrAnIdentity` | 1, 5, 11, H |
| | Cross-tutor data isolation | PASS | `PortalAuthzTest::TutorsCannotTouchEachOthersVideosOrPayouts`, `TutorPagesListOnlyTheTutorsOwnRecordsAndNoBuyerIdentity`, `LedgerTest::StatementShowsOnlyTheTutorsOwnAccounts` | 4, 9, 11 |
| Video access | Free video access | PASS | `EntitlementServiceTest::FreeVideoIsForSignedInMembersOnly` | - (the live tutor sells paid videos) |
| | Purchased video access | PASS | `EntitlementServiceTest::GrantFromOrderItemComputesExpiryAndIsUnique`, `PaymentSettlementTest::VerifiedSuccessSettlesTheOrderExactlyOnce` | 6 to 8 |
| | Permanent entitlement | PASS | `EntitlementServiceTest::PermanentPurchaseNeverExpires` | 8 (permanent purchase) |
| | Expired entitlement | PASS | `EntitlementServiceTest::TimedPurchaseExpiresExactlyAtTheConfiguredTimestamp`, `MediaGuardTest::RevocationAndExpiryTakeEffectOnTheNextRequest` | - (needs time travel) |
| | Membership-based access | PASS | `EntitlementServiceTest::MembershipTiers`, `PortalFlowTest::MembershipPurchaseUnlocksTierVideos` | M |
| | Revoked access | PASS | `EntitlementServiceTest::RevokedAccessIsDeniedImmediately`, `PaymentSettlementTest::AdminRefundReversesEverything` | R |
| | Direct playback URL authorization | PASS | `MediaGuardTest::UnentitledMemberAnonymousAndEntitledMember`, `FreeFolderCannotUnlockAPaidFile`, `UnmappedAndMalformedRequestsAreDenied`; unit `MediaGuardCandidatesTest` | 5b, 8, R; scripts 50, 51 |
| Payments | Successful payment | PASS | `PaymentSettlementTest::VerifiedSuccessSettlesTheOrderExactlyOnce`, `StripeProviderTest::VerifiedCheckoutCompletedSettlesTheOrder` (fixture) | 7 |
| | Failed payment | PASS | `PaymentSettlementTest::FailedPaymentCanBeRetried`, `PortalFlowTest::DeclinedPaymentGrantsNothingAndCanBeRetried`; amount or currency mismatch: `AmountOrCurrencyMismatchIsRecordedAndDoesNotSettle` | 7 (amount mismatch recorded as failed) |
| | Duplicate callback | PASS | `PaymentSettlementTest::DuplicateDeliveryOfTheSameEventIsAcknowledgedWithoutEffect`, `TheSameProviderTransactionCannotSettleTwoOrders` | 7 (replay) |
| | Invalid callback signature | PASS | `PaymentSettlementTest::BadSignaturesAreRejectedBeforeAnythingIsWritten`, `WebhookControllerTest::BadSignaturesAndBodiesAreRejectedWithoutAnyEffect` | 7 (unsigned, forged) |
| | Refund | PASS | `PaymentSettlementTest::AdminRefundReversesEverything`, `ProviderRefundEventReversesTheOrderOnce` | R |
| | Duplicate settlement prevention | PASS | `PaymentSettlementTest::NothingButPaymentServiceMarksOrdersPaid`, `BrowserReturnNeverSettlesAnOrder`, `MigrationsPhase1Test::IdempotencyAnchorsAreUniqueKeys` | 6, 7 |
| Financial | Correct commission calculation | PASS | `MoneyTest::SpecExampleHkd100At30Percent`, `RoundingIsHalfUpAndTutorGetsTheRemainder`, `PlatformPlusTutorAlwaysEqualsGross`; `CommissionRulesTest`; `LedgerTest::RevenueSharingFollowsOverridesAndRounding` | 7 (3000 + 7000 = 10000) |
| | Tutor wallet credit | PASS | `LedgerTest::HoldPeriodEndsExactlyAtAvailableAt`, `MaintenanceTest::MinuteJobMaturesEarningsAndIsIdempotent` | 9, 11 |
| | Platform commission credit | PASS | `LedgerTest::RevenueSharingFollowsOverridesAndRounding`, `PaymentSettlementTest::MembershipPurchaseIsPlatformRevenueAndUnlocksItsTier` | 10, M |
| | Duplicate commission prevention | PASS | `LedgerTest::PostingIsIdempotentAndRefusesKeyReuseWithDifferentContent`, `MigrationsPhase1Test::IdempotencyAnchorsAreUniqueKeys` | 7 (one commission) |
| | Refund ledger entries | PASS | `PaymentSettlementTest::AdminRefundReversesEverything`, `RefundAfterTheHoldTakesTheMoneyFromTheAvailableBalance`, `LedgerTest::RefundedCommissionsNeverMature` | R |
| | Payout approval | PASS | `PayoutServiceTest::ApproveProcessAndCompleteMoveTheMoneyToWithdrawn`, `TransitionsFollowTheStateMachine` | 12 |
| | Payout rejection | PASS | `PayoutServiceTest::RejectionAndFailureReleaseTheReservation`, `AnAdministratorCannotReviewTheirOwnPayout` | - (live: a completed payout cannot be rejected, 409) |
| | Payout completion | PASS | `PayoutServiceTest::ApproveProcessAndCompleteMoveTheMoneyToWithdrawn`, `PaymentReferenceIsRequiredAndBounded` | 12 |
| Referral | Valid referral | PASS | `ReferralServiceTest::ValidReferral`, `SignupHookRecordsTheReferralFromTheCookie`, `RefControllerTest::AValidCodeSetsA30DayCookieAndGoesToSignUp` | F |
| | Invalid referral | PASS | `ReferralServiceTest::UnknownCodeRejected`, `MalformedCodeRejected`, `RefControllerTest::BadUnknownAndOddInputsNeverSetACookieButStillReachSignUp` | F (unknown code) |
| | Self-referral prevention | PASS | `ReferralServiceTest::SelfReferralRejected`, `ReferralLoopsRejected` | - |
| | Duplicate relationship prevention | PASS | `ReferralServiceTest::SecondReferrerRejected`, `RelationshipImmutableByTrigger` | F (409, trigger) |

"All tests must run without modifying production financial records": the plugin suite only uses its private scratch schemas. The live
script creates its own records (users, videos, orders and ledger entries whose names start with `mhp1`) in the development database,
never edits the Phase 0 rows, and restores the one setting it changes; the ledger is append-only, so those entries stay.

## 6. Reviews required after implementation (MASTER-PROMPT section 5)

| Review | Where it is documented | Evidence |
|---|---|---|
| Security | `docs/architecture/SECURITY-DESIGN.md` section 7 (controls table, status of the Phase 0 findings S1 to S13, residual risks) | plugin tests named there; live sections 5b, 7, 8, H, S, R; scripts 50, 51; secret scan: no secret value outside the two gitignored credential files |
| Database migrations | `docs/phase-1/DATABASE-DESIGN.md`, `docs/database/DATABASE-SCHEMA.md` (23 `mh_*` tables) | `MigrationsPhase1Test` (up, down, up again; append-only triggers; unique idempotency anchors; seeds), `SchemaFilesTest` (only `mh_` names, LF line endings); the live database was migrated by `migrate.php up` after a dump; script 30 compares the live tables and recorded migrations with the plugin's own SQL files and re-runs `updateScript()` and `install.sql` without effect |
| Financial calculations | `docs/phase-1/TDD.md`, `PRD.md` D6 to D8 | integer minor units; `MoneyTest` (HKD 100.00 at 30 percent is 30.00 + 70.00, half-up rounding with the remainder to the tutor, platform + tutor always equals gross), `CommissionRulesTest` (history is never rewritten), `LedgerTest` (balance, idempotency, reconciliation detects inconsistencies); live: reconciliation after every financial section and the SQL balance check |
| Permissions | `docs/phase-1/API-SPECIFICATION.md` (role per page and action) | `PortalAuthzTest` (every page and action against every role; roles re-read from the database on each request); live sections 1, 2, 5, 11, H, S |

## 7. Phase 0 regression scripts and the closed playback gaps

| Script | Result | What it checks |
|---|---|---|
| `10-stack.sh` | PASS: 35 passed, 0 failed, 1 known (cosmetic: the `Server` header still shows the OS because Ubuntu's `security.conf` overrides `ServerTokens Prod`) | the stack runs, is pinned to the recorded versions, uses persistent storage, and the public URL resolves from the host and from inside both AVideo containers |
| `20-accounts.sh` | PASS: 20 passed, 0 failed | admin login; the test member and test tutor are registered through the official `signUp` API (never the CAPTCHA form) and sign in; a throw-away member is registered, signs in and is removed again (the sign-up route works now); admin-only endpoints refuse non-admins |
| `30-plugin-lifecycle.sh` | first run 35 passed, 1 failed (registry version, section 8 item 8); re-run **PASS**: 36 passed, 0 failed | plugin installed and active; the live `mh_*` tables (23) and recorded migrations (6) equal what the plugin's own SQL files define; deactivate and activate; admin page and endpoint protected; log lines carry no secrets; runs the plugin suite as its last step |
| `40-upload-encode-play.sh` | PASS: 34 passed, 0 failed, 2 known | tutor uploads through the Encoder, the video is encoded and plays (owner's MP4: range, content type, full decode); anonymous and member requests are refused; HLS segments are refused by the web server. The `KNOWN` lines are the HLS limitations: the key route belongs to a paid plugin and HLS does not decode |
| `50-playback-authorization.sh` | PASS: 30 passed, 0 failed | wiring regression of both playback hooks (Entitlement Service decides with the dev probe off; probe grant and deny; HLS surface) |
| `51-playback-gaps.sh` | PASS: 43 passed, 0 failed, 1 known (the cached verdict) | the gaps Phase 0 recorded as `KNOWN` are closed: K3 (the bypass parameter and every way of hiding it), K6 (`?download=1`, a spoofed AVideo User-Agent, a `CDN-Host` header) all answer 403 even for a client the hook would allow (K4, the HLS segments and audio playlists, is checked by scripts 40 and 50); the cached verdict (K5) stays `KNOWN` where core serves it |
| `15-no-core-modification.sh` (FULL) | PASS: 12 passed, 0 failed | every tracked upstream file in the running containers is byte-identical to the pinned release (git blob hashes): Streamer 76327 files identical, none changed or missing; Encoder 252 of 253 identical, the one difference is the expanded `encoder-build.json` that names the pinned commit; our image layers add nothing inside the AVideo or Encoder trees |
| `60-persistence.sh` (FULL) | PASS: 13 passed, 0 failed | `docker compose down` and `up`: healthy again after 34 s; users, videos, plugin state, media checksums and, new in Phase 1, the business tables (6 orders, 8 payments, 4 entitlements, 14 ledger transactions, 34 wallet entries, 2 payouts) are identical; the owner is served the MP4 again, an anonymous visitor still gets 403, the ledger reconciles |
| `70-backup-drill.sh` (FULL) | PASS: 10 passed, 0 failed (two earlier attempts failed on test-side defects, section 8 item 9) | hot backup, then a restore into a scratch MariaDB: checksums, row counts of the key tables and, new in Phase 1, of the money tables; all 23 `mh_` tables and all 8 append-only triggers are restored and the restored ledger still refuses an edit; a restored media file equals the live file. `restore.sh` itself is not executed (it replaces live data) |

## 8. Defects found by the live acceptance run (all fixed)

These passed every plugin test and failed only behind the real AVideo, which is why the live script exists.

1. AVideo's `objects/security.php` rewrites request parameters before any plugin code runs. It turned the `page` parameter into an
   integer, so every portal page was "not found" and every form lost its return page. Fix: the parameter is `section`;
   `AvideoRequestFilterTest` fails if a portal reads a parameter name that core rewrites.
2. The same file turns every parameter whose name ends in `_id` into a PHP integer, which `Request::str()` did not accept: every admin
   and tutor action that takes an id answered "Invalid user" (HTTP 422). Fix in `Request`; the portal test helper now delivers ids as
   integers, so every portal test exercises the real shape.
3. AVideo's `.htaccess` replaces the portal's `Cache-Control: no-store` on every `.php` response. Fix in our own Apache rule
   (`deployment/streamer/apache/app-common.conf.tmpl`), not in core.
4. AVideo rate-limits sign-ups (10 per 10 minutes per IP, 2 for crawler-like User-Agents). The script uses a browser User-Agent,
   registers few fresh users, re-uses the persistent Phase 0 member as second buyer, and waits and retries; the limit was never
   lowered and the CAPTCHA never involved.
5. Restarting the Streamer leaves the Encoder (it shares the Streamer's network namespace) answering 503 until it is restarted too
   (`docker compose restart streamer encoder`); documented in the README, `DEPLOYMENT.md` and `SYSTEM-ARCHITECTURE.md`.
6. Script 51 (test side): the refusal-size check allowed 200 bytes while Apache's own 403 page is about 300 bytes (limit now
   1024); the session-verdict experiment needs one request that opens the session first, otherwise core's cache behaves
   differently from run to run.
7. Edit tools can write CRLF line endings; `SchemaFilesTest::testShippedFilesUseLfLineEndings` caught it.
8. AVideo records the version of a plugin only when an administrator runs its update action. The live site had been migrated with
   `migrate.php up`, so the registry still said 0.1.0 and script 30 reported one FAIL in the first complete run (all other checks
   passed). Section 5 of the same script runs AVideo's update action, the registry then said 0.2.0 and the re-run passed.
   `docs/phase-0/DEPLOYMENT.md` section 10 now says to run the update action after replacing the plugin files.
9. Backup drill (test side). Script 70 took "the last directory in `deployment/backups/`" by name; the hand-named dump taken before the
   Phase 1 migrations sorts after the timestamped ones, so it drilled the wrong directory (now it uses the directory that `backup.sh`
   reports). The new check that the restored ledger refuses an edit first met MariaDB error 1449 and then 1142: a trigger runs with the
   rights of its definer, the application account, which the scratch server did not have. The drill now creates that account with its
   rights, as the official image does for a real restore; the finding is documented in `DEPLOYMENT.md` section 10.
10. Script 60 (test side, found by review before it was run): it still expected the anonymous MP4 URL to answer 200, which Phase 1
   refuses on purpose; it now expects 200 for the owner and 403 for an anonymous visitor, and it also fingerprints the business tables.

Hardening made during the review: the CSRF key is derived from the site secret (`Csrf::keyFor`, closes finding S12).

## 9. UNVERIFIED, BLOCKED, not delivered, known limitations

| Item | Status | Reason, and what closes it |
|---|---|---|
| Stripe Checkout, webhooks and refunds against the real service | UNVERIFIED | no test keys were supplied (PRD D5); the adapter has its own signature verification and 11 tests with fixtures signed by a self-generated secret. Needs `MH_STRIPE_SECRET_KEY` and `MH_STRIPE_WEBHOOK_SECRET` (test mode) from the owner |
| PayPal | UNVERIFIED | documented stub only |
| Playback in a real browser | BLOCKED (carried from Phase 0) | the host does not trust the local development CA and the project does not bypass certificate warnings; delivery was proven at protocol level (status codes, ranges, content types, full download, `ffprobe` decode) |
| HLS delivery with an own key endpoint | not delivered (D1) | progressive MP4 is the delivery format; HLS playlists are authorized, HLS segments and audio playlists are refused by the web server; the ordering of the web-server rules against AVideo's `videos/.htaccess` for a future key endpoint is UNVERIFIED |
| Auto-renewing memberships (D4), partial refunds (D13), anonymous free previews (D11), referral commissions (D9) | not delivered | owner decisions or follow-ups; none is needed by the 13 steps |
| Tutor-facing "subscribers" figure, links to the portals in AVideo's menus, automatic payout transfers | not delivered | the portals are reachable by URL (`API-SPECIFICATION.md`); payouts are recorded by an administrator, as specified |
| Cached verdict of the watch page and API (K5) | known core limitation | AVideo keeps `userCanWatchVideo` answers for 600 s per session; revocation is guaranteed on the direct media hook (uncached) and the portal's `watch` action purges the cached entry; script 51 reports `KNOWN` where core serves a stale verdict |
| Refund after a payout | known limitation | the tutor's available balance becomes negative (debt) and blocks new payout requests; refunds are full only |
| Append-only triggers | known limitation | they cannot stop `TRUNCATE` or DDL by a privileged account |
| Deactivating the plugin | risk | AVideo then falls back to its native playback policy; only the Apache rules remain |
| Webhook source address | known limitation | rate limits use `REMOTE_ADDR`; behind a reverse proxy on the same host the loopback exception `MH_INTERNAL_ADDRESSES` must be revisited |
| Separate database account for the Encoder (S7), penetration test, dependency scan, CI | open | not done in Phase 0 or Phase 1 |

## 10. Questions for the owner

1. Stripe and PayPal TEST keys, to run the provider adapters against the real services (everything payment related stays UNVERIFIED for them until then).
2. Auto-renewing subscriptions (D4) and partial refunds (D13): wanted in the next phase?
3. HLS delivery with an own key endpoint (D1), and anonymous free previews (D11)?
4. Confirm the seeds: platform commission 30 percent, hold period 7 days, minimum payout HKD 50.00.
5. Which of the stock-plugin recommendations in `docs/architecture/AVIDEO-INTEGRATION.md` section 9.5 should the operator apply (nothing was deactivated, D10)?
