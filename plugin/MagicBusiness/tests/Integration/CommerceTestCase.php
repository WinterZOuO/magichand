<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\Payments\SimulatorProvider;

/**
 * Base of the commerce tests: a tutor with a published video, buyers, and helpers that drive the purchase through the
 * real services exactly as the portals do (create order, start checkout, deliver SIGNED webhooks).
 */
abstract class CommerceTestCase extends Phase1TestCase
{
    /** @var int */
    protected $root;
    /** @var int */
    protected $tutor;
    /** @var int */
    protected $buyer;
    /** @var int a published, priced video of $tutor (HKD 100.00 = 10000 minor) */
    protected $video;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->coreAdminId();
        $this->tutor = $this->makeTutor('tutor');
        $this->buyer = $this->addUser('buyer');
        $this->video = $this->publishedVideo($this->tutor, ['price_minor' => 10000]);
    }

    protected function member(int $usersId): Actor
    {
        return new Actor($usersId, Actor::MEMBER, '203.0.113.7');
    }

    protected function simulator(): SimulatorProvider
    {
        $p = $this->c->providers()->get('simulator');
        $this->assertInstanceOf(SimulatorProvider::class, $p);
        return $p;
    }

    /** Order + checkout started with the simulator. @return array<string,mixed> the order (with items) */
    protected function startedOrder(int $buyer, ?int $video = null): array
    {
        $order = $this->c->orders()->createVideoOrder($this->member($buyer), $video ?? $this->video);
        $this->c->payments()->startCheckout($this->member($buyer), $order['order_no'], 'simulator', ['return' => 'https://x.test/r', 'cancel' => 'https://x.test/c', 'simulator' => 'https://x.test/sim']);
        return $this->c->orders()->order((int) $order['id']);
    }

    /**
     * Deliver one signed simulator event through the webhook entry point.
     * @return array<string,mixed> handleWebhook() result
     */
    protected function deliver(string $rawType, array $order, ?int $amount = null, ?string $currency = null, ?string $eventId = null, ?string $txnId = null, ?int $timestamp = null): array
    {
        $d = $this->simulator()->signedDelivery(
            $rawType, (string) $order['order_no'], $amount ?? (int) $order['total_minor'], $currency ?? (string) $order['currency'],
            $txnId, $eventId, $timestamp ?? $this->clock->now()->getTimestamp()
        );
        return $this->c->payments()->handleWebhook('simulator', $d['body'], $d['headers']);
    }

    /** Pay an order (started or not) with a fresh event. @return array<string,mixed> the order afterwards */
    protected function pay(array $order): array
    {
        $r = $this->deliver('payment.succeeded', $order);
        $this->assertSame('processed', $r['status'], (string) ($r['detail'] ?? ''));
        return $this->c->orders()->order((int) $order['id']);
    }

    /** Started and paid purchase of the default video. */
    protected function paidPurchase(?int $buyer = null): array
    {
        return $this->pay($this->startedOrder($buyer ?? $this->buyer));
    }

    protected function commissionOf(int $orderId): array
    {
        return $this->db->query("SELECT * FROM mh_commissions WHERE order_id = $orderId")->fetch_assoc();
    }
}
