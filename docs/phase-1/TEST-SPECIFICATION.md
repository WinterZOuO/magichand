# Phase 1 test specification

Results (counts, dates, evidence) are in `ACCEPTANCE-REPORT.md`. This document says what is tested, where, and how.

## 1. Layers and commands

| Layer | Where | Runs with | Touches |
|---|---|---|---|
| Unit | `plugin/MagicBusiness/tests/Unit/*Test.php` | `bash deployment/scripts/run-tests.sh --testsuite unit` | nothing (no DB) |
| Integration | `plugin/MagicBusiness/tests/Integration/*Test.php` | `bash deployment/scripts/run-tests.sh` | private scratch schema `mh_test_<random>` created and dropped per test by the restricted account `mh_test` (can only touch `mh_test_%`). Never the live `avideo` data |
| Acceptance | `tests/acceptance/*.sh` | `bash tests/acceptance/run-all.sh` (all) or a single script | the live stack; creates its own users, videos, orders (prefix `mhp1`) and never edits existing Phase 0 rows |

Integration tests build the services on a scratch schema that contains the real `mh_*` migrations plus minimal `users` and `videos`
tables whose columns and types are copied from the live core schema. Time is injected (`FixedClock`) so expiry, hold periods and
replay windows are deterministic. Filters: `--filter 'ClassA|ClassB'`.

**Fidelity rule learned from the first live runs.** Tests that build a `Request` directly bypass AVideo's `objects/security.php`,
which rewrites request parameters on every request (`page` and every `*_id` become integers, other names lose quotes). Two defects
of the portals were invisible to the unit and integration tests for that reason and were found by the live acceptance script.
Therefore `PortalTestCase::request()` delivers `*_id` parameters as integers like AVideo does, `Request::PAGE_PARAM` is `section`,
and `AvideoRequestFilterTest` fails if a portal ever reads a parameter name that core rewrites.

## 2. Mapping of MASTER-PROMPT section 4 to tests

U = unit class, I = integration class (names of the test methods without the `test` prefix), A = live acceptance script and section.

### Identity
| Requirement | Tests |
|---|---|
| Member registration | I `IdentityTest::EnsureMemberIsIdempotentAndOnlyForExistingUsers`, `HooksTest::SignupCreatesTheMemberRoleOnce`; A 80 section 5 (the live sign-up hook creates the role row) |
| Tutor role assignment | I `TutorServiceTest::ApplicationApprovalFlowKeepsProfileAndRoleInSync`, `AdminCreatesTutorDirectly`, `RejectionAndReapplication`, `IllegalTransitionsAndDuplicatesAreRejected`, `OnlyAdminsMayReviewAndEveryActionIsAudited`; `IdentityTest::UploadVoteFollowsTutorStatus`; A 80 sections 1, 2, S |
| Unauthorized access rejection | I `PortalAuthzTest::AnonymousVisitorsAreSentToLoginOrRefused`, `EveryPageAndActionIsRefusedToTheWrongRole`, `RolesComeFromTheDatabaseOnEveryRequest`, `PlainRequestsCannotClaimARoleOrAnIdentity`, `StateChangesNeedTheSessionBoundTokenAndTheSameOrigin`, `SuspendedTutorCanReadButChangeNothing`, `NoProductionCodeBuildsActorsOutsideTheRoleResolver`; A 80 sections 1, 5, H, S |
| Cross-tutor data isolation | I `PortalAuthzTest::TutorsCannotTouchEachOthersVideosOrPayouts`, `TutorPagesListOnlyTheTutorsOwnRecordsAndNoBuyerIdentity`, `MembersOnlySeeTheirOwnOrders`; `CatalogServiceTest::OnlyTheOwnerAndAdminsMayConfigureAVideo`; `LedgerTest::StatementShowsOnlyTheTutorsOwnAccounts`; `PayoutServiceTest::ViewsAreScopedAndInstructionsStayWithAdministrators`; A 80 sections 4, 9, 11 |

### Video access
| Requirement | Tests |
|---|---|
| Free video access | I `EntitlementServiceTest::FreeVideoIsForSignedInMembersOnly` |
| Purchased video access | I `EntitlementServiceTest::GrantFromOrderItemComputesExpiryAndIsUnique`, `PaymentSettlementTest::VerifiedSuccessSettlesTheOrderExactlyOnce`; A 80 sections 6 to 8 |
| Permanent entitlement | I `EntitlementServiceTest::PermanentPurchaseNeverExpires` |
| Expired entitlement | I `EntitlementServiceTest::TimedPurchaseExpiresExactlyAtTheConfiguredTimestamp`, `MediaGuardTest::RevocationAndExpiryTakeEffectOnTheNextRequest`, `PaymentSettlementTest::TimedPurchaseStartsAtPaymentTime` |
| Membership-based access | I `EntitlementServiceTest::MembershipTiers`, `MembershipStatesThatDoNotGrantAccess`, `PortalFlowTest::MembershipPurchaseUnlocksTierVideos`; A 80 section M |
| Revoked access | I `EntitlementServiceTest::RevokedAccessIsDeniedImmediately`, `PaymentSettlementTest::AdminRefundReversesEverything`, `PortalFlowTest::AdministratorGrantsAndRevokesVideoAccess`; A 80 section R |
| Direct playback URL authorization | I `MediaGuardTest::UnentitledMemberAnonymousAndEntitledMember`, `FreeFolderCannotUnlockAPaidFile`, `UnmappedAndMalformedRequestsAreDenied`, `OwnerAdminAndInternalCallers`, `AnotherMembersEntitlementDoesNotHelp`; U `MediaGuardCandidatesTest`; `HooksTest::MediaVerdictUsesTheMediaGuard`; A 80 sections 5b, 8, R; A 50 and 51 (hook wiring, K3 to K6) |
| Fail closed | I `EntitlementServiceTest::FailsClosedOnAnyError`, `MediaGuardTest::GuardFailsClosed`; U `PluginContractTest::PlaybackHooksFailClosedWithoutADatabase`, `FileHookFailsClosedAndTerminatesTheRequest` |

### Payments
| Requirement | Tests |
|---|---|
| Successful payment | I `PaymentSettlementTest::VerifiedSuccessSettlesTheOrderExactlyOnce`, `WebhookControllerTest::AVerifiedDeliverySettlesTheOrderOnceAndDuplicatesAreHarmless`, `StripeProviderTest::VerifiedCheckoutCompletedSettlesTheOrder`; A 80 section 7 |
| Failed payment | I `PaymentSettlementTest::FailedPaymentCanBeRetried`, `PortalFlowTest::DeclinedPaymentGrantsNothingAndCanBeRetried` |
| Duplicate callback | I `PaymentSettlementTest::DuplicateDeliveryOfTheSameEventIsAcknowledgedWithoutEffect`, `ASecondEventForAnAlreadyPaidOrderIsIgnored`, `TheSameProviderTransactionCannotSettleTwoOrders`; A 80 section 7 (replay) |
| Invalid callback signature | I `PaymentSettlementTest::BadSignaturesAreRejectedBeforeAnythingIsWritten`, `MalformedBodiesWithAValidSignatureAreRejected`, `WebhookControllerTest::BadSignaturesAndBodiesAreRejectedWithoutAnyEffect`, `ForgedDeliveriesAreThrottledPerSource`, `StripeProviderTest::StripeSignatureRules`; A 80 section 7 (unsigned, forged) |
| Refund | I `PaymentSettlementTest::AdminRefundReversesEverything`, `RefundAfterTheHoldTakesTheMoneyFromTheAvailableBalance`, `ProviderRefundEventReversesTheOrderOnce`, `RefundOfAnUnpaidOrderEventFailsAndRefundNeedsAdminAndPaidOrder`; `StripeProviderTest::ChargeRefundedEventReversesThePaidOrder`; A 80 section R |
| Duplicate settlement prevention | I `PaymentSettlementTest::NothingButPaymentServiceMarksOrdersPaid`, `BrowserReturnNeverSettlesAnOrder`, `AmountOrCurrencyMismatchIsRecordedAndDoesNotSettle`, `UnknownOrderAndProviderMismatchAreRecordedAsFailures`; `MigrationsPhase1Test::IdempotencyAnchorsAreUniqueKeys`; A 80 sections 6, 7 |
| Provider adapters | I `StripeProviderTest` (11 tests, fixtures signed with a self-generated secret); `PaymentSettlementTest::DisabledSimulatorRefusesEverything`; `PortalFlowTest::ThePaymentSimulatorDoesNotExistWhenItIsSwitchedOff` |

### Financial operations
| Requirement | Tests |
|---|---|
| Correct commission calculation | U `MoneyTest::SpecExampleHkd100At30Percent`, `RoundingIsHalfUpAndTutorGetsTheRemainder`, `BoundaryRates`, `PlatformPlusTutorAlwaysEqualsGross`; I `CommissionRulesTest` (default 30 percent, history never rewritten, tutor override), `LedgerTest::RevenueSharingFollowsOverridesAndRounding`; A 80 section 7 (3000 + 7000) |
| Tutor wallet credit | I `LedgerTest::HoldPeriodEndsExactlyAtAvailableAt`, `HoldDaysIsConfigurableAndSnapshottedPerSale`; `MaintenanceTest::MinuteJobMaturesEarningsAndIsIdempotent`; A 80 sections 9, 11 |
| Platform commission credit | I `LedgerTest::RevenueSharingFollowsOverridesAndRounding`, `PaymentSettlementTest::MembershipPurchaseIsPlatformRevenueAndUnlocksItsTier`; A 80 sections 10, M |
| Duplicate commission prevention | I `LedgerTest::PostingIsIdempotentAndRefusesKeyReuseWithDifferentContent`, `MigrationsPhase1Test::IdempotencyAnchorsAreUniqueKeys`, the duplicate-callback tests above; A 80 section 7 (one payment, one entitlement, one commission) |
| Refund ledger entries | I `PaymentSettlementTest::AdminRefundReversesEverything`, `RefundAfterTheHoldTakesTheMoneyFromTheAvailableBalance`; `LedgerTest::RefundedCommissionsNeverMature`; `PayoutServiceTest::RefundAfterAPayoutLeavesTheTutorInDebtAndBlocksNewRequests`, `RefundWhileAPayoutIsOpenKeepsTheReservationIntact`; A 80 section R |
| Payout approval, rejection, completion | I `PayoutServiceTest::ApproveProcessAndCompleteMoveTheMoneyToWithdrawn`, `RejectionAndFailureReleaseTheReservation`, `TransitionsFollowTheStateMachine`, `RepeatedRequestsCanNeverOverdrawTheBalance`, `AnAdministratorCannotReviewTheirOwnPayout`, `PaymentReferenceIsRequiredAndBounded`; A 80 sections 11, 12 |
| Ledger balance, immutability, reconciliation | I `LedgerTest::PostingMustBalanceAndBeWellFormed`, `LedgerRowsCannotBeChangedOrDeleted`, `ReconciliationIsGreenOnAnEmptyAndOnABusyLedger`, `ReconciliationDetectsInconsistencies`, `ReconciliationDetectsAPaidOrderWithoutItsLedgerEntry`; `MigrationsPhase1Test::AppendOnlyTablesRejectUpdateAndDelete`; A 80 sections 13, Z |

### Referral
| Requirement | Tests |
|---|---|
| Valid referral | I `ReferralServiceTest::ValidReferral`, `SignupHookRecordsTheReferralFromTheCookie`; `RefControllerTest::AValidCodeSetsA30DayCookieAndGoesToSignUp`, `TheCookieDrivesTheRelationshipAtSignup`; A 80 section F |
| Invalid referral | I `ReferralServiceTest::UnknownCodeRejected`, `MalformedCodeRejected`, `BadSignupCodesNeverBreakRegistration`; `RefControllerTest::BadUnknownAndOddInputsNeverSetACookieButStillReachSignUp`; A 80 section F (unknown code, no cookie) |
| Self-referral prevention | I `ReferralServiceTest::SelfReferralRejected`, `ReferralLoopsRejected` |
| Duplicate relationship prevention | I `ReferralServiceTest::SecondReferrerRejected`, `RelationshipImmutableByTrigger`; A 80 section F (second referrer 409; trigger refuses an edit) |

### Security and plumbing
U `CsrfTest`, `RedactorTest`, `ValidatorTest`, `HtmlRendererTest` (every output context escapes), `SchemaFilesTest` (naming, LF line endings, only `mh_`), `PluginContractTest`, `AvideoContractTest` (reads the REAL AVideo source of the pinned release and fails if an extension point we rely on changes), `AvideoRequestFilterTest`; I `FoundationTest` (settings, audit redaction, rate limiter), `MigrationsPhase1Test` (up, down, up; foreign keys; unique keys; seeds; triggers), `PluginInstallSqlTest`, `MaintenanceTest`, `ReportsTest`, `HooksTest`, `PortalAuthzTest`, `PortalFlowTest` (the whole workflow through the portals on a scratch schema), `WebhookControllerTest`, `RefControllerTest`.

## 3. Acceptance scripts (live stack)

- `80-phase1-workflow.sh` (new): the 13 steps of MASTER-PROMPT section 7, plus: 403 for the unentitled member and for anonymous visitors on the direct MP4 URL, invalid and duplicate webhooks, refund revokes access at once, payout approval to completion, suspended tutor, referral cookie and relationship, membership access, request hardening (CSRF, Origin, GET never writes, caching header), ledger reconciliation before, during and after, a ledger tamper probe that proves the database trigger. It signs simulator webhooks INSIDE the Streamer container, so the secret never leaves it.
- `40-upload-encode-play.sh`: upload permission boundaries, encode, playback of the owner's MP4 (range, content type, full decode); anonymous and member requests are refused; HLS segments are refused by the web server (K4). Two `KNOWN` lines remain: the HLS key route needs a paid plugin and HLS does not decode.
- `50-playback-authorization.sh`: wiring regression test of both playback hooks (probe off = the Entitlement Service decides; probe grant/deny; HLS surface).
- `51-playback-gaps.sh`: regression test of the closed gaps: K3, K4, K6 answer 403 (were `KNOWN` in Phase 0); the session verdict cache and the HLS playlist-per-session limitation stay `KNOWN`.
- `30-plugin-lifecycle.sh`: now compares the live `mh_*` tables and recorded migrations with the plugin's own SQL files; runs the whole plugin suite.
- `10`, `20`, `15` (FULL): unchanged Phase 0 regressions.
- `60-persistence.sh` (FULL): extended in Phase 1: besides users, videos and media it fingerprints the business tables (orders, payments,
  entitlements, ledger, payouts); after the restart the owner is served again, an anonymous visitor is still refused (403) and the ledger reconciles.
- `70-backup-drill.sh` (FULL): `deployment/scripts/verify-backup.sh` was extended in Phase 1: the restored copy must hold the money tables with the
  live row counts, all `mh_` tables and all append-only triggers, and the restored ledger must still refuse an edit.

## 4. Pass criteria

All unit and integration tests green on a clean run; acceptance scripts exit 0 with no FAIL; every UNVERIFIED item (live Stripe, PayPal,
HLS key endpoint) is listed in the report with the reason. A feature is not "done" until its tests pass.
