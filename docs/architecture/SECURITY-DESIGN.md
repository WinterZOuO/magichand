# MagicHand - Security design (Phase 0 baseline; Phase 1 review in section 7)

Scope: what is implemented and verified in Phase 0, the security-relevant findings from the code
reconnaissance, and the rules Phase 1 must follow when it adds money, entitlements and payouts.
No secret value appears in this repository's documentation; the only real secrets live in the
gitignored files named below.

## 1. Assets, actors, trust boundaries

| Asset | Where it lives | Why it matters |
|---|---|---|
| Money records (orders, ledger, payouts) | Phase 1: `mh_*` tables in the `avideo` database | integrity and auditability |
| Entitlements to paid videos | Phase 1: `mh_*`; enforced through two AVideo hooks | revenue |
| Media files | volume `streamer_videos` | revenue, tutors' IP |
| Accounts, e-mail addresses, profile data | AVideo `users` | personal data |
| Secrets | `.env`, `deployment/local-credentials.env`, `videos/configuration.php` (DB password, salts) inside the `streamer_videos` volume | everything else |

Actors: anonymous visitor, member, tutor (upload right), administrator, payment-provider webhooks (no
session), the Encoder service, and a *malicious tutor* (can edit their own videos' AVideo fields).
Boundaries: Internet -> Apache (TLS) -> AVideo PHP; Streamer <-> Encoder (same network namespace, reverse
proxy `/Encoder/`); Streamer/Encoder -> MariaDB; Streamer -> memcached (sessions).

## 2. Implemented and verified in Phase 0

| Control | Implementation | Evidence |
|---|---|---|
| Secrets out of git | `.gitignore` excludes `.env`, `.env.*`, `deployment/local-credentials.env`, `deployment/certs/`, `deployment/backups/`, `tests/.results/`, `vendor-src/`; `.env.example` holds placeholders only; `gen-secrets.sh` creates 48-hex-character random values and prints none | file review; `docs` contain no secret values |
| Least exposure | only `127.0.0.1:8443` is published (`BIND_ADDRESS`); MariaDB, memcached and the Encoder's port 8002 are not published; no directory listings (`/videos/`, `/plugin/`, `/objects/` answer 403); `videos/configuration.php`, `videos/avideo.log`, `.env` and the plugin's `.sql`/`.php` internals are not served (403); no `X-Powered-By` (`expose_php=Off`) | `10-stack.sh` ("Exposure checks") |
| TLS | Apache terminates TLS 1.2/1.3 only; dev certificate from a local CA created by `make-certs.sh` (CA trusted inside the two containers, **not** installed in any host trust store); verified from the host with `--cacert` and inside the containers without `-k` | `10-stack.sh` |
| Immutable code | AVideo/Encoder code is inside the image; only `plugin/MagicBusiness` is bind-mounted, read-only; byte comparison against upstream | `15-no-core-modification.sh` |
| Resource ceilings | `mem_limit` on every container, Encoder concurrency 1, no OOM kills | `10-stack.sh` |
| AuthN/AuthZ checks | admin-only endpoints refuse anonymous, member and tutor; member cannot upload; wrong password refused; session cookie `Secure; HttpOnly; SameSite=None` | `20-accounts.sh` |
| MagicBusiness admin surface | admin page and migrate endpoint: enabled plugin, administrator session, POST, same-origin `Origin`, session-bound CSRF token (HMAC over user id, hashed session id, expiry); every refusal tested (anonymous, member, no token, forged token, foreign origin) | `30-plugin-lifecycle.sh` |
| Log hygiene | `Services/Logger.php` writes through AVideo's `_error_log()` only after `Services/Redactor.php` (masks passwords, tokens, API keys, bearer values, URL credentials, JWTs, Stripe-style keys, Luhn-valid card numbers, sensitive array keys) | `RedactorTest`; `30` step 6 logs a probe line containing all of them and finds none in the log |
| Test isolation | the PHPUnit integration tests use a DB account that can only touch `mh_test_*` databases | `deployment/db/initdb/10-extra-databases.sh`, `30` step 7 |
| Persistence and backup | named volumes; `backup.sh` (consistent `mysqldump --single-transaction` + volume archives with SHA-256 manifest); non-destructive `verify-backup.sh` drill | `60`, `70` |

## 3. Security-relevant findings about the upstream platform

Severity is for *MagicHand's use* (paid content, money), not a general vulnerability rating. All are upstream
behaviour that cannot be removed without editing core, which this project does not do; mitigations are at the
deployment layer or in MagicBusiness. Evidence: `docs/phase-0/CODEBASE-RECONNAISSANCE.md`.

| # | Finding | Severity for MagicHand | Mitigation / owner |
|---|---|---|---|
| S1 | Static media is served without a per-request check; the file hook is skipped by `?ignoreXsendfilePreVideoPlay=1` (`view/xsendfile.php:166`) and `.ts` segments, audio playlists and thumbnails have no hook at all. | **High** for paid video | Phase 1: vhost rule refusing that parameter; MP4 through the hook; decide on signed URLs for the rest (`AVIDEO-INTEGRATION.md` section 5) |
| S2 | `view/hls.php:105` accepts client-controlled trust signals (`User-Agent` `AVideoMobileApp`/`AVideoEncoder`/..., `CDN-Host`). `?download=1` skips the hook and is gated only by the site "allow download" setting (off here). | Medium (High if downloads are enabled) | keep downloads off; refuse the pattern at the web server |
| S3 | Verdict caches: 600 s per session (`userCanWatchVideo`), 60 s anonymous (`canWatchVideoNOTLOGGED<id>`; up to 3 days for clients that `isBot()` classes as crawlers, e.g. curl's default User-Agent - code reading, `CODEBASE-RECONNAISSANCE.md` section 5). | Medium (refund/chargeback latency) | enforce revocation on the uncached file hook; purge the session cache on revocation |
| S4 | Core refusal in `view/hls.php` is HTTP 200 with a text body. | Low | rely on the hook's 403 |
| S5 | AVideo's `globalToken` is rendered into every page and is not session-bound; it is not a CSRF defence. | Medium | MagicBusiness uses its own session-bound token; admin-only AVideo endpoints are additionally guarded by AVideo's origin check |
| S6 | Password storage is `md5(whirlpool(sha1(pw)))` (+optional salt). Upstream documents it as accepted legacy. Login returns an encrypted 7-day `_user_hash_` token in `pass`; the Encoder stores such a token per uploader in `avideo_encoder.streamers.pass` (a 32-character value for the CLI-registered admin row). | Medium | MagicHand never stores AVideo passwords; protect DB dumps and backups as credential stores; password change revokes the tokens |
| S7 | One DB account (`avideo`) has all privileges on both `avideo` and `avideo_encoder`. A flaw in either app reaches both schemas. | Medium | create a separate Encoder DB user (Phase 1); consider a separate schema/user for the ledger (MariaDB cannot grant on a table-name prefix) |
| S8 | API calls accept `user` and `pass` in the query string, and Apache logs the full request line (`CustomLog /dev/stdout combined`); `Redactor` does not see Apache's log. | Medium | MagicBusiness endpoints are POST + session only; tests never put credentials in URLs; ship logs to a store with access control |
| S9 | Compose passes secrets as container environment variables (visible with `docker inspect` to anyone with Docker access). | Low in dev, Medium in production | production: Docker/Swarm secrets or a secret manager; restrict Docker access |
| S10 | Several plugins are enabled by default that need services this deployment does not run (`Live`, `Meet`, `YPTSocket`, `User_Location`). Unneeded attack surface. | Low-Medium | review and deactivate in Phase 1; effect unverified (U5) |
| S11 | `videos/configuration.php` (DB password, salts) sits in the media volume and therefore in every media backup. | Medium | encrypt backups, keep them off the host; `.env` is deliberately not in the backup |
| S12 | The CSRF HMAC key is the AVideo salt used directly. | Low | derive a purpose-specific key (`HMAC(salt, "magicbusiness-csrf-v1")`) in Phase 1 |
| S13 | The `Server:` header showed `Apache/2.4.66 (Ubuntu)`: our `ServerTokens Prod` (`/etc/apache2/conf-enabled/magichand-mpm.conf`, written by `deployment/streamer/docker-entrypoint.sh`) was overridden by Ubuntu's `security.conf` (`ServerTokens OS`), which loads later. Found by the exposure checks. | Low (cosmetic) | **Closed 2026-12-15 (review fix A2).** `ServerTokens Prod` and `ServerSignature Off` now stand at the top level of the rendered virtual host file (`deployment/streamer/apache/vhost.conf.tmpl`, mounted from the repository; `sites-enabled/` is read after `conf-enabled/`), and the `/Encoder/` proxy does not forward the Encoder's own `Server` header. `10-stack.sh` fails when the header says more than `Apache`. Section 7.4. |

## 4. Rules for Phase 1 (security requirements)

**Money**
1. Integer minor units plus a currency code for every amount; never floats (`wallet.balance` is `DOUBLE(20,10)`). Rounding is explicit and unit-tested.
2. Append-only ledger (no UPDATE/DELETE of posted entries); corrections are new entries. Every movement carries an idempotency key and the provider reference.
3. Webhooks: verify the provider signature on the **raw** body before parsing; whitelist event types; process inside one DB transaction under a named lock keyed by the provider payment id; return non-2xx on failure so the provider retries; duplicates are no-ops (pattern: `YPTWallet::processPaymentOnce`). Webhook endpoints need no AVideo session and are exempt from `autoCSRFGuard()` by name (`webhook*.json.php`).
4. Refunds and chargebacks are first-class events that reverse entitlements and ledger postings (AVideo's free plugins do **not** take credit back).
5. No card data ever touches our servers (hosted fields/Checkout only). `Redactor` masks Luhn-valid numbers as a safety net, not as a design.
6. Reconciliation job (Scheduler tick) comparing ledger totals with provider reports; alert on drift.

**Access**
7. Every controller re-checks authentication, role, ownership/tenant (a tutor sees only their own data), CSRF and input; the UI is never the control.
8. State-changing endpoints: POST only, session-bound CSRF token + same-origin check, JSON error bodies without stack traces, `Cache-Control: no-store`.
9. Entitlement checks sit behind both hooks (`userCanWatchVideo` and `xsendfilePreVideoPlay`) and fail **closed**: an exception, a missing table or an unknown video denies.
10. Authorization decisions are logged (user id, video id, verdict, rule) without personal data beyond ids; payout and refund actions are audit-logged with the acting admin.

**Operations**
11. Backups encrypted and off-host; restore drilled (`verify-backup.sh`) before every release.
12. Production: real certificate (HSTS is sent by our Apache since review fix A2, section 7.4, but only works over a trusted certificate), firewall (80/443 only), fail2ban or equivalent for `/objects/login.json.php`, separate Encoder DB user, secrets via a secret manager, log shipping with redaction of query strings.

## 5. What Phase 0 did **not** do (so nobody assumes it)

* No penetration test, no dependency/CVE scan of the upstream images (they are upstream's responsibility; upgrade path in `DEPLOYMENT.md` section 9).
* No WAF, no rate limiting beyond AVideo's own login throttling (10 attempts per 300 s on the API sign-in).
* Production TLS (public CA/ACME) and production secret management are designed, not exercised.
* In-browser verification is blocked by the local-CA certificate; no TLS warning was bypassed and no trust store was changed.

## 6. Video protection: what DRM and screen-recording protection can and cannot do

MagicHand sells video, so "protected" must be defined honestly. This is what the platform gives and what no design can give.

**What exists today (verified in Phase 0, `docs/phase-0/ACCEPTANCE-REPORT.md` section 4.6)**

* Server-side access verification per request on the watch page, embed and API (`userCanWatchVideo`) and on direct MP4 files and
  HLS playlists (`xsendfilePreVideoPlay`), with the gaps S1-S4 above. Authorization is always decided on the server.
* **No short-lived playback authorization is built into the free AVideo tree.** Media URLs are stable; the pieces the hook never
  sees (segments, audio playlists, thumbnails) are protected only by unguessable directory names. Upstream's own answer
  (token-protected video directories, plugin `SecureVideosDirectory`) is a paid plugin that is not installed (U1, UNVERIFIED).
* The Encoder's HLS output is AES-128 encrypted (`#EXT-X-KEY:METHOD=AES-128`), with the key file stored next to the video and served
  by a route that belongs to the absent paid `VideoHLS` plugin. That is transport obfuscation, **not DRM**: every client that may fetch
  the playlist and the key can decrypt and save the stream.

**What is not available**

* **DRM** (Widevine, FairPlay, PlayReady) needs CENC/CBCS packaging, a license server and a licensed content-decryption module in
  the player. Nothing in the pinned AVideo tree or Encoder implements it. Verified by a case-insensitive search (php, js, json, md)
  of `plugin/`, `objects/` and `view/` in the running Streamer and of the whole Encoder checkout: the three names occur only inside
  bundled third-party player libraries (`view/js/video-js-olderversion/video*.js` and
  `plugin/Live/view/http-streaming/videojs-http-streaming*.js`, where they identify DASH `ContentProtection` UUIDs); no PHP file
  in those directories mentions a key system, a license server, CENC/CBCS or a DRM packager, and the Encoder checkout contains
  none of the three names, CENC/CBCS, Shaka or "license server". (Directories outside those three, such as `vendor/`, were
  not searched.) Adding DRM means an external DRM provider and a different player: an owner decision, outside Phase 0 and
  Phase 1 unless required.
* **Screen-recording protection.** No website can stop an authorized viewer from recording the screen, filming it with a camera
  or capturing the decoded video. Browsers offer no reliable detection; hardware-backed DRM only raises the effort for software
  capture, and the "analog hole" always remains. A viewer who may watch a video can copy it; every control below only makes
  that harder, traceable or unlawful.
* **Forensic (per-viewer, invisible) watermarking** is not in the tree. The only overlay plugin found, `VideoLogoOverlay`
  ("Put an Logo overlay on video"), draws one static logo for everybody.

**Realistic measures for Phase 1 (design options, none implemented)**

1. Authorize every media request on the server and fail closed: both hooks plus the web-server rules for K3/K6.
2. Short-lived signed media URLs (token bound to user, video and expiry) checked in `xsendfilePreVideoPlay` and by a web-server rule for the static
   pieces. UNVERIFIED design: it must be tested against `view/xsendfile.php`/`view/hls.php` and the cache behaviour first.
3. A visible per-viewer overlay (member name or id) as a deterrent; forensic watermarking would need external tooling.
4. Rate limiting and anomaly review (one account, many networks); revoke access on abuse (revocation latency: S3).
5. Terms of use that forbid redistribution, and a takedown process. State the residual risk to tutors in the tutor agreement.

## 7. Phase 1 security review

Reviewed against MASTER-PROMPT section 3 after the implementation, with evidence from the plugin suite and from the live acceptance run
(`docs/phase-1/ACCEPTANCE-REPORT.md`). "Live" = `tests/acceptance/80-phase1-workflow.sh` unless another script is named.

### 7.1 Controls

| Requirement | Implementation | Evidence |
|---|---|---|
| Server-side authorization | `Portal::handle()` is the only path into the portals: anonymous gate, role gate from `Roles::actor()` (roles resolved from the database on every request, never from request data), object ownership checks (`ownVideo`, `orderForBuyer`, payouts scoped by the tutor id of the session), suspended tutors read-only (`beforeAction`), an administrator can never review their own payout. A static test allows `new Actor(` only in `Roles` and `ReferralService` | `PortalAuthzTest` (every page and action refused to the wrong role, plain requests cannot claim a role or identity, roles re-read per request); live sections 1, 5, 11, H, S |
| CSRF | POST only; `Origin` must equal the site origin (missing = refused); `csrf` field = HMAC bound to user id, session id and expiry, key derived from the site secret (`Csrf::keyFor`, closes S12); GET never writes | `CsrfTest`, `PortalAuthzTest::StateChangesNeedTheSessionBoundTokenAndTheSameOrigin`, `AGetRequestNeverRunsAnAction`; live H (no token, foreign Origin, no Origin, another user's token: 403 `csrf`) |
| Input validation | `Validator` and `Request` helpers; money parsed from decimal text into minor units (`Money::parseMajor`), percent into basis points; ids are positive integers | `ValidatorTest`, `MoneyTest`, `PortalFlowTest`; live 11 (below minimum 422, above balance 409) |
| SQL injection | all queries go through `Db` with placeholders, including `IN (...)` lists; dynamic `WHERE` clauses are assembled from constant fragments with placeholders (manual scan at review time: no string concatenation of request values into SQL) | scan; every integration test runs on a real MariaDB |
| XSS | `Html` renders every value through an escaping function per context (text, attribute, URL part); pages are server-rendered, no inline data in scripts | `HtmlRendererTest` (8 tests), `PortalFlowTest::WebPagesRenderAndEscapeUserText` |
| Session handling | AVideo's session; cookies are `Secure; HttpOnly`; the portal never reads credentials; the referral cookie is `HttpOnly; SameSite=Lax` | live F (cookie attributes) |
| Payment webhook verification | HMAC over the raw body with a timestamp window; verification happens before parsing; constant-time compare; secrets only from the environment | `PaymentSettlementTest`, `StripeProviderTest::StripeSignatureRules`, `WebhookControllerTest`; live 7 |
| Idempotent financial operations | unique event id claimed inside the settlement transaction, order row locked, unique anchors (`mh_orders(provider, payment_txn_id)`, `mh_commissions(order_item_id)`, `mh_ledger_txns(txn_key)`, ...), txn keys `sale:`, `refund:`, `mature:`, `payout:<id>:reserve|release|complete` | `PaymentSettlementTest` (duplicates, replays, same transaction on two orders), `LedgerTest::PostingIsIdempotentAndRefusesKeyReuseWithDifferentContent`, `MigrationsPhase1Test`; live 7 (one payment, one entitlement, one commission) |
| Ledger invariants | transactions balance to zero, accounts per currency, append-only (service API has no update or delete, plus DB triggers), commission snapshots, balances derived by `SUM`; reconciliation has 8 checks (each transaction balances with its declared line count; all lines sum to zero; net cash equals the paid orders; every paid or refunded item has a commission snapshot and a sale entry; items add up to the order total and each split to its item; per tutor: pending equals the commissions in their hold period; pending + available + reserved + withdrawn equals earnings not refunded; reserved equals open payouts and withdrawn equals completed payouts) | `LedgerTest` (12), `MigrationsPhase1Test::AppendOnlyTablesRejectUpdateAndDelete`; live 13 and Z (reconciliation green before, during and after; a no-op `UPDATE` on a ledger line is refused by the trigger) |
| Audit logging | every state change and every refusal that matters (`PAYMENT_MISMATCH`, role changes, payout reviews, refunds, commission changes) writes `mh_audit_logs` (append-only) with actor, IP and redacted details; payout instructions never enter the log | `FoundationTest::AuditLogRedactsSecretsAndPayoutInstructions`; live 1, 4, 10 |
| Rate limiting | fixed-window counters in `mh_rate_limits`: all portal writes 120 per minute per user; checkout 10 per minute; payout requests 5 per hour (every attempt counts); tutor applications 3 per day; referral 10 per hour; refunds 20 per hour; payout reviews 100 per hour; role changes 10 per hour; webhook 600 per minute and 20 failed verifications per minute per source; the referral link; the entitlement API | `PortalAuthzTest::WritesAreRateLimitedPerUser`, `CheckoutCreationIsRateLimitedSeparately`, `WebhookControllerTest::ForgedDeliveriesAreThrottledPerSource`, `RefControllerTest::TheLinkIsRateLimitedWithoutBreakingTheVisitor` |
| Restricted financial records | a tutor sees only own sales (no buyer identity), earnings, wallet, payouts; payout instructions are visible to the tutor who wrote them (own profile) and to administrators, and the tutor's payout list does not repeat the snapshot; administrators see everything | `PortalAuthzTest::TutorPagesListOnlyTheTutorsOwnRecordsAndNoBuyerIdentity`, `TutorsCannotTouchEachOthersVideosOrPayouts`; live 9, 11, 12 |
| No secrets exposed | secrets only in the gitignored `.env`; webhook and error answers contain no secret, SQL or stack trace (`internal` is generic); the acceptance scripts sign simulator webhooks inside the container; `Redactor` masks values of secret-like keys (passwords, tokens, signatures, cookies, payout instructions) and card-like numbers in logs | `RedactorTest`, `WebhookControllerTest::InternalFailuresAreReportedAsRetryableWithoutDetails`, `PortalAuthzTest::HtmlFailuresAreRenderedPagesNotStackTraces` |
| Video protection | Entitlement Service behind both playback hooks, fail closed; web-server rules K3 to K6; revocation on the uncached file hook; see section 6 for what DRM cannot do | scripts `50`, `51`, live 5b, 8, R |

### 7.2 Status of the Phase 0 findings

| # | Status after Phase 1 |
|---|---|
| S1 | **closed** for media (K3, K4): bypass parameter and static segments refused at the web server; thumbnails stay public on purpose; HLS not delivered (own key endpoint is a follow-up) |
| S2 | **closed** on media routes: AVideo User-Agents and `CDN-Host` are honoured only from the loopback address; `download` and friends refused |
| S3 | **mitigated**: revocation enforced on the uncached file hook; the page/API verdict cache of core remains (portal `watch` purges it) |
| S4 | not relevant any more: our hook answers a real 403 first |
| S5, S12 | **closed**: own session-bound token with a derived key |
| S6, S9, S11 | unchanged (upstream or deployment items; see section 3) |
| S13 | **closed** 2026-12-15 (review fix A2, section 7.4) |
| S7 | open: a separate Encoder database account is still to do |
| S8 | the portals and the webhook never take credentials in URLs; Apache's request-line log is unchanged |
| S10 | recommendations in `AVIDEO-INTEGRATION.md` 9.5 (nothing deactivated, owner decision 10) |

### 7.3 Residual risks and limits (so nobody assumes more)

* Payment providers: Stripe and PayPal are UNVERIFIED against the live services (no keys supplied, no account created); the simulator
  and the playback probe exist only with `MH_ENV=development` AND their own flag (`MH_DEV_PAYMENT_SIMULATOR=1`, `MH_DEV_PLAYBACK_PROBE=1`). `MH_ENV`
  unset or any other value than the exact word `development` means production, where both refuse to start (one warning in the log, no secret in it),
  whatever the flags say. `gen-secrets.sh` writes `MH_ENV=development` explicitly for a development `.env`; `gen-secrets.sh --production` writes
  `MH_ENV=production` with both flags 0; `.env.example` and `docker-compose.yml` default to production. Checked by `DevFeatureGuardTest`,
  `PluginContractTest::testProbeIsRefusedWithoutTheDevelopmentMarkerEvenWhenTheFlagIsSet`, `PaymentSettlementTest::testTheSimulatorIsRefusedWithoutTheDevelopmentMarkerEvenWithItsFlagAndAValidSignature`
  and `PortalFlowTest::testThePaymentSimulatorDoesNotExistWhenItIsSwitchedOff`.
* Refunds are full refunds only; a refund after a payout leaves the tutor with a negative available balance (debt) that blocks new payout requests.
* Append-only triggers cannot stop `TRUNCATE` or DDL by a privileged account; they need the `TRIGGER` privilege. They run with the rights
  of their definer (the application account), so a restore into a server without that account fails closed: every write to the
  append-only tables errors (1449 or 1142) until the account exists. The restore drill (`70-backup-drill.sh`) proves that the triggers
  come back and still refuse an edit.
* Webhook IP throttling uses `REMOTE_ADDR`; behind a reverse proxy on the same host the loopback exception for internal callers (`MH_INTERNAL_ADDRESSES`) must be revisited.
* The webhook endpoint creates an AVideo session per call (AVideo bootstraps it); harmless but noisy.
* If the plugin is deactivated, its hooks vanish and AVideo's native policy applies (only the Apache rules remain).
* HTML form posts that fail lose the typed input (the JSON mode reports field errors); portal navigation links in AVideo's menus are not added.
* Screen recording and DRM: unchanged from section 6; the tutor agreement must state the residual risk.
* No penetration test and no dependency scan were run.

### 7.4 Response headers and the Server header (review fix A2, 2026-12-15)

Set by OUR Apache configuration (`deployment/streamer/apache/vhost.conf.tmpl` and `app-common.conf.tmpl`); no AVideo file is edited. AVideo itself
sets none of these globally (a few single endpoints set one for themselves: the installer `install/index.php` sends `X-Frame-Options: DENY`, the
`CustomizeAdvanced` endpoint `localEncoderLogin.json.php` sends `Referrer-Policy: no-referrer`; found by reading the source in `vendor-src/AVideo`). All are sent with `Header always`, so errors, redirects and
the 403 answers of the media rules carry them too. `bash tests/acceptance/10-stack.sh` checks them on six paths and on the internal HTTP host.

| Header | Value | Why / limit |
|---|---|---|
| `Server` | `Apache` | no version, no OS; error pages carry no signature. The Encoder's own Apache answers `Server: Apache/2.4.71 (Debian)` (measured 2026-12-15 from inside the shared network namespace); the proxy would pass that on, so the `/Encoder/` location removes it and the public header is `Apache` there too |
| `Strict-Transport-Security` | `max-age=31536000` | HTTPS virtual host only. No `includeSubDomains`, no `preload`: those are decisions for the owner of the domain. **Browsers apply it only when they trust the certificate**: with the untrusted development CA it has no effect; with a trusted one it is remembered per host name, NOT per port, so on a development machine whose browser trusts the dev CA, `localhost` stays HTTPS-only for a year (other local HTTP servers on `localhost` would be redirected; clear it in the browser's HSTS settings). Browser behaviour: UNVERIFIED here, no browser was run |
| `X-Content-Type-Options` | `nosniff` | a browser must not guess the type of a script or style sheet. `10-stack.sh` fetches every same-origin script and style sheet of `/`, `/user` and `/Encoder/` and checks the Content-Type, because a wrong type would now be refused |
| `X-Frame-Options` | `SAMEORIGIN` | the site and the same-origin Encoder may frame themselves, other sites may not (clickjacking). Trade-off: AVideo's embed code (an iframe of `/videoEmbeded/...`) no longer works on OTHER sites; to allow it, remove the header for that location |
| `Referrer-Policy` | `strict-origin-when-cross-origin` | other sites get the origin only. The one AVideo endpoint that sets `no-referrer` for itself ends up with both values (the browser uses the last it knows) |
| `Content-Security-Policy-Report-Only` | `frame-ancestors 'self'; base-uri 'self'; object-src 'none'` | **report only: nothing is blocked**, violations show in the browser console. Chromium (Playwright 1.65.2 image, 2026-12-15) logs a `frame-ancestors` violation of the report-only policy and takes no action; the framing protection is `X-Frame-Options`, which that Chromium obeyed: a page of another origin got an error page instead of the site in its iframe, a same-origin frame worked. Other browsers: UNVERIFIED |

Making the policy enforcing (rename the header to `Content-Security-Policy`) is a step for the owner, after browsing the site, the three portals, the
upload page and the Encoder with the browser console open and seeing no violation (`base-uri` can break when the site is opened under another host name than
`PUBLIC_HOST`). A script policy (`script-src`) is not attempted: AVideo relies on inline scripts, so it would need nonces in core files.
Browser check (Chromium of the Playwright 1.65.2 image, 2026-12-15, public pages only, no account): `/`, `/user`, `/Encoder/` and the member portal URL answered 200 and logged no console message about MIME type, framing, CSP or HSTS; the site could frame itself, another origin could not. Not exercised in a browser: signed-in pages and video playback (curl checked the headers and the sub-resource types there).

After changing the templates run `docker compose up -d` (the virtual host file is rendered when the Streamer starts) and `docker compose restart encoder` if the Encoder answers 503.
