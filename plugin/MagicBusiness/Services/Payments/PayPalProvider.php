<?php

namespace MagicBusiness\Services\Payments;

use MagicBusiness\Services\ServiceException;

/**
 * PayPal: documented stub, UNVERIFIED and NOT implemented in Phase 1 (no sandbox credentials were supplied, and no
 * integration is claimed). It exists so the provider registry, the checkout page and the docs show where PayPal
 * plugs in: implement PaymentProvider (webhook verification through PayPal's verify-webhook-signature API, capture
 * events mapped to ProviderEvent) and register it in Providers::fromEnv(). Until then it is never offered.
 */
final class PayPalProvider implements PaymentProvider
{
    public const NAME = 'paypal';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'PayPal (not available)';
    }

    public function canCheckout(): bool
    {
        return false;
    }

    public function acceptsWebhooks(): bool
    {
        return false;
    }

    public function createCheckout(array $order, array $items, array $urls): CheckoutSession
    {
        throw ServiceException::provider('PayPal is not implemented (UNVERIFIED stub)');
    }

    public function parseWebhook(string $rawBody, array $headers, \DateTimeImmutable $now): ProviderEvent
    {
        throw ServiceException::notFound('Payment provider not enabled');
    }

    public function refund(array $order, ?array $payment, int $amountMinor, string $reason): RefundResult
    {
        throw ServiceException::provider('PayPal is not implemented (UNVERIFIED stub)');
    }
}
