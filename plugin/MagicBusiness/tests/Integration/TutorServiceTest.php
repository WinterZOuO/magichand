<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\ServiceException;

/** FR-TU: tutor lifecycle, role/profile consistency, authorization, audit. */
final class TutorServiceTest extends Phase1TestCase
{
    /** @var int */
    private $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->coreAdminId();
    }

    private function statusOf(int $u): ?string
    {
        $r = $this->c->roles()->resolve($u);
        return $r->tutorStatus;
    }

    public function testApplicationApprovalFlowKeepsProfileAndRoleInSync(): void
    {
        $u = $this->addUser('carol');
        $actor = new Actor($u, Actor::MEMBER);
        $p = $this->c->tutors()->apply($actor, 'Carol Magic', 'I teach cards', 'Pay to my bank');
        $this->assertSame('APPLIED', $p['status']);
        $this->assertNull($this->statusOf($u), 'an application grants no tutor rights');
        $this->assertSame(0, $this->c->roles()->uploadVote($u));

        $this->c->tutors()->approve($this->admin($this->root), $u, 'welcome');
        $this->assertSame('ACTIVE', $this->statusOf($u));
        $this->assertSame('APPROVED', $this->c->tutors()->profile($u)['status']);

        $this->c->tutors()->suspend($this->admin($this->root), $u, 'complaint');
        $this->assertSame('SUSPENDED', $this->statusOf($u));
        $this->assertSame('SUSPENDED', $this->c->tutors()->profile($u)['status']);

        $this->c->tutors()->reactivate($this->admin($this->root), $u);
        $this->assertSame('ACTIVE', $this->statusOf($u));
        $this->assertSame(1, $this->rows('mh_user_roles', "users_id = $u AND role = 'MEMBER'"), 'a tutor stays a member');
    }

    public function testRejectionAndReapplication(): void
    {
        $u = $this->addUser('dave');
        $actor = new Actor($u, Actor::MEMBER);
        $this->c->tutors()->apply($actor, 'Dave', null, null);
        $r = $this->c->tutors()->reject($this->admin($this->root), $u, 'not enough experience');
        $this->assertSame('REJECTED', $r['status']);
        $this->assertSame('not enough experience', $r['review_note']);
        $this->assertNull($this->statusOf($u));
        $again = $this->c->tutors()->apply($actor, 'Dave Again', 'more detail', null);
        $this->assertSame('APPLIED', $again['status']);
        $this->assertNull($again['review_note'], 'review fields are reset on re-application');
    }

    public function testIllegalTransitionsAndDuplicatesAreRejected(): void
    {
        $u = $this->addUser('erin');
        $actor = new Actor($u, Actor::MEMBER);
        $admin = $this->admin($this->root);
        $this->c->tutors()->apply($actor, 'Erin', null, null);
        $this->assertServiceError('conflict', function () use ($actor) {
            $this->c->tutors()->apply($actor, 'Erin', null, null);
        });
        $this->assertServiceError('state', function () use ($admin, $u) {
            $this->c->tutors()->suspend($admin, $u); // APPLIED -> SUSPENDED is not allowed
        });
        $this->c->tutors()->approve($admin, $u);
        $this->assertServiceError('state', function () use ($admin, $u) {
            $this->c->tutors()->approve($admin, $u);
        });
        $this->assertServiceError('state', function () use ($admin, $u) {
            $this->c->tutors()->reject($admin, $u);
        });
        $this->assertServiceError('conflict', function () use ($admin, $u) {
            $this->c->tutors()->adminCreate($admin, $u, 'Erin');
        });
        $this->assertServiceError('not_found', function () use ($admin) {
            $this->c->tutors()->approve($admin, 424242);
        });
        $this->assertServiceError('not_found', function () use ($admin) {
            $this->c->tutors()->adminCreate($admin, 424242, 'Ghost');
        });
    }

    public function testAdminCreatesTutorDirectly(): void
    {
        $u = $this->addUser('frank');
        $p = $this->c->tutors()->adminCreate($this->admin($this->root), $u, 'Frank the Magician', 'bio', 'instructions');
        $this->assertSame('APPROVED', $p['status']);
        $this->assertSame('ACTIVE', $this->statusOf($u));
        $this->assertSame(1, $this->c->roles()->uploadVote($u));
        $this->assertSame((string) $this->root, (string) $p['reviewed_by']);
    }

    public function testOnlyAdminsMayReviewAndEveryActionIsAudited(): void
    {
        $u = $this->addUser('gina');
        $this->c->tutors()->apply(new Actor($u, Actor::MEMBER), 'Gina', null, null);
        $t = $this->makeTutor('hank');
        foreach ([new Actor($u, Actor::MEMBER), new Actor($t, Actor::TUTOR), new Actor(0, Actor::PROVIDER)] as $actor) {
            foreach (['approve', 'reject', 'suspend', 'reactivate'] as $method) {
                $this->assertServiceError('forbidden', function () use ($actor, $method, $u) {
                    $this->c->tutors()->$method($actor, $u);
                });
            }
            $this->assertServiceError('forbidden', function () use ($actor, $u) {
                $this->c->tutors()->adminCreate($actor, $u, 'X Y');
            });
        }
        $this->c->tutors()->approve($this->admin($this->root), $u);
        foreach (['TUTOR_APPLIED', 'TUTOR_CREATED', 'TUTOR_APPROVED'] as $action) {
            $this->assertGreaterThanOrEqual(1, $this->rows('mh_audit_logs', "action = '$action'"), $action);
        }
    }

    public function testProfileEditsAndIsolationBetweenTutors(): void
    {
        $a = $this->makeTutor('tutora');
        $b = $this->makeTutor('tutorb');
        $own = new Actor($a, Actor::TUTOR);
        $p = $this->c->tutors()->updateProfile($own, $a, 'Tutor A New', 'new bio', 'IBAN XX00 1234');
        $this->assertSame('Tutor A New', $p['display_name']);
        $this->assertServiceError('forbidden', function () use ($own, $b) {
            $this->c->tutors()->updateProfile($own, $b, 'Hacked', null, null);
        });
        $this->assertSame('Tutorb', $this->c->tutors()->profile($b)['display_name']);
        $this->c->tutors()->updateProfile($this->admin($this->root), $b, 'Edited by admin', null, null);
        $this->assertSame('Edited by admin', $this->c->tutors()->profile($b)['display_name']);

        $this->c->tutors()->suspend($this->admin($this->root), $a);
        $this->assertServiceError('forbidden', function () use ($own, $a) {
            $this->c->tutors()->updateProfile($own, $a, 'Still me', null, null);
        });
        $this->assertSame(0, $this->rows('mh_audit_logs', "details LIKE '%IBAN%'"), 'payout instructions never reach the audit log');
    }

    public function testInputValidationAndListing(): void
    {
        $u = $this->addUser('ivy');
        $this->assertServiceError('validation', function () use ($u) {
            $this->c->tutors()->apply(new Actor($u, Actor::MEMBER), 'X', null, null);
        });
        $this->assertServiceError('validation', function () use ($u) {
            $this->c->tutors()->apply(new Actor($u, Actor::MEMBER), 'Valid name', str_repeat('b', 4001), null);
        });
        $this->assertServiceError('forbidden', function () {
            $this->c->tutors()->apply(new Actor(0, Actor::MEMBER), 'Anonymous', null, null);
        });
        $t1 = $this->makeTutor('jack');
        $this->c->tutors()->apply(new Actor($u, Actor::MEMBER), 'Ivy Applicant', null, null);
        $this->assertCount(1, $this->c->tutors()->listTutors('APPLIED'));
        $this->assertCount(1, $this->c->tutors()->listTutors('APPROVED'));
        $this->assertCount(2, $this->c->tutors()->listTutors());
        $this->assertCount(1, $this->c->tutors()->listTutors(null, 'Ivy'));
        $this->assertSame(['APPLIED' => 1, 'APPROVED' => 1, 'REJECTED' => 0, 'SUSPENDED' => 0], $this->c->tutors()->countByStatus());
        $this->assertServiceError('validation', function () {
            $this->c->tutors()->listTutors('BOGUS');
        });
        $this->assertGreaterThan(0, $t1);
    }

    private function assertServiceError(string $code, callable $fn): void
    {
        try {
            $fn();
            $this->fail("expected ServiceException($code)");
        } catch (ServiceException $e) {
            $this->assertSame($code, $e->errorCode(), $e->getMessage());
        }
    }
}
