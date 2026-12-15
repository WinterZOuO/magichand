<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\ServiceException;

/** Settings, audit log, rate limiter (shared plumbing used by every module). */
final class FoundationTest extends Phase1TestCase
{
    public function testSettingsDefaultsAndAdminOnlyValidatedWrites(): void
    {
        $s = $this->c->settings();
        $this->assertSame('HKD', $s->get('currency.default'));
        $this->assertSame(7, $s->getInt('ledger.hold_days'));
        $admin = $this->admin($this->coreAdminId());

        $s->set('ledger.hold_days', '14', $admin, $this->c->audit());
        $this->assertSame(14, $s->getInt('ledger.hold_days'), 'cache is invalidated on write');
        $row = $this->db->query("SELECT action, details FROM mh_audit_logs WHERE action = 'SETTING_CHANGED'")->fetch_assoc();
        $this->assertStringContainsString('"old":"7"', $row['details']);
        $this->assertStringContainsString('"new":"14"', $row['details']);

        foreach ([['ledger.hold_days', '366'], ['ledger.hold_days', 'abc'], ['ledger.hold_days', '-1'], ['payout.max_open', '0'], ['referral.commission_enabled', '2'], ['currency.default', 'XXX'], ['no.such.key', '1']] as [$k, $v]) {
            try {
                $s->set($k, $v, $admin, $this->c->audit());
                $this->fail("$k=$v must be rejected");
            } catch (ServiceException $e) {
                $this->assertSame('validation', $e->errorCode(), "$k=$v");
            }
        }
        $this->expectException(ServiceException::class);
        $s->set('ledger.hold_days', '3', new Actor(5, Actor::MEMBER), $this->c->audit());
    }

    public function testAuditLogRedactsSecretsAndPayoutInstructions(): void
    {
        $fakeKey = 'sk_' . 'live_' . 'abcdefghijklmnop';   // key-shaped but fake, assembled at runtime so no key-like literal is in the source (review fix A11)
        $this->c->audit()->record(new Actor(3, Actor::ADMIN, '10.0.0.1'), 'PAYOUT_COMPLETED', 'payout', 7, [
            'payment_reference' => 'BANK-REF-1', 'password' => 'hunter2', 'payout_instructions' => 'IBAN DE89 3704 0044 0532 0130 00', 'api_key' => $fakeKey,
        ]);
        $r = $this->db->query('SELECT * FROM mh_audit_logs')->fetch_assoc();
        $this->assertSame('3', $r['actor_users_id']);
        $this->assertSame('ADMIN', $r['actor_role']);
        $this->assertSame('10.0.0.1', $r['ip']);
        $this->assertSame('payout', $r['entity_type']);
        $this->assertSame('7', $r['entity_id']);
        $this->assertStringContainsString('BANK-REF-1', $r['details']);
        foreach (['hunter2', 'IBAN', $fakeKey] as $secret) {
            $this->assertStringNotContainsString($secret, $r['details']);
        }
        $this->assertCount(1, $this->c->audit()->search('PAYOUT_COMPLETED', 'payout', '7'));
        $this->assertCount(0, $this->c->audit()->search('NOPE'));
    }

    public function testRateLimiterCountsPerBucketAndWindow(): void
    {
        $rl = $this->c->rateLimiter();
        for ($i = 0; $i < 3; $i++) {
            $rl->hit('checkout:u1', 3, 60);
        }
        try {
            $rl->hit('checkout:u1', 3, 60);
            $this->fail('the 4th attempt in the window must be rejected');
        } catch (ServiceException $e) {
            $this->assertSame('rate_limited', $e->errorCode());
            $this->assertSame(429, $e->httpStatus());
            $this->assertGreaterThan(0, $e->retryAfter);
            $this->assertLessThanOrEqual(60, $e->retryAfter);
        }
        $rl->hit('checkout:u2', 3, 60); // another bucket is unaffected
        $this->clock->advance('+61 seconds');
        $rl->hit('checkout:u1', 3, 60); // next window
        $this->assertSame(2, $rl->purge(30), 'the closed windows of u1 and u2 are older than 30 seconds');
        $this->assertSame(1, $this->rows('mh_rate_limits'), 'the current window survives');
    }
}
