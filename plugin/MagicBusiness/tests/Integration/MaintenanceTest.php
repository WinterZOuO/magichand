<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\Maintenance;

/** The minute job (maturity, order expiry, purge, heartbeat) and the API plugin routes. */
final class MaintenanceTest extends CommerceTestCase
{
    /** Move the clock to the next time at which the minute job also purges rate limits (every tenth minute). */
    private function atPurgeMinute(): void
    {
        $ts = intdiv($this->clock->now()->getTimestamp(), 600) * 600 + 600;
        $this->clock->set(gmdate('Y-m-d H:i:s', $ts));
    }

    public function testMinuteJobMaturesEarningsAndIsIdempotent(): void
    {
        $this->paidPurchase();
        $m = $this->c->maintenance();
        $first = $m->minute();
        $this->assertSame([0, 0, []], [$first['matured'], $first['expired'], $first['errors']], 'still within the hold period');
        $this->clock->advance('+8 days');
        $second = $m->minute();
        $this->assertSame(1, $second['matured']);
        $this->assertSame(0, $m->minute()['matured'], 'a repeated run changes nothing');
        $this->assertSame(['pending' => 0, 'available' => 7000, 'reserved' => 0, 'withdrawn' => 0], $this->c->ledger()->tutorBalances($this->tutor, 'HKD'));
        $this->assertTrue($this->c->reconciliation()->run()['ok']);
    }

    public function testMinuteJobExpiresOnlyOldUnpaidOrders(): void
    {
        $old = $this->startedOrder($this->buyer);
        $this->clock->advance('+23 hours');
        $other = $this->addUser('buyer_two');
        $fresh = $this->startedOrder($other);
        $this->clock->advance('+2 hours');   // old: 25 h, fresh: 2 h (lifetime 24 h)
        $r = $this->c->maintenance()->minute();
        $this->assertSame(1, $r['expired']);
        $this->assertSame('CANCELLED', $this->c->orders()->order((int) $old['id'])['status']);
        $this->assertSame('PENDING', $this->c->orders()->order((int) $fresh['id'])['status']);
    }

    public function testHeartbeatShowsWhenTheJobLastRan(): void
    {
        $m = $this->c->maintenance();
        $this->assertNull($m->lastRun());
        $m->minute();
        $this->assertSame('2026-12-04T08:00:00Z', $m->lastRun());
        $this->clock->advance('+1 minute');
        $m->minute();
        $this->assertSame('2026-12-04T08:01:00Z', $m->lastRun());
        $this->assertSame(Maintenance::META_LAST_RUN, $this->db->query('SELECT meta_key FROM mh_plugin_meta WHERE meta_key LIKE \'maintenance%\'')->fetch_row()[0]);
    }

    public function testRateLimitWindowsArePurgedEveryTenthMinute(): void
    {
        $this->c->rateLimiter()->hit('probe:1', 10, 60);
        $this->atPurgeMinute();
        $this->clock->advance('+2 days');
        $this->atPurgeMinute();
        $this->assertSame(1, $this->c->maintenance()->minute()['purged']);
        $this->assertSame(0, $this->rows('mh_rate_limits'));
        $this->c->rateLimiter()->hit('probe:2', 10, 60);
        $this->clock->advance('+3 days');
        $this->clock->advance('+1 minute');   // not a purge minute any more
        $this->assertSame(0, $this->c->maintenance()->minute()['purged']);
        $this->assertSame(1, $this->rows('mh_rate_limits'), 'only purged on the tenth minute');
    }

    public function testAFailingStepDoesNotStopTheOthers(): void
    {
        $this->paidPurchase();
        $this->clock->advance('+8 days');
        $this->atPurgeMinute();
        $this->db->query('DROP TABLE mh_rate_limits');   // the purge step will fail
        $r = $this->c->maintenance()->minute();
        $this->assertSame(['purge'], $r['errors']);
        $this->assertSame(1, $r['matured'], 'earnings still matured');
    }

    // ------------------------------------------------------------------------------- API ----

    public function testEntitlementRouteAnswersForTheCallerAndForAdmins(): void
    {
        $api = $this->c->api();
        $me = $this->member($this->buyer);
        $this->assertFalse($api->entitlement($me, $this->video)['allowed']);
        $this->paidPurchase();
        $own = $api->entitlement($me, (string) $this->video);
        $this->assertSame([$this->video, $this->buyer, true, 'PURCHASE_PERMANENT', null], [$own['videos_id'], $own['users_id'], $own['allowed'], $own['reason'], $own['expiresAt']]);
        $this->assertSame($this->buyer, $api->entitlement($me, $this->video, (string) $this->buyer)['users_id'], 'asking about yourself explicitly is fine');

        $other = $this->addUser('someone_else');
        $this->assertServiceCode('forbidden', function () use ($api, $me, $other) {
            $api->entitlement($me, $this->video, $other);
        }, 'a member cannot look up another user');
        $admin = $this->admin($this->root);
        $this->assertFalse($api->entitlement($admin, $this->video, $other)['allowed']);
        $this->assertTrue($api->entitlement($admin, $this->video, $this->buyer)['allowed']);
        $this->assertServiceCode('forbidden', function () use ($api) {
            $api->entitlement(new Actor(0, Actor::MEMBER), $this->video);
        }, 'anonymous');
        foreach ([0, -3, 'abc', null] as $bad) {
            $this->assertServiceCode('validation', function () use ($api, $me, $bad) {
                $api->entitlement($me, $bad);
            });
        }
    }

    public function testEntitlementRouteIsRateLimited(): void
    {
        $api = $this->c->api();
        $me = $this->member($this->buyer);
        for ($i = 0; $i < 120; $i++) {
            $api->entitlement($me, $this->video);
        }
        $this->assertServiceCode('rate_limited', function () use ($api, $me) {
            $api->entitlement($me, $this->video);
        });
        $this->clock->advance('+61 seconds');
        $this->assertFalse($api->entitlement($me, $this->video)['allowed']);
    }

    public function testReconciliationRouteIsAdminOnly(): void
    {
        $api = $this->c->api();
        $this->paidPurchase();
        $this->assertTrue($api->reconciliation($this->admin($this->root))['ok']);
        foreach ([$this->member($this->buyer), new Actor($this->tutor, Actor::TUTOR), new Actor(0, Actor::MEMBER)] as $actor) {
            $this->assertServiceCode('forbidden', function () use ($api, $actor) {
                $api->reconciliation($actor);
            });
        }
    }
}
