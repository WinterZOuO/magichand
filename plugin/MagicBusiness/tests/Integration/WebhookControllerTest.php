<?php

use MagicBusiness\Controllers\WebhookController;

/** The webhook endpoint's own behaviour: transport rules, signature failures, idempotent settlement and throttling. */
final class WebhookControllerTest extends CommerceTestCase
{
    /** @return array{status:int,body:array<string,mixed>,headers:array<string,string>} */
    private function send(array $delivery, string $provider = 'simulator', string $method = 'POST', string $ip = '198.51.100.20'): array
    {
        return WebhookController::handle($this->c, $method, $provider, $delivery['body'], $delivery['headers'], $ip);
    }

    /** @return array{body:string,headers:array<string,string>} */
    private function signed(array $order, string $type = 'payment.succeeded', ?string $eventId = null): array
    {
        return $this->simulator()->signedDelivery($type, (string) $order['order_no'], (int) $order['total_minor'], (string) $order['currency'], null, $eventId, $this->clock->now()->getTimestamp());
    }

    public function testAVerifiedDeliverySettlesTheOrderOnceAndDuplicatesAreHarmless(): void
    {
        $order = $this->startedOrder($this->buyer);
        $delivery = $this->signed($order, 'payment.succeeded', 'evt_ctl_0001');
        $first = $this->send($delivery);
        $this->assertSame(200, $first['status']);
        $this->assertSame(['error' => false, 'data' => ['status' => 'processed', 'event_id' => 'evt_ctl_0001']], $first['body']);
        $this->assertSame('PAID', $this->c->orders()->order((int) $order['id'])['status']);
        $second = $this->send($delivery);
        $this->assertSame(200, $second['status']);
        $this->assertSame('duplicate', $second['body']['data']['status']);
        $this->assertSame(1, $this->rows('mh_commissions'));
        $this->assertSame(1, $this->rows('mh_entitlements'));
        $this->assertSame(1, $this->rows('mh_payment_events'));
    }

    public function testBadSignaturesAndBodiesAreRejectedWithoutAnyEffect(): void
    {
        $order = $this->startedOrder($this->buyer);
        $good = $this->signed($order);
        $forged = ['body' => $good['body'], 'headers' => ['x-mh-signature' => 't=' . $this->clock->now()->getTimestamp() . ',v1=' . str_repeat('0', 64)]];
        $this->assertSame(400, $this->send($forged)['status']);
        $this->assertSame(400, $this->send(['body' => $good['body'], 'headers' => []])['status'], 'no signature');
        $tampered = ['body' => str_replace('"amount_minor":10000', '"amount_minor":1', $good['body']), 'headers' => $good['headers']];
        $this->assertNotSame($good['body'], $tampered['body']);
        $this->assertSame(400, $this->send($tampered)['status'], 'body changed after signing');
        $stale = $this->simulator()->signedDelivery('payment.succeeded', (string) $order['order_no'], 10000, 'HKD', null, null, $this->clock->now()->getTimestamp() - 3600);
        $this->assertSame(400, $this->send($stale)['status'], 'replayed old delivery');
        $this->assertSame('PENDING', $this->c->orders()->order((int) $order['id'])['status']);
        $this->assertSame(0, $this->rows('mh_payment_events'));
        $body = $this->send($forged)['body'];
        $this->assertTrue($body['error']);
        $this->assertSame('bad_request', $body['code']);
        $this->assertStringNotContainsString($this->env['MH_PAYSIM_SECRET'], json_encode($body));
    }

    public function testTransportRules(): void
    {
        $order = $this->startedOrder($this->buyer);
        $d = $this->signed($order);
        $get = $this->send($d, 'simulator', 'GET');
        $this->assertSame([405, 'POST'], [$get['status'], $get['headers']['Allow']]);
        $this->assertSame(404, $this->send($d, 'nope')['status'], 'unknown provider');
        $this->assertSame(404, $this->send($d, '../x')['status'], 'malformed provider name');
        $this->assertSame(404, $this->send($d, 'paypal')['status'], 'provider that cannot accept webhooks');
        $huge = WebhookController::handle($this->c, 'POST', 'simulator', str_repeat('a', WebhookController::MAX_BODY_BYTES + 1), $d['headers'], '198.51.100.21');
        $this->assertSame(413, $huge['status']);
        $this->assertSame('PENDING', $this->c->orders()->order((int) $order['id'])['status']);
    }

    public function testAPaymentForAnUnknownOrderIsRecordedForTriageButChangesNothing(): void
    {
        $ghost = ['order_no' => 'MH-GHOST-9999', 'total_minor' => 10000, 'currency' => 'HKD'];
        $r = $this->send($this->signed($ghost, 'payment.succeeded', 'evt_ctl_ghost'));
        $this->assertSame(200, $r['status']);
        $this->assertSame('failed', $r['body']['data']['status'], 'a verified payment nobody can match is flagged for an administrator');
        $this->assertSame(0, $this->rows('mh_orders', "status = 'PAID'"));
        $this->assertSame(['FAILED', 'unknown order'], $this->db->query('SELECT outcome, detail FROM mh_payment_events')->fetch_row());
    }

    public function testForgedDeliveriesAreThrottledPerSource(): void
    {
        $order = $this->startedOrder($this->buyer);
        $forged = ['body' => $this->signed($order)['body'], 'headers' => ['x-mh-signature' => 't=1,v1=' . str_repeat('1', 64)]];
        $statuses = [];
        for ($i = 0; $i < 22; $i++) {
            $statuses[] = $this->send($forged, 'simulator', 'POST', '192.0.2.99')['status'];
        }
        $this->assertSame(array_fill(0, 20, 400), array_slice($statuses, 0, 20));
        $this->assertSame([429, 429], array_slice($statuses, 20));
        $retry = $this->send($forged, 'simulator', 'POST', '192.0.2.99');
        $this->assertGreaterThanOrEqual(1, (int) $retry['headers']['Retry-After']);
        // Another source, and a genuine delivery from a fresh source, are not affected.
        $this->assertSame(200, $this->send($this->signed($order), 'simulator', 'POST', '192.0.2.100')['status']);
    }

    public function testInternalFailuresAreReportedAsRetryableWithoutDetails(): void
    {
        $order = $this->startedOrder($this->buyer);
        $d = $this->signed($order);
        $this->db->query('RENAME TABLE mh_payment_events TO mh_payment_events_gone');
        $r = $this->send($d);
        $this->assertSame(500, $r['status']);
        $this->assertSame('internal', $r['body']['code']);
        $this->assertStringNotContainsString('mh_payment_events', json_encode($r['body']), 'no SQL details leave the server');
    }
}
