# MagicHand - database schema (state after Phase 1)

One MariaDB 11.4 server, two application schemas: `avideo` (Streamer **and** MagicBusiness) and `avideo_encoder`
(Encoder). Scratch schemas `mh_test_*` exist only while the plugin tests run. The design reasoning for every Phase 1 table
(columns, keys, ledger model, rounding, invariants) is in `docs/phase-1/DATABASE-DESIGN.md`; the executable truth is the
numbered migration files.

## 1. Conventions for every `mh_*` table (enforced by the skeleton and its tests)

* Prefix `mh_`; MagicBusiness never creates, alters or drops any other table (`tests/acceptance/30` compares the live table list with AVideo's own SQL files).
* `ENGINE=InnoDB`, `utf8mb4` / `utf8mb4_unicode_ci`.
* All timestamps are UTC (`DATETIME` written by PHP from an injectable clock); column comment `UTC`.
* Money: `BIGINT` integer minor units plus an explicit ISO currency code (default `HKD`); never `FLOAT/DOUBLE`. Rates are basis points.
* No foreign keys into AVideo tables (AVideo owns their lifecycle); `users_id` / `videos_id` are plain integers validated on use.
  Foreign keys exist between `mh_` tables (RESTRICT: financial history cannot be deleted by accident).
* Append-only tables are protected by triggers that reject UPDATE and DELETE (see section 2).
* DDL is not transactional in MariaDB: migrations are written idempotently (`IF NOT EXISTS`, `ON DUPLICATE KEY`) and each has a `.down.sql`.
* Changes only through numbered migrations `plugin/MagicBusiness/install/migrations/NNNN_name.sql` (+ `NNNN_name.down.sql`), applied by
  `Services/Migrator.php` (checksum recorded, MariaDB advisory lock, refuses to run if an applied migration file changed).
  Apply: `docker compose exec streamer php plugin/MagicBusiness/install/migrate.php up` (also `status`, `down N`), or the admin page, or AVideo's "update plugin" button.
* `install/install.sql` contains only the bookkeeping table (AVideo's executor is line-based) and must equal `Migrator::TABLE_DDL` (unit test `SchemaFilesTest`).
* Creating the append-only triggers needs the `TRIGGER` privilege of the application account (the live `avideo` account has it). With
  binary logging on and a non-SUPER account MariaDB also needs `log_bin_trust_function_creators=1`. Triggers cannot stop `TRUNCATE`
  or DDL by a privileged account; the application account does not use them, and the reconciliation checks would show the damage.

## 2. Tables that exist today (23 `mh_*` tables; the live `avideo` schema has 108 = 85 AVideo + 23)

| Migration | Table | Purpose |
|---|---|---|
| bookkeeping | `mh_schema_migrations` | which migrations ran (version, checksum, applied_at, execution_ms) |
| 0001 | `mh_plugin_meta` | plugin state (e.g. `installed_at_utc`) |
| 0002 | `mh_settings` | key/value settings: `currency.default=HKD`, `ledger.hold_days=7`, `payout.min_minor=5000`, `payout.max_open=3`, `order.pending_ttl_minutes=1440`, `referral.commission_enabled=0` |
| 0002 | `mh_user_roles` | role per AVideo user: ADMIN, TUTOR, MEMBER with ACTIVE/SUSPENDED; UNIQUE(users_id, role) |
| 0002 | `mh_audit_logs` | who did what, redacted JSON details, IP. **Append-only** (triggers `mh_audit_logs_no_update/_no_delete`) |
| 0002 | `mh_rate_limits` | fixed-window counters per bucket (portal actions, webhook, sign-up) |
| 0003 | `mh_tutor_profiles` | tutor application and profile: APPLIED, APPROVED, REJECTED, SUSPENDED; payout instructions text |
| 0003 | `mh_commission_rules` | platform share in basis points: DEFAULT rule and per-tutor overrides, effective-dated, history kept |
| 0003 | `mh_membership_plans` | Basic/Silver/Gold/VIP seeds: tier level, price, billing interval (fixed term, not auto-renewing) |
| 0003 | `mh_video_products` | sale policy per video: free or price, PERMANENT/TIME_LIMITED, required membership tier, DRAFT/PUBLISHED/ARCHIVED |
| 0004 | `mh_orders`, `mh_order_items` | orders (PENDING, PAID, FAILED, CANCELLED, REFUNDED) and price/policy snapshots of what was bought |
| 0004 | `mh_payments` | charge and refund attempts per order and provider |
| 0004 | `mh_payment_events` | every verified webhook delivery; UNIQUE(provider, provider_event_id) is the idempotency anchor |
| 0004 | `mh_entitlements` | right to watch a video: PURCHASE or ADMIN_GRANT, expiry, ACTIVE/REVOKED |
| 0004 | `mh_memberships` | membership terms bought: tier snapshot, starts_at, expires_at, ACTIVE/REVOKED |
| 0005 | `mh_payout_requests` | withdrawal requests: REQUESTED, APPROVED, REJECTED, PROCESSING, COMPLETED, FAILED; payment reference |
| 0005 | `mh_wallet_accounts` | ledger accounts per owner and currency: TUTOR_PENDING/AVAILABLE/RESERVED/WITHDRAWN, PLATFORM_REVENUE, EXTERNAL (no balance column) |
| 0005 | `mh_ledger_txns`, `mh_wallet_ledger` | the double-entry ledger: transaction headers with a unique `txn_key` and signed lines that sum to zero. **Append-only** (triggers) |
| 0005 | `mh_commissions` | one row per sold item: commission snapshot (gross, platform_bps, platform/tutor minor, rule source, hold_days, available_at) and status PENDING, AVAILABLE, REVERSED |
| 0006 | `mh_referral_codes` | one code per user |
| 0006 | `mh_referrals` | immutable referrer/referred relationship (SIGNUP or PORTAL). **Append-only** (triggers) |

Triggers on the live database: `mh_audit_logs`, `mh_ledger_txns`, `mh_wallet_ledger`, `mh_referrals`, each with `_no_update`
and `_no_delete`. Tests: `MigrationsPhase1Test` (up, down, up; triggers; unique keys; seeds), `LedgerTest`, and the acceptance
script `tests/acceptance/80-phase1-workflow.sh` (section 13: balanced transactions SQL check and a tamper probe).

## 3. AVideo tables MagicBusiness reads (read-only reference; never altered)

| Table | Columns that matter to MagicHand |
|---|---|
| `users` | `id`, `user`, `email`, `isAdmin`, `canUpload`, `canStream`, `status` (`a`/`i`), `emailVerified` |
| `videos` | `id`, `users_id` (owner), `users_id_company`, `filename`, `status` (see `Video::STATUS_*`), `only_for_paid`, `categories_id`, `video_password`, `duration` |
| `users_groups`, `users_has_users_groups`, `videos_group_view`, `categories_has_users_groups` | native group-based visibility (not synchronised with plans, owner decision 3) |
| `playback_access_rules` (`scope`, `scope_id`, `mode`, `groups_json`) | mandatory group requirement (`PlaybackAccess`) |
| `plugins` | plugin registry (`uuid`, `status`, `object_data`, `pluginversion` varchar(6)) |
| `wallet`, `wallet_log` (YPTWallet, only if that plugin is enabled) | `DOUBLE(20,10)` balances; NOT used (the MagicBusiness ledger is the source of truth, owner decision 7) |

The plugin does not store any AVideo-owned data twice except the snapshots that financial history needs (video title in an
order item, tier level in a membership).
