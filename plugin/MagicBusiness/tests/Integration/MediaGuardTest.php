<?php

use MagicBusiness\Services\Decision;

/** Direct playback URL authorization (spec section 4: "direct playback URL authorization"). */
final class MediaGuardTest extends Phase1TestCase
{
    /** @var int */
    private $tutor;
    /** @var int */
    private $member;
    /** @var string */
    private $paidName = 'video_261204100000_paid1';
    /** @var string */
    private $freeName = 'video_261204100001_free1';
    /** @var int */
    private $paid;
    /** @var int */
    private $free;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tutor = $this->makeTutor('tutor');
        $this->member = $this->addUser('member');
        $this->paid = $this->addVideo($this->tutor, $this->paidName);
        $this->free = $this->addVideo($this->tutor, $this->freeName);
        $root = $this->admin($this->coreAdminId());
        $this->c->catalog()->savePolicy($root, $this->paid, ['price_minor' => 2800]);
        $this->c->catalog()->publish($root, $this->paid);
        $this->c->catalog()->savePolicy($root, $this->free, ['is_free' => 1]);
        $this->c->catalog()->publish($root, $this->free);
    }

    /** @return array{allowed:bool,reason:string,videoIds:int[]} */
    private function check(int $user, array $query, string $uri = '', ?string $addr = '203.0.113.9'): array
    {
        return $this->c->mediaGuard()->authorize($user, $query, $uri, $addr);
    }

    public function testUnentitledMemberAnonymousAndEntitledMember(): void
    {
        $q = ['file' => $this->paidName . '_SD.mp4', 'folder' => $this->paidName . '/'];
        $this->assertFalse($this->check(0, $q)['allowed'], 'anonymous');
        $this->assertFalse($this->check($this->member, $q)['allowed'], 'signed in but not entitled');
        $this->grantRow($this->member, $this->paid);
        $r = $this->check($this->member, $q);
        $this->assertTrue($r['allowed']);
        $this->assertSame([$this->paid], $r['videoIds']);
    }

    public function testFreeFolderCannotUnlockAPaidFile(): void
    {
        $this->grantRow($this->member, $this->free);
        $mixed = ['file' => $this->paidName . '_SD.mp4', 'folder' => $this->freeName . '/'];
        $this->assertFalse($this->check($this->member, $mixed)['allowed'], 'the paid file is named in the request, so it must be authorised too');
        $this->assertTrue($this->check($this->member, ['file' => $this->freeName . '_SD.mp4', 'folder' => $this->freeName . '/'])['allowed']);
        $viaUri = $this->check($this->member, ['file' => $this->freeName . '.mp4'], '/videos/' . $this->paidName . '/' . $this->freeName . '.mp4');
        $this->assertFalse($viaUri['allowed'], 'the directory of the original URL counts as well');
    }

    public function testUnmappedAndMalformedRequestsAreDenied(): void
    {
        $this->assertSame(Decision::NO_PRODUCT, $this->check($this->member, ['file' => 'video_999999_nothere.mp4'])['reason']);
        $this->assertFalse($this->check($this->member, [])['allowed']);
        $this->assertFalse($this->check($this->member, ['file' => '../../configuration.php'])['allowed']);
        $this->assertFalse($this->check($this->member, ['file' => "video_x\0.mp4", 'folder' => $this->paidName])['allowed'], 'NUL byte is discarded, the paid folder still needs an entitlement');
    }

    public function testRevocationAndExpiryTakeEffectOnTheNextRequest(): void
    {
        $q = ['file' => $this->paidName . '_SD.mp4'];
        $e = $this->grantRow($this->member, $this->paid, '2026-12-05 08:00:00');
        $this->assertTrue($this->check($this->member, $q)['allowed']);
        $this->clock->set('2026-12-05 08:00:00');
        $this->assertFalse($this->check($this->member, $q)['allowed'], 'expired');
        $this->clock->set('2026-12-04 09:00:00');
        $this->assertTrue($this->check($this->member, $q)['allowed']);
        $this->c->entitlements()->revoke($this->admin($this->coreAdminId()), $e, 'refund');
        $r = $this->check($this->member, $q);
        $this->assertSame([false, Decision::REVOKED], [$r['allowed'], $r['reason']], 'revoked, and the file hook has no cache');
    }

    public function testOwnerAdminAndInternalCallers(): void
    {
        $q = ['file' => $this->paidName . '_SD.mp4'];
        $this->assertTrue($this->check($this->tutor, $q)['allowed'], 'owner');
        $this->assertTrue($this->check($this->coreAdminId(), $q)['allowed'], 'admin');
        $this->assertSame('INTERNAL', $this->check(0, $q, '', '127.0.0.1')['reason'], 'AVideo components on the loopback address');
        $this->assertSame('INTERNAL', $this->check(0, $q, '', '::1')['reason']);
        $this->assertFalse($this->check(0, $q, '', '172.18.0.1')['allowed'], 'the docker bridge address is an external client');
        $this->assertFalse($this->check(0, $q, '', null)['allowed'], 'unknown address is not internal');
    }

    public function testAnotherMembersEntitlementDoesNotHelp(): void
    {
        $other = $this->addUser('other');
        $this->grantRow($other, $this->paid);
        $this->assertFalse($this->check($this->member, ['file' => $this->paidName . '_SD.mp4'])['allowed']);
        $this->assertTrue($this->check($other, ['file' => $this->paidName . '_SD.mp4'])['allowed']);
    }

    public function testGuardFailsClosed(): void
    {
        $this->assertTrue($this->db->query('DROP TABLE mh_video_products'), 'test setup: the table must be gone');
        $r = $this->check($this->member, ['file' => $this->freeName . '.mp4']);
        $this->assertSame([false, Decision::ERROR], [$r['allowed'], $r['reason']]);
    }
}
