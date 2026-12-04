<?php

use MagicBusiness\Services\Ledger;

/** Ledger invariants: balanced, idempotent, append-only, derived balances; maturity; reconciliation detects tampering. */
final class LedgerTest extends CommerceTestCase
{
    private function pair(int $amount): array
    {
        $l = $this->c->ledger();
        return [[$l->account($this->tutor, Ledger::TUTOR_PENDING, 'HKD'), $amount], [$l->account($this->tutor, Ledger::TUTOR_AVAILABLE, 'HKD'), -$amount]];
    }

    public function testAccountsAreCreatedOnceAndTypedByOwner(): void
    {
        $l = $this->c->ledger();
        $a = $l->account($this->tutor, Ledger::TUTOR_AVAILABLE, 'HKD');
        $this->assertSame($a, $l->account($this->tutor, Ledger::TUTOR_AVAILABLE, 'HKD'));
        $this->assertNotSame($a, $l->account($this->tutor, Ledger::TUTOR_AVAILABLE, 'USD'), 'one account per currency');
        $this->assertSame(0, $this->rows('mh_wallet_accounts', 'owner_users_id = 0'));
        $l->account(0, Ledger::EXTERNAL, 'HKD');
        $l->account(0, Ledger::PLATFORM_REVENUE, 'HKD');
        foreach ([[0, Ledger::TUTOR_PENDING, 'HKD'], [$this->tutor, Ledger::EXTERNAL, 'HKD'], [5, Ledger::PLATFORM_REVENUE, 'HKD'], [$this->tutor, 'MADE_UP', 'HKD'], [$this->tutor, Ledger::TUTOR_PENDING, 'XXX']] as [$owner, $type, $cur]) {
            try {
                $l->account($owner, $type, $cur);
                $this->fail("account($owner, $type, $cur) must be rejected");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testPostingMustBalanceAndBeWellFormed(): void
    {
        $l = $this->c->ledger();
        [$p, $a] = $this->pair(500);
        $bad = [
            'unbalanced' => [[$p[0], 500], [$a[0], -400]], 'single line' => [[$p[0], 0]], 'zero amount line' => [[$p[0], 500], [$a[0], -500], [$p[0], 0]],
            'no lines' => [], 'non integer amount' => [[$p[0], 5.5], [$a[0], -5.5]], 'unknown account' => [[$p[0], 500], [987654, -500]],
        ];
        foreach ($bad as $label => $lines) {
            try {
                $l->post('test:bad:' . strlen($label), 'ADJUSTMENT', 'HKD', $lines);
                $this->fail("$label must be rejected");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage(), $label);
            }
        }
        foreach (['x', 'has space', str_repeat('k', 81), 'semi;colon'] as $key) {
            try {
                $l->post($key, 'ADJUSTMENT', 'HKD', [$p, $a]);
                $this->fail("key '$key' must be rejected");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('key', $e->getMessage());
            }
        }
        $usd = $l->account($this->tutor, Ledger::TUTOR_PENDING, 'USD');
        try {
            $l->post('test:currency', 'ADJUSTMENT', 'HKD', [[$p[0], 500], [$usd, -500]]);
            $this->fail('a line from another currency must be rejected');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('currency', $e->getMessage());
        }
        $this->assertSame(0, $this->rows('mh_ledger_txns'), 'rejected postings leave nothing behind');
    }

    public function testPostingIsIdempotentAndRefusesKeyReuseWithDifferentContent(): void
    {
        $l = $this->c->ledger();
        [$p, $a] = $this->pair(500);
        $first = $l->post('test:idem', 'ADJUSTMENT', 'HKD', [$p, $a]);
        $again = $l->post('test:idem', 'ADJUSTMENT', 'HKD', [$p, $a]);
        $this->assertSame([true, false, $first['id']], [$first['created'], $again['created'], $again['id']]);
        $this->assertSame([1, 2], [$this->rows('mh_ledger_txns'), $this->rows('mh_wallet_ledger')]);
        [$p2, $a2] = $this->pair(700);
        $this->expectException(LogicException::class);
        $l->post('test:idem', 'ADJUSTMENT', 'HKD', [$p2, $a2]);
    }

    public function testLedgerRowsCannotBeChangedOrDeleted(): void
    {
        $this->paidPurchase();
        foreach (['UPDATE mh_wallet_ledger SET amount = amount + 1', 'DELETE FROM mh_wallet_ledger', 'UPDATE mh_ledger_txns SET memo = \'x\'', 'DELETE FROM mh_ledger_txns'] as $sql) {
            mysqli_report(MYSQLI_REPORT_OFF);
            $this->assertFalse($this->db->query($sql), $sql);
        }
        // (TRUNCATE/DROP are DDL: triggers cannot stop a privileged database user; the application account is the guard, see DATABASE-DESIGN.)
        $this->assertSame([1, 3], [$this->rows('mh_ledger_txns'), $this->rows('mh_wallet_ledger')], 'the sale (external, platform, tutor pending) is intact');
        $this->assertTrue($this->c->reconciliation()->run()['ok']);
    }

    public function testStatementShowsOnlyTheTutorsOwnAccounts(): void
    {
        $this->paidPurchase();
        $other = $this->makeTutor('tutor_b');
        $v = $this->publishedVideo($other, ['price_minor' => 2000]);
        $this->pay($this->startedOrder($this->addUser('buyer2'), $v));
        $mine = $this->c->ledger()->statement($this->tutor, 'HKD');
        $this->assertCount(1, $mine);
        $this->assertSame(['TUTOR_PENDING', 7000, 'SALE'], [$mine[0]['account_type'], (int) $mine[0]['amount'], $mine[0]['entry_type']]);
        $theirs = $this->c->ledger()->statement($other, 'HKD');
        $this->assertSame(1400, (int) $theirs[0]['amount']);
        $this->assertSame([], $this->c->ledger()->statement($this->addUser('nobody'), 'HKD'));
    }

    // ------------------------------------------------------------------------------ maturity ----

    public function testHoldPeriodEndsExactlyAtAvailableAt(): void
    {
        $order = $this->paidPurchase();      // paid 2026-12-04 08:00:00, hold 7 days
        $this->clock->set('2026-12-11 07:59:59');
        $this->assertSame(0, $this->c->maturity()->matureDue());
        $this->assertSame(7000, $this->c->ledger()->tutorBalances($this->tutor, 'HKD')['pending']);
        $this->clock->set('2026-12-11 08:00:00');
        $this->assertSame(1, $this->c->maturity()->matureDue());
        $this->assertSame(['pending' => 0, 'available' => 7000, 'reserved' => 0, 'withdrawn' => 0], $this->c->ledger()->tutorBalances($this->tutor, 'HKD'));
        $c = $this->commissionOf((int) $order['id']);
        $this->assertSame(['AVAILABLE', '2026-12-11 08:00:00'], [$c['status'], $c['matured_at']]);
        $this->assertSame(0, $this->c->maturity()->matureDue(), 'running the job again changes nothing');
        $this->assertSame(2, $this->rows('mh_ledger_txns'));
        $this->assertTrue($this->c->reconciliation()->run()['ok']);
    }

    public function testHoldDaysIsConfigurableAndSnapshottedPerSale(): void
    {
        $admin = $this->admin($this->root);
        $this->c->settings()->set('ledger.hold_days', 0, $admin, $this->c->audit());
        $order = $this->paidPurchase();
        $this->assertSame('0', $this->commissionOf((int) $order['id'])['hold_days']);
        $this->assertSame(1, $this->c->maturity()->matureDue(), 'with no hold the earning is available at once');

        $this->c->settings()->set('ledger.hold_days', 30, $admin, $this->c->audit());
        $other = $this->addUser('other');
        $second = $this->paidPurchase($other);
        $this->assertSame('30', $this->commissionOf((int) $second['id'])['hold_days']);
        $this->c->settings()->set('ledger.hold_days', 1, $admin, $this->c->audit());
        $this->clock->advance('+2 days');
        $this->assertSame(0, $this->c->maturity()->matureDue(), 'changing the setting later does not shorten an existing hold');
    }

    public function testRefundedCommissionsNeverMature(): void
    {
        $order = $this->paidPurchase();
        $this->c->payments()->refund($this->admin($this->root), (int) $order['id'], 'changed mind');
        $this->clock->advance('+30 days');
        $this->assertSame(0, $this->c->maturity()->matureDue());
        $this->assertSame(0, $this->c->ledger()->tutorBalances($this->tutor, 'HKD')['available']);
    }

    public function testRevenueSharingFollowsOverridesAndRounding(): void
    {
        $this->c->commissions()->setTutorOverride($this->tutor, 2500, 'launch deal', $this->admin($this->root));
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 3333]);
        $order = $this->pay($this->startedOrder($this->buyer, $v));
        $c = $this->commissionOf((int) $order['id']);
        $this->assertSame(['TUTOR_OVERRIDE', '2500', '833', '2500'], [$c['rule_source'], $c['platform_bps'], $c['platform_minor'], $c['tutor_minor']], 'platform share rounds half up (833.25 -> 833); the tutor gets the remainder');
        $this->c->commissions()->setTutorOverride($this->tutor, 5000, 'changed', $this->admin($this->root));
        $this->assertSame('2500', $this->commissionOf((int) $order['id'])['platform_bps'], 'a rate change never rewrites an existing sale');
        $this->assertSame(3333, (int) $c['platform_minor'] + (int) $c['tutor_minor']);
    }

    // ------------------------------------------------------------------------ reconciliation ----

    public function testReconciliationIsGreenOnAnEmptyAndOnABusyLedger(): void
    {
        $this->assertTrue($this->c->reconciliation()->run()['ok'], 'empty ledger');
        $this->paidPurchase();
        $this->clock->advance('+8 days');
        $this->c->maturity()->matureDue();
        $r = $this->c->reconciliation()->run();
        $this->assertTrue($r['ok'], json_encode($r['checks']));
        $this->assertGreaterThanOrEqual(7, count($r['checks']));
    }

    public function testReconciliationDetectsInconsistencies(): void
    {
        $this->paidPurchase();
        // 1. An unbalanced transaction written behind the services' back (INSERT is allowed by the triggers).
        $acc = $this->c->ledger()->account($this->tutor, Ledger::TUTOR_AVAILABLE, 'HKD');
        $this->db->query("INSERT INTO mh_ledger_txns (txn_key, entry_type, currency, line_count, created_at) VALUES ('rogue:1', 'ADJUSTMENT', 'HKD', 1, '2026-12-04 08:00:00')");
        $rogue = (int) $this->db->insert_id;
        $this->db->query("INSERT INTO mh_wallet_ledger (txn_id, line_no, account_id, amount, created_at) VALUES ($rogue, 1, $acc, 999, '2026-12-04 08:00:00')");
        $r = $this->c->reconciliation()->run();
        $this->assertFalse($r['ok']);
        $failed = array_column(array_filter($r['checks'], static function ($c) {
            return !$c['ok'];
        }), 'name');
        $this->assertNotEmpty(array_filter($failed, static function ($n) {
            return strpos($n, 'balances to zero') !== false;
        }));
        $this->assertNotEmpty(array_filter($failed, static function ($n) {
            return strpos($n, 'sum of all ledger lines') !== false;
        }));
        $this->assertNotEmpty(array_filter($failed, static function ($n) {
            return strpos($n, 'each tutor') !== false;
        }), 'the tutor balance no longer matches the commissions');
    }

    public function testReconciliationDetectsAPaidOrderWithoutItsLedgerEntry(): void
    {
        $order = $this->startedOrder($this->buyer);
        $this->db->query("UPDATE mh_orders SET status = 'PAID', payment_status = 'SUCCEEDED', paid_at = '2026-12-04 08:00:00' WHERE id = {$order['id']}");   // forged state: no webhook, no ledger
        $r = $this->c->reconciliation()->run();
        $this->assertFalse($r['ok']);
        $names = array_column(array_filter($r['checks'], static function ($c) {
            return !$c['ok'];
        }), 'name');
        $this->assertNotEmpty(array_filter($names, static function ($n) {
            return strpos($n, 'net cash received') !== false || strpos($n, 'commission snapshot') !== false;
        }));
    }
}
