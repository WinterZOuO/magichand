<?php

namespace MagicBusiness\Services\Payments;

use MagicBusiness\Services\Environment;
use MagicBusiness\Services\ServiceException;

/** The set of payment providers known to this installation. */
final class Providers
{
    /** @var array<string,PaymentProvider> */
    private $providers = [];

    /** @param PaymentProvider[] $providers */
    public function __construct(array $providers)
    {
        foreach ($providers as $p) {
            $this->providers[$p->name()] = $p;
        }
    }

    /**
     * Production wiring from environment values only (never from the database or the plugin configuration).
     * The simulator is built with MH_ENV as well: its flag alone never switches it on (Services/Environment.php).
     * @param callable(string):?string $env
     */
    public static function fromEnv(callable $env): self
    {
        return new self([
            new SimulatorProvider($env('MH_DEV_PAYMENT_SIMULATOR') === '1', (string) $env('MH_PAYSIM_SECRET'), $env(Environment::VARIABLE)),
            new StripeProvider((string) $env('MH_STRIPE_SECRET_KEY'), (string) $env('MH_STRIPE_WEBHOOK_SECRET')),
            new PayPalProvider(),
        ]);
    }

    public function get(string $name): PaymentProvider
    {
        if (!isset($this->providers[$name])) {
            throw ServiceException::notFound('Payment provider not found');
        }
        return $this->providers[$name];
    }

    /** @return PaymentProvider[] providers a buyer may choose at checkout */
    public function checkoutProviders(): array
    {
        return array_values(array_filter($this->providers, static function (PaymentProvider $p): bool {
            return $p->canCheckout();
        }));
    }
}
