<?php

use MagicBusiness\Services\Decision;
use MagicBusiness\Services\PaymentService;
use MagicBusiness\Services\Payments\PayPalProvider;
use MagicBusiness\Services\Payments\Providers;
use MagicBusiness\Services\Payments\Signature;
use MagicBusiness\Services\Payments\StripeProvider;

/**
 * Stripe adapter. UNVERIFIED against a live Stripe account (no keys were supplied): these tests prove OUR implementation of
 * the documented webhook signature scheme and event mapping with fixtures signed by a self-generated test secret, and the
 * shape of the requests we would send (transport is a recording fake).
 */
final class StripeProviderTest extends CommerceTestCase
{
    /** @var StripeProvider */
    private $stripe;
    /** @var PaymentService */
    private $payments;
    /** @var array<int,array<string,mixed>> */
    private $requests = [];
    /** @var array{status:int,body:string} */
    private $response = ['status' => 200, 'body' => '{}'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->stripe = new StripeProvider($this->env['MH_STRIPE_SECRET_KEY'], $this->env['MH_STRIPE_WEBHOOK_SECRET'], function (string $method, string $url, array $headers, string $body): array {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            return $this->response;
        });
        $this->payments = new PaymentService(
            $this->wrapped, $this->clock, new Providers([$this->stripe, new PayPalProvider()]), $this->c->orders(), $this->c->entitlements(),
            $this->c->memberships(), $this->c->commissions(), $this->c->ledger(), $this->c->audit()
        );
    }

    private function urls(): array
    {
        return ['return' => 'https://magichand.test/return', 'cancel' => 'https://magichand.test/cancel', 'simulator' => ''];
    }

    private function startStripeOrder(): array
    {
        $order = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $this->response = ['status' => 200, 'body' => json_encode(['id' => 'cs_test_123', 'url' => 'https://checkout.stripe.test/c/pay/cs_test_123'])];
        $this->payments->startCheckout($this->member($this->buyer), $order['order_no'], 'stripe', $this->urls());
        return $this->c->orders()->order((int) $order['id']);
    }

    /** @return array{0:string,1:array<string,string>} body and headers of a signed Stripe delivery */
    private function signed(array $event, ?string $secret = null, ?int $timestamp = null): array
    {
        $body = (string) json_encode($event);
        return [$body, ['stripe-signature' => Signature::header($secret ?? $this->env['MH_STRIPE_WEBHOOK_SECRET'], $body, $timestamp ?? $this->clock->now()->getTimestamp())]];
    }

    private function completed(array $order, string $eventId = 'evt_test_1', string $intent = 'pi_test_1', string $status = 'paid'): array
    {
        return ['id' => $eventId, 'type' => 'checkout.session.completed', 'data' => ['object' => [
            'id' => 'cs_test_123', 'client_reference_id' => $order['order_no'], 'payment_intent' => $intent, 'payment_status' => $status,
            'amount_total' => (int) $order['total_minor'], 'currency' => 'hkd',
        ]]];
    }

    private function deliverStripe(array $event): array
    {
        [$body, $headers] = $this->signed($event);
        return $this->payments->handleWebhook('stripe', $body, $headers);
    }

    public function testCheckoutRequestHasTheDocumentedShape(): void
    {
        $order = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $req = $this->stripe->checkoutRequest($order, $order['items'], $this->urls());
        $this->assertSame(['POST', 'https://api.stripe.com/v1/checkout/sessions'], [$req['method'], $req['url']]);
        $flat = [];
        foreach (explode('&', $req['body']) as $pair) {
            [$k, $v] = explode('=', $pair, 2);
            $flat[rawurldecode($k)] = rawurldecode($v);
        }
        $this->assertSame('payment', $flat['mode']);
        $this->assertSame($order['order_no'], $flat['client_reference_id']);
        $this->assertSame($order['order_no'], $flat['metadata[order_no]']);
        $this->assertSame(['1', 'hkd', '10000'], [$flat['line_items[0][quantity]'], $flat['line_items[0][price_data][currency]'], $flat['line_items[0][price_data][unit_amount]']]);
        $this->assertSame('https://magichand.test/return?order=' . $order['order_no'], $flat['success_url']);
        $this->assertContains('Authorization: Bearer ' . $this->env['MH_STRIPE_SECRET_KEY'], $req['headers']);
        $this->assertContains('Idempotency-Key: mh-checkout-' . $order['order_no'], $req['headers']);
    }

    public function testStartCheckoutThroughStripeRecordsTheSessionAndGrantsNothing(): void
    {
        $order = $this->startStripeOrder();
        $this->assertSame(['stripe', 'PENDING'], [$order['provider'], $order['payment_status']]);
        $this->assertSame(1, $this->rows('mh_payments', "provider = 'stripe' AND provider_session_id = 'cs_test_123' AND status = 'CREATED'"));
        $this->assertSame(1, count($this->requests));
        $this->assertSame(0, $this->rows('mh_entitlements'));
    }

    public function testProviderFailuresChangeNothing(): void
    {
        $order = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        foreach ([['status' => 500, 'body' => 'oops'], ['status' => 200, 'body' => '{"id":"cs_1"}'], ['status' => 200, 'body' => '{"id":"cs_1","url":"http://plain.example/pay"}'], ['status' => 200, 'body' => 'not json']] as $bad) {
            $this->response = $bad;
            $this->assertServiceCode('provider', function () use ($order) {
                $this->payments->startCheckout($this->member($this->buyer), $order['order_no'], 'stripe', $this->urls());
            }, json_encode($bad));
        }
        $this->assertSame([0, null], [$this->rows('mh_payments'), $this->c->orders()->order((int) $order['id'])['provider']]);
    }

    public function testVerifiedCheckoutCompletedSettlesTheOrder(): void
    {
        $order = $this->startStripeOrder();
        $r = $this->deliverStripe($this->completed($order));
        $this->assertSame('processed', $r['status']);
        $paid = $this->c->orders()->order((int) $order['id']);
        $this->assertSame(['PAID', 'pi_test_1'], [$paid['status'], $paid['payment_txn_id']]);
        $this->assertSame(Decision::PURCHASE_PERMANENT, $this->c->entitlements()->decide($this->buyer, $this->video)->reason);
        $this->assertSame('duplicate', $this->deliverStripe($this->completed($order))['status'], 'Stripe retries deliver the same event id');
        $this->assertSame([1, 1], [$this->rows('mh_entitlements'), $this->rows('mh_ledger_txns')]);
        $this->assertSame('ignored', $this->deliverStripe($this->completed($order, 'evt_test_2', 'pi_test_2'))['status'], 'a second event for a paid order is ignored');
        $this->assertTrue($this->c->reconciliation()->run()['ok']);
    }

    public function testStripeSignatureRules(): void
    {
        $order = $this->startStripeOrder();
        $event = $this->completed($order);
        $secret = $this->env['MH_STRIPE_WEBHOOK_SECRET'];
        $now = $this->clock->now()->getTimestamp();
        $body = (string) json_encode($event);
        $good = hash_hmac('sha256', $now . '.' . $body, $secret);
        $bad = str_repeat('0', 64);
        $rejected = [
            'wrong secret' => 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $body, 'whsec_other'),
            'test-mode v0 only' => 't=' . $now . ',v0=' . $good,
            'old timestamp' => 't=' . ($now - 301) . ',v1=' . hash_hmac('sha256', ($now - 301) . '.' . $body, $secret),
            'timestamp not signed' => 't=' . ($now - 1) . ',v1=' . $good,
            'zero signature' => 't=' . $now . ',v1=' . $bad,
        ];
        foreach ($rejected as $label => $header) {
            $this->assertServiceCode('bad_request', function () use ($body, $header) {
                $this->payments->handleWebhook('stripe', $body, ['stripe-signature' => $header]);
            }, $label);
        }
        $this->assertSame(0, $this->rows('mh_payment_events'));
        // Rotation: several v1 values, any valid one is enough.
        $r = $this->payments->handleWebhook('stripe', $body, ['stripe-signature' => 't=' . $now . ',v1=' . $bad . ',v1=' . $good]);
        $this->assertSame('processed', $r['status']);
    }

    public function testOtherEventsAreHandledSafely(): void
    {
        $order = $this->startStripeOrder();
        $this->assertSame('ignored', $this->deliverStripe($this->completed($order, 'evt_unpaid', 'pi_x', 'unpaid'))['status'], 'a completed session that is not paid yet is not a payment');
        $this->assertSame('ignored', $this->deliverStripe(['id' => 'evt_other', 'type' => 'customer.created', 'data' => ['object' => ['id' => 'cus_1']]])['status']);
        $this->assertSame('PENDING', $this->c->orders()->order((int) $order['id'])['status']);

        $wrongAmount = $this->completed($order, 'evt_amount');
        $wrongAmount['data']['object']['amount_total'] = 100;
        $this->assertSame('failed', $this->deliverStripe($wrongAmount)['status']);
        $wrongCurrency = $this->completed($order, 'evt_cur');
        $wrongCurrency['data']['object']['currency'] = 'usd';
        $this->assertSame('failed', $this->deliverStripe($wrongCurrency)['status']);
        $this->assertSame(0, $this->rows('mh_entitlements'));

        $expired = ['id' => 'evt_exp', 'type' => 'checkout.session.expired', 'data' => ['object' => ['id' => 'cs_test_123', 'client_reference_id' => $order['order_no'], 'payment_intent' => null, 'amount_total' => 10000, 'currency' => 'hkd']]];
        $this->assertSame('processed', $this->deliverStripe($expired)['status']);
        $this->assertSame('FAILED', $this->c->orders()->order((int) $order['id'])['status']);
    }

    public function testChargeRefundedEventReversesThePaidOrder(): void
    {
        $order = $this->startStripeOrder();
        $this->deliverStripe($this->completed($order));
        $refund = function (int $amount, string $id): array {
            return ['id' => $id, 'type' => 'charge.refunded', 'data' => ['object' => ['id' => 'ch_1', 'payment_intent' => 'pi_test_1', 'amount_refunded' => $amount, 'currency' => 'hkd', 'refunds' => ['data' => [['id' => 're_1']]]]]];
        };
        $this->assertSame('failed', $this->deliverStripe($refund(4000, 'evt_partial'))['status'], 'partial refunds are not supported and need attention');
        $this->assertSame('PAID', $this->c->orders()->order((int) $order['id'])['status']);
        $this->assertSame('processed', $this->deliverStripe($refund(10000, 'evt_full'))['status']);
        $this->assertSame('REFUNDED', $this->c->orders()->order((int) $order['id'])['status']);
        $this->assertSame(1, $this->rows('mh_payments', "kind = 'REFUND' AND provider_txn_id = 're_1' AND status = 'SUCCEEDED'"));
        $this->assertFalse($this->c->entitlements()->decide($this->buyer, $this->video)->allowed);
        $this->assertTrue($this->c->reconciliation()->run()['ok']);
    }

    public function testAdminRefundUsesTheRefundApi(): void
    {
        $order = $this->startStripeOrder();
        $this->deliverStripe($this->completed($order));
        $this->requests = [];
        $this->response = ['status' => 200, 'body' => json_encode(['id' => 're_9', 'status' => 'succeeded'])];
        $this->assertSame('refunded', $this->payments->refund($this->admin($this->root), (int) $order['id'], 'customer request')['status']);
        $req = $this->requests[0];
        $this->assertSame('https://api.stripe.com/v1/refunds', $req['url']);
        $this->assertStringContainsString('payment_intent=pi_test_1', $req['body']);
        $this->assertStringContainsString('amount=10000', $req['body']);
        $this->assertContains('Idempotency-Key: mh-refund-' . $order['order_no'], $req['headers']);
        $this->assertSame('REFUNDED', $this->c->orders()->order((int) $order['id'])['status']);
    }

    public function testAsynchronousRefundWaitsForTheWebhook(): void
    {
        $order = $this->startStripeOrder();
        $this->deliverStripe($this->completed($order));
        $this->response = ['status' => 200, 'body' => json_encode(['id' => 're_10', 'status' => 'pending'])];
        $this->assertSame('pending', $this->payments->refund($this->admin($this->root), (int) $order['id'], 'bank transfer')['status']);
        $this->assertSame('PAID', $this->c->orders()->order((int) $order['id'])['status'], 'nothing is reversed before the provider confirms');
        $this->assertTrue($this->c->entitlements()->decide($this->buyer, $this->video)->allowed);
        $this->deliverStripe(['id' => 'evt_rf', 'type' => 'charge.refunded', 'data' => ['object' => ['payment_intent' => 'pi_test_1', 'amount_refunded' => 10000, 'currency' => 'hkd', 'refunds' => ['data' => [['id' => 're_10']]]]]]);
        $this->assertSame('REFUNDED', $this->c->orders()->order((int) $order['id'])['status']);
        $this->assertSame([1, 0], [$this->rows('mh_payments', "kind = 'REFUND'"), $this->rows('mh_payments', "kind = 'REFUND' AND status = 'PENDING'")], 'the pending refund row is completed, not duplicated');
    }

    public function testRefundApiFailureChangesNothing(): void
    {
        $order = $this->startStripeOrder();
        $this->deliverStripe($this->completed($order));
        $this->response = ['status' => 402, 'body' => '{"error":{"message":"declined"}}'];
        $this->assertServiceCode('provider', function () use ($order) {
            $this->payments->refund($this->admin($this->root), (int) $order['id'], 'will fail');
        });
        $this->assertSame('PAID', $this->c->orders()->order((int) $order['id'])['status']);
        $this->assertTrue($this->c->entitlements()->decide($this->buyer, $this->video)->allowed);
    }

    public function testUnconfiguredProvidersAreNeverOffered(): void
    {
        $order = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $paypal = new PayPalProvider();
        $this->assertSame([false, false], [$paypal->canCheckout(), $paypal->acceptsWebhooks()]);
        $this->assertServiceCode('provider', function () use ($order) {
            $this->payments->startCheckout($this->member($this->buyer), $order['order_no'], 'paypal', $this->urls());
        });
        $this->assertServiceCode('not_found', function () {
            $this->payments->handleWebhook('paypal', '{}', []);
        });
        $this->assertServiceCode('not_found', function () {
            $this->payments->handleWebhook('nonsense', '{}', []);
        }, 'unknown provider name');
        $empty = new StripeProvider('', '');
        $this->assertSame([false, false], [$empty->canCheckout(), $empty->acceptsWebhooks()]);
        $this->assertServiceCode('not_found', function () use ($empty) {
            $empty->parseWebhook('{}', [], $this->clock->now());
        });
    }
}
