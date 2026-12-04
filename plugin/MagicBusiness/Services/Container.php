<?php

namespace MagicBusiness\Services;

/**
 * Wiring of the plugin's services (one instance per request). Production uses fromAvideo(); tests build a
 * Container on a scratch schema with a FixedClock and a fake gateway. Services only receive their collaborators,
 * so nothing else in the plugin reaches for globals.
 */
final class Container
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var AvideoGateway */
    private $gateway;
    /** @var array<string,object> */
    private $instances = [];
    /** @var array<string,string>|null explicit environment (tests); null = the process environment */
    private $env;

    /** @param array<string,string>|null $env */
    public function __construct(Db $db, Clock $clock, AvideoGateway $gateway, ?array $env = null)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->gateway = $gateway;
        $this->env = $env;
    }

    /** Configuration value from the environment (secrets live there, never in the database). */
    public function env(string $key): ?string
    {
        if ($this->env !== null) {
            return $this->env[$key] ?? null;
        }
        $value = getenv($key);
        return $value === false ? null : (string) $value;
    }

    /** Production wiring on AVideo's shared connection. */
    public static function fromAvideo(): self
    {
        global $global;
        $db = new Db(StatusService::db());
        $videosDir = rtrim((string) ($global['systemRootPath'] ?? ''), '/\\') . '/videos';
        return new self($db, new SystemClock(), new SqlAvideoGateway($db, $videosDir));
    }

    public function db(): Db
    {
        return $this->db;
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function gateway(): AvideoGateway
    {
        return $this->gateway;
    }

    public function settings(): Settings
    {
        return $this->once('settings', function () {
            return new Settings($this->db, $this->clock);
        });
    }

    public function audit(): AuditLog
    {
        return $this->once('audit', function () {
            return new AuditLog($this->db, $this->clock);
        });
    }

    public function rateLimiter(): RateLimiter
    {
        return $this->once('rateLimiter', function () {
            return new RateLimiter($this->db, $this->clock);
        });
    }

    public function roles(): RoleService
    {
        return $this->once('roles', function () {
            return new RoleService($this->db, $this->clock, $this->gateway, $this->audit());
        });
    }

    public function tutors(): TutorService
    {
        return $this->once('tutors', function () {
            return new TutorService($this->db, $this->clock, $this->gateway, $this->roles(), $this->audit());
        });
    }

    public function commissions(): CommissionService
    {
        return $this->once('commissions', function () {
            return new CommissionService($this->db, $this->clock, $this->settings(), $this->audit());
        });
    }

    public function catalog(): CatalogService
    {
        return $this->once('catalog', function () {
            return new CatalogService($this->db, $this->clock, $this->gateway, $this->roles(), $this->settings(), $this->audit());
        });
    }

    public function entitlements(): EntitlementService
    {
        return $this->once('entitlements', function () {
            return new EntitlementService($this->db, $this->clock, $this->gateway, $this->roles(), $this->audit());
        });
    }

    public function mediaGuard(): MediaGuard
    {
        return $this->once('mediaGuard', function () {
            $env = $this->env('MH_INTERNAL_ADDRESSES');
            $addresses = $env !== null && trim($env) !== '' ? array_map('trim', explode(',', $env)) : ['127.0.0.1', '::1'];
            return new MediaGuard($this->gateway, $this->entitlements(), $addresses);
        });
    }

    public function ledger(): Ledger
    {
        return $this->once('ledger', function () {
            return new Ledger($this->db, $this->clock);
        });
    }

    public function memberships(): MembershipService
    {
        return $this->once('memberships', function () {
            return new MembershipService($this->db, $this->clock);
        });
    }

    public function orders(): OrderService
    {
        return $this->once('orders', function () {
            return new OrderService($this->db, $this->clock, $this->gateway, $this->roles(), $this->entitlements(), $this->catalog(), $this->settings(), $this->audit());
        });
    }

    public function providers(): Payments\Providers
    {
        return $this->once('providers', function () {
            return Payments\Providers::fromEnv(function (string $key): ?string {
                return $this->env($key);
            });
        });
    }

    public function payments(): PaymentService
    {
        return $this->once('payments', function () {
            return new PaymentService($this->db, $this->clock, $this->providers(), $this->orders(), $this->entitlements(), $this->memberships(), $this->commissions(), $this->ledger(), $this->audit());
        });
    }

    public function maturity(): MaturityService
    {
        return $this->once('maturity', function () {
            return new MaturityService($this->db, $this->clock, $this->ledger(), $this->audit());
        });
    }

    public function reconciliation(): Reconciliation
    {
        return $this->once('reconciliation', function () {
            return new Reconciliation($this->db, $this->clock);
        });
    }

    public function payouts(): PayoutService
    {
        return $this->once('payouts', function () {
            return new PayoutService($this->db, $this->clock, $this->roles(), $this->ledger(), $this->settings(), $this->audit());
        });
    }

    public function referrals(): ReferralService
    {
        return $this->once('referrals', function () {
            return new ReferralService($this->db, $this->clock, $this->gateway, $this->audit());
        });
    }

    public function reports(): Reports
    {
        return $this->once('reports', function () {
            return new Reports($this->db, $this->clock, $this->gateway, $this->ledger(), $this->memberships(), $this->entitlements());
        });
    }

    public function api(): ApiService
    {
        return $this->once('api', function () {
            return new ApiService($this->entitlements(), $this->reconciliation(), $this->rateLimiter());
        });
    }

    public function maintenance(): Maintenance
    {
        return $this->once('maintenance', function () {
            return new Maintenance($this->db, $this->clock, $this->maturity(), $this->orders(), $this->rateLimiter());
        });
    }

    /**
     * @template T of object
     * @param callable():T $factory
     * @return T
     */
    private function once(string $key, callable $factory)
    {
        if (!isset($this->instances[$key])) {
            $this->instances[$key] = $factory();
        }
        return $this->instances[$key];
    }
}
