<?php

use MagicBusiness\Services\Environment;
use MagicBusiness\Services\Hooks;
use MagicBusiness\Services\Logger;
use MagicBusiness\Services\Payments\ProviderEvent;
use MagicBusiness\Services\Payments\Providers;
use MagicBusiness\Services\Payments\SimulatorProvider;
use MagicBusiness\Services\ServiceException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Review fix A1 (issue 4 H1): the development-only features (payment simulator, playback probe) cannot run in production.
 * Each needs MH_ENV=development AND its own flag; MH_ENV unset, empty or anything else means production (fail closed).
 * No database and no AVideo needed.
 */
final class DevFeatureGuardTest extends TestCase
{
    /** @var array<int,array{0:string,1:string}> [level, line] of everything the logger wrote */
    private $lines = [];

    protected function setUp(): void
    {
        $this->lines = [];
        Environment::forgetReported();
        Logger::setThreshold('warning');
        Logger::setSink(function (string $level, string $line): void {
            $this->lines[] = [$level, $line];
        });
    }

    protected function tearDown(): void
    {
        Logger::setSink(null);
        Logger::setThreshold(null);
        Environment::forgetReported();
    }

    /** A length-only fixture (the simulator needs 16+ characters); not a credential of anything. */
    private static function longEnough(): string
    {
        return str_repeat('k', 32);
    }

    // ---------------------------------------------------------------- the rule itself ----

    /** @return array<string,array{0:?string,1:bool}> */
    public static function markers(): array
    {
        return [
            'development' => ['development', true],
            'production' => ['production', false],
            'unset' => [null, false],
            'empty' => ['', false],
            'capitalised' => ['Development', false],
            'upper case' => ['DEVELOPMENT', false],
            'leading space' => [' development', false],
            'trailing space' => ['development ', false],
            'trailing newline' => ["development\n", false],
            'abbreviation' => ['dev', false],
            'staging' => ['staging', false],
            'one' => ['1', false],
            'true' => ['true', false],
        ];
    }

    #[DataProvider('markers')]
    public function testOnlyTheExactWordDevelopmentIsDevelopment(?string $value, bool $expected): void
    {
        $this->assertSame($expected, Environment::isDevelopment($value));
        $this->assertSame($expected ? 'development' : 'production', Environment::name($value));
    }

    #[DataProvider('markers')]
    public function testAFeatureNeedsItsFlagAndTheDevelopmentMarker(?string $value, bool $isDevelopment): void
    {
        $this->assertSame($isDevelopment, Environment::allowsDevFeature('some feature', true, $value), 'flag on');
        $this->assertFalse(Environment::allowsDevFeature('some feature', false, $value), 'flag off is always off');
    }

    public function testARefusedFeatureIsReportedOncePerFeatureAndProcess(): void
    {
        $this->assertFalse(Environment::allowsDevFeature('payment simulator', true, null));
        $this->assertFalse(Environment::allowsDevFeature('payment simulator', true, 'production'));
        $this->assertFalse(Environment::allowsDevFeature('payment simulator', true, 'staging'));
        $this->assertCount(1, $this->lines, 'the same feature is reported once');
        $this->assertSame('warning', $this->lines[0][0]);
        $this->assertStringContainsString('MH_ENV', $this->lines[0][1]);
        $this->assertStringContainsString('payment simulator', $this->lines[0][1]);

        $this->assertFalse(Environment::allowsDevFeature('playback probe', true, null));
        $this->assertCount(2, $this->lines, 'another feature is reported separately');
        $this->assertStringContainsString('playback probe', $this->lines[1][1]);

        Environment::forgetReported();
        Environment::allowsDevFeature('payment simulator', true, null);
        $this->assertCount(3, $this->lines, 'forgetReported() starts over (tests only)');
    }

    public function testNothingIsReportedWhenThereIsNothingToRefuse(): void
    {
        Environment::allowsDevFeature('payment simulator', false, null);          // not asked for
        Environment::allowsDevFeature('payment simulator', false, 'production');
        Environment::allowsDevFeature('payment simulator', true, 'development');   // allowed
        $this->assertSame([], $this->lines);
    }

    public function testTheReportNamesTheStateInFixedWordsAndNeverEchoesTheRawValue(): void
    {
        $raw = 'Stag' . 'ing-' . bin2hex(random_bytes(6));
        Environment::allowsDevFeature('feature a', true, $raw);
        Environment::allowsDevFeature('feature b', true, null);
        Environment::allowsDevFeature('feature c', true, '');
        Environment::allowsDevFeature('feature d', true, 'production');
        $all = implode("\n", array_column($this->lines, 1));
        $this->assertStringNotContainsString($raw, $all, 'the raw MH_ENV value is never logged');
        $this->assertStringContainsString('unrecognised (treated as production)', $all);
        $this->assertStringContainsString('unset (treated as production)', $all);
        $this->assertSame(4, substr_count($all, '[MagicBusiness]'));
    }

    // ---------------------------------------------------------------- payment simulator ----

    public function testTheSimulatorIsOffInProductionEvenWithItsFlagAndSecret(): void
    {
        foreach ([null, '', 'production', 'Development', 'staging', 'dev'] as $marker) {
            $p = new SimulatorProvider(true, self::longEnough(), $marker);
            $label = var_export($marker, true);
            $this->assertFalse($p->canCheckout(), 'MH_ENV=' . $label);
            $this->assertFalse($p->acceptsWebhooks(), 'MH_ENV=' . $label);
        }
        $legacy = new SimulatorProvider(true, self::longEnough());   // a caller that does not pass the marker is production
        $this->assertFalse($legacy->canCheckout());
        $this->assertFalse($legacy->acceptsWebhooks());
    }

    public function testARefusedSimulatorRefusesEveryOperation(): void
    {
        $p = new SimulatorProvider(true, self::longEnough(), 'production');
        $this->assertCount(1, $this->lines, 'refused once, at construction');
        $this->assertSame('warning', $this->lines[0][0]);
        $this->assertStringNotContainsString(self::longEnough(), $this->lines[0][1], 'the log never carries the secret');

        $attempts = [
            'createCheckout' => static function (SimulatorProvider $p): void {
                $p->createCheckout(['order_no' => 'MH-TEST-1'], [], ['simulator' => 'https://example.test/pay']);
            },
            'parseWebhook' => static function (SimulatorProvider $p): void {
                $p->parseWebhook('{}', [], new DateTimeImmutable());
            },
            'refund' => static function (SimulatorProvider $p): void {
                $p->refund(['order_no' => 'MH-TEST-1'], null, 100, 'test');
            },
            'signedDelivery' => static function (SimulatorProvider $p): void {
                $p->signedDelivery('payment.succeeded', 'MH-TEST-1', 100, 'HKD');
            },
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt($p);
                $this->fail($name . ' must be refused in production');
            } catch (ServiceException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheSimulatorWorksInDevelopmentWithFlagAndSecret(): void
    {
        $p = new SimulatorProvider(true, self::longEnough(), 'development');
        $this->assertTrue($p->canCheckout());
        $this->assertTrue($p->acceptsWebhooks());
        $d = $p->signedDelivery('payment.succeeded', 'MH-TEST-1', 1000, 'HKD');
        $event = $p->parseWebhook($d['body'], $d['headers'], new DateTimeImmutable());
        $this->assertSame(ProviderEvent::PAYMENT_SUCCEEDED, $event->type);
        $this->assertSame([], $this->lines, 'nothing to report in development');
    }

    public function testTheSimulatorStillNeedsItsOwnFlagAndASecretInDevelopment(): void
    {
        $this->assertFalse((new SimulatorProvider(false, self::longEnough(), 'development'))->canCheckout(), 'flag off');
        $this->assertFalse((new SimulatorProvider(true, 'short', 'development'))->canCheckout(), 'secret shorter than 16 characters');
        $this->assertFalse((new SimulatorProvider(true, '', 'development'))->canCheckout(), 'no secret');
        $this->assertSame([], $this->lines, 'a switched-off simulator is not a refusal');
    }

    public function testTheProviderRegistryOffersTheSimulatorOnlyInDevelopment(): void
    {
        $base = ['MH_DEV_PAYMENT_SIMULATOR' => '1', 'MH_PAYSIM_SECRET' => self::longEnough()];
        $names = static function (array $values): array {
            $providers = Providers::fromEnv(static function (string $key) use ($values): ?string {
                return $values[$key] ?? null;
            });
            return array_map(static function ($p): string {
                return $p->name();
            }, $providers->checkoutProviders());
        };
        $this->assertSame([], $names($base), 'MH_ENV unset = production');
        $this->assertSame([], $names($base + ['MH_ENV' => 'production']));
        $this->assertSame([], $names($base + ['MH_ENV' => 'Development']), 'not the exact word');
        $this->assertSame(['simulator'], $names($base + ['MH_ENV' => 'development']));
        $this->assertSame([], $names(['MH_ENV' => 'development', 'MH_PAYSIM_SECRET' => self::longEnough()]), 'development without the flag');
        $this->assertSame([], $names(['MH_ENV' => 'development', 'MH_DEV_PAYMENT_SIMULATOR' => '1']), 'development without a secret');
    }

    // ---------------------------------------------------------------- playback probe ----

    public function testProbeSettingsNeedTheFlagTheDevelopmentMarkerAndAnActiveMode(): void
    {
        $cfg = ['mode' => 'deny', 'videoIds' => '42', 'userIds' => ''];
        $this->assertSame([], Hooks::probeSettings($cfg, '1'), 'no marker passed: production');
        $this->assertSame([], Hooks::probeSettings($cfg, '1', null));
        $this->assertSame([], Hooks::probeSettings($cfg, '1', 'production'));
        $this->assertSame([], Hooks::probeSettings($cfg, '1', 'Development'));
        $this->assertSame([], Hooks::probeSettings($cfg, null, 'development'), 'flag unset');
        $this->assertSame([], Hooks::probeSettings($cfg, '0', 'development'));
        $this->assertSame([], Hooks::probeSettings($cfg, 'true', 'development'), 'only the exact value 1');
        $this->assertSame([], Hooks::probeSettings(['mode' => 'off', 'videoIds' => '42'], '1', 'development'), 'mode off');
        $this->assertSame([], Hooks::probeSettings([], '1', 'development'));
        $this->assertSame($cfg, Hooks::probeSettings($cfg, '1', 'development'));
    }

    public function testTheProbeRefusalIsLoggedOnceAndNamesTheFeature(): void
    {
        $cfg = ['mode' => 'grant', 'videoIds' => '42', 'userIds' => '7'];
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame([], Hooks::probeSettings($cfg, '1', null));
        }
        $this->assertCount(1, $this->lines, 'one line per process, not one per request');
        $this->assertStringContainsString('playback probe', $this->lines[0][1]);
        $this->assertStringNotContainsString('42', str_replace('[MagicBusiness]', '', $this->lines[0][1]), 'configuration values are not logged');
    }

    public function testTheProbeIsSilentWhenItsFlagIsOff(): void
    {
        $this->assertSame([], Hooks::probeSettings(['mode' => 'grant', 'videoIds' => '42'], null));
        $this->assertSame([], Hooks::probeSettings(['mode' => 'grant', 'videoIds' => '42'], '0', 'production'));
        $this->assertSame([], $this->lines);
    }
}
