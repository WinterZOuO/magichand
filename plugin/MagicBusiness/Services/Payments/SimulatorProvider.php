<?php

namespace MagicBusiness\Services\Payments;

use MagicBusiness\Services\Environment;
use MagicBusiness\Services\Money;
use MagicBusiness\Services\ServiceException;

/**
 * DEVELOPMENT payment provider. It stands in for Stripe/PayPal so the whole purchase flow can be exercised without any
 * payment account: it "pays" by delivering a SIGNED webhook (HMAC-SHA256 with MH_PAYSIM_SECRET, same scheme as Stripe)
 * to the same settlement code a real provider would reach. It refuses to do anything unless ALL of these hold: its flag
 * (MH_DEV_PAYMENT_SIMULATOR=1), the environment marker MH_ENV=development, and a secret of at least 16 characters.
 * The marker is what keeps it out of production: a production host (MH_ENV unset or "production") never runs it, even
 * with the flag copied over from a development .env (see Services/Environment.php).
 */
final class SimulatorProvider implements PaymentProvider
{
    public const NAME = 'simulator';
    public const SIGNATURE_HEADER = 'x-mh-signature';
    private const FEATURE = 'payment simulator';

    /** @var bool */
    private $enabled;
    /** @var string */
    private $secret;

    /**
     * @param bool        $enabled     the flag MH_DEV_PAYMENT_SIMULATOR === '1'
     * @param string|null $environment raw MH_ENV; null (not passed, not set) = production = the simulator stays off
     */
    public function __construct(bool $enabled, string $secret, ?string $environment = null)
    {
        $this->enabled = Environment::allowsDevFeature(self::FEATURE, $enabled, $environment);
        $this->secret = $secret;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'Payment simulator (development only)';
    }

    private function active(): bool
    {
        return $this->enabled && strlen($this->secret) >= 16;
    }

    public function canCheckout(): bool
    {
        return $this->active();
    }

    public function acceptsWebhooks(): bool
    {
        return $this->active();
    }

    public function createCheckout(array $order, array $items, array $urls): CheckoutSession
    {
        if (!$this->active()) {
            throw ServiceException::provider('The payment simulator is disabled');
        }
        return new CheckoutSession('sim_' . bin2hex(random_bytes(8)), (string) $urls['simulator']);
    }

    public function parseWebhook(string $rawBody, array $headers, \DateTimeImmutable $now): ProviderEvent
    {
        if (!$this->active()) {
            throw ServiceException::notFound('Payment provider not enabled');
        }
        Signature::verify($headers[self::SIGNATURE_HEADER] ?? null, $rawBody, $this->secret, $now->getTimestamp());
        $d = json_decode($rawBody, true, 8);
        if (!is_array($d)) {
            throw ServiceException::badRequest('Body is not JSON');
        }
        $id = $d['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_.:-]{3,120}$/', $id)) {
            throw ServiceException::badRequest('Invalid event id');
        }
        $rawType = (string) ($d['type'] ?? '');
        $map = ['payment.succeeded' => ProviderEvent::PAYMENT_SUCCEEDED, 'payment.failed' => ProviderEvent::PAYMENT_FAILED, 'refund.succeeded' => ProviderEvent::REFUND_SUCCEEDED];
        $type = $map[$rawType] ?? ProviderEvent::IGNORED;
        $orderNo = isset($d['order_no']) && is_string($d['order_no']) && preg_match('/^[A-Za-z0-9-]{6,20}$/', $d['order_no']) ? $d['order_no'] : null;
        $txn = isset($d['txn_id']) && is_string($d['txn_id']) && preg_match('/^[A-Za-z0-9_.:-]{3,120}$/', $d['txn_id']) ? $d['txn_id'] : null;
        $amount = isset($d['amount_minor']) && is_int($d['amount_minor']) && $d['amount_minor'] > 0 && $d['amount_minor'] <= Money::MAX_MINOR ? $d['amount_minor'] : null;
        $currency = isset($d['currency']) && is_string($d['currency']) && Money::isSupportedCurrency($d['currency']) ? $d['currency'] : null;
        if ($type !== ProviderEvent::IGNORED && ($orderNo === null || $txn === null || $amount === null || $currency === null)) {
            throw ServiceException::badRequest('Event is missing order, transaction, amount or currency');
        }
        $failure = isset($d['failure_code']) && is_string($d['failure_code']) ? substr(preg_replace('/[^A-Za-z0-9_.-]/', '', $d['failure_code']), 0, 60) : null;
        return new ProviderEvent(self::NAME, $id, $type, $rawType, $orderNo, $txn, $amount, $currency, $failure, $type === ProviderEvent::REFUND_SUCCEEDED ? $txn : null);
    }

    public function refund(array $order, ?array $payment, int $amountMinor, string $reason): RefundResult
    {
        if (!$this->active()) {
            throw ServiceException::provider('The payment simulator is disabled');
        }
        return new RefundResult(RefundResult::SUCCEEDED, 'sim_rf_' . bin2hex(random_bytes(6)));
    }

    /**
     * A signed delivery as the simulator "provider" would send it (used by the simulator page and by tests).
     * @return array{body:string,headers:array<string,string>}
     */
    public function signedDelivery(string $rawType, string $orderNo, int $amountMinor, string $currency, ?string $txnId = null, ?string $eventId = null, ?int $timestamp = null, ?string $failureCode = null): array
    {
        if (!$this->active()) {
            throw ServiceException::provider('The payment simulator is disabled');
        }
        $body = (string) json_encode(array_filter([
            'id' => $eventId ?? 'evt_sim_' . bin2hex(random_bytes(8)),
            'type' => $rawType,
            'order_no' => $orderNo,
            'txn_id' => $txnId ?? 'sim_txn_' . bin2hex(random_bytes(8)),
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'failure_code' => $failureCode,
        ], static function ($v) {
            return $v !== null;
        }), JSON_UNESCAPED_SLASHES);
        return ['body' => $body, 'headers' => [self::SIGNATURE_HEADER => Signature::header($this->secret, $body, $timestamp ?? time())]];
    }
}
