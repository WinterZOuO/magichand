<?php

use MagicBusiness\Services\Actor;

/** FR-VC-1..3 and the plan administration: sale policies, publication rules, authorization. */
final class CatalogServiceTest extends Phase1TestCase
{
    /** @var int */
    private $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->coreAdminId();
    }

    private function tutorActor(int $id): Actor
    {
        return new Actor($id, Actor::TUTOR);
    }

    public function testTutorConfiguresOwnVideoAndItStartsAsDraft(): void
    {
        $t = $this->makeTutor('tutor1');
        $v = $this->addVideo($t);
        $p = $this->c->catalog()->savePolicy($this->tutorActor($t), $v, ['price_minor' => 2800, 'purchase_type' => 'PERMANENT']);
        $this->assertSame('DRAFT', $p['publication_status']);
        $this->assertSame(2800, (int) $p['price_minor']);
        $this->assertSame('HKD', $p['currency'], 'the default currency is stored explicitly on the product');
        $this->assertSame($t, (int) $p['owner_users_id']);
        $this->assertNull($p['access_days']);
    }

    public function testPolicyNormalisation(): void
    {
        $t = $this->makeTutor('tutor2');
        $a = $this->tutorActor($t);
        $v = $this->addVideo($t);
        $timed = $this->c->catalog()->savePolicy($a, $v, ['price_minor' => 5800, 'purchase_type' => 'TIME_LIMITED', 'access_days' => 7]);
        $this->assertSame([7, 'TIME_LIMITED'], [(int) $timed['access_days'], $timed['purchase_type']]);
        $perm = $this->c->catalog()->savePolicy($a, $v, ['price_minor' => 5800, 'purchase_type' => 'PERMANENT', 'access_days' => 30]);
        $this->assertNull($perm['access_days'], 'a permanent product never carries access days');
        $free = $this->c->catalog()->savePolicy($a, $v, ['is_free' => 1, 'price_minor' => 100, 'required_tier' => 2, 'purchase_type' => 'TIME_LIMITED', 'access_days' => 3]);
        $this->assertSame(1, (int) $free['is_free']);
        $this->assertNull($free['price_minor']);
        $this->assertNull($free['required_tier']);
        $this->assertNull($free['access_days']);
        $this->assertSame('PERMANENT', $free['purchase_type']);
        $this->assertSame(1, $this->rows('mh_video_products'), 'saving again updates the same product row');
    }

    public function testPolicyValidation(): void
    {
        $t = $this->makeTutor('tutor2b');
        $a = $this->tutorActor($t);
        $v = $this->addVideo($t);
        $bad = [
            ['price_minor' => 0], ['price_minor' => -5], ['price_minor' => 'abc'], ['price_minor' => 1.5],
            ['price_minor' => 100, 'currency' => 'XXX'], ['price_minor' => 100, 'currency' => 'hkd'],
            ['price_minor' => 100, 'purchase_type' => 'FOREVER'], ['price_minor' => 100, 'purchase_type' => 'TIME_LIMITED'],
            ['purchase_type' => 'TIME_LIMITED', 'access_days' => 7],
            ['price_minor' => 100, 'purchase_type' => 'TIME_LIMITED', 'access_days' => 0],
            ['price_minor' => 100, 'purchase_type' => 'TIME_LIMITED', 'access_days' => 4000],
            ['required_tier' => 0], ['required_tier' => 101], ['required_tier' => 'gold'],
        ];
        foreach ($bad as $input) {
            $this->assertServiceCode('validation', function () use ($a, $v, $input) {
                $this->c->catalog()->savePolicy($a, $v, $input);
            }, json_encode($input));
        }
        $this->assertSame(0, $this->rows('mh_video_products'), 'nothing is stored by a rejected policy');
    }

    public function testOnlyTheOwnerAndAdminsMayConfigureAVideo(): void
    {
        $t1 = $this->makeTutor('tutor3');
        $t2 = $this->makeTutor('tutor4');
        $member = $this->addUser('plain');
        $v = $this->addVideo($t1);
        $policy = ['price_minor' => 1000];
        $this->assertServiceCode('forbidden', function () use ($t2, $v, $policy) {
            $this->c->catalog()->savePolicy($this->tutorActor($t2), $v, $policy);
        }, 'another tutor');
        $this->assertServiceCode('forbidden', function () use ($member, $v, $policy) {
            $this->c->catalog()->savePolicy(new Actor($member, Actor::MEMBER), $v, $policy);
        }, 'a plain member');
        $this->assertServiceCode('forbidden', function () use ($v, $policy) {
            $this->c->catalog()->savePolicy(new Actor(0, Actor::MEMBER), $v, $policy);
        }, 'anonymous');
        $this->assertSame(0, $this->rows('mh_video_products'));

        $this->c->catalog()->savePolicy($this->admin($this->root), $v, $policy);
        $this->assertSame(1, $this->rows('mh_video_products', "owner_users_id = $t1"), 'the product stays owned by the tutor when an admin edits it');

        $this->c->tutors()->suspend($this->admin($this->root), $t1);
        $this->assertServiceCode('forbidden', function () use ($t1, $v, $policy) {
            $this->c->catalog()->savePolicy($this->tutorActor($t1), $v, $policy);
        }, 'a suspended tutor is read-only');
        $this->assertServiceCode('not_found', function () use ($policy) {
            $this->c->catalog()->savePolicy($this->admin($this->root), 99999, $policy);
        });
    }

    public function testPublicationRules(): void
    {
        $t = $this->makeTutor('tutor5');
        $a = $this->tutorActor($t);
        $v = $this->addVideo($t);
        $this->assertServiceCode('state', function () use ($a, $v) {
            $this->c->catalog()->publish($a, $v);
        }, 'no sale policy yet');
        $this->c->catalog()->savePolicy($a, $v, ['price_minor' => 2800]);

        $this->hasMp4 = false;
        $this->assertServiceCode('state', function () use ($a, $v) {
            $this->c->catalog()->publish($a, $v);
        }, 'no progressive MP4 file');
        $this->hasMp4 = true;

        $this->db->query("UPDATE videos SET status = 'e' WHERE id = $v");
        $this->assertServiceCode('state', function () use ($a, $v) {
            $this->c->catalog()->publish($a, $v);
        }, 'video still encoding');
        $this->db->query("UPDATE videos SET status = 'a' WHERE id = $v");

        $p = $this->c->catalog()->publish($a, $v);
        $this->assertSame('PUBLISHED', $p['publication_status']);
        $this->assertNotNull($p['published_at']);
        $this->assertSame('DRAFT', $this->c->catalog()->unpublish($a, $v)['publication_status']);
        $this->assertServiceCode('forbidden', function () use ($a, $v) {
            $this->c->catalog()->archive($a, $v);
        }, 'only admins archive');
        $this->assertSame('ARCHIVED', $this->c->catalog()->archive($this->admin($this->root), $v)['publication_status']);
        $this->assertSame('PUBLISHED', $this->c->catalog()->publish($this->admin($this->root), $v)['publication_status']);
        $intruder = $this->makeTutor('intruder');
        $this->assertServiceCode('forbidden', function () use ($v, $intruder) {
            $this->c->catalog()->publish($this->tutorActor($intruder), $v);
        });
        $this->assertGreaterThanOrEqual(2, $this->rows('mh_audit_logs', "action = 'PRODUCT_PUBLISHED'"), 'every publication is audited');
    }

    public function testNothingSellableCannotBePublishedAndNeitherCanAVideoOfANonTutor(): void
    {
        $t = $this->makeTutor('tutor6');
        $v = $this->addVideo($t);
        $this->c->catalog()->savePolicy($this->tutorActor($t), $v, ['is_free' => 0]); // no price and no tier
        $this->assertServiceCode('state', function () use ($t, $v) {
            $this->c->catalog()->publish($this->tutorActor($t), $v);
        });
        $plain = $this->addUser('uploader');
        $v2 = $this->addVideo($plain);
        $this->c->catalog()->savePolicy($this->admin($this->root), $v2, ['is_free' => 1]);
        $this->assertServiceCode('state', function () use ($v2) {
            $this->c->catalog()->publish($this->admin($this->root), $v2);
        }, 'the owner of a published video must be an active tutor or an admin');
    }

    public function testCatalogueShowsOnlyPublishedVideosOfActiveTutors(): void
    {
        $t1 = $this->makeTutor('tutor7');
        $t2 = $this->makeTutor('tutor8');
        $v1 = $this->publishedVideo($t1, ['price_minor' => 1000]);
        $v2 = $this->publishedVideo($t2, ['is_free' => 1]);
        $draft = $this->addVideo($t1);
        $this->c->catalog()->savePolicy($this->admin($this->root), $draft, ['price_minor' => 500]);
        $ids = array_map('intval', array_column($this->c->catalog()->catalog(), 'videos_id'));
        $this->assertEqualsCanonicalizing([$v1, $v2], $ids);
        $this->c->tutors()->suspend($this->admin($this->root), $t1);
        $ids = array_map('intval', array_column($this->c->catalog()->catalog(), 'videos_id'));
        $this->assertSame([$v2], $ids, 'products of a suspended tutor leave the catalogue (existing buyers keep access, see EntitlementServiceTest)');
    }

    public function testTutorOverviewListsOnlyOwnVideosWithTheirState(): void
    {
        $t1 = $this->makeTutor('tutor9');
        $t2 = $this->makeTutor('tutor10');
        $a = $this->addVideo($t1);
        $b = $this->publishedVideo($t1, ['price_minor' => 900]);
        $foreign = $this->addVideo($t2);
        $list = $this->c->catalog()->videosOfTutor($t1);
        $this->assertCount(2, $list);
        $state = [];
        foreach ($list as $row) {
            $state[(int) $row['video']['id']] = $row['publication_status'];
        }
        $this->assertSame('NONE', $state[$a]);
        $this->assertSame('PUBLISHED', $state[$b]);
        $this->assertArrayNotHasKey($foreign, $state);
    }

    public function testPlanAdministration(): void
    {
        $admin = $this->admin($this->root);
        $plan = $this->c->catalog()->savePlan($admin, ['code' => 'Platinum', 'name' => 'Platinum', 'tier_level' => 4, 'price_minor' => 39800, 'billing_interval' => 'YEAR']);
        $this->assertSame(['platinum', 'ACTIVE', 'YEAR', 'HKD'], [$plan['code'], $plan['status'], $plan['billing_interval'], $plan['currency']]);
        $edited = $this->c->catalog()->savePlan($admin, ['id' => $plan['id'], 'code' => 'platinum', 'name' => 'Platinum Plus', 'tier_level' => 4, 'price_minor' => 41800, 'billing_interval' => 'YEAR', 'status' => 'ACTIVE']);
        $this->assertSame(41800, (int) $edited['price_minor']);
        $this->assertSame('INACTIVE', $this->c->catalog()->setPlanStatus($admin, (int) $plan['id'], 'INACTIVE')['status']);
        $this->assertCount(4, $this->c->catalog()->plans(true), 'active plans only: basic, silver, gold, vip');
        $this->assertCount(5, $this->c->catalog()->plans(false));
        $this->assertGreaterThanOrEqual(3, $this->rows('mh_audit_logs', "entity_type = 'plan'"));
    }

    public function testPlanValidationAndAuthorization(): void
    {
        $admin = $this->admin($this->root);
        $this->assertServiceCode('conflict', function () use ($admin) {
            $this->c->catalog()->savePlan($admin, ['code' => 'basic', 'name' => 'Duplicate', 'tier_level' => 5, 'price_minor' => 100, 'billing_interval' => 'MONTH']);
        }, 'duplicate plan code');
        $bad = [
            ['code' => 'free1', 'name' => 'Free tier', 'tier_level' => 0, 'price_minor' => 100, 'billing_interval' => 'MONTH'],
            ['code' => 'paid0', 'name' => 'Paid zero', 'tier_level' => 2, 'price_minor' => 0, 'billing_interval' => 'MONTH'],
            ['code' => 'x', 'name' => 'Short code', 'tier_level' => 2, 'price_minor' => 100, 'billing_interval' => 'MONTH'],
            ['code' => 'bad code', 'name' => 'Space', 'tier_level' => 2, 'price_minor' => 100, 'billing_interval' => 'MONTH'],
            ['code' => 'okcode', 'name' => 'Bad interval', 'tier_level' => 2, 'price_minor' => 100, 'billing_interval' => 'WEEK'],
            ['code' => 'okcode', 'name' => 'Bad tier', 'tier_level' => 'high', 'price_minor' => 100, 'billing_interval' => 'MONTH'],
            ['code' => 'okcode', 'name' => 'Negative', 'tier_level' => 2, 'price_minor' => -1, 'billing_interval' => 'MONTH'],
        ];
        foreach ($bad as $input) {
            $this->assertServiceCode('validation', function () use ($admin, $input) {
                $this->c->catalog()->savePlan($admin, $input);
            }, json_encode($input));
        }
        $plan = $this->c->catalog()->plans()[1];
        $this->assertServiceCode('forbidden', function () {
            $this->c->catalog()->savePlan(new Actor(5, Actor::TUTOR), ['code' => 'hack', 'name' => 'Hack', 'tier_level' => 1, 'price_minor' => 1, 'billing_interval' => 'MONTH']);
        });
        $this->assertServiceCode('forbidden', function () use ($plan) {
            $this->c->catalog()->setPlanStatus(new Actor(5, Actor::MEMBER), (int) $plan['id'], 'INACTIVE');
        });
        $this->assertServiceCode('not_found', function () use ($admin) {
            $this->c->catalog()->setPlanStatus($admin, 777, 'ACTIVE');
        });
        $this->assertCount(4, $this->c->catalog()->plans(), 'only the four seeded plans exist');
    }
}
