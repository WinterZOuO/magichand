<?php

use MagicBusiness\Services\Csrf;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    private const SECRET = 'unit-test-secret-not-a-real-one';

    public function testRoundTrip(): void
    {
        $t = Csrf::issue(5, 'session-A', self::SECRET, 60, 1000);
        $this->assertTrue(Csrf::verify($t, 5, 'session-A', self::SECRET, 1010));
    }

    public function testBoundToUserSessionAndSecret(): void
    {
        $t = Csrf::issue(5, 'session-A', self::SECRET, 60, 1000);
        $this->assertFalse(Csrf::verify($t, 6, 'session-A', self::SECRET, 1010), 'other user');
        $this->assertFalse(Csrf::verify($t, 5, 'session-B', self::SECRET, 1010), 'other session');
        $this->assertFalse(Csrf::verify($t, 5, 'session-A', 'another-secret', 1010), 'other secret');
    }

    public function testExpired(): void
    {
        $t = Csrf::issue(5, 'session-A', self::SECRET, 60, 1000);
        $this->assertFalse(Csrf::verify($t, 5, 'session-A', self::SECRET, 1061));
    }

    public function testRejectsAnonymousAndGarbage(): void
    {
        $t = Csrf::issue(0, 'session-A', self::SECRET, 60, 1000);
        $this->assertFalse(Csrf::verify($t, 0, 'session-A', self::SECRET, 1010), 'anonymous user id 0');
        $this->assertFalse(Csrf::verify('', 5, 'session-A', self::SECRET, 1010));
        $this->assertFalse(Csrf::verify('no-dot', 5, 'session-A', self::SECRET, 1010));
        $this->assertFalse(Csrf::verify('a.b.c', 5, 'session-A', self::SECRET, 1010));
        $this->assertFalse(Csrf::verify($t, 5, '', self::SECRET, 1010), 'empty session id');
    }

    public function testTamperedPayloadFails(): void
    {
        $t = Csrf::issue(5, 'session-A', self::SECRET, 60, 1000);
        [$payload, $mac] = explode('.', $t);
        $forged = rtrim(strtr(base64_encode('9.' . substr(hash('sha256', 'session-A'), 0, 24) . '.9999999999'), '+/', '-_'), '=');
        $this->assertFalse(Csrf::verify($forged . '.' . $mac, 9, 'session-A', self::SECRET, 1010));
    }

    public function testThePurposeKeyIsDerivedFromTheSiteSecretAndNeverTheSecretItself(): void
    {
        $key = Csrf::keyFor('site-salt-not-a-real-one');
        $this->assertSame(64, strlen($key));
        $this->assertNotSame('site-salt-not-a-real-one', $key);
        $this->assertSame($key, Csrf::keyFor('site-salt-not-a-real-one'), 'deterministic');
        $this->assertNotSame($key, Csrf::keyFor('another-site-salt'));
        $token = Csrf::issue(5, 'session-A', $key, 60, 1000);
        $this->assertTrue(Csrf::verify($token, 5, 'session-A', $key, 1010));
        $this->assertFalse(Csrf::verify($token, 5, 'session-A', 'site-salt-not-a-real-one', 1010), 'the raw salt is a different key');
    }

    public function testWithoutASiteSecretNothingVerifies(): void
    {
        $this->assertSame('', Csrf::keyFor(''));
        $token = Csrf::issue(5, 'session-A', Csrf::keyFor(''), 60, 1000);
        $this->assertFalse(Csrf::verify($token, 5, 'session-A', Csrf::keyFor(''), 1010));
    }

    public function testOriginMatching(): void
    {
        $site = 'https://localhost:8443/';
        $this->assertTrue(Csrf::originMatches('https://localhost:8443', $site));
        $this->assertFalse(Csrf::originMatches('https://localhost:9999', $site), 'port differs');
        $this->assertFalse(Csrf::originMatches('http://localhost:8443', $site), 'scheme differs');
        $this->assertFalse(Csrf::originMatches('https://evil.example', $site));
        $this->assertFalse(Csrf::originMatches(null, $site), 'missing Origin rejected');
        $this->assertFalse(Csrf::originMatches('', $site));
        $this->assertTrue(Csrf::originMatches('https://example.com', 'https://example.com/'), 'implicit 443');
    }
}
