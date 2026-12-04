<?php

use MagicBusiness\Controllers\RefController;

/** The referral link: remembers a valid code in a cookie and always lands the visitor on the sign-up page. */
final class RefControllerTest extends Phase1TestCase
{
    private const SITE = 'https://magichand.test/';

    public function testAValidCodeSetsA30DayCookieAndGoesToSignUp(): void
    {
        $owner = $this->addUser('inviter');
        $code = $this->c->referrals()->codeFor($owner);
        $now = $this->clock->now()->getTimestamp();
        $r = RefController::handle($this->c, strtolower($code), '198.51.100.5', self::SITE, $now);
        $this->assertSame('https://magichand.test/signUp', $r['location']);
        $this->assertSame(['name' => 'mh_ref', 'value' => $code, 'expires' => $now + 30 * 86400], $r['cookie']);
    }

    public function testBadUnknownAndOddInputsNeverSetACookieButStillReachSignUp(): void
    {
        $this->c->referrals()->codeFor($this->addUser('inviter'));
        foreach ([null, '', 'x', 'ZZZZZZZZ', '../../etc', "AB\r\nSet-Cookie: x=1", ['a'], str_repeat('A', 40), 12345678] as $input) {
            $r = RefController::handle($this->c, $input, '198.51.100.6', self::SITE, 1);
            $this->assertNull($r['cookie'], json_encode($input));
            $this->assertSame('https://magichand.test/signUp', $r['location']);
        }
    }

    public function testTheLinkIsRateLimitedWithoutBreakingTheVisitor(): void
    {
        $code = $this->c->referrals()->codeFor($this->addUser('inviter'));
        $with = 0;
        for ($i = 0; $i < 63; $i++) {
            $r = RefController::handle($this->c, $code, '198.51.100.7', self::SITE, 1);
            $this->assertSame('https://magichand.test/signUp', $r['location']);
            $with += $r['cookie'] === null ? 0 : 1;
        }
        $this->assertSame(60, $with, 'past the limit the visitor still reaches sign-up, only the cookie is withheld');
    }

    public function testTheCookieDrivesTheRelationshipAtSignup(): void
    {
        $owner = $this->addUser('inviter');
        $code = $this->c->referrals()->codeFor($owner);
        $cookie = RefController::handle($this->c, $code, '198.51.100.8', self::SITE, 1)['cookie'];
        $newcomer = $this->addUser('newcomer');
        $this->assertNotNull($this->c->referrals()->applyAtSignup($newcomer, $cookie['value'], '198.51.100.8'));
        $this->assertSame($owner, (int) $this->db->query('SELECT referrer_users_id FROM mh_referrals WHERE referred_users_id = ' . $newcomer)->fetch_row()[0]);
    }
}
