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
        return [
            'bearer header' => ['Authorization: Bearer abcdefghijklmnop1234567890', 'abcdefghijklmnop1234567890'],
            'password kv' => ['login failed password=Sup3rS3cret! user=bob', 'Sup3rS3cret!'],
            'json password' => ['{"user":"bob","password":"hunter2hunter2"}', 'hunter2hunter2'],
            'api key' => ['apikey=AKIAIOSFODNN7EXAMPLE', 'AKIAIOSFODNN7EXAMPLE'],
            'url credentials' => ['mysql://avideo:dbp4ssw0rd@db:3306/avideo', 'dbp4ssw0rd'],
            'stripe key' => ['using sk_live_51ABCDEFGHIJKLMNOP', 'sk_live_51ABCDEFGHIJKLMNOP'],
            'webhook secret' => ['whsec_abcdefghijklmnopqrstuvwxyz012345', 'whsec_abcdefghijklmnopqrstuvwxyz012345'],
            'jwt' => ['token eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV', 'SflKxwRJSMeKKF2QT4'],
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
