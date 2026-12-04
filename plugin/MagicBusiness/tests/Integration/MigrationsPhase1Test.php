<?php

use MagicBusiness\Services\Migrator;

/**
 * The shipped schema (migrations 0001-0006) on a real MariaDB scratch schema: tables, seeds, triggers, foreign keys,
 * unique keys that carry idempotency, CHECK constraints, and the up / down / up round trip.
 */
final class MigrationsPhase1Test extends Phase1TestCase
{
    private const EXPECTED = [
        'mh_audit_logs', 'mh_commission_rules', 'mh_commissions', 'mh_entitlements', 'mh_ledger_txns', 'mh_membership_plans',
        'mh_memberships', 'mh_order_items', 'mh_orders', 'mh_payment_events', 'mh_payments', 'mh_payout_requests',
        'mh_plugin_meta', 'mh_rate_limits', 'mh_referral_codes', 'mh_referrals', 'mh_schema_migrations', 'mh_settings',
        'mh_tutor_profiles', 'mh_user_roles', 'mh_video_products', 'mh_wallet_accounts', 'mh_wallet_ledger',
    ];

    private function mhTables(): array
    {
        return array_values(array_filter($this->tables(), static function ($t) {
            return strpos($t, 'mh_') === 0;
        }));
    }

    public function testEveryPhase1TableExists(): void
    {
        $this->assertSame(self::EXPECTED, $this->mhTables());
    }

    public function testSeeds(): void
    {
        $settings = [];
        $res = $this->db->query('SELECT setting_key, setting_value FROM mh_settings');
        while ($r = $res->fetch_row()) {
            $settings[$r[0]] = $r[1];
        }
        $this->assertSame('HKD', $settings['currency.default']);
        $this->assertSame('7', $settings['ledger.hold_days']);
        $this->assertSame('0', $settings['referral.commission_enabled']);
        $rule = $this->db->query("SELECT platform_bps, tutor_users_id FROM mh_commission_rules WHERE scope = 'DEFAULT'")->fetch_row();
        $this->assertSame(['3000', '0'], $rule);
        $plans = $this->db->query('SELECT code, tier_level, price_minor, currency FROM mh_membership_plans ORDER BY tier_level')->fetch_all();
        $this->assertSame([['basic', '0', '0', 'HKD'], ['silver', '1', '5800', 'HKD'], ['gold', '2', '9800', 'HKD'], ['vip', '3', '19800', 'HKD']], $plans);
    }

    public function testAppendOnlyTablesRejectUpdateAndDelete(): void
    {
        $this->c->audit()->record(new MagicBusiness\Services\Actor(0, 'SYSTEM'), 'TEST', 'test', '1');
        $this->assertStringContainsString('append-only', $this->expectSqlError("UPDATE mh_audit_logs SET action = 'X'"));
        $this->assertStringContainsString('append-only', $this->expectSqlError('DELETE FROM mh_audit_logs'));

        $this->db->query("INSERT INTO mh_wallet_accounts (owner_users_id, account_type, currency, created_at) VALUES (0, 'EXTERNAL', 'HKD', NOW()), (0, 'PLATFORM_REVENUE', 'HKD', NOW())");
        $this->db->query("INSERT INTO mh_ledger_txns (txn_key, entry_type, currency, line_count, created_at) VALUES ('t:1', 'ADJUSTMENT', 'HKD', 2, NOW())");
        $this->db->query('INSERT INTO mh_wallet_ledger (txn_id, line_no, account_id, amount, created_at) VALUES (1, 1, 1, -5, NOW()), (1, 2, 2, 5, NOW())');
        foreach (['mh_ledger_txns SET memo = \'x\'' => 'UPDATE', 'mh_wallet_ledger SET amount = 9' => 'UPDATE'] as $set => $verb) {
            $this->assertStringContainsString('append-only', $this->expectSqlError("UPDATE $set"));
        }
        $this->assertStringContainsString('append-only', $this->expectSqlError('DELETE FROM mh_wallet_ledger'));
        $this->assertStringContainsString('append-only', $this->expectSqlError('DELETE FROM mh_ledger_txns'));

        $this->db->query("INSERT INTO mh_referrals (referrer_users_id, referred_users_id, code, source, created_at) VALUES (1, 2, 'ABCDEFGH', 'SIGNUP', NOW())");
        $this->assertStringContainsString('immutable', $this->expectSqlError('UPDATE mh_referrals SET referrer_users_id = 3'));
        $this->assertStringContainsString('immutable', $this->expectSqlError('DELETE FROM mh_referrals'));
    }

    public function testIdempotencyAnchorsAreUniqueKeys(): void
    {
        [$orderId, $itemId] = $this->rawOrder();
        $sql = "INSERT INTO mh_payment_events (provider, provider_event_id, event_type, outcome, payload_sha256, received_at) VALUES ('simulator', 'evt_1', 'payment.succeeded', 'PROCESSED', '" . str_repeat('a', 64) . "', NOW())";
        $this->assertTrue($this->db->query($sql));
        $this->assertStringContainsString('Duplicate', $this->expectSqlError($sql));

        $this->assertTrue($this->db->query("INSERT INTO mh_ledger_txns (txn_key, entry_type, currency, line_count, created_at) VALUES ('sale:$itemId', 'SALE', 'HKD', 3, NOW())"));
        $this->assertStringContainsString('Duplicate', $this->expectSqlError("INSERT INTO mh_ledger_txns (txn_key, entry_type, currency, line_count, created_at) VALUES ('sale:$itemId', 'SALE', 'HKD', 3, NOW())"));

        $commission = "INSERT INTO mh_commissions (order_item_id, order_id, tutor_users_id, currency, gross_minor, platform_bps, platform_minor, tutor_minor, rule_source, status, hold_days, available_at, created_at)
                       VALUES ($itemId, $orderId, 9, 'HKD', 10000, 3000, 3000, 7000, 'DEFAULT', 'PENDING', 7, NOW(), NOW())";
        $this->assertTrue($this->db->query($commission));
        $this->assertStringContainsString('Duplicate', $this->expectSqlError($commission), 'one commission per order item');

        $this->assertTrue($this->db->query("INSERT INTO mh_entitlements (users_id, videos_id, source_type, order_item_id, granted_at, status) VALUES (5, 6, 'PURCHASE', $itemId, NOW(), 'ACTIVE')"));
        $this->assertStringContainsString('Duplicate', $this->expectSqlError("INSERT INTO mh_entitlements (users_id, videos_id, source_type, order_item_id, granted_at, status) VALUES (5, 6, 'PURCHASE', $itemId, NOW(), 'ACTIVE')"));

        $this->assertTrue($this->db->query("UPDATE mh_orders SET provider = 'simulator', payment_txn_id = 'tx1' WHERE id = $orderId"));
        $other = $this->db->query("INSERT INTO mh_orders (order_no, users_id, status, currency, subtotal_minor, discount_minor, total_minor, provider, payment_txn_id, created_at, updated_at) VALUES ('MHDUP', 5, 'PENDING', 'HKD', 100, 0, 100, 'simulator', 'tx1', NOW(), NOW())");
        $this->assertFalse($other, 'a provider transaction id can settle only one order');
    }

    public function testForeignKeysAndCheckConstraints(): void
    {
        $this->assertStringContainsString('foreign key', strtolower($this->expectSqlError("INSERT INTO mh_order_items (order_id, item_type, title, unit_price_minor, final_minor, currency, purchase_type) VALUES (999, 'VIDEO', 't', 1, 1, 'HKD', 'PERMANENT')")));
        $this->assertStringContainsString('constraint', strtolower($this->expectSqlError("INSERT INTO mh_orders (order_no, users_id, currency, subtotal_minor, discount_minor, total_minor, created_at, updated_at) VALUES ('X1', 1, 'HKD', 100, 10, 100, NOW(), NOW())")), 'total must equal subtotal - discount');
        [$orderId, $itemId] = $this->rawOrder();
        $this->assertStringContainsString('constraint', strtolower($this->expectSqlError("INSERT INTO mh_commissions (order_item_id, order_id, tutor_users_id, currency, gross_minor, platform_bps, platform_minor, tutor_minor, rule_source, status, hold_days, available_at, created_at) VALUES ($itemId, $orderId, 9, 'HKD', 10000, 3000, 3000, 6999, 'DEFAULT', 'PENDING', 7, NOW(), NOW())")), 'platform + tutor must equal gross');
        $this->assertStringContainsString('constraint', strtolower($this->expectSqlError("INSERT INTO mh_commission_rules (scope, tutor_users_id, platform_bps, effective_from, created_at) VALUES ('DEFAULT', 0, 10001, NOW(), NOW())")));
        $this->assertStringContainsString('constraint', strtolower($this->expectSqlError("INSERT INTO mh_commission_rules (scope, tutor_users_id, platform_bps, effective_from, created_at) VALUES ('DEFAULT', 0, NULL, NOW(), NOW())")), 'default rule needs a rate');
        $this->assertTrue($this->db->query("INSERT INTO mh_commission_rules (scope, tutor_users_id, platform_bps, effective_from, created_at) VALUES ('TUTOR', 9, NULL, NOW(), NOW())"), 'NULL on a tutor rule removes the override');
        $this->assertStringContainsString('constraint', strtolower($this->expectSqlError("INSERT INTO mh_referrals (referrer_users_id, referred_users_id, code, source, created_at) VALUES (4, 4, 'ABCDEFGH', 'SIGNUP', NOW())")), 'no self referral');
        $this->assertStringContainsString('constraint', strtolower($this->expectSqlError('INSERT INTO mh_wallet_ledger (txn_id, line_no, account_id, amount, created_at) VALUES (1, 1, 1, 0, NOW())')), 'zero amount lines are meaningless');
    }

    public function testUpDownUpRoundTrip(): void
    {
        $m = new Migrator($this->db, MB_PLUGIN_DIR . '/install/migrations');
        $applied = count($m->status()['applied']);
        $this->assertSame(6, $applied);
        $down = $m->rollback($applied);
        $this->assertTrue($down['ok'], (string) $down['error']);
        $this->assertSame(['mh_schema_migrations'], $this->mhTables());
        $up = $m->migrate();
        $this->assertTrue($up['ok'], (string) $up['error']);
        $this->assertSame(self::EXPECTED, $this->mhTables());
        $this->assertSame(1, $this->rows('mh_commission_rules'), 'seed is restored exactly once');
        $this->assertSame(4, $this->rows('mh_membership_plans'));
    }

    /** @return array{0:int,1:int} order id, item id (no FK to core tables, so raw ids are fine) */
    private function rawOrder(): array
    {
        $this->assertTrue($this->db->query("INSERT INTO mh_orders (order_no, users_id, status, currency, subtotal_minor, discount_minor, total_minor, created_at, updated_at) VALUES ('MHRAW" . random_int(100, 999999) . "', 5, 'PAID', 'HKD', 10000, 0, 10000, NOW(), NOW())"), $this->db->error);
        $orderId = (int) $this->db->insert_id;
        $this->assertTrue($this->db->query("INSERT INTO mh_order_items (order_id, item_type, videos_id, tutor_users_id, title, unit_price_minor, discount_minor, final_minor, currency, purchase_type) VALUES ($orderId, 'VIDEO', 6, 9, 'Coin', 10000, 0, 10000, 'HKD', 'PERMANENT')"), $this->db->error);
        return [$orderId, (int) $this->db->insert_id];
    }
}
