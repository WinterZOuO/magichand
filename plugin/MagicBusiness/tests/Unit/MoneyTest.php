<?php

use MagicBusiness\Services\Money;
use MagicBusiness\Services\ServiceException;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testSpecExampleHkd100At30Percent(): void
    {
        // MASTER-PROMPT 1.6: price HKD 100, tutor 70 percent, platform 30 percent.
        $this->assertSame([3000, 7000], Money::split(10000, 3000));
    }

    public function testRoundingIsHalfUpAndTutorGetsTheRemainder(): void
    {
        $this->assertSame([30, 71], Money::split(101, 3000));   // 30.3 -> 30
        $this->assertSame([32, 73], Money::split(105, 3000));   // 31.5 -> 32 (half up)
        $this->assertSame([1, 0], Money::split(1, 5000));        // 0.5 -> 1
        $this->assertSame([0, 1], Money::split(1, 4999));        // 0.4999 -> 0
    }

    public function testBoundaryRates(): void
    {
        $this->assertSame([0, 12345], Money::split(12345, 0));
        $this->assertSame([12345, 0], Money::split(12345, 10000));
        $this->assertSame([0, 0], Money::split(0, 3000));
    }

    public function testPlatformPlusTutorAlwaysEqualsGross(): void
    {
        foreach ([0, 1, 2, 3, 99, 100, 101, 999, 12345, 999999999, Money::MAX_MINOR] as $gross) {
            foreach ([0, 1, 1234, 3000, 3333, 5000, 9999, 10000] as $bps) {
                [$p, $t] = Money::split($gross, $bps);
                $this->assertSame($gross, $p + $t, "gross=$gross bps=$bps");
                $this->assertGreaterThanOrEqual(0, $p);
                $this->assertGreaterThanOrEqual(0, $t);
            }
        }
    }

    public function testSplitRejectsInvalidInput(): void
    {
        foreach ([[-1, 3000], [100, -1], [100, 10001], [Money::MAX_MINOR + 1, 3000]] as [$g, $b]) {
            try {
                Money::split($g, $b);
                $this->fail("must reject gross=$g bps=$b");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testFormat(): void
    {
        $this->assertSame('HKD 100.00', Money::format(10000, 'HKD'));
        $this->assertSame('HKD 0.05', Money::format(5, 'HKD'));
        $this->assertSame('HKD -2.50', Money::format(-250, 'HKD'));
        $this->assertSame('JPY 500', Money::format(500, 'JPY'));
    }

    public function testParseMajorAcceptsPlainDecimalsOnly(): void
    {
        $this->assertSame(5800, Money::parseMajor('58', 'HKD'));
        $this->assertSame(5850, Money::parseMajor('58.5', 'HKD'));
        $this->assertSame(5850, Money::parseMajor(' 58.50 ', 'HKD'));
        $this->assertSame(1, Money::parseMajor('0.01', 'HKD'));
        $this->assertSame(100, Money::parseMajor('100', 'JPY'));
        foreach (['-1', '1,000', '1.234', 'abc', '', '1e3', '.5', '1.', '+5', '99999999999999'] as $bad) {
            try {
                Money::parseMajor($bad, 'HKD');
                $this->fail("must reject '$bad'");
            } catch (ServiceException $e) {
                $this->assertSame('validation', $e->errorCode());
            }
        }
        $this->expectException(ServiceException::class);
        Money::parseMajor('100.5', 'JPY');
    }

    public function testToMajorIsTheInverseOfParseMajor(): void
    {
        foreach ([['HKD', 0, '0.00'], ['HKD', 5, '0.05'], ['HKD', 10050, '100.50'], ['HKD', 10000, '100.00'], ['JPY', 1234, '1234'], ['USD', 99, '0.99']] as [$cur, $minor, $text]) {
            $this->assertSame($text, Money::toMajor($minor, $cur), "$cur $minor");
            $this->assertSame($minor, Money::parseMajor($text, $cur));
        }
        $this->assertSame('-5.00', Money::toMajor(-500, 'HKD'));
    }

    public function testParsePercentGivesBasisPoints(): void
    {
        foreach (['15' => 1500, '12.5' => 1250, '12.50' => 1250, '0' => 0, '0.01' => 1, '99.99' => 9999, '100' => 10000, '100.00' => 10000, ' 30 ' => 3000] as $in => $bps) {
            $this->assertSame($bps, Money::parsePercent((string) $in), (string) $in);
        }
        foreach (['', '-1', '+5', '1e1', '100.01', '101', '12.345', '1,5', 'abc', '5%', '.5', '5.'] as $bad) {
            try {
                Money::parsePercent($bad);
                $this->fail("'$bad' must be rejected");
            } catch (ServiceException $e) {
                $this->assertSame('validation', $e->errorCode(), $bad);
            }
        }
    }

    public function testAddIntervalClampsToMonthEndAndKeepsTime(): void
    {
        $utc = new DateTimeZone('UTC');
        $at = static function (string $s) use ($utc) {
            return new DateTimeImmutable($s, $utc);
        };
        $this->assertSame('2027-02-28 10:00:00', Money::addInterval($at('2027-01-31 10:00:00'), 'MONTH')->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-04 08:15:30', Money::addInterval($at('2026-12-04 08:15:30'), 'QUARTER')->format('Y-m-d H:i:s'));
        $this->assertSame('2027-12-04 08:15:30', Money::addInterval($at('2026-12-04 08:15:30'), 'YEAR')->format('Y-m-d H:i:s'));
        $this->assertSame('2029-02-28 00:00:00', Money::addInterval($at('2028-02-29 00:00:00'), 'YEAR')->format('Y-m-d H:i:s'));
        $this->expectException(\InvalidArgumentException::class);
        Money::addInterval($at('2026-12-04 00:00:00'), 'WEEK');
    }
}
