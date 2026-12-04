<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\Hooks;

/** Referral codes and relationships: validity rules, immutability, loops, signup application, admin search, no money effect. */
final class ReferralServiceTest extends CommerceTestCase
{
    /** @var int */
    private $alice;
    /** @var int */
    private $bob;
    /** @var int */
    private $carol;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alice = $this->addUser('alice');
        $this->bob = $this->addUser('bob');
        $this->carol = $this->addUser('carol');
    }

    private function portal(int $usersId, string $code): array
    {
        return $this->c->referrals()->applyFromPortal($this->member($usersId), $code);
    }

    private function code(int $usersId): string
    {
        return $this->c->referrals()->codeFor($usersId);
    }

    // ------------------------------------------------------------------------------- codes ----

    public function testEachMemberGetsOneStableUniqueCode(): void
    {
        $r = $this->c->referrals();
        $a = $r->codeFor($this->alice);
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $a, 'eight characters, no 0/O/1/I');
        $this->assertSame($a, $r->codeFor($this->alice));
        $seen = [$a => true];
        for ($i = 0; $i < 25; $i++) {
            $code = $r->codeFor($this->addUser('member' . $i));
            $this->assertArrayNotHasKey($code, $seen, 'codes are unique');
            $seen[$code] = true;
        }
        $this->assertSame(26, $this->rows('mh_referral_codes'));
        $this->assertServiceCode('not_found', function () use ($r) {
            $r->codeFor(987654);
        });
        $this->assertServiceCode('validation', function () use ($r) {
            $r->codeFor(0);
        });
        $this->assertSame($this->alice, $r->ownerOf(strtolower(' ' . $a . ' ')), 'lookup ignores case and spaces');
        $this->assertNull($r->ownerOf('ZZZZZZZZ'));
        $this->assertNull($r->ownerOf('x'));
    }

    // -------------------------------------------------------------------------------- apply ----

    public function testValidReferral(): void
    {
        $code = $this->code($this->alice);
        $row = $this->portal($this->bob, '  ' . strtolower($code) . ' ');
        $this->assertSame([$this->alice, $this->bob, $code, 'PORTAL'], [(int) $row['referrer_users_id'], (int) $row['referred_users_id'], $row['code'], $row['source']]);
        $this->assertSame(1, $this->rows('mh_audit_logs', "action = 'REFERRAL_APPLIED' AND actor_users_id = {$this->bob}"));

        $mine = $this->c->referrals()->summaryFor($this->alice);
        $this->assertSame([$code, 1, null], [$mine['code'], $mine['referred_count'], $mine['referrer']]);
        $this->assertSame([['users_id' => $this->bob, 'display_name' => 'Bob']], array_map(static function ($r) {
            return ['users_id' => $r['users_id'], 'display_name' => $r['display_name']];
        }, $mine['referred']));
        $theirs = $this->c->referrals()->summaryFor($this->bob);
        $this->assertSame([$this->alice, 'Alice', 0], [$theirs['referrer']['users_id'], $theirs['referrer']['display_name'], $theirs['referred_count']]);
        $this->assertArrayNotHasKey('email', $mine['referred'][0], 'only display names are shown to members');
    }

    public function testUnknownCodeRejected(): void
    {
        $this->code($this->alice);
        $this->assertServiceCode('not_found', function () {
            $this->portal($this->bob, 'ZZZZZZZZ');
        });
        $this->assertSame(0, $this->rows('mh_referrals'));
    }

    public function testMalformedCodeRejected(): void
    {
        foreach (['', '   ', 'abc', 'has space!', "AB'; DROP TABLE x;--", str_repeat('A', 17), 'ÄÖÜÄÖÜÄÖ', "ABCD\0EFG"] as $bad) {
            $this->assertServiceCode('validation', function () use ($bad) {
                $this->portal($this->bob, $bad);
            }, 'code ' . json_encode($bad));
        }
        $this->assertSame(0, $this->rows('mh_referrals'));
    }

    public function testSelfReferralRejected(): void
    {
        $own = $this->code($this->alice);
        $this->assertServiceCode('validation', function () use ($own) {
            $this->portal($this->alice, $own);
        });
        $this->assertSame(0, $this->rows('mh_referrals'));
        $err = $this->expectSqlError("INSERT INTO mh_referrals (referrer_users_id, referred_users_id, code, source, created_at) VALUES ({$this->alice}, {$this->alice}, '$own', 'PORTAL', NOW())");
        $this->assertStringContainsString('constraint', strtolower($err), 'the database refuses it too');
    }

    public function testSecondReferrerRejected(): void
    {
        $a = $this->code($this->alice);
        $c = $this->code($this->carol);
        $this->portal($this->bob, $a);
        $this->assertServiceCode('conflict', function () use ($c) {
            $this->portal($this->bob, $c);
        }, 'a different referrer');
        $this->assertServiceCode('conflict', function () use ($a) {
            $this->portal($this->bob, $a);
        }, 'the same code again');
        $this->assertSame([[$this->alice]], array_map(static function ($r) {
            return [(int) $r['referrer_users_id']];
        }, $this->c->referrals()->search($this->admin($this->root), (string) $this->bob)));
    }

    public function testRelationshipImmutableByTrigger(): void
    {
        $this->portal($this->bob, $this->code($this->alice));
        $this->assertStringContainsString('immutable', $this->expectSqlError("UPDATE mh_referrals SET referrer_users_id = {$this->carol}"));
        $this->assertStringContainsString('immutable', $this->expectSqlError('DELETE FROM mh_referrals'));
        $this->assertSame(1, $this->rows('mh_referrals', "referrer_users_id = {$this->alice}"));
        $this->assertStringContainsString('duplicate', strtolower($this->expectSqlError("INSERT INTO mh_referrals (referrer_users_id, referred_users_id, code, source, created_at) VALUES ({$this->carol}, {$this->bob}, 'ABCDEFGH', 'PORTAL', NOW())")), 'one referrer per member, enforced by a unique key');
    }

    public function testReferralLoopsRejected(): void
    {
        $this->portal($this->bob, $this->code($this->alice));      // alice -> bob
        $this->portal($this->carol, $this->code($this->bob));      // bob -> carol, so alice -> bob -> carol
        $this->assertServiceCode('conflict', function () {
            $this->portal($this->alice, $this->code($this->bob));  // would make bob refer alice: alice -> bob -> alice
        }, 'two-step loop');
        $this->assertServiceCode('conflict', function () {
            $this->portal($this->alice, $this->code($this->carol)); // alice -> bob -> carol -> alice
        }, 'three-step loop');
        $this->assertSame(2, $this->rows('mh_referrals'));
        // a member outside the chain is unaffected
        $dave = $this->addUser('dave');
        $this->assertSame('PORTAL', $this->portal($dave, $this->code($this->carol))['source']);
    }

    public function testOnlyExistingActiveMembersCanOwnUsableCodes(): void
    {
        $code = $this->code($this->alice);
        $this->db->query("UPDATE users SET status = 'i' WHERE id = {$this->alice}");
        $this->assertServiceCode('not_found', function () use ($code) {
            $this->portal($this->bob, $code);
        }, 'an inactive account earns nothing');
        $this->db->query("UPDATE users SET status = 'a' WHERE id = {$this->alice}");
        $this->assertSame('PORTAL', $this->portal($this->bob, $code)['source']);
        $this->assertServiceCode('forbidden', function () use ($code) {
            $this->c->referrals()->applyFromPortal(new Actor(0, Actor::MEMBER), $code);
        }, 'anonymous');
        $ghost = 424242;   // not an AVideo user
        $this->assertServiceCode('not_found', function () use ($ghost, $code) {
            $this->c->referrals()->applyFromPortal($this->member($ghost), $code);
        });
    }

    // ------------------------------------------------------------------------------- signup ----

    public function testSignupHookRecordsTheReferralFromTheCookie(): void
    {
        $code = $this->code($this->alice);
        $hooks = new Hooks($this->c);
        $newbie = $this->addUser('newbie');
        $hooks->signedUp($newbie, $code, '203.0.113.9');
        $row = $this->db->query("SELECT referrer_users_id, source FROM mh_referrals WHERE referred_users_id = $newbie")->fetch_assoc();
        $this->assertSame([(string) $this->alice, 'SIGNUP'], [$row['referrer_users_id'], $row['source']]);
        $this->assertSame(1, $this->rows('mh_user_roles', "users_id = $newbie AND role = 'MEMBER'"), 'the member role is still created');
        $this->assertSame('203.0.113.9', $this->db->query("SELECT ip FROM mh_audit_logs WHERE action = 'REFERRAL_APPLIED'")->fetch_row()[0]);
    }

    public function testBadSignupCodesNeverBreakRegistration(): void
    {
        $hooks = new Hooks($this->c);
        $own = $this->code($this->alice);
        foreach (['unknown' => 'ZZZZZZZZ', 'malformed' => 'no no no', 'empty' => '', 'oversized' => str_repeat('A', 500)] as $label => $cookie) {
            $user = $this->addUser('signup_' . $label);
            $hooks->signedUp($user, $cookie);
            $this->assertSame(1, $this->rows('mh_user_roles', "users_id = $user"), "$label: still a member");
        }
        $this->assertSame(0, $this->rows('mh_referrals'), 'nothing recorded for unusable codes');
        // the owner "signing up" with their own code is also ignored
        $this->assertNull($this->c->referrals()->applyAtSignup($this->alice, $own));
        // a second code at signup is ignored without an error
        $this->assertNotNull($this->c->referrals()->applyAtSignup($this->bob, $own));
        $this->assertNull($this->c->referrals()->applyAtSignup($this->bob, $this->code($this->carol)));
        $this->assertNull($this->c->referrals()->applyAtSignup($this->bob, null));
        $this->assertSame(1, $this->rows('mh_referrals'));
    }

    // --------------------------------------------------------------------------------- admin ----

    public function testAdminSearchByCodeUserIdAndName(): void
    {
        $a = $this->code($this->alice);
        $this->portal($this->bob, $a);
        $this->portal($this->carol, $a);
        $zed = $this->addUser('zed');
        $this->portal($zed, $this->code($this->bob));
        $admin = $this->admin($this->root);
        $r = $this->c->referrals();

        $this->assertCount(3, $r->search($admin), 'everything, newest first');
        $this->assertSame([$zed], array_map('intval', array_column($r->search($admin, '', 1), 'referred_users_id')));
        $byCode = $r->search($admin, strtolower($a));
        $this->assertSame([$this->carol, $this->bob], array_map('intval', array_column($byCode, 'referred_users_id')));
        $this->assertSame(['Alice', 'Alice'], array_column($byCode, 'referrer_name'));
        $this->assertSame(['Carol', 'Bob'], array_column($byCode, 'referred_name'));
        $this->assertCount(2, $r->search($admin, (string) $this->bob), 'as referrer and as referred');
        $this->assertCount(2, $r->search($admin, 'ali'), 'by name fragment (referrer)');
        $this->assertCount(1, $r->search($admin, 'zed@magichand.test'), 'by e-mail');
        $this->assertSame([], $r->search($admin, 'nobody-like-this'));
        $this->assertCount(1, $r->search($admin, '', 1, 1), 'paging');
        $this->assertSame([], $r->search($admin, '%'), 'wildcards are escaped');
        $this->assertSame(['users_id' => $this->alice, 'display_name' => 'Alice', 'code' => $a], $r->codeOwner($admin, strtolower($a)));
        $this->assertNull($r->codeOwner($admin, 'ZZZZZZZZ'));

        $stats = $r->stats($admin);
        $this->assertSame([3, ['SIGNUP' => 0, 'PORTAL' => 3]], [$stats['total'], $stats['by_source']]);
        $this->assertSame([[$this->alice, 2], [$this->bob, 1]], array_map(static function ($t) {
            return [$t['users_id'], $t['referred']];
        }, $stats['top_referrers']));
    }

    public function testAdminOnlyAndMembersSeeOnlyTheirOwn(): void
    {
        $this->portal($this->bob, $this->code($this->alice));
        $r = $this->c->referrals();
        foreach ([$this->member($this->bob), new Actor($this->tutor, Actor::TUTOR), new Actor(0, Actor::MEMBER)] as $actor) {
            $this->assertServiceCode('forbidden', function () use ($r, $actor) {
                $r->search($actor);
            });
            $this->assertServiceCode('forbidden', function () use ($r, $actor) {
                $r->stats($actor);
            });
            $this->assertServiceCode('forbidden', function () use ($r, $actor) {
                $r->codeOwner($actor, 'ABCDEFGH');
            });
        }
        $carol = $r->summaryFor($this->carol);
        $this->assertSame([0, null, []], [$carol['referred_count'], $carol['referrer'], $carol['referred']], "carol sees nothing of alice and bob's relationship");
    }

    // ------------------------------------------------------------------------ no money effect ----

    public function testReferralsHaveNoFinancialEffectInPhase1(): void
    {
        $this->assertSame('0', $this->c->settings()->get('referral.commission_enabled'), 'referral commissions are off by default');
        $plain = $this->paidPurchase($this->buyer);
        $referred = $this->addUser('referred_buyer');
        $this->portal($referred, $this->code($this->buyer));
        $second = $this->paidPurchase($referred);
        $a = $this->commissionOf((int) $plain['id']);
        $b = $this->commissionOf((int) $second['id']);
        $this->assertSame([$a['platform_minor'], $a['tutor_minor'], $a['rule_source']], [$b['platform_minor'], $b['tutor_minor'], $b['rule_source']]);
        $this->assertSame(2, $this->rows('mh_commissions'), 'no extra commission rows');
        $this->assertSame(6, $this->rows('mh_wallet_ledger'), 'two sales of three lines each: no referral lines');
        $this->assertSame(0, $this->rows('mh_wallet_accounts', "owner_users_id = {$this->buyer}"), 'the referrer has no wallet accounts');
        $this->assertTrue($this->c->reconciliation()->run()['ok']);
    }
}
