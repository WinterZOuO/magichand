# Phase 1 technical design

## 1. Architecture

```
Browser --HTTPS--> Apache (mod_rewrite media rules, deployment/streamer/apache/app-common.conf.tmpl)
                     |-- AVideo core (unmodified) --hooks--> MagicBusiness.php (userCanWatchVideo, xsendfilePreVideoPlay,
                     |                                        userCanUpload, onUserSignup, executeEveryMinute)
                     |-- /plugin/MagicBusiness/view/{admin,tutor,member}/index.php   (portals, server-rendered)
                     |-- /plugin/MagicBusiness/Controllers/*.php                     (webhook, simulator, return)
                     `-- Services/*  (pure PHP + mysqli, no AVideo static calls except in the *Gateway adapters)
MariaDB: avideo.mh_* tables (plugin-owned) next to untouched core tables.
```

Layering (dependencies point down only):
1. `Portal/Controllers` (HTTP): authentication, CSRF/origin, role gate, input parsing, rendering. No SQL, no money maths.
2. `Services` (domain): `RoleService`, `TutorService`, `CatalogService`, `EntitlementService`, `MediaGuard`, `OrderService`, `PaymentService`, `Ledger`, `CommissionService`, `MaturityService`, `PayoutService`, `ReferralService`, `Reconciliation`, `DashboardService`, `AuditLog`, `RateLimiter`, `Settings`.
3. `Services\Db` (prepared-statement wrapper over `mysqli`, nested transactions via depth counter), `Clock`, `Money`, `Validator`.
4. Adapters to AVideo: `AvideoGateway` (read `users`/`videos` rows, admin flag) and `Services\Payments\*` (providers). Everything else is testable without AVideo.

All services receive their collaborators in the constructor (`Container` builds the production wiring from `$global['mysqli']`; tests build services on a scratch schema with a `FixedClock`).

## 2. Technical decisions

| # | Decision | Reason |
|---|---|---|
| T1 | Own Stripe signature verification (`t=,v1=` HMAC-SHA256 over `t.payload`, 300 s tolerance, constant-time compare) instead of StripeYPT | StripeYPT's webhook is wallet-centric and uses global static state; cannot be wrapped without modification. Verifier cross-checked once against the vendored stripe-php `Webhook::constructEvent` (see ACCEPTANCE-REPORT) |
| T2 | Idempotency by claim-row: `INSERT mh_payment_events` (unique provider+event id) inside the settlement transaction, then `SELECT .. FOR UPDATE` on the order | Duplicate or concurrent deliveries block on the unique key and then see "already processed"; a crash rolls everything back so a retry settles exactly once |
| T3 | Balances are derived (`SUM(amount)`), never cached | No second balance to drift (spec 1.6); account row lock serialises payout requests |
| T4 | Append-only enforced twice: no update/delete API in services, plus DB triggers | Defence in depth for "immutable ledger entry" |
| T5 | No FK to AVideo tables | Core deletes must not be blocked or cascade into financial history |
| T6 | Entitlement decision is a pure function of DB rows and an injected clock | Time travel in tests for expiry |
| T7 | Hooks never throw: any exception while deciding = deny + error log | Fail closed (D2) |
| T8 | Portal pages are plain server-rendered PHP using AVideo's `Page` layout when available | No front-end build chain, no duplicated auth |
| T9 | CSRF: existing session-bound `Csrf` token plus `Origin` check on every POST. Webhooks use signatures instead (no session) | Phase 0 design reused |
| T10 | Time-limited entitlements start at settlement time (`paid_at`), not at order creation | The member must not lose days waiting for the webhook |

## 3. Key flows

### 3.1 Purchase and settlement
1. Member POSTs `buy` (item type + id, CSRF). `OrderService::create` validates (product PUBLISHED, owner tutor ACTIVE or admin-owned, not already entitled, plan ACTIVE and price > 0), snapshots price/title/policy into `mh_orders` + `mh_order_items` (status PENDING), reusing an identical PENDING order of the same member created in the last 30 minutes.
2. `PaymentService::startCheckout(order, provider)` creates `mh_payments` (CHARGE, PENDING) and asks the provider for a checkout URL. Simulator: a page of the member portal (`view/member/index.php?section=simulator&order_no=...`, action `simulate`). Stripe: Checkout Session (UNVERIFIED live).
3. The member returns to `checkout_return`. This page only READS the order status and tells the member "processing" or "paid". It never writes.
4. The provider (or the simulator page acting as provider) POSTs the webhook. `PaymentService::handleWebhook(provider, rawBody, headers, ip)`:
   rate-limit invalid attempts -> `provider->verify()` (signature, tolerance) -> normalised `ProviderEvent` -> `Db::transaction`: insert event claim (duplicate = acknowledge, no effect) -> lock order -> check amount and currency vs order -> state machine (PENDING|FAILED|CANCELLED -> PAID on success; PENDING -> FAILED on failure; PAID -> REFUNDED on refund) -> on PAID: payment SUCCEEDED, for each item grant entitlement or membership, `CommissionService::allocate` (snapshot) and `Ledger::post(sale)` -> audit -> commit.
5. Any exception rolls back the whole transaction and returns HTTP 500 so the provider retries (safe by T2).

### 3.2 Entitlement decision (`EntitlementService::decide`)
Inputs: user id (0 = anonymous), video id, now. Output: `Decision{allowed, reason, expiresAt}`.
Reasons: OWNER, ADMIN, FREE, PURCHASE_PERMANENT, PURCHASE_TIMED, MEMBERSHIP, ADMIN_GRANT; denials ANONYMOUS, NO_PRODUCT, NOT_PUBLISHED, NO_ENTITLEMENT, EXPIRED, REVOKED, ERROR.
Order: owner/admin (always, even for DRAFT) -> product must exist and be PUBLISHED -> free flag (needs a signed-in user) -> best active entitlement (latest expiry; permanent wins) -> membership tier -> deny with the most informative reason.

### 3.3 Direct media (`MediaGuard`, called from `xsendfilePreVideoPlay`)
Sources of video identity in one request: query `file`, `folder`, `videoDirectory`, and the first path segment under `/videos/` of `REQUEST_URI`. Each is reduced to a candidate filename (strip resolution suffix and extension, reject traversal). All candidates that map to a `videos` row must be authorised; if none maps, deny. Internal callers (loopback address AND AVideo self User-Agent) pass (the Encoder and AVideo's own self-requests). Deny = HTTP 403 plain text and `exit` (core treats a returned string as output, so denial must terminate).
This closes the Phase 0 flaw where the first mappable candidate won (a free `folder` could unlock a paid `file`).

### 3.4 Web-server rules (K3-K6)
`deployment/streamer/apache/app-common.conf.tmpl` (mod_rewrite, server context, runs before AVideo's `.htaccess` and again after its internal rewrite):
- K3 `?ignoreXsendfilePreVideoPlay=` and K6 `?download=`, `cacheDownload`, `forceIndex`, `playHLSasMP4` on media routes: 403.
- Query strings with characters outside `[A-Za-z0-9_=&./-]` on media routes: 403 (blocks parameter-name obfuscation).
- K6 trust shortcuts: an AVideo-component User-Agent or a `CDN-Host` header from a non-loopback address on media routes: 403.
- K4 media files that core does not route through PHP (`.ts`, `.m4s`, audio-track playlists, sub-directory files, `convertedMP4`, upper-case extensions): 403. Thumbnails stay public (catalogue previews).
- K5 (cached verdicts): MP4 delivery is uncached, so revocation is immediate. The page/API verdict cache (600 s per session) cannot be removed; after a purchase we purge the current session's cache entry (`ObjectYPT::deleteSessionCache`).
Consequence of D1: HLS playback is not available (segments are blocked). The publication check requires a progressive MP4.

### 3.5 Refund
Admin POST `refund` -> `PaymentService::refund(order)`: provider refund (simulator: signed refund event posted to our own webhook; Stripe: refund API, state change on the webhook) -> the webhook handler performs the state change in a transaction: order REFUNDED, payment rows, entitlements/memberships REVOKED, commission REVERSED, ledger `refund:<item>`. A provider-initiated refund takes the same path.

### 3.6 Maturity and payouts
`MaturityService::run(now)` (called by `MagicBusiness::executeEveryMinute` and `install/job.php maturity`): for each PENDING commission with `available_at <= now` (batches of 200, one transaction each, row lock, recheck) post `mature:<id>` and mark AVAILABLE. `PayoutService`: transitions REQUESTED->APPROVED|REJECTED, APPROVED->PROCESSING|COMPLETED|REJECTED, PROCESSING->COMPLETED|FAILED; request and release/complete post ledger entries under the tutor's account lock.

## 4. Authorization model

`RoleService::resolve(userId)` -> {isAdmin, isActiveTutor, isSuspendedTutor, isMember}. Portal front controllers call `Guard::requireRole()` before any output; each POST action additionally calls `Guard::requirePost()` (method, Origin, CSRF). Tutor queries always take the tutor id from the session and add it to the `WHERE` clause; tutor routes never accept a user id parameter. Admin-only actions are separate action names checked against `isAdmin`.

## 5. Failure handling

DB or provider errors never leak details to the browser (generic message + log with `Redactor`). Webhook endpoint returns 400 (bad signature or payload), 429 (rate limit), 200 (processed or duplicate), 500 (retryable failure). Hooks return deny on any `Throwable`.

## 6. Follow-ups (not in Phase 1)

HLS with an own key endpoint (K2), auto-renewing subscriptions, partial refunds, referral commissions, anonymous free previews, PayPal adapter, live Stripe verification, plugin-deactivation guard (if the plugin is disabled, AVideo falls back to its native policy and the web-server rules still block bypasses but entitlement checks no longer run: keep MagicBusiness enabled; see SECURITY-DESIGN).

## 7. As built: where the implementation differs from the plan above

Found while implementing and while running the workflow against the live stack. The code and `API-SPECIFICATION.md` are authoritative.

| Planned | As built | Why |
|---|---|---|
| `Guard::requireRole()` / `Guard::requirePost()` in each front controller | `Portal::handle()` (base class of the three portals): anonymous gate, role gate from `Roles::actor()`, then for POST: Origin, session-bound CSRF, unknown action = 404, `beforeAction` (suspended tutor = read-only), rate limits, action. Front controllers only call `Runner::run()` | one place that every request passes, tested by `PortalAuthzTest` |
| page selected by `?page=` | `?section=` (`Request::PAGE_PARAM`) | AVideo's `objects/security.php` turns `page` into an integer on every request |
| ids read as text | `Request::str()` also reads PHP integers; the test helper delivers `*_id` parameters as integers | the same file forces every parameter ending in `_id` to an integer (found by the live run: "Invalid user" on every admin action) |
| simulator page `Controllers/pay-simulator.php` | page `simulator` and action `simulate` of the member portal; the signed event goes through `PaymentService::handleWebhook` in the same process | fewer entry points to protect; the same verification path as the real webhook |
| CSRF key = AVideo salt | key derived with `Csrf::keyFor()` (`HMAC(salt, "magicbusiness-csrf-v1")`) | closes S12: the raw site salt is never used as the HMAC key of this feature |
| `Cache-Control: no-store` set by PHP | PHP sets it and an Apache `<LocationMatch>` in our deployment configuration enforces it | AVideo's `.htaccess` replaces the header of every `.php` response with `max-age=1, private, must-revalidate` |
| tutor can cancel a request (own state) | a cancelled payout request ends as REJECTED with the note "cancelled by the tutor" | one terminal state less in the machine |
| background work in several jobs | one `executeEveryMinute()` hook calling `Maintenance::minute()`; GET requests never write | simplest scheduler contract; no side effects on page views |
| the portals would use AVideo's sign-up page as is | unchanged; the live acceptance script registers through the official `signUp` API (CAPTCHA is never bypassed) and waits when AVideo's own sign-up rate limit answers | the limit (10 per 10 minutes per IP, 2 for crawler-like User-Agents) is core behaviour and stays |
