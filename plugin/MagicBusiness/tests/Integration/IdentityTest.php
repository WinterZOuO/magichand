<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\ServiceException;

/** FR-ID: business roles on top of AVideo identity, server-side. */
final class IdentityTest extends Phase1TestCase
{
    public function testEnsureMemberIsIdempotentAndOnlyForExistingUsers(): void
    {
        $u = $this->addUser('alice');
        $this->assertTrue($this->c->roles()->ensureMember($u));
        $this->assertTrue($this->c->roles()->ensureMember($u));
        $this->assertSame(1, $this->rows('mh_user_roles', "users_id = $u AND role = 'MEMBER'"));
        $this->assertFalse($this->c->roles()->ensureMember(9999), 'no role rows for users that do not exist in AVideo');
        $this->assertSame(0, $this->rows('mh_user_roles', 'users_id = 9999'));
    }

    public function testResolveRoles(): void
    {
        $roles = $this->c->roles();
        $anon = $roles->resolve(0);
        $this->assertFalse($anon->isSignedIn());
        $this->assertFalse($anon->isAdmin);

        $member = $this->addUser('bob');
        $r = $roles->resolve($member);
        $this->assertTrue($r->isSignedIn());
        $this->assertFalse($r->isAdmin);
        $this->assertNull($r->tutorStatus);
        $this->assertSame(Actor::MEMBER, $r->actor()->role);

        $core = $this->addUser('root', true);
        $this->assertTrue($roles->resolve($core)->isAdmin, 'AVideo administrators are MagicHand administrators');
        $this->assertSame(Actor::ADMIN, $roles->resolve($core)->actor('1.2.3.4')->role);
    }

    public function testAdminRoleCanOnlyBeGrantedByAnAvideoAdministrator(): void
    {
        $core = $this->addUser('root', true);
        $staff = $this->addUser('staff');
        $roles = $this->c->roles();
        $roles->grantAdmin($staff, $this->admin($core));
        $this->assertTrue($roles->resolve($staff)->isAdmin);
        $this->assertSame([$staff], $roles->adminRoleHolders());

        // A MagicHand-only admin cannot create more admins, nor can a plain member.
        $other = $this->addUser('other');
        foreach ([$this->admin($staff), new Actor($other, Actor::MEMBER)] as $actor) {
            try {
                $roles->grantAdmin($other, $actor);
                $this->fail('must be forbidden');
            } catch (ServiceException $e) {
                $this->assertSame('forbidden', $e->errorCode());
            }
        }
        $this->assertFalse($roles->resolve($other)->isAdmin);

        $roles->revokeAdmin($staff, $this->admin($core));
        $this->assertFalse($roles->resolve($staff)->isAdmin);
        $this->assertSame([], $roles->adminRoleHolders());
        $this->assertSame(2, $this->rows('mh_audit_logs', "action IN ('ROLE_ADMIN_GRANTED','ROLE_ADMIN_REVOKED')"));

        $this->expectException(ServiceException::class);
        $roles->grantAdmin(98765, $this->admin($core)); // unknown user
    }

    public function testInactiveCoreAdministratorLosesTheAdminRole(): void
    {
        $core = $this->addUser('root', true);
        $this->assertTrue($this->c->roles()->resolve($core)->isAdmin);
        $this->db->query("UPDATE users SET status = 'i' WHERE id = $core");
        $this->assertFalse($this->c->roles()->resolve($core)->isAdmin);
    }

    public function testUploadVoteFollowsTutorStatus(): void
    {
        $root = $this->coreAdminId();
        $t = $this->makeTutor('tina');
        $this->assertSame(1, $this->c->roles()->uploadVote($t));
        $this->c->tutors()->suspend($this->admin($root), $t);
        $this->assertSame(-1, $this->c->roles()->uploadVote($t));
        $this->c->tutors()->reactivate($this->admin($root), $t);
        $this->assertSame(1, $this->c->roles()->uploadVote($t));
        $this->assertSame(0, $this->c->roles()->uploadVote($this->addUser('plain')), 'members get no opinion');
        $this->assertSame(0, $this->c->roles()->uploadVote(0));
    }
}
