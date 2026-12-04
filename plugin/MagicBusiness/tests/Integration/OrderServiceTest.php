<?php

use MagicBusiness\Services\Actor;

/** Orders: snapshot, reuse, eligibility rules, cancellation and expiry. Orders never grant anything. */
final class OrderServiceTest extends CommerceTestCase
{
    public function testVideoOrderIsAPendingSnapshotAndGrantsNothing(): void
    {
        $order = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $this->assertSame('PENDING', $order['status']);
        $this->assertSame([10000, 0, 10000, 'HKD', 'NONE'], [(int) $order['subtotal_minor'], (int) $order['discount_minor'], (int) $order['total_minor'], $order['currency'], $order['payment_status']]);
        $this->assertMatchesRegularExpression('/^MH\d{6}-[0-9A-F]{8}$/', $order['order_no']);
        $this->assertCount(1, $order['items']);
        $item = $order['items'][0];
        $this->assertSame(['VIDEO', $this->video, $this->tutor, 10000, 'PERMANENT'], [$item['item_type'], (int) $item['videos_id'], (int) $item['tutor_users_id'], (int) $item['final_minor'], $item['purchase_type']]);
        $this->assertSame(0, $this->rows('mh_entitlements'));
        $this->assertSame(0, $this->rows('mh_commissions'));
        $this->assertSame(0, $this->rows('mh_ledger_txns'));
        $this->assertFalse($this->c->entitlements()->decide($this->buyer, $this->video)->allowed, 'an unpaid order gives no access');
    }

    public function testPriceChangeAfterOrderDoesNotChangeTheSnapshot(): void
    {
        $order = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $this->c->catalog()->savePolicy($this->admin($this->root), $this->video, ['price_minor' => 99900]);
        $again = $this->c->orders()->order((int) $order['id']);
        $this->assertSame(10000, (int) $again['total_minor']);
        $this->assertSame(10000, (int) $again['items'][0]['final_minor']);
    }

    public function testRepeatedStartResumesTheSamePendingOrderAndAPriceChangeReplacesIt(): void
    {
        $a = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $b = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $this->assertSame($a['order_no'], $b['order_no']);
        $this->assertSame(1, $this->rows('mh_orders'));
        $this->c->catalog()->savePolicy($this->admin($this->root), $this->video, ['price_minor' => 12000]);
        $c = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $this->assertNotSame($a['order_no'], $c['order_no']);
        $this->assertSame(12000, (int) $c['total_minor']);
        $this->assertSame('CANCELLED', $this->c->orders()->order((int) $a['id'])['status'], 'the order at the old price is closed');
    }

    public function testTimeLimitedPolicyIsSnapshotted(): void
    {
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 5800, 'purchase_type' => 'TIME_LIMITED', 'access_days' => 7]);
        $item = $this->c->orders()->createVideoOrder($this->member($this->buyer), $v)['items'][0];
        $this->assertSame(['TIME_LIMITED', 7], [$item['purchase_type'], (int) $item['access_days']]);
    }

    public function testWhatCannotBeBought(): void
    {
        $o = $this->c->orders();
        $free = $this->publishedVideo($this->tutor, ['is_free' => 1]);
        $tierOnly = $this->publishedVideo($this->tutor, ['required_tier' => 2]);
        $draft = $this->addVideo($this->tutor);
        $this->c->catalog()->savePolicy($this->admin($this->root), $draft, ['price_minor' => 500]);
        $archived = $this->publishedVideo($this->tutor, ['price_minor' => 500]);
        $this->c->catalog()->archive($this->admin($this->root), $archived);
        $suspendedTutor = $this->makeTutor('tutor_b');
        $theirs = $this->publishedVideo($suspendedTutor, ['price_minor' => 500]);
        $this->c->tutors()->suspend($this->admin($this->root), $suspendedTutor);

        $cases = [
            'free video' => [$free, 'state'], 'membership-only video' => [$tierOnly, 'state'], 'draft video' => [$draft, 'not_found'],
            'archived video' => [$archived, 'not_found'], 'video of a suspended tutor' => [$theirs, 'not_found'], 'unknown video' => [424242, 'not_found'],
        ];
        foreach ($cases as $label => [$video, $code]) {
            $this->assertServiceCode($code, function () use ($o, $video) {
                $o->createVideoOrder($this->member($this->buyer), $video);
            }, $label);
        }
        $this->assertServiceCode('state', function () use ($o) {
            $o->createVideoOrder($this->member($this->tutor), $this->video);
        }, 'own video');
        $this->assertServiceCode('forbidden', function () use ($o) {
            $o->createVideoOrder(new Actor(0, Actor::MEMBER), $this->video);
        }, 'anonymous');
        $this->assertServiceCode('forbidden', function () use ($o) {
            $o->createVideoOrder(new Actor($this->buyer, Actor::SYSTEM), $this->video);
        }, 'system actor');
        $this->assertSame(0, $this->rows('mh_orders'), 'no order was created by any rejected attempt');
    }

    public function testAlreadyEntitledBuyerCannotBuyAgain(): void
    {
        $this->grantRow($this->buyer, $this->video);
        $this->assertServiceCode('conflict', function () {
            $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        });
    }

    public function testMembershipOrder(): void
    {
        $gold = $this->db->query("SELECT id FROM mh_membership_plans WHERE code = 'gold'")->fetch_row()[0];
        $order = $this->c->orders()->createMembershipOrder($this->member($this->buyer), (int) $gold);
        $item = $order['items'][0];
        $this->assertSame([9800, 'MEMBERSHIP', 'MEMBERSHIP_TERM', 'MONTH', 2], [(int) $order['total_minor'], $item['item_type'], $item['purchase_type'], $item['term_interval'], (int) $item['tier_level']]);
        $this->assertNull($item['tutor_users_id'], 'membership sales belong to the platform');
        $this->assertSame($order['order_no'], $this->c->orders()->createMembershipOrder($this->member($this->buyer), (int) $gold)['order_no'], 'resumes the pending order');

        $basic = $this->db->query("SELECT id FROM mh_membership_plans WHERE code = 'basic'")->fetch_row()[0];
        $this->assertServiceCode('not_found', function () use ($basic) {
            $this->c->orders()->createMembershipOrder($this->member($this->buyer), (int) $basic);
        }, 'the free Basic tier is not sold');
        $this->c->catalog()->setPlanStatus($this->admin($this->root), (int) $gold, 'INACTIVE');
        $this->assertServiceCode('not_found', function () use ($gold) {
            $this->c->orders()->createMembershipOrder($this->member($this->addUser('late')), (int) $gold);
        }, 'inactive plan');
    }

    public function testCancelAndOwnership(): void
    {
        $order = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $stranger = $this->addUser('stranger');
        $this->assertServiceCode('not_found', function () use ($order, $stranger) {
            $this->c->orders()->cancel($this->member($stranger), (int) $order['id']);
        }, 'another member cannot cancel');
        $this->assertServiceCode('not_found', function () use ($order, $stranger) {
            $this->c->orders()->orderForBuyer($order['order_no'], $stranger);
        }, 'another member cannot read the order');
        $this->assertSame('CANCELLED', $this->c->orders()->cancel($this->member($this->buyer), (int) $order['id'])['status']);
        $this->assertServiceCode('state', function () use ($order) {
            $this->c->orders()->cancel($this->member($this->buyer), (int) $order['id']);
        }, 'already cancelled');
        $paid = $this->paidPurchase($stranger);
        $this->assertServiceCode('state', function () use ($paid, $stranger) {
            $this->c->orders()->cancel($this->member($stranger), (int) $paid['id']);
        }, 'a paid order cannot be cancelled');
    }

    public function testPendingOrdersExpireAfterTheConfiguredLifetime(): void
    {
        $order = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);   // created 2026-12-04 08:00:00, TTL 1440 minutes
        $this->clock->set('2026-12-05 08:00:00');
        $this->assertSame(0, $this->c->orders()->expirePending(), 'exactly at the limit it is still alive');
        $this->clock->set('2026-12-05 08:00:01');
        $this->assertSame(1, $this->c->orders()->expirePending());
        $this->assertSame('CANCELLED', $this->c->orders()->order((int) $order['id'])['status']);
        $this->assertSame(0, $this->c->orders()->expirePending(), 'idempotent');
    }

    public function testListingAndSearch(): void
    {
        $a = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $other = $this->addUser('other');
        $this->paidPurchase($other);
        $this->assertCount(1, $this->c->orders()->ordersOfBuyer($this->buyer));
        $this->assertCount(2, $this->c->orders()->search([]));
        $this->assertCount(1, $this->c->orders()->search(['status' => 'PAID']));
        $this->assertCount(2, $this->c->orders()->search(['tutor_users_id' => $this->tutor]));
        $this->assertCount(1, $this->c->orders()->search(['q' => $a['order_no']]));
        $this->assertServiceCode('validation', function () {
            $this->c->orders()->search(['status' => 'WHATEVER']);
        });
        $this->assertServiceCode('validation', function () {
            $this->c->orders()->search(['q' => '%']);
        }, 'LIKE wildcards are not accepted in the search text');
    }
}
