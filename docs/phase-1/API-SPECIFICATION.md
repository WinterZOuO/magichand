# Phase 1 HTTP interface specification

Base: `https://<host>:<port>/plugin/MagicBusiness/`. All responses are UTF-8. Money is integer minor units plus `currency`
(HKD by default). Time is UTC: `Y-m-d H:i:s` in the database and in the JSON pages, ISO-8601 where stated.

Status of this document: written from the implementation after the first live-stack runs; the executable specification of every
statement below is `tests/acceptance/80-phase1-workflow.sh` (live stack) and the portal tests of the plugin suite.

## 1. Conventions

- Authentication: the AVideo session cookie. The AVideo API secret is NOT accepted by portal endpoints. Roles are resolved from
  the database on every request (`Roles::actor()`), never from the request.
- Page selection: `GET <portal>/index.php?section=<page>`. The parameter is called `section` and NOT `page`, because AVideo's
  `objects/security.php` turns `page` into an integer on every request. For the same reason every request parameter whose name
  ends in `_id` (`users_id`, `videos_id`, `plan_id`, `payout_id`, `entitlement_id`, `tutor_users_id`) reaches the plugin as an
  integer (0 when empty or not a number), and a list of other names (`search`, `type`, `email`, `key`, `link`, `user`, `pass`, ...)
  has quotes or characters stripped. The portals use none of the latter (a test scans for them).
- State-changing requests: `POST` with the header `Origin` equal to the site origin (a missing or foreign Origin is refused),
  form field `action=<name>`, and form field `csrf` = a token bound to the user id and the PHP session id (hidden field in every
  form and `data.csrf` in every JSON page). Failure = HTTP 403, code `csrf`. GET requests never change state.
- Order of the POST checks: Origin and CSRF, then unknown action (404), then the portal's `beforeAction` (a SUSPENDED tutor is
  read-only: 403), then the rate limits (`portal-write:<user>` 120 per 60 s plus the action's own bucket), then the action.
- Access gate: anonymous = 302 to the AVideo sign-in page (HTML) or 401 `unauthenticated` (JSON); a signed-in user without the
  role = 403 `forbidden`.
- JSON mode: `format=json` (query or form) or `Accept: application/json`. Pages answer
  `{"error":false,"data":{"portal","page","title","csrf","notice","facts":{...},"blocks":[...]}}`; actions answer 200
  `{"error":false,"data":{"notice":"<key>", ...action fields}}` (plus `redirect_url` when the buyer must go to a provider), where
  HTML mode answers 303 to the next page with `?notice=<key>`. Errors: `{"error":true,"code":"...","message":"..."}`.
- Error codes and statuses: `validation` 422, `forbidden` 403, `csrf` 403, `not_found` 404, `conflict` 409, `state` 409,
  `rate_limited` 429 (with `Retry-After`), `provider` 502, `unauthenticated` 401, `bad_request` 400/405/413, `internal` 500 (generic text, details only in the log).
- Every response of the portal paths carries `Cache-Control: no-store` (set by the plugin and, because AVideo's `.htaccess`
  overrides it, enforced by our own Apache rule in `deployment/streamer/apache/app-common.conf.tmpl`).

## 2. Provider and public endpoints

### POST `Controllers/webhook.json.php?provider=simulator|stripe`
No session, no CSRF. Authenticated by the signature over the RAW body.
- Simulator header `x-mh-signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "<t>.<body>")>`, secret `MH_PAYSIM_SECRET`; the provider
  does not exist (404) unless `MH_ENV=development` and `MH_DEV_PAYMENT_SIMULATOR=1` (a production host never serves it). Timestamp tolerance 300 s.
- Stripe header `Stripe-Signature` (same scheme, `v1` may repeat), secrets from `MH_STRIPE_WEBHOOK_SECRET` (comma separated).
  UNVERIFIED against the real Stripe service; fixtures are signed with a self-generated secret.
- PayPal: documented stub, cannot accept webhooks (404). UNVERIFIED.
- Simulator body (flat JSON): `{"id":"evt_...","type":"payment.succeeded|payment.failed|refund.succeeded","order_no":"MH...","txn_id":"sim_...","amount_minor":10000,"currency":"HKD"}` (`failure_code` optional).
- Answers: 200 `{"error":false,"data":{"status":"processed|duplicate|ignored|failed","event_id":"..."}}` for every delivery that was
  understood; 400 `bad_request` (signature, stale timestamp, malformed body); 404 unknown or disabled provider; 405 (`Allow: POST`);
  413 above 256 KB; 429 (`Retry-After`; 600 deliveries per minute per source and 20 failed verifications per minute per source);
  500 `internal` (the provider should retry).
- Guarantees (all tested): the same event id twice = `duplicate`, no second effect; an unknown order = recorded as `failed`, nothing
  changes; a payment of another provider or a different amount/currency = `failed`, the order stays PENDING and `PAYMENT_MISMATCH`
  is audited; a paid order that receives another success = `ignored`; a signature failure changes nothing; the response never
  contains the secret or SQL details.

### GET `Controllers/ref.php?code=ABCD1234`
Validates the code and answers 302 to the AVideo sign-up page. A valid code sets the cookie `mh_ref` (HttpOnly, SameSite=Lax, 30
days); an unknown code redirects without a cookie. At sign-up the `onUserSignup` hook turns the cookie into an immutable
`mh_referrals` row (`SIGNUP`); self-referral is refused.

### The payment simulator (development only)
Not a separate controller: the member portal page `simulator&order_no=MH...` shows the pending order, and the action `simulate`
(fields `order_no`, `outcome=success|fail`) builds the signed event and hands it to `PaymentService::handleWebhook` in the same
process, through exactly the verification path of the real webhook endpoint. The result is `data.settlement`
(`processed|duplicate|ignored|failed`). 404 unless the simulator is enabled and the order belongs to the signed-in member. The
page itself never changes an order. Browser redirects never settle an order.

## 3. AVideo API plugin routes

`GET /plugin/API/get.json.php?APIPlugin=MagicBusiness&APIName=<name>` (static `MagicBusiness::API_get_<name>`).
- `status`: liveness; administrators get migration detail.
- `entitlement&videos_id=N[&users_id=M]`: the caller's own decision; `users_id` only for administrators. Returns the decision
  (`allowed`, `reason`, `expiresAt`). Signed-in only; rate limited.
- `reconciliation` (administrators): the ledger consistency checks and their result.
AVideo's own `user_can_watch_video` route uses the same Entitlement Service through the `userCanWatchVideo` hook.

## 4. Portals

Front controllers `view/member/index.php`, `view/tutor/index.php`, `view/admin/index.php`; an absolute URL looks like
`/plugin/MagicBusiness/view/tutor/index.php?section=wallet&format=json`.

### 4.1 Member (any signed-in user)
| `section` | content |
|---|---|
| `dashboard` (default) | membership tier and expiry, entitlements, recent orders |
| `catalog` | PUBLISHED videos with price, tutor, access summary; buy forms |
| `plans` | active membership plans; buy forms |
| `purchases` | videos the member may watch (with expiry), Watch button |
| `subscriptions` | memberships and history |
| `orders`, `order&order_no=` | own orders (other members' orders are 404) |
| `profile` | account data, tutor application form |
| `referral` | own code and link, referrals made, apply someone else's code (once) |
| `checkout_return&order_no=` | read-only order status |
| `simulator&order_no=` | development payment simulator (see section 2) |

Actions (rate limit in brackets): `buy_video(videos_id, provider)` and `buy_plan(plan_id, provider)` [checkout 10/60 s] answer
`data.order_no` and `data.redirect_url`; `pay_order(order_no, provider)` [checkout]; `cancel_order(order_no)` (PENDING only);
`apply_referral(code)` [10/h]; `apply_tutor(display_name, bio, payout_instructions)` [3/day]; `simulate(order_no, outcome)` [30/h];
`watch(videos_id)`: refused 403 unless the Entitlement Service allows, otherwise purges the cached AVideo verdict and answers
`data.redirect_url` (the player page).

### 4.2 Tutor (ACTIVE tutor; a SUSPENDED tutor sees the pages read-only; an administrator who is not a tutor is refused)
Pages: `dashboard`, `videos`, `video&videos_id=` (sale policy form; only the tutor's own videos), `sales` (no buyer identity),
`earnings` (commission snapshot per sale), `wallet` (pending, available, reserved, withdrawn and own ledger lines), `payouts`,
`profile`.
Actions: `save_profile`, `save_policy(videos_id, is_free|price, purchase_type, access_days, required_tier)`,
`publish(videos_id)`, `unpublish(videos_id)`, `request_payout(amount)` [5/h, every attempt counts], `cancel_payout(payout_id)`
(REQUESTED only). No tutor id is accepted from the request: every query is scoped by the session user.

### 4.3 Admin (administrators)
Pages: `dashboard` (platform revenue, tutor liability, withdrawn, order counts, maintenance age), `members`, `member&users_id=`,
`tutors`, `applications`, `tutor&users_id=`, `videos`, `plans`, `orders`, `order&order_no=` (items, payment events, ledger),
`payments` (payment events), `transactions` (ledger lines; filter `order_no`), `commissions` (filter `tutor_users_id`), `payouts`,
`payout&payout_id=`, `referrals` (search by code, user), `settings`, `reconciliation`, `audit` (filters `action`, `entity_type`,
`entity`).
Actions: `create_tutor(users_id, display_name, bio, payout_instructions)`, `approve_tutor|reject_tutor|suspend_tutor|reactivate_tutor(users_id, note)` [30/h],
`set_commission(scope=default|tutor, users_id, percent, note)`, `save_plan`, `set_plan_status`, `admin_publish|admin_unpublish|admin_archive(videos_id)`,
`grant_access(users_id, videos_id, days?, note)`, `revoke_access(entitlement_id, reason)` [60/h], `refund_order(order_no, reason)` [20/h, full refunds only],
`payout_approve|payout_reject|payout_processing|payout_complete|payout_fail(payout_id, note, reference)` [100/h],
`save_settings` [20/h], `run_maintenance` [30/h] (matures commissions, expires, reconciles), `grant_admin|revoke_admin(users_id)` [10/h].

## 5. Payout state machine

```
REQUESTED  -> APPROVED | REJECTED   (a request cancelled by its tutor ends as REJECTED, note "cancelled by the tutor")
APPROVED   -> PROCESSING | COMPLETED | REJECTED
PROCESSING -> COMPLETED | FAILED
REJECTED, FAILED and COMPLETED are terminal.
```
The amount is reserved from the AVAILABLE balance when requested, released on REJECTED/FAILED (including a cancellation), and moved to WITHDRAWN on
COMPLETED (which needs a payment reference). Minimum 5000 minor units (HKD 50.00), at most 3 open requests; a request below the
minimum is 422 `validation`, above the available balance (or with nothing available) 409 `state`. An administrator can never
review their own payout.

## 6. CLI

`php plugin/MagicBusiness/install/migrate.php [up|down|status]`, `install/job.php maturity|reconcile|purge` (cron-safe, exit code 1
on failure). The Streamer container's cron runs AVideo's Scheduler every minute, which calls the plugin's `executeEveryMinute()`.
