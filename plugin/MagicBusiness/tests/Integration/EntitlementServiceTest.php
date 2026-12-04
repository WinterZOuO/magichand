<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\Decision;

/** FR-VC-4..6 and spec section 4 "video access": every reason code, time boundaries, revocation, fail-closed. */
final class EntitlementServiceTest extends Phase1TestCase
{
    /** @var int */
    private $root;
    /** @var int */
    private $tutor;
    /** @var int */
    private $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->coreAdminId();
        $this->tutor = $this->makeTutor('tutor');
        $this->member = $this->addUser('member');
    }

    private function decide(int $user, int $video): Decision
    {
        return $this->c->entitlements()->decide($user, $video);
    }

    public function testFreeVideoIsForSignedInMembersOnly(): void
    {
        $v = $this->publishedVideo($this->tutor, ['is_free' => 1]);
        $anon = $this->decide(0, $v);
        $this->assertFalse($anon->allowed);
        $this->assertSame(Decision::ANONYMOUS, $anon->reason);
        $d = $this->decide($this->member, $v);
        $this->assertTrue($d->allowed);
        $this->assertSame(Decision::FREE, $d->reason);
        $this->assertNull($d->expiresAt);
    }

    public function testUnmappedDraftAndOwnerRules(): void
    {
        $raw = $this->addVideo($this->tutor);
        $d = $this->decide($this->member, $raw);
        $this->assertSame([false, Decision::NO_PRODUCT], [$d->allowed, $d->reason], 'a video without a product is never served to members');
        $this->assertSame(Decision::OWNER, $this->decide($this->tutor, $raw)->reason, 'the uploader can preview an unconfigured video');
        $this->assertSame(Decision::ADMIN, $this->decide($this->root, $raw)->reason);
        $this->assertSame(Decision::NO_PRODUCT, $this->decide(0, $raw)->reason);
        $this->assertSame(Decision::NO_PRODUCT, $this->decide($this->member, 0)->reason);
        $this->assertSame(Decision::NO_PRODUCT, $this->decide($this->member, 424242)->reason);

        $this->c->catalog()->savePolicy($this->admin($this->root), $raw, ['price_minor' => 1000]); // DRAFT
        $this->assertSame(Decision::NOT_PUBLISHED, $this->decide($this->member, $raw)->reason);
        $this->grantRow($this->member, $raw);
        $this->assertSame(Decision::NOT_PUBLISHED, $this->decide($this->member, $raw)->reason, 'DRAFT is hidden even from entitled members');
        $this->assertSame(Decision::OWNER, $this->decide($this->tutor, $raw)->reason);
        $this->assertSame(Decision::ADMIN, $this->decide($this->root, $raw)->reason);
    }

    public function testPermanentPurchaseNeverExpires(): void
    {
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 2800]);
        $this->assertSame(Decision::NO_ENTITLEMENT, $this->decide($this->member, $v)->reason);
        $this->grantRow($this->member, $v, null);
        $d = $this->decide($this->member, $v);
        $this->assertSame([true, Decision::PURCHASE_PERMANENT, null], [$d->allowed, $d->reason, $d->expiresAt]);
        $this->clock->advance('+10 years');
        $this->assertTrue($this->decide($this->member, $v)->allowed);
    }

    public function testTimedPurchaseExpiresExactlyAtTheConfiguredTimestamp(): void
    {
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 5800, 'purchase_type' => 'TIME_LIMITED', 'access_days' => 7]);
        $this->grantRow($this->member, $v, '2026-12-11 08:00:00');
        $this->clock->set('2026-12-11 07:59:59');
        $d = $this->decide($this->member, $v);
        $this->assertSame([true, Decision::PURCHASE_TIMED, '2026-12-11T08:00:00Z'], [$d->allowed, $d->reason, $d->toArray()['expiresAt']]);
        $this->clock->set('2026-12-11 08:00:00');
        $d = $this->decide($this->member, $v);
        $this->assertSame([false, Decision::EXPIRED], [$d->allowed, $d->reason], 'access ends at the expiry instant');
        $this->clock->set('2027-01-01 00:00:00');
        $this->assertSame(Decision::EXPIRED, $this->decide($this->member, $v)->reason);
    }

    public function testRevokedAccessIsDeniedImmediately(): void
    {
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 2800]);
        $e = $this->grantRow($this->member, $v);
        $this->assertTrue($this->decide($this->member, $v)->allowed);
        $this->c->entitlements()->revoke($this->admin($this->root), $e, 'chargeback');
        $d = $this->decide($this->member, $v);
        $this->assertSame([false, Decision::REVOKED], [$d->allowed, $d->reason]);
        $this->assertServiceCode('state', function () use ($e) {
            $this->c->entitlements()->revoke($this->admin($this->root), $e, 'again');
        }, 'revoking twice');
        $this->assertSame(1, $this->rows('mh_audit_logs', "action = 'ENTITLEMENT_REVOKED'"));
        $this->assertServiceCode('forbidden', function () use ($e) {
            $this->c->entitlements()->revoke(new Actor($this->tutor, Actor::TUTOR), $e, 'nope');
        });
    }

    public function testBestEntitlementWinsAndAccessIsPerUserAndPerVideo(): void
    {
        $v1 = $this->publishedVideo($this->tutor, ['price_minor' => 100]);
        $v2 = $this->publishedVideo($this->tutor, ['price_minor' => 100]);
        $other = $this->addUser('other');
        $this->grantRow($this->member, $v1, '2026-12-05 00:00:00');
        $this->grantRow($this->member, $v1, null);
        $this->assertSame(Decision::PURCHASE_PERMANENT, $this->decide($this->member, $v1)->reason);
        $this->assertFalse($this->decide($this->member, $v2)->allowed, 'an entitlement to one video does not unlock another');
        $this->assertFalse($this->decide($other, $v1)->allowed, 'nor does it unlock anything for another user');
    }

    public function testAdminGrantIsAnExplicitAuditedOverride(): void
    {
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 100]);
        $id = $this->c->entitlements()->adminGrant($this->admin($this->root), $this->member, $v, 3, 'support gift');
        $d = $this->decide($this->member, $v);
        $this->assertSame([true, Decision::ADMIN_GRANT], [$d->allowed, $d->reason]);
        $this->assertNotNull($d->expiresAt);
        $this->clock->advance('+3 days');
        $this->assertSame(Decision::EXPIRED, $this->decide($this->member, $v)->reason);
        $this->assertSame(1, $this->rows('mh_audit_logs', "action = 'ENTITLEMENT_GRANTED' AND entity_id = '$id'"));

        foreach ([new Actor($this->tutor, Actor::TUTOR), new Actor($this->member, Actor::MEMBER)] as $actor) {
            $this->assertServiceCode('forbidden', function () use ($actor, $v) {
                $this->c->entitlements()->adminGrant($actor, $this->member, $v, null, null);
            });
        }
        $this->assertServiceCode('not_found', function () {
            $this->c->entitlements()->adminGrant($this->admin($this->root), 31337, 1, null, null);
        }, 'unknown user');
        $raw = $this->addVideo($this->tutor);
        $this->assertServiceCode('not_found', function () use ($raw) {
            $this->c->entitlements()->adminGrant($this->admin($this->root), $this->member, $raw, null, null);
        }, 'video without a sale policy');
        $this->assertServiceCode('validation', function () use ($v) {
            $this->c->entitlements()->adminGrant($this->admin($this->root), $this->member, $v, 0, null);
        }, 'zero days');
    }

    public function testMembershipTiers(): void
    {
        $silver = $this->publishedVideo($this->tutor, ['required_tier' => 1]);
        $gold = $this->publishedVideo($this->tutor, ['required_tier' => 2]);
        $vip = $this->publishedVideo($this->tutor, ['required_tier' => 3]);
        $this->assertSame(Decision::NO_ENTITLEMENT, $this->decide($this->member, $silver)->reason, 'without a membership only free videos are available');

        $this->membershipRow($this->member, 2, '2026-12-01 00:00:00', '2027-01-01 00:00:00');
        $this->assertSame(
            [true, true, false],
            [$this->decide($this->member, $silver)->allowed, $this->decide($this->member, $gold)->allowed, $this->decide($this->member, $vip)->allowed],
            'Gold includes Silver but not VIP'
        );
        $d = $this->decide($this->member, $gold);
        $this->assertSame([Decision::MEMBERSHIP, '2027-01-01T00:00:00Z'], [$d->reason, $d->toArray()['expiresAt']]);

        $vipUser = $this->addUser('vipuser');
        $this->membershipRow($vipUser, 3, '2026-12-01 00:00:00', '2027-01-01 00:00:00');
        $this->assertSame(
            [true, true, true],
            [$this->decide($vipUser, $silver)->allowed, $this->decide($vipUser, $gold)->allowed, $this->decide($vipUser, $vip)->allowed]
        );

        $this->clock->set('2027-01-01 00:00:00');
        $this->assertFalse($this->decide($this->member, $gold)->allowed, 'a membership ends at its expiry instant');
        $this->assertFalse($this->decide($vipUser, $vip)->allowed);
    }

    public function testMembershipStatesThatDoNotGrantAccess(): void
    {
        $v = $this->publishedVideo($this->tutor, ['required_tier' => 1]);
        $revoked = $this->addUser('revokedmember');
        $this->membershipRow($revoked, 1, '2026-12-01 00:00:00', '2027-01-01 00:00:00', 'REVOKED');
        $this->assertFalse($this->decide($revoked, $v)->allowed, 'revoked membership');

        $future = $this->addUser('futuremember');
        $this->membershipRow($future, 1, '2026-12-20 00:00:00', '2027-01-20 00:00:00');
        $this->assertFalse($this->decide($future, $v)->allowed, 'a renewal term that has not started yet does not count');
        $this->clock->set('2026-12-20 00:00:01');
        $this->assertTrue($this->decide($future, $v)->allowed);

        $plain = $this->publishedVideo($this->tutor, ['price_minor' => 100]);
        $this->assertFalse($this->decide($future, $plain)->allowed, 'a video without a required tier is not part of any membership');
    }

    public function testArchivedProductsKeepOnlyExistingEntitlements(): void
    {
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 100, 'required_tier' => 1]);
        $buyer = $this->addUser('buyer');
        $subscriber = $this->addUser('subscriber');
        $this->grantRow($buyer, $v);
        $this->membershipRow($subscriber, 1, '2026-12-01 00:00:00', '2027-06-01 00:00:00');
        $this->assertTrue($this->decide($subscriber, $v)->allowed);
        $this->c->catalog()->archive($this->admin($this->root), $v);
        $this->assertTrue($this->decide($buyer, $v)->allowed, 'buyers keep what they paid for');
        $this->assertFalse($this->decide($subscriber, $v)->allowed, 'membership access follows the sale status');
        $free = $this->publishedVideo($this->tutor, ['is_free' => 1]);
        $this->assertTrue($this->decide($this->member, $free)->allowed);
        $this->c->catalog()->archive($this->admin($this->root), $free);
        $this->assertFalse($this->decide($this->member, $free)->allowed, 'an archived free video is no longer served');
    }

    public function testSuspendedTutorAndTheirBuyers(): void
    {
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 100]);
        $this->grantRow($this->member, $v);
        $this->c->tutors()->suspend($this->admin($this->root), $this->tutor);
        $this->assertTrue($this->decide($this->member, $v)->allowed, 'existing buyers keep access');
        $this->assertSame(Decision::OWNER, $this->decide($this->tutor, $v)->reason);
    }

    public function testFailsClosedOnAnyError(): void
    {
        $v = $this->publishedVideo($this->tutor, ['is_free' => 1]);
        $this->assertTrue($this->decide($this->member, $v)->allowed);
        $this->assertTrue($this->db->query('DROP TABLE mh_entitlements'), 'test setup: the table must be gone');
        $d = $this->decide($this->member, $v);
        $this->assertSame([false, Decision::ERROR], [$d->allowed, $d->reason]);
    }

    public function testGrantFromOrderItemComputesExpiryAndIsUnique(): void
    {
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 5800, 'purchase_type' => 'TIME_LIMITED', 'access_days' => 7]);
        $this->db->query("INSERT INTO mh_orders (order_no, users_id, status, currency, subtotal_minor, total_minor, created_at, updated_at)
            VALUES ('MHT1', {$this->member}, 'PAID', 'HKD', 5800, 5800, '2026-12-04 09:00:00', '2026-12-04 09:00:00')");
        $orderId = (int) $this->db->insert_id;
        $this->db->query("INSERT INTO mh_order_items (order_id, item_type, videos_id, tutor_users_id, title, unit_price_minor, final_minor, currency, purchase_type, access_days)
            VALUES ($orderId, 'VIDEO', $v, {$this->tutor}, 'T', 5800, 5800, 'HKD', 'TIME_LIMITED', 7)");
        $itemId = (int) $this->db->insert_id;
        $item = $this->db->query("SELECT * FROM mh_order_items WHERE id = $itemId")->fetch_assoc();
        $paid = new DateTimeImmutable('2026-12-04 09:00:00', new DateTimeZone('UTC'));

        $this->c->entitlements()->grantFromOrderItem($item, $this->member, $paid);
        $row = $this->db->query('SELECT expires_at, source_type, order_item_id FROM mh_entitlements')->fetch_assoc();
        $this->assertSame(['2026-12-11 09:00:00', 'PURCHASE', (string) $itemId], [$row['expires_at'], $row['source_type'], $row['order_item_id']], 'time starts at payment time');
        $this->assertServiceCode('conflict', function () use ($item, $paid) {
            $this->c->entitlements()->grantFromOrderItem($item, $this->member, $paid);
        }, 'one entitlement per order item');
        $this->assertSame(1, $this->rows('mh_entitlements'));
        $this->assertCount(1, $this->c->entitlements()->activeForUser($this->member));

        $this->assertSame(1, $this->c->entitlements()->revokeForOrder($orderId, 'REFUND', $paid));
        $this->assertSame(0, $this->c->entitlements()->revokeForOrder($orderId, 'REFUND', $paid), 'a second revocation is a no-op');
        $this->assertSame([], $this->c->entitlements()->activeForUser($this->member));
        $this->assertSame('REVOKED', $this->db->query('SELECT status FROM mh_entitlements')->fetch_row()[0]);
    }

    public function testNonVideoItemsAreRejected(): void
    {
        $paid = new DateTimeImmutable('2026-12-04 09:00:00', new DateTimeZone('UTC'));
        $this->expectException(InvalidArgumentException::class);
        $this->c->entitlements()->grantFromOrderItem(['item_type' => 'MEMBERSHIP', 'id' => 1], $this->member, $paid);
    }
}
