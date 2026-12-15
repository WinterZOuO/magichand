<?php

use MagicBusiness\Services\Logger;
use MagicBusiness\Services\Redactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedactorTest extends TestCase
{
    #[DataProvider('secretStrings')]
    public function testStringSecretsAreMasked(string $input, string $mustNotContain): void
    {
        $out = Redactor::string($input);
        $this->assertStringNotContainsString($mustNotContain, $out, "leaked in: {$out}");
    }

    public static function secretStrings(): array
    {
        // Fake values in REAL formats (the Redactor matches formats, so the test needs them). They are assembled at runtime from
        // pieces, so no complete key-shaped literal sits in the repository for secret scanners to flag (review fix A11); the
        // Redactor receives exactly the same full strings as before.
        $stripe = 'sk_' . 'live_' . '51ABCDEFGHIJKLMNOP';
        $webhook = 'whsec' . '_' . 'abcdefghijklmnopqrstuvwxyz012345';
        $awsExample = 'AKIA' . 'IOSFODNN7EXAMPLE';                      // the example key of the AWS documentation
        $jwtSignature = 'SflKxwRJSMeKKF2QT4' . 'fwpMeJf36POk6yJV';
        $jwt = 'eyJhbGciOiJIUzI1NiJ9' . '.' . 'eyJzdWIiOiIxMjM0NTY3ODkwIn0' . '.' . $jwtSignature;
        return [
            'bearer header' => ['Authorization: Bearer abcdefghijklmnop1234567890', 'abcdefghijklmnop1234567890'],
            'password kv' => ['login failed password=Sup3rS3cret! user=bob', 'Sup3rS3cret!'],
            'json password' => ['{"user":"bob","password":"hunter2hunter2"}', 'hunter2hunter2'],
            'api key' => ['apikey=' . $awsExample, $awsExample],
            'url credentials' => ['mysql://avideo:dbp4ssw0rd@db:3306/avideo', 'dbp4ssw0rd'],
            'stripe key' => ['using ' . $stripe, $stripe],
            'webhook secret' => [$webhook, $webhook],
            'jwt' => ['token ' . $jwt, 'SflKxwRJSMeKKF2QT4'],
            'card number (Luhn valid)' => ['paid with 4111 1111 1111 1111 today', '4111 1111 1111 1111'],
        ];
    }

    public function testNonLuhnDigitRunsAreKept(): void
    {
        $this->assertStringContainsString('1234567890123', Redactor::string('order ref 1234567890123'));
    }

    public function testArrayKeysAreMaskedRecursively(): void
    {
        $out = Redactor::value([
            'users_id' => 7,
            'password' => 'x',
            'nested' => ['apiKey' => 'k', 'Authorization' => 'Bearer zzz', 'keep' => 'visible'],
        ]);
        $this->assertSame(7, $out['users_id']);
        $this->assertSame(Redactor::MASK, $out['password']);
        $this->assertSame(Redactor::MASK, $out['nested']['apiKey']);
        $this->assertSame(Redactor::MASK, $out['nested']['Authorization']);
        $this->assertSame('visible', $out['nested']['keep']);
    }

    public function testLoggerAlwaysRedactsAndHonoursLevel(): void
    {
        $lines = [];
        Logger::setSink(static function (string $level, string $line) use (&$lines): void {
            $lines[] = [$level, $line];
        });
        Logger::setThreshold('warning');
        try {
            Logger::error('db failure', ['dsn' => 'mysql://u:topsecretpw@db/x', 'secret' => 'abc']);
            Logger::info('not written at warning level');
            Logger::warning('password=letmein123 rejected');
        } finally {
            Logger::setSink(null);
            Logger::setThreshold(null);
        }
        $this->assertCount(2, $lines);
        $joined = implode("\n", array_column($lines, 1));
        $this->assertStringStartsWith('[MagicBusiness] ', $lines[0][1]);
        $this->assertStringNotContainsString('topsecretpw', $joined);
        $this->assertStringNotContainsString('letmein123', $joined);
        $this->assertStringNotContainsString('"secret":"abc"', $joined);
    }
}
