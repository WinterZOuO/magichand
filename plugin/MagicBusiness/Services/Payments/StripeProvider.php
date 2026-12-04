<?php

namespace MagicBusiness\Services\Payments;

use MagicBusiness\Services\Money;
use MagicBusiness\Services\ServiceException;

/**
 * Stripe Checkout adapter. UNVERIFIED against a live Stripe account: no test keys were supplied, so what is verified is
 * (1) our own implementation of Stripe's documented webhook signature scheme and the event mapping, with fixtures
 * signed by a self-generated test secret, and (2) the shape of the API requests we would send. The HTTP transport is
 * injectable; the default uses cURL with TLS verification on. Secrets come from the environment only.
 */
final class StripeProvider implements PaymentProvider
{
    public const NAME = 'stripe';
    public const API_BASE = 'https://api.stripe.com';

    /** @var string */
    private $secretKey;
    /** @var string */
    private $webhookSecret;
    /** @var callable|null fn(string $method, string $url, array $headers, string $body): array{status:int,body:string} */
    private $http;

    public function __construct(string $secretKey, string $webhookSecret, ?callable $http = null)
    {
        $this->secretKey = $secretKey;
        $this->webhookSecret = $webhookSecret;
        $this->http = $http;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'Card payment (Stripe)';
    }

    public function canCheckout(): bool
    {
        return $this->secretKey !== '' && $this->webhookSecret !== '';
    }

    public function acceptsWebhooks(): bool
    {
        return $this->webhookSecret !== '';
    }

    /**
     * The exact request that creates a Checkout Session for an order (pure; used by createCheckout and by tests).
     * @param array<string,mixed> $order
     * @param array<int,array<string,mixed>> $items
     * @param array<string,string> $urls
     * @return array{method:string,url:string,headers:array<int,string>,body:string}
     */
    public function checkoutRequest(array $order, array $items, array $urls): array
    {
        $orderNo = (string) $order['order_no'];
        $currency = strtolower((string) $order['currency']);
        $fields = [
            'mode' => 'payment',
            'client_reference_id' => $orderNo,
            'success_url' => $urls['return'] . (strpos($urls['return'], '?') === false ? '?' : '&') . 'order=' . rawurlencode($orderNo),
            'cancel_url' => $urls['cancel'],
            'metadata[order_no]' => $orderNo,
            'payment_intent_data[metadata][order_no]' => $orderNo,
        ];
        foreach (array_values($items) as $i => $item) {
            $fields["line_items[$i][quantity]"] = '1';
            $fields["line_items[$i][price_data][currency]"] = $currency;
            $fields["line_items[$i][price_data][unit_amount]"] = (string) (int) $item['final_minor'];
            $fields["line_items[$i][price_data][product_data][name]"] = (string) $item['title'];
        }
        return [
            'method' => 'POST',
            'url' => self::API_BASE . '/v1/checkout/sessions',
            'headers' => ['Authorization: Bearer ' . $this->secretKey, 'Content-Type: application/x-www-form-urlencoded', 'Idempotency-Key: mh-checkout-' . $orderNo],
            'body' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986),
        ];
    }

    public function createCheckout(array $order, array $items, array $urls): CheckoutSession
    {
        if (!$this->canCheckout()) {
            throw ServiceException::provider('Stripe is not configured');
        }
        $req = $this->checkoutRequest($order, $items, $urls);
        $res = $this->send($req['method'], $req['url'], $req['headers'], $req['body']);
        $d = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($d) || empty($d['id']) || empty($d['url']) || !preg_match('#^https://#', (string) $d['url'])) {
            throw ServiceException::provider('Stripe did not create the checkout');
        }
        return new CheckoutSession((string) $d['id'], (string) $d['url']);
    }

    public function parseWebhook(string $rawBody, array $headers, \DateTimeImmutable $now): ProviderEvent
    {
        if (!$this->acceptsWebhooks()) {
            throw ServiceException::notFound('Payment provider not enabled');
        }
        Signature::verify($headers['stripe-signature'] ?? null, $rawBody, $this->webhookSecret, $now->getTimestamp());
        $d = json_decode($rawBody, true, 16);
        if (!is_array($d) || !isset($d['id'], $d['type']) || !is_string($d['id']) || !is_string($d['type']) || !preg_match('/^[A-Za-z0-9_.:-]{3,120}$/', $d['id'])) {
            throw ServiceException::badRequest('Malformed event');
        }
        $rawType = $d['type'];
        $obj = is_array($d['data']['object'] ?? null) ? $d['data']['object'] : [];
        $orderNo = $this->orderNo($obj);
        $currency = isset($obj['currency']) && is_string($obj['currency']) ? strtoupper($obj['currency']) : null;
        if ($currency !== null && !Money::isSupportedCurrency($currency)) {
            $currency = null;
        }
        switch ($rawType) {
            case 'checkout.session.completed':
            case 'checkout.session.async_payment_succeeded':
                if (($obj['payment_status'] ?? '') !== 'paid') {
                    return new ProviderEvent(self::NAME, $d['id'], ProviderEvent::IGNORED, $rawType, $orderNo, null, null, null);
                }
                return new ProviderEvent(self::NAME, $d['id'], ProviderEvent::PAYMENT_SUCCEEDED, $rawType, $orderNo, $this->str($obj['payment_intent'] ?? $obj['id'] ?? null),
                    $this->int($obj['amount_total'] ?? null), $currency);
            case 'checkout.session.async_payment_failed':
            case 'checkout.session.expired':
                return new ProviderEvent(self::NAME, $d['id'], ProviderEvent::PAYMENT_FAILED, $rawType, $orderNo, $this->str($obj['payment_intent'] ?? null),
                    $this->int($obj['amount_total'] ?? null), $currency, $rawType === 'checkout.session.expired' ? 'expired' : 'async_payment_failed');
            case 'charge.refunded':
                $refund = $obj['refunds']['data'][0]['id'] ?? null;
                return new ProviderEvent(self::NAME, $d['id'], ProviderEvent::REFUND_SUCCEEDED, $rawType, $orderNo, $this->str($obj['payment_intent'] ?? null),
                    $this->int($obj['amount_refunded'] ?? null), $currency, null, $this->str($refund));
            default:
                return new ProviderEvent(self::NAME, $d['id'], ProviderEvent::IGNORED, $rawType, null, null, null, null);
        }
    }

    public function refund(array $order, ?array $payment, int $amountMinor, string $reason): RefundResult
    {
        if (!$this->canCheckout()) {
            throw ServiceException::provider('Stripe is not configured');
        }
        $paymentIntent = (string) ($order['payment_txn_id'] ?? '');
        if ($paymentIntent === '') {
            throw ServiceException::provider('The order has no Stripe payment to refund');
        }
        $body = http_build_query(['payment_intent' => $paymentIntent, 'amount' => (string) $amountMinor, 'reason' => 'requested_by_customer', 'metadata[order_no]' => (string) $order['order_no']], '', '&', PHP_QUERY_RFC3986);
        $res = $this->send('POST', self::API_BASE . '/v1/refunds', ['Authorization: Bearer ' . $this->secretKey, 'Content-Type: application/x-www-form-urlencoded', 'Idempotency-Key: mh-refund-' . $order['order_no']], $body);
        $d = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($d) || empty($d['id'])) {
            throw ServiceException::provider('Stripe did not accept the refund');
        }
        return new RefundResult(($d['status'] ?? '') === 'succeeded' ? RefundResult::SUCCEEDED : RefundResult::PENDING, (string) $d['id']);
    }

    // ---------------------------------------------------------------------------- internals ----

    /** @param array<string,mixed> $obj */
    private function orderNo(array $obj): ?string
    {
        $no = $obj['client_reference_id'] ?? ($obj['metadata']['order_no'] ?? null);
        return is_string($no) && preg_match('/^[A-Za-z0-9-]{6,20}$/', $no) ? $no : null;
    }

    private function str($v): ?string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_.:-]{3,120}$/', $v) ? $v : null;
    }

    private function int($v): ?int
    {
        return is_int($v) && $v > 0 && $v <= Money::MAX_MINOR ? $v : null;
    }

    /** @return array{status:int,body:string} */
    private function send(string $method, string $url, array $headers, string $body): array
    {
        if ($this->http !== null) {
            return ($this->http)($method, $url, $headers, $body);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($out)) {
            throw ServiceException::provider('Could not reach Stripe');
        }
        return ['status' => $status, 'body' => $out];
    }
}
