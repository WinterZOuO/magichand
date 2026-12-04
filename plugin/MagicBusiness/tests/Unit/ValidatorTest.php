<?php

use MagicBusiness\Services\ServiceException;
use MagicBusiness\Services\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testId(): void
    {
        $this->assertSame(5, Validator::id('5'));
        $this->assertSame(7, Validator::id(7));
        foreach (['0', '-1', 'abc', '1.5', '', '01', null, [], '9999999999999999999', ' 5'] as $bad) {
            $this->assertRejected(static function () use ($bad) {
                Validator::id($bad);
            });
        }
    }

    public function testIntRange(): void
    {
        $this->assertSame(10, Validator::intRange('10', 0, 20));
        $this->assertSame(0, Validator::intRange(0, 0, 20));
        $this->assertRejected(static function () {
            Validator::intRange('21', 0, 20);
        });
        $this->assertRejected(static function () {
            Validator::intRange('x', 0, 20);
        });
        $this->assertRejected(static function () {
            Validator::intRange('1.5', 0, 20);
        });
    }

    public function testTextTrimsStripsNulBytesAndCountsCharacters(): void
    {
        $this->assertSame('hello', Validator::text("  hel\0lo  ", 1, 10));
        $this->assertSame('魔術', Validator::text('魔術', 2, 2), 'length is counted in characters, not bytes');
        $this->assertRejected(static function () {
            Validator::text('   ', 1, 10);
        });
        $this->assertRejected(static function () {
            Validator::text(str_repeat('a', 11), 1, 10);
        });
        $this->assertRejected(static function () {
            Validator::text([], 1, 10);
        });
        $this->assertNull(Validator::optionalText('  ', 10));
        $this->assertNull(Validator::optionalText(null, 10));
        $this->assertSame('x', Validator::optionalText(' x ', 10));
    }

    public function testEnumCurrencyTokenFlag(): void
    {
        $this->assertSame('A', Validator::enum('A', ['A', 'B']));
        $this->assertRejected(static function () {
            Validator::enum('C', ['A', 'B']);
        });
        $this->assertRejected(static function () {
            Validator::enum(1, [1, 2]);
        });
        $this->assertSame('HKD', Validator::currency('HKD'));
        $this->assertRejected(static function () {
            Validator::currency('XXX');
        });
        $this->assertRejected(static function () {
            Validator::currency('hkd');
        });
        $this->assertSame('MH123_a-b.c', Validator::token('MH123_a-b.c'));
        $this->assertRejected(static function () {
            Validator::token("a b");
        });
        $this->assertRejected(static function () {
            Validator::token("a'; DROP TABLE x;--");
        });
        $this->assertSame(1, Validator::flag('1'));
        $this->assertSame(1, Validator::flag('on'));
        $this->assertSame(0, Validator::flag('0'));
        $this->assertSame(0, Validator::flag(null));
        $this->assertSame(0, Validator::flag('2'));
    }

    private function assertRejected(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected a validation failure');
        } catch (ServiceException $e) {
            $this->assertSame('validation', $e->errorCode());
        }
    }
}
