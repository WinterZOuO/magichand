<?php

namespace MagicBusiness\Services\Payments;

/**
 * What the business layer needs from a payment provider. Providers never touch the database: they create checkout
 * sessions, verify and parse webhook deliveries into ProviderEvent objects, and ask for refunds. Settlement is the
 * business layer's job (PaymentService) and happens ONLY from a verified webhook event.
 */
interface PaymentProvider
{
    /** Stable lower-case identifier stored in mh_orders.provider / mh_payments.provider. */
    public function name(): string;

    public function label(): string;

    /** True when buyers may start a checkout with this provider. */
    public function canCheckout(): bool;

    /** True when the webhook endpoint of this provider is live (secret configured). */
    public function acceptsWebhooks(): bool;

    /**
     * @param array<string,mixed> $order order row (order_no, total_minor, currency)
     * @param array<int,array<string,mixed>> $items order item rows
     * @param array<string,string> $urls return, cancel, simulator
     * @throws \MagicBusiness\Services\ServiceException when the provider cannot create the checkout
     */
    public function createCheckout(array $order, array $items, array $urls): CheckoutSession;

    /**
     * Verify the authenticity and freshness of a webhook delivery and turn it into a normalised event.
     * @param array<string,string> $headers header names in lower case
     * @throws \MagicBusiness\Services\ServiceException bad_request when the signature or body is not acceptable
     */
    public function parseWebhook(string $rawBody, array $headers, \DateTimeImmutable $now): ProviderEvent;

    /**
     * Ask the provider to refund a payment in full.
     * @param array<string,mixed> $order
     * @param array<string,mixed>|null $payment the CHARGE row
     */
    public function refund(array $order, ?array $payment, int $amountMinor, string $reason): RefundResult;
}
