<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\ServiceException;

/** FR-TU-3 / FR-LG-2: default and per-tutor commission rules with history. */
final class CommissionRulesTest extends Phase1TestCase
{
    public function testDefaultRuleIsSeededAt30Percent(): void
    {
        $r = $this->c->commissions()->ruleFor(null, $this->clock->now());
        $this->assertSame(3000, $r['bps']);
        $this->assertSame('DEFAULT', $r['source']);
    }

    public function testChangingTheDefaultNeverRewritesHistory(): void
    {
        $admin = $this->admin($this->coreAdminId());
        $before = $this->clock->now();
        $this->clock->advance('+1 hour');
        $this->c->commissions()->setDefault(2500, 'promo', $admin);
        $this->assertSame(3000, $this->c->commissions()->ruleFor(null, $before)['bps'], 'a sale settled before the change keeps 30 percent');
        $this->assertSame(2500, $this->c->commissions()->ruleFor(null, $this->clock->now())['bps']);
        $this->assertSame(2, $this->rows('mh_commission_rules', "scope = 'DEFAULT'"), 'old rule row is kept');
    }

    public function testTutorOverrideAndRemoval(): void
    {
        $admin = $this->admin($this->coreAdminId());
        $t = $this->makeTutor('olga');
        $other = $this->makeTutor('pete');
        $this->clock->advance('+1 minute');
        $this->c->commissions()->setTutorOverride($t, 2000, 'top seller', $admin);
        $r = $this->c->commissions()->ruleFor($t, $this->clock->now());
        $this->assertSame([2000, 'TUTOR_OVERRIDE'], [$r['bps'], $r['source']]);
        $this->assertSame(3000, $this->c->commissions()->ruleFor($other, $this->clock->now())['bps'], 'other tutors keep the default');

        $this->clock->advance('+1 minute');
        $this->c->commissions()->setTutorOverride($t, null, 'back to default', $admin);
        $this->assertSame('DEFAULT', $this->c->commissions()->ruleFor($t, $this->clock->now())['source']);
        $this->clock->set('2026-12-04 08:01:30');
        $this->assertSame('TUTOR_OVERRIDE', $this->c->commissions()->ruleFor($t, $this->clock->now())['source'], 'history: the override applied in between');

        $this->c->commissions()->setTutorOverride($t, 0, 'zero commission', $admin);
        $this->c->commissions()->setTutorOverride($t, 4500, 'same second, later row wins', $admin);
        $this->assertSame(4500, $this->c->commissions()->ruleFor($t, $this->clock->now())['bps']);
        $this->assertCount(4, $this->c->commissions()->history($t) ? array_filter($this->c->commissions()->history($t), static function ($r) {
            return $r['scope'] === 'TUTOR';
        }) : []);
    }

    public function testValidationAndAuthorization(): void
    {
        $admin = $this->admin($this->coreAdminId());
        $t = $this->makeTutor('quinn');
        foreach ([-1, 10001] as $bad) {
            $this->assertError('validation', function () use ($admin, $bad) {
                $this->c->commissions()->setDefault($bad, null, $admin);
            });
        }
        $this->assertError('not_found', function () use ($admin) {
            $this->c->commissions()->setTutorOverride(31337, 1000, null, $admin);
        });
        foreach ([new Actor($t, Actor::TUTOR), new Actor(5, Actor::MEMBER)] as $actor) {
            $this->assertError('forbidden', function () use ($actor, $t) {
                $this->c->commissions()->setTutorOverride($t, 0, null, $actor);
            });
            $this->assertError('forbidden', function () use ($actor) {
                $this->c->commissions()->setDefault(0, null, $actor);
            });
        }
        $this->assertSame(1, $this->rows('mh_commission_rules'), 'rejected changes leave no rows');
    }

    private function assertError(string $code, callable $fn): void
    {
        try {
            $fn();
            $this->fail("expected $code");
        } catch (ServiceException $e) {
            $this->assertSame($code, $e->errorCode());
        }
    }
}
