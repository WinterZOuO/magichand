# MagicHand Phase 1 - Product Requirements (member and business core)

Scope: `docs/MASTER-PROMPT.md` sections 1.1-1.10, 3 (security), 4 (testing), 7 (Phase 1 acceptance).
Implementation: the independent AVideo plugin `plugin/MagicBusiness/` on the accepted Phase 0 stack
(unmodified AVideo Streamer v29.10.0 + Encoder v8.7.0). No AVideo core or third-party plugin is modified.

## 1. Goals

1. Three server-rendered portals (Admin, Tutor, Member) with server-side role checks.
2. Tutors sell videos; members buy videos or memberships; payments are verified server-side.
3. One authoritative Entitlement Service decides every playback request (page, API and direct file).
4. An append-only double-entry ledger is the single source of truth for tutor earnings and platform commission.
5. Manual, admin-approved payouts. Basic referral tracking.
6. Everything financial is idempotent and auditable.

Out of scope (Phase 1): live streaming, social features, recommendations, AI, automatic bank transfers,
auto-renewing subscriptions, partial refunds, HLS delivery with own key endpoint, referral commissions
(schema and switch exist, disabled), multi-currency conversion.

## 2. Roles

| Role | How obtained | Can |
|---|---|---|
| Member | every AVideo account (row `mh_user_roles` created at signup or first visit) | browse, buy, watch entitled videos, see own orders, memberships, referral code |
| Tutor | admin creates, or member applies and admin approves | everything a member can, plus: own profile, own videos' sale policy, own sales/earnings/wallet, payout requests. Suspended tutors keep member rights and existing buyers keep access; no new sales, no upload, no payout request |
| Admin | AVideo administrator (`users.isAdmin`) or `mh_user_roles` ADMIN granted by an AVideo administrator | everything, including approval, commission, refunds, payouts, settings, reports |

The AVideo `users.id` is the canonical identity. No second account system. No role check is ever done only in
the browser; every portal action re-checks the role on the server.

## 3. Owner decisions (each is changeable by the owner; where they live is stated)

| # | Decision | Changeable by |
|---|---|---|
| D1 | Video delivery is progressive MP4, protected by both AVideo hooks plus web-server rules in our deployment config (`deployment/streamer/apache/app-common.conf.tmpl`) that close playback gaps K3-K6. HLS with an own key endpoint is a documented follow-up. The Entitlement Service itself is delivery-agnostic. | Owner decision; Apache rules removable per rule |
| D2 | Entitlement Service replaces `PlaybackProbe` behind both hooks and fails closed (any error or unknown video = deny). Revocation takes effect on the uncached file hook immediately; the cached page/API verdict may lag up to 600 s. | Fixed by AVideo behaviour (cache) |
| D3 | MagicBusiness owns products, plans, memberships, orders, payments and entitlements. AVideo user groups are NOT synchronised (verified value none; would create a second, unaudited source of access). | Follow-up if a verified use appears |
| D4 | Memberships are fixed-term and do not auto-renew. The billing interval (month/quarter/year) sets the term; renewal is a new purchase that extends the expiry. | Follow-up: auto-renew |
| D5 | Payment providers sit behind one interface: dev simulator (HMAC-signed webhooks, only with `MH_ENV=development` and `MH_DEV_PAYMENT_SIMULATOR=1`), Stripe adapter (webhook signature verified, own implementation), PayPal documented stub marked UNVERIFIED. Browser redirects never settle an order; only verified webhooks do, idempotently. | Owner supplies provider test keys |
| D6 | Currency HKD by default, stored explicitly on every money row; amounts are integer minor units (cents). | Setting `currency.default` |
| D7 | The MagicBusiness ledger is the source of truth for tutor earnings and platform commission. Earnings are pending for a hold period (default 7 days, setting `ledger.hold_days`) and then available. Payouts draw only on available balance and reserve it. Refunds post compensating entries and revoke entitlements. YPTWallet is not used for earnings. | Settings |
| D8 | Commission = platform default rate plus optional per-tutor override; each sale stores a snapshot of the rate applied. Default platform share 30% (seeded), changing it never alters history. | Admin portal |
| D9 | Referrals: one code per member, one immutable referrer per member, no self-referral, admin search. Referral commissions disabled. | Setting `referral.commission_enabled` (no effect in Phase 1) |
| D10 | Stock AVideo plugins are not deactivated by us. We list recommendations in `docs/architecture/AVIDEO-INTEGRATION.md`. | Operator |
| D11 | A video without a product row is not watchable except by its owner and admins (fail closed). A free video is watchable by any signed-in member (anonymous previews are a follow-up). | Owner decision |
| D12 | Basic membership (tier 0, price 0) is implicit for every member and cannot be purchased. Higher plans include all lower tiers (Gold includes Silver content). | Admin portal (tier level per plan) |
| D13 | Refunds in Phase 1 are full refunds of an order (single-item orders). Partial refunds are a follow-up. | Follow-up |

## 4. Functional requirements

IDs are referenced from `TEST-SPECIFICATION.md`.

### 4.1 Identity and roles (FR-ID)
- FR-ID-1 Role resolution from `mh_user_roles` plus AVideo admin flag; auto-provision MEMBER row.
- FR-ID-2 Admin can grant/revoke the TUTOR role (via tutor management) and ADMIN role (AVideo administrators only).
- FR-ID-3 `userCanUpload` hook: ACTIVE tutor = allow, SUSPENDED tutor = deny, otherwise no opinion (no `users.canUpload` writes).
- FR-ID-4 Every portal route and every POST action checks role server-side; unauthenticated = redirect to login; wrong role = HTTP 403.
- FR-ID-5 Cross-tutor isolation: a tutor can only read or change rows whose owner is the tutor.

### 4.2 Tutor management (FR-TU)
- FR-TU-1 Member applies (display name, bio, payout instructions); status APPLIED.
- FR-TU-2 Admin creates a tutor directly, or approves/rejects an application; suspends and reactivates.
- FR-TU-3 Admin sets a per-tutor commission override (history kept, never edited).
- FR-TU-4 Tutor edits own profile. Tutor-owned video = `videos.users_id`; a product row carries `owner_users_id`.
- FR-TU-5 Admin sees tutor list, performance (sales count, gross, tutor share, platform share) and financial records.

### 4.3 Membership plans (FR-PL)
- FR-PL-1 Admin creates/edits/deactivates plans (code, name, tier level, price, billing interval).
- FR-PL-2 Seed: Basic (tier 0, 0), Silver (1), Gold (2), VIP (3) with example prices, editable.
- FR-PL-3 Member buys a plan; membership term = interval; buying the same plan again extends from the current expiry.
- FR-PL-4 Member sees current membership, expiry and history.

### 4.4 Video commerce and entitlements (FR-VC)
- FR-VC-1 Product per video: free flag, price, currency, PERMANENT or TIME_LIMITED (days), required membership tier, DRAFT/PUBLISHED/ARCHIVED.
- FR-VC-2 Tutor edits sale policy of own videos only; admin of any.
- FR-VC-3 Publishing requires: owner is an ACTIVE tutor (or admin acts), a policy (free, or price, or tier), and a progressive MP4 file for the video.
- FR-VC-4 Entitlement Service `decide(user, video, now)` returns allowed, reason code and expiry. Order of evaluation: owner, admin, free (signed-in), active entitlement (permanent or unexpired time-limited), active membership tier >= required tier, admin grant. Anything else denies.
- FR-VC-5 Hooks: `userCanWatchVideo` (page/API) and `xsendfilePreVideoPlay` (direct media). Direct media resolves every video named by the request; all must be authorised; none resolvable = deny.
- FR-VC-6 Revoked or expired access is denied immediately on direct media URLs.

### 4.5 Orders and payments (FR-OP)
- FR-OP-1 Order types: VIDEO, MEMBERSHIP. Statuses PENDING, PAID, FAILED, CANCELLED, REFUNDED. All required fields of spec 1.5.
- FR-OP-2 Checkout creates a PENDING order and a payment attempt; the provider confirms asynchronously by webhook.
- FR-OP-3 Webhook: verify signature on the raw body, check timestamp tolerance, claim the event id (unique), lock the order, compare amount and currency, settle once.
- FR-OP-4 Settlement in ONE database transaction: order PAID, entitlement or membership granted, commission snapshot, ledger sale entries.
- FR-OP-5 Duplicate events, duplicate settlements, invalid signatures, amount mismatches change nothing and are audited.
- FR-OP-6 Refund: full; order REFUNDED, access revoked, compensating ledger entries, commission REVERSED.
- FR-OP-7 No card data is stored or logged.

### 4.6 Ledger, commission, wallet (FR-LG)
- FR-LG-1 Double-entry, append-only, balanced per transaction, integer minor units, idempotent by transaction key.
- FR-LG-2 Commission: platform bps from the rule in force at sale time, stored on the commission row; platform share rounded half up, tutor gets the remainder.
- FR-LG-3 Tutor balances: pending, available, reserved, withdrawn, all derived from ledger lines.
- FR-LG-4 Maturity job moves pending to available after the hold period; scheduled by the plugin's `executeEveryMinute`.
- FR-LG-5 Reconciliation: paid orders vs ledger vs commissions vs entitlements, global zero-sum, reserved vs open payouts.

### 4.7 Payouts (FR-PO)
- FR-PO-1 Tutor requests a withdrawal (amount <= available, >= minimum, at most N open); the amount is reserved at once.
- FR-PO-2 Admin approves, rejects (release), marks processing, completes with a payment reference (withdrawn), or fails (release). Notes recorded.
- FR-PO-3 Allowed transitions only (see TDD); every transition audited; manual payment only.

### 4.8 Referrals (FR-RF)
- FR-RF-1 Lazily created unique code per member. FR-RF-2 Apply at signup (cookie from the referral link) or once from the portal.
- FR-RF-3 Reject unknown code, self-referral, second referrer, referral cycles. FR-RF-4 Immutable once set. FR-RF-5 Admin search and report.

### 4.9 Portals and reports (FR-PT)
- Admin: dashboard (members, tutors, pending applications, video sales, membership sales, platform revenue, tutor liabilities, pending payouts); pages members, tutors, videos, plans, orders, transactions, commissions, payouts, referrals, settings, audit.
- Tutor: dashboard (published videos, sales, total/pending/available earnings), profile, my videos, sales, earnings, wallet, payouts. "Subscribers" is not supported (memberships are platform-wide, not per tutor).
- Member: dashboard, profile (links to the AVideo profile editor), catalogue, plans, my purchases, my subscriptions, order history, referral code.

## 5. Non-functional requirements

Security (spec section 3): server-side authorization on every endpoint, CSRF token plus same-origin check on every state-changing POST, prepared statements only, output escaping, input validation, rate limits (checkout, payout request, referral apply, tutor apply, invalid webhooks), audit log for every privileged or financial action, secrets only from environment, `Redactor` on all logs.
Limits: DRM and screen recording cannot be prevented; a legitimate viewer can record. Documented in `docs/architecture/SECURITY-DESIGN.md`.
Time: UTC everywhere. Money: integers. Tests never touch live `avideo` data.

## 6. Acceptance criteria

The 13-step workflow of MASTER-PROMPT section 7, executed against the live stack with the simulator by
`tests/acceptance/80-phase1-workflow.sh`, plus: unentitled member gets 403 on the direct MP4 URL, refund
revokes access, duplicate and invalid webhooks change nothing, reconciliation passes. Results in
`docs/phase-1/ACCEPTANCE-REPORT.md` (PASS / FAIL / BLOCKED / UNVERIFIED with evidence).

## 7. Open questions for the owner

1. Stripe and PayPal TEST keys (live provider runs stay UNVERIFIED until supplied).
2. Auto-renewing subscriptions (D4) and partial refunds (D13).
3. HLS delivery with a key endpoint (D1) and anonymous free previews (D11).
4. Minimum payout amount (seed HKD 50) and hold period (seed 7 days).

## 8. Delivery status (see `ACCEPTANCE-REPORT.md` for the evidence)

All functional requirement groups FR-ID, FR-TU, FR-PL, FR-VC, FR-OP, FR-LG, FR-PO, FR-RF and FR-PT are implemented and covered by
the plugin suite and by the live workflow script. Deliberately not delivered (owner decisions or follow-ups, none of them needed by the
13-step workflow):

- HLS delivery with an own key endpoint (D1): progressive MP4 only; HLS segments are refused by the web server.
- Auto-renewing subscriptions (D4), partial refunds (D13), anonymous free previews (D11), referral commissions (disabled by setting).
- A tutor-facing "subscribers" figure (memberships are platform-wide).
- Live verification of Stripe and PayPal (no test keys were supplied; no provider account was created): UNVERIFIED.
- Links to the portals in AVideo's own menus (the portals are reachable by URL, see `API-SPECIFICATION.md`).
- Automatic payout transfers (payouts are recorded manually by an administrator, as specified).
