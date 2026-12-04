<?php

use MagicBusiness\Services\Hooks;

/** The logic behind the AVideo hooks, against the real schema (the plugin class itself is covered by PluginContractTest). */
final class HooksTest extends Phase1TestCase
{
    /** @var int */
    private $tutor;
    /** @var int */
    private $member;
    /** @var int */
    private $paid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tutor = $this->makeTutor('tutor');
        $this->member = $this->addUser('member');
        $this->paid = $this->publishedVideo($this->tutor, ['price_minor' => 2800]);
    }

    public function testWatchVoteIsNeverNoOpinion(): void
    {
        $hooks = new Hooks($this->c);
        $this->assertSame(-1, $hooks->watchVote($this->member, $this->paid), 'unentitled member');
        $this->assertSame(-1, $hooks->watchVote(0, $this->paid), 'anonymous');
        $this->assertSame(-1, $hooks->watchVote($this->member, 987654), 'video MagicHand does not sell');
        $this->assertSame(-1, $hooks->watchVote($this->member, 0));
        $this->grantRow($this->member, $this->paid);
        $this->assertSame(1, $hooks->watchVote($this->member, $this->paid));
        $this->assertSame(1, $hooks->watchVote($this->tutor, $this->paid), 'owner');
        $this->assertSame(1, $hooks->watchVote($this->coreAdminId(), $this->paid), 'admin');
    }

    public function testDevProbeOnlyDecidesForTheVideosItLists(): void
    {
        $probe = ['mode' => 'grant', 'videoIds' => '4242', 'userIds' => (string) $this->member];
        $hooks = new Hooks($this->c, $probe);
        $this->assertSame(1, $hooks->watchVote($this->member, 4242), 'probe approves a listed video for a listed user even without a product');
        $this->assertSame(-1, $hooks->watchVote($this->tutor, 4242), 'probe grant mode denies every other user');
        $this->grantRow($this->member, $this->paid);
        $this->assertSame(1, $hooks->watchVote($this->member, $this->paid), 'videos the probe does not list follow the Entitlement Service');
        $unlisted = $this->addUser('other');
        $this->assertSame(-1, $hooks->watchVote($unlisted, $this->paid));

        $deny = new Hooks($this->c, ['mode' => 'deny', 'videoIds' => (string) $this->paid, 'userIds' => '']);
        $this->assertSame(-1, $deny->watchVote($this->member, $this->paid), 'probe deny wins for a listed video');
    }

    public function testMediaVerdictUsesTheMediaGuard(): void
    {
        $name = (string) $this->db->query("SELECT filename FROM videos WHERE id = {$this->paid}")->fetch_row()[0];
        $hooks = new Hooks($this->c);
        $q = ['file' => $name . '_SD.mp4', 'folder' => $name . '/'];
        $this->assertFalse($hooks->mediaVerdict($this->member, $q, '', '203.0.113.5')['allowed']);
        $this->grantRow($this->member, $this->paid);
        $this->assertTrue($hooks->mediaVerdict($this->member, $q, '', '203.0.113.5')['allowed']);
    }

    public function testUploadVoteFollowsTheTutorStatus(): void
    {
        $hooks = new Hooks($this->c);
        $this->assertSame(1, $hooks->uploadVote($this->tutor));
        $this->assertSame(0, $hooks->uploadVote($this->member), 'members: AVideo decides');
        $this->assertSame(0, $hooks->uploadVote(0));
        $this->c->tutors()->suspend($this->admin($this->coreAdminId()), $this->tutor);
        $this->assertSame(-1, $hooks->uploadVote($this->tutor), 'a suspended tutor cannot upload even if AVideo says canUpload');
    }

    public function testSignupCreatesTheMemberRoleOnce(): void
    {
        $hooks = new Hooks($this->c);
        $u = $this->addUser('newbie');
        $this->assertSame(0, $this->rows('mh_user_roles', "users_id = $u"));
        $hooks->signedUp($u);
        $hooks->signedUp($u);
        $this->assertSame(1, $this->rows('mh_user_roles', "users_id = $u AND role = 'MEMBER' AND status = 'ACTIVE'"));
        $hooks->signedUp(999999);   // unknown id: no row, no error
        $this->assertSame(0, $this->rows('mh_user_roles', 'users_id = 999999'));
    }
}
