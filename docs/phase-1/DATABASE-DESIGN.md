# Phase 1 database design

Executable truth: `plugin/MagicBusiness/install/migrations/0002..0006_*.sql` (+ `.down.sql`). This document explains
the design. A summary of every table also lives in `docs/database/DATABASE-SCHEMA.md`.

## 1. Rules

- Only `mh_` tables. InnoDB, utf8mb4_unicode_ci. Core tables (`users`, `videos`) are never altered.
- Money: `BIGINT` minor units (HKD cents) plus an explicit `currency CHAR(3)` on every money row. Rates in basis points (`platform_bps`, 3000 = 30.00%).
- Time: `DATETIME` in UTC, always written by PHP (`Clock`), no `DEFAULT CURRENT_TIMESTAMP`, no `ON UPDATE`.
- Core references (`users_id`, `videos_id`, tutor ids) are `INT` like the core columns and are NOT foreign keys: an AVideo user or video delete must neither be blocked by nor cascade into financial history. Integrity of these references is checked by `Reconciliation` (orphans) and the services (existence checks on write).
- Foreign keys exist between `mh_` tables (default RESTRICT: financial history cannot be deleted by accident).
- Append-only tables are protected by triggers that reject UPDATE and DELETE: `mh_audit_logs`, `mh_ledger_txns`, `mh_wallet_ledger`, `mh_referrals`.
- Idempotency anchors (unique keys): `mh_payment_events(provider, provider_event_id)`, `mh_payments(provider, provider_session_id)` and `(provider, kind, provider_txn_id)`, `mh_orders(provider, payment_txn_id)`, `mh_ledger_txns(txn_key)`, `mh_commissions(order_item_id)`, `mh_entitlements(order_item_id)`, `mh_memberships(order_item_id)`.

## 2. Tables

### Migration 0002 identity, audit, settings
- `mh_settings(setting_key PK, setting_value, updated_by, updated_at)`. Seeds: `currency.default=HKD`, `ledger.hold_days=7`, `payout.min_minor=5000`, `payout.max_open=3`, `order.pending_ttl_minutes=1440`, `referral.commission_enabled=0`.
- `mh_user_roles(id, users_id, role ENUM ADMIN/TUTOR/MEMBER, status ENUM ACTIVE/SUSPENDED, granted_by, created_at, updated_at)`; UNIQUE(users_id, role); KEY(role, status).
- `mh_audit_logs(id, created_at, actor_users_id, actor_role, action, entity_type, entity_id, details TEXT (redacted JSON), ip)`; indexes on entity, actor, action; append-only triggers.
- `mh_rate_limits(bucket, window_start, hits)` PK(bucket, window_start); fixed-window counters (`INSERT .. ON DUPLICATE KEY UPDATE hits=hits+1`), purged by the minute job.

### Migration 0003 tutors, commission rules, plans, video products
- `mh_tutor_profiles(id, users_id UNIQUE, display_name, bio, payout_instructions, status ENUM APPLIED/APPROVED/REJECTED/SUSPENDED, applied_at, reviewed_at, reviewed_by, review_note, created_at, updated_at)`. `payout_instructions` is free text written by the tutor; it is treated as sensitive (never logged, only shown to the owner and admins).
- `mh_commission_rules(id, scope ENUM DEFAULT/TUTOR, tutor_users_id (0 for DEFAULT), platform_bps CHECK <=10000, effective_from, note, created_by, created_at)`. Append-only by convention (new row = new rate; the rule in force is the latest `effective_from <= now`). Seed: DEFAULT 3000 from 2000-01-01.
- `mh_membership_plans(id, code UNIQUE, name, description, tier_level, price_minor, currency, billing_interval ENUM MONTH/QUARTER/YEAR, status ACTIVE/INACTIVE, sort_order, created_at, updated_at)`. Seeds Basic(0, price 0), Silver(1), Gold(2), VIP(3) with example prices.
- `mh_video_products(id, videos_id UNIQUE, owner_users_id, is_free, price_minor NULL, currency, purchase_type PERMANENT/TIME_LIMITED, access_days NULL, required_tier NULL, publication_status DRAFT/PUBLISHED/ARCHIVED, published_at, created_at, updated_at)`. Service rules: TIME_LIMITED needs `access_days` 1..3650; PERMANENT needs NULL; PUBLISHED needs free or price or tier.

### Migration 0004 orders, payments, entitlements, memberships
- `mh_orders(id, order_no UNIQUE (opaque, used in URLs), users_id, status PENDING/PAID/FAILED/CANCELLED/REFUNDED, currency, subtotal_minor, discount_minor, total_minor, provider, payment_txn_id, payment_status NONE/PENDING/SUCCEEDED/FAILED/REFUNDED, created_at, paid_at, refunded_at, cancelled_at, updated_at)`; UNIQUE(provider, payment_txn_id); CHECK total = subtotal - discount.
- `mh_order_items(id, order_id FK, item_type VIDEO/MEMBERSHIP, videos_id, plan_id FK, tutor_users_id, title, unit_price_minor, discount_minor, final_minor, currency, purchase_type, access_days, term_interval, tier_level)`. Snapshots: later price or policy changes never alter an existing order.
- `mh_payments(id, order_id FK, kind CHARGE/REFUND, provider, provider_session_id, provider_txn_id, amount_minor, currency, status CREATED/PENDING/SUCCEEDED/FAILED/REFUNDED, failure_code, created_at, updated_at, settled_at)`.
- `mh_payment_events(id, provider, provider_event_id, event_type, order_id FK, outcome PROCESSED/IGNORED/FAILED, detail, payload_sha256, payload (bounded JSON, no card data), received_at)`; UNIQUE(provider, provider_event_id).
- `mh_entitlements(id, users_id, videos_id, source_type PURCHASE/ADMIN_GRANT, order_item_id FK UNIQUE, granted_at, expires_at NULL=permanent, status ACTIVE/REVOKED, revoked_at, revoke_reason, created_by)`; KEY(users_id, videos_id, status).
- `mh_memberships(id, users_id, plan_id FK, order_item_id FK UNIQUE, tier_level snapshot, starts_at, expires_at, status ACTIVE/REVOKED, revoked_at, created_at)`; KEY(users_id, status, expires_at). Expiry is derived (`expires_at <= now`); no status flip job is needed.

### Migration 0005 payouts, ledger, commissions
- `mh_payout_requests(id, tutor_users_id, amount_minor, currency, status REQUESTED/APPROVED/REJECTED/PROCESSING/COMPLETED/FAILED, instructions snapshot, requested_at, reviewed_by, reviewed_at, admin_note, payment_reference, completed_at, updated_at)`.
- `mh_wallet_accounts(id, owner_users_id (0 for platform/external), account_type TUTOR_PENDING/TUTOR_AVAILABLE/TUTOR_RESERVED/TUTOR_WITHDRAWN/PLATFORM_REVENUE/EXTERNAL, currency, created_at)`; UNIQUE(owner, type, currency). No balance column: balances are `SUM(amount)` of ledger lines.
- `mh_ledger_txns(id, txn_key UNIQUE, entry_type SALE/MATURITY/PAYOUT_RESERVE/PAYOUT_RELEASE/PAYOUT_COMPLETE/REFUND/ADJUSTMENT, currency, line_count, order_id FK, order_item_id FK, payout_id FK, memo, created_by, created_at)`; append-only.
- `mh_wallet_ledger(id, txn_id FK, line_no, account_id FK, amount signed non-zero, created_at)`; UNIQUE(txn_id, line_no); KEY(account_id, id); append-only.
- `mh_commissions(id, order_item_id UNIQUE FK, order_id FK, tutor_users_id (0 = platform only), currency, gross_minor, platform_bps, platform_minor, tutor_minor, rule_id FK, rule_source DEFAULT/TUTOR_OVERRIDE/PLATFORM_ONLY, status PENDING/AVAILABLE/REVERSED, hold_days, available_at, matured_at, reversed_at, created_at)`; KEY(status, available_at) for the maturity job.

### Migration 0006 referrals
- `mh_referral_codes(id, users_id UNIQUE, code UNIQUE, created_at)`.
- `mh_referrals(id, referrer_users_id, referred_users_id UNIQUE, code, source SIGNUP/PORTAL, created_at)`; CHECK referrer <> referred; append-only triggers (a relationship can never change).

## 3. Ledger model

Each ledger transaction is a set of signed lines that sum to zero. Account balance = sum of its lines.
`EXTERNAL` is the counterparty of money entering or leaving the platform's books (customers, refunds).

| Event (txn_key) | Lines |
|---|---|
| Sale `sale:<item>` (gross G, platform P, tutor T = G - P) | EXTERNAL -G; PLATFORM_REVENUE +P; TUTOR_PENDING +T |
| Maturity `mature:<commission>` | TUTOR_PENDING -T; TUTOR_AVAILABLE +T |
| Payout request `payout:<id>:reserve` | TUTOR_AVAILABLE -X; TUTOR_RESERVED +X |
| Payout rejected/failed `payout:<id>:release` | TUTOR_RESERVED -X; TUTOR_AVAILABLE +X |
| Payout completed `payout:<id>:complete` | TUTOR_RESERVED -X; TUTOR_WITHDRAWN +X |
| Refund `refund:<item>` | EXTERNAL +G; PLATFORM_REVENUE -P; TUTOR_PENDING or TUTOR_AVAILABLE -T (where the commission currently sits) |

Invariants (checked by `Reconciliation` and tests):
1. Per transaction sum of lines = 0 and line count = header `line_count`.
2. Sum of all lines per currency = 0.
3. Per paid order item: exactly one SALE transaction and one commission row; EXTERNAL line = -final_minor; platform_minor + tutor_minor = gross_minor.
4. Per refunded order item: one REFUND transaction mirroring the sale.
5. TUTOR_RESERVED balance = sum of open payouts (REQUESTED, APPROVED, PROCESSING). TUTOR_WITHDRAWN = sum of COMPLETED payouts.
6. A tutor's AVAILABLE balance may go negative only through a refund after payout (reported as "tutor debt"); payouts never draw below zero.

Rounding: platform = floor((gross * bps + 5000) / 10000) (half up), tutor = gross - platform. HKD 100.00 at 30%: platform 3000, tutor 7000.

## 4. Migration and rollback

`Services/Migrator` applies numbered files, records checksums, takes an advisory lock, and supports `rollback(steps)` using the `.down.sql` pair. Down scripts drop only the tables of that migration in reverse dependency order (triggers go with their tables). Statements are idempotent where MariaDB allows (`CREATE TABLE IF NOT EXISTS`, seeds with `ON DUPLICATE KEY`) because DDL is not transactional. Tested: up, down, up again; every table prefixed `mh_`; no `ON UPDATE`; versions contiguous.
