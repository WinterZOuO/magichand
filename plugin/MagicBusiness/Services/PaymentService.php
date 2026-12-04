<?php

namespace MagicBusiness\Services;

use MagicBusiness\Services\Payments\PaymentProvider;
use MagicBusiness\Services\Payments\ProviderEvent;
use MagicBusiness\Services\Payments\Providers;
use MagicBusiness\Services\Payments\RefundResult;

/**
 * Checkout, settlement and refunds.
 *
 * THE RULE: an order is settled only by a verified webhook event (never by a browser redirect). Settlement runs in ONE
 * database transaction: claim the event id (unique key), lock the order, check amount and currency, mark it PAID, grant
 * the entitlement or membership, snapshot the commission and post the sale to the ledger. Any unexpected error rolls
 * everything back (including the claim) and the provider retries; a replay of an event id is acknowledged without effect;
 * a second event for an order that is already PAID is ignored (no double grant, no double ledger posting).
 */
final class PaymentService
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var Providers */
    private $providers;
    /** @var OrderService */
    private $orders;
    /** @var EntitlementService */
    private $entitlements;
    /** @var MembershipService */
    private $memberships;
    /** @var CommissionService */
    private $commissions;
    /** @var Ledger */
    private $ledger;
    /** @var AuditLog */
    private $audit;

    public function __construct(Db $db, Clock $clock, Providers $providers, OrderService $orders, EntitlementService $entitlements, MembershipService $memberships, CommissionService $commissions, Ledger $ledger, AuditLog $audit)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->providers = $providers;
        $this->orders = $orders;
        $this->entitlements = $entitlements;
        $this->memberships = $memberships;
        $this->commissions = $commissions;
        $this->ledger = $ledger;
        $this->audit = $audit;
    }

    public function providers(): Providers
    {
        return $this->providers;
    }

    // ---------------------------------------------------------------------------- checkout ----

    /**
     * Start paying an order with a provider. Creates the provider-side checkout (no money moves, nothing is granted).
     * @param array<string,string> $urls return, cancel, simulator
     * @return array{redirectUrl:string,order_no:string,provider:string}
     */
    public function startCheckout(Actor $buyer, string $orderNo, string $providerName, array $urls): array
    {
        $order = $this->orders->orderForBuyer($orderNo, $buyer->usersId);
        if (!in_array($order['status'], ['PENDING', 'FAILED'], true)) {
            throw ServiceException::state('This order is already paid or closed');
        }
        $provider = $this->providers->get($providerName);
        if (!$provider->canCheckout()) {
            throw ServiceException::provider('This payment method is not available');
        }
        $session = $provider->createCheckout($order, $order['items'], $urls);   // provider I/O happens outside our transaction
        return $this->db->transaction(function () use ($buyer, $order, $provider, $session) {
            $locked = $this->db->row('SELECT * FROM mh_orders WHERE id = ? FOR UPDATE', [$order['id']]);
            if ($locked === null || !in_array($locked['status'], ['PENDING', 'FAILED'], true)) {
                throw ServiceException::state('This order is already paid or closed');
            }
            $now = SystemClock::sql($this->clock->now());
            $this->db->insert(
                "INSERT INTO mh_payments (order_id, kind, provider, provider_session_id, amount_minor, currency, status, created_at, updated_at) VALUES (?, 'CHARGE', ?, ?, ?, ?, 'CREATED', ?, ?)",
                [$order['id'], $provider->name(), $session->sessionId, (int) $order['total_minor'], $order['currency'], $now, $now]
            );
            $this->db->exec("UPDATE mh_orders SET provider = ?, status = 'PENDING', payment_status = 'PENDING', updated_at = ? WHERE id = ?", [$provider->name(), $now, $order['id']]);
            $this->audit->record($buyer, 'CHECKOUT_STARTED', 'order', $order['id'], ['provider' => $provider->name(), 'total_minor' => (int) $order['total_minor'], 'currency' => $order['currency']]);
            return ['redirectUrl' => $session->redirectUrl, 'order_no' => (string) $order['order_no'], 'provider' => $provider->name()];
        });
    }

    // ----------------------------------------------------------------------------- webhooks ----

    /**
     * Process one webhook delivery.
     * @param array<string,string> $headers header names in lower case
     * @return array{status:string,event_id:string,order_id?:int|null,detail?:string|null} status: processed, ignored, failed or duplicate
     * @throws ServiceException bad_request (signature/body), not_found (provider not enabled); any other exception means "retry later"
     */
    public function handleWebhook(string $providerName, string $rawBody, array $headers): array
    {
        $provider = $this->providers->get($providerName);
        if (!$provider->acceptsWebhooks()) {
            throw ServiceException::notFound('Payment provider not enabled');
        }
        $now = $this->clock->now();
        $event = $provider->parseWebhook($rawBody, $headers, $now);
        return $this->db->transaction(function () use ($provider, $event, $rawBody, $now) {
            try {
                $rowId = $this->db->insert(
                    "INSERT INTO mh_payment_events (provider, provider_event_id, event_type, order_id, outcome, detail, payload_sha256, payload, received_at) VALUES (?, ?, ?, NULL, 'IGNORED', NULL, ?, ?, ?)",
                    [$event->provider, $event->id, substr($event->rawType, 0, 80), hash('sha256', $rawBody), $event->summaryJson(), SystemClock::sql($now)]
                );
            } catch (DbException $e) {
                if ($e->isDuplicateKey()) {
                    return ['status' => 'duplicate', 'event_id' => $event->id];
                }
                throw $e;
            }
            [$outcome, $orderId, $detail] = $this->dispatch($provider, $event, $now);
            $this->db->exec('UPDATE mh_payment_events SET order_id = ?, outcome = ?, detail = ? WHERE id = ?', [$orderId, $outcome, $detail === null ? null : substr($detail, 0, 255), $rowId]);
            return ['status' => strtolower($outcome), 'event_id' => $event->id, 'order_id' => $orderId, 'detail' => $detail];
        });
    }

    /** @return array{0:string,1:int|null,2:string|null} outcome, order id, detail */
    private function dispatch(PaymentProvider $provider, ProviderEvent $e, \DateTimeImmutable $now): array
    {
        switch ($e->type) {
            case ProviderEvent::PAYMENT_SUCCEEDED:
                return $this->settle($provider, $e, $now);
            case ProviderEvent::PAYMENT_FAILED:
                return $this->recordFailure($provider, $e, $now);
            case ProviderEvent::REFUND_SUCCEEDED:
                return $this->applyProviderRefund($provider, $e, $now);
            default:
                return ['IGNORED', null, 'event type is not used'];
        }
    }

    private function settle(PaymentProvider $provider, ProviderEvent $e, \DateTimeImmutable $now): array
    {
        $order = $e->orderNo === null ? null : $this->db->row('SELECT * FROM mh_orders WHERE order_no = ? FOR UPDATE', [$e->orderNo]);
        if ($order === null) {
            return ['FAILED', null, 'unknown order'];
        }
        $orderId = (int) $order['id'];
        if ($order['provider'] !== $provider->name()) {
            return ['FAILED', $orderId, 'checkout was not started with this provider'];
        }
        if (in_array($order['status'], ['PAID', 'REFUNDED'], true)) {
            return ['IGNORED', $orderId, 'order already settled'];
        }
        if ((int) $order['total_minor'] !== $e->amountMinor || $order['currency'] !== $e->currency) {
            $this->audit->record(Actor::provider(), 'PAYMENT_MISMATCH', 'order', $orderId, ['expected_minor' => (int) $order['total_minor'], 'received_minor' => $e->amountMinor, 'expected_currency' => $order['currency'], 'received_currency' => $e->currency]);
            return ['FAILED', $orderId, 'amount or currency does not match the order'];
        }
        $nowSql = SystemClock::sql($now);
        try {
            $this->db->exec("UPDATE mh_orders SET status = 'PAID', payment_status = 'SUCCEEDED', payment_txn_id = ?, paid_at = ?, updated_at = ? WHERE id = ?", [$e->txnId, $nowSql, $nowSql, $orderId]);
        } catch (DbException $d) {
            if ($d->isDuplicateKey()) {
                return ['FAILED', $orderId, 'provider transaction already used by another order'];
            }
            throw $d;
        }
        foreach ($this->db->all('SELECT * FROM mh_order_items WHERE order_id = ? ORDER BY id', [$orderId]) as $item) {
            if ($item['item_type'] === 'VIDEO') {
                $this->entitlements->grantFromOrderItem($item, (int) $order['users_id'], $now);
            } else {
                $this->memberships->grantFromOrderItem($item, (int) $order['users_id'], $now);
            }
            $this->ledger->postSale($this->commissions->allocate($item, $orderId, $now));
        }
        $this->recordCharge($order, $provider, $e->txnId, 'SUCCEEDED', null, $now);
        $this->audit->record(Actor::provider(), 'ORDER_PAID', 'order', $orderId, ['provider' => $provider->name(), 'txn_id' => $e->txnId, 'total_minor' => (int) $order['total_minor'], 'currency' => $order['currency']]);
        return ['PROCESSED', $orderId, null];
    }

    private function recordFailure(PaymentProvider $provider, ProviderEvent $e, \DateTimeImmutable $now): array
    {
        $order = $e->orderNo === null ? null : $this->db->row('SELECT * FROM mh_orders WHERE order_no = ? FOR UPDATE', [$e->orderNo]);
        if ($order === null) {
            return ['IGNORED', null, 'unknown order'];
        }
        $orderId = (int) $order['id'];
        if ($order['provider'] !== $provider->name() || $order['status'] !== 'PENDING') {
            return ['IGNORED', $orderId, 'the order is not waiting for this provider'];
        }
        $this->db->exec("UPDATE mh_orders SET status = 'FAILED', payment_status = 'FAILED', updated_at = ? WHERE id = ?", [SystemClock::sql($now), $orderId]);
        $this->recordCharge($order, $provider, $e->txnId, 'FAILED', $e->failureCode, $now);
        $this->audit->record(Actor::provider(), 'ORDER_PAYMENT_FAILED', 'order', $orderId, ['provider' => $provider->name(), 'failure_code' => $e->failureCode]);
        return ['PROCESSED', $orderId, null];
    }

    private function applyProviderRefund(PaymentProvider $provider, ProviderEvent $e, \DateTimeImmutable $now): array
    {
        $order = $e->orderNo === null ? null : $this->db->row('SELECT * FROM mh_orders WHERE order_no = ? FOR UPDATE', [$e->orderNo]);
        if ($order === null && $e->txnId !== null) {
            $order = $this->db->row('SELECT * FROM mh_orders WHERE provider = ? AND payment_txn_id = ? FOR UPDATE', [$provider->name(), $e->txnId]);
        }
        if ($order === null) {
            return ['FAILED', null, 'unknown order'];
        }
        $orderId = (int) $order['id'];
        if ($order['provider'] !== $provider->name()) {
            return ['FAILED', $orderId, 'the order was paid through another provider'];
        }
        if ($order['status'] === 'REFUNDED') {
            return ['IGNORED', $orderId, 'order already refunded'];
        }
        if ($order['status'] !== 'PAID') {
            return ['FAILED', $orderId, 'refund for an order that is not paid'];
        }
        if ($e->amountMinor !== (int) $order['total_minor'] || $e->currency !== $order['currency']) {
            $this->audit->record(Actor::provider(), 'PAYMENT_MISMATCH', 'order', $orderId, ['kind' => 'refund', 'expected_minor' => (int) $order['total_minor'], 'received_minor' => $e->amountMinor]);
            return ['FAILED', $orderId, 'only full refunds are supported (amount does not match the order)'];
        }
        $this->refundOrder($order, $e->refundTxnId ?? $e->txnId, Actor::provider(), 'PROVIDER_REFUND', $now);
        return ['PROCESSED', $orderId, null];
    }

    // ------------------------------------------------------------------------------ refunds ----

    /**
     * Admin-initiated full refund: ask the provider, then reverse everything the sale did. With a provider that confirms
     * later (status PENDING) nothing is reversed until its refund webhook arrives.
     * @return array{status:string,order_id:int}
     */
    public function refund(Actor $admin, int $orderId, string $reason): array
    {
        if (!$admin->isAdmin()) {
            throw ServiceException::forbidden();
        }
        $reason = Validator::text($reason, 2, 200, 'reason');
        $order = $this->orders->order(Validator::id($orderId, 'order'));
        if ($order === null) {
            throw ServiceException::notFound('Order not found');
        }
        if ($order['status'] !== 'PAID') {
            throw ServiceException::state('Only a paid order can be refunded');
        }
        $provider = $this->providers->get((string) $order['provider']);
        $payment = $this->db->row("SELECT * FROM mh_payments WHERE order_id = ? AND kind = 'CHARGE' AND status = 'SUCCEEDED' ORDER BY id DESC LIMIT 1", [$order['id']]);
        $result = $provider->refund($order, $payment, (int) $order['total_minor'], $reason);
        return $this->db->transaction(function () use ($admin, $order, $reason, $result) {
            $locked = $this->db->row('SELECT * FROM mh_orders WHERE id = ? FOR UPDATE', [$order['id']]);
            if ($locked === null || $locked['status'] !== 'PAID') {
                throw ServiceException::state('The order was changed meanwhile');
            }
            if ($result->status === RefundResult::SUCCEEDED) {
                $this->refundOrder($locked, $result->refundTxnId, $admin, $reason, $this->clock->now());
                return ['status' => 'refunded', 'order_id' => (int) $order['id']];
            }
            $now = SystemClock::sql($this->clock->now());
            $this->db->insert(
                "INSERT INTO mh_payments (order_id, kind, provider, provider_txn_id, amount_minor, currency, status, created_at, updated_at) VALUES (?, 'REFUND', ?, ?, ?, ?, 'PENDING', ?, ?)",
                [$order['id'], $order['provider'], $result->refundTxnId, (int) $order['total_minor'], $order['currency'], $now, $now]
            );
            $this->audit->record($admin, 'ORDER_REFUND_REQUESTED', 'order', $order['id'], ['reason' => $reason]);
            return ['status' => 'pending', 'order_id' => (int) $order['id']];
        });
    }

    /** Reverse a paid order (caller holds the order row lock and runs inside a transaction). */
    private function refundOrder(array $order, ?string $refundTxnId, Actor $actor, string $reason, \DateTimeImmutable $now): void
    {
        $orderId = (int) $order['id'];
        $nowSql = SystemClock::sql($now);
        $this->db->exec("UPDATE mh_orders SET status = 'REFUNDED', payment_status = 'REFUNDED', refunded_at = ?, updated_at = ? WHERE id = ?", [$nowSql, $nowSql, $orderId]);
        $pending = $this->db->row("SELECT id FROM mh_payments WHERE order_id = ? AND kind = 'REFUND' AND status = 'PENDING' ORDER BY id DESC LIMIT 1 FOR UPDATE", [$orderId]);
        if ($pending !== null) {
            $this->db->exec("UPDATE mh_payments SET status = 'SUCCEEDED', provider_txn_id = COALESCE(provider_txn_id, ?), updated_at = ?, settled_at = ? WHERE id = ?", [$refundTxnId, $nowSql, $nowSql, $pending['id']]);
        } else {
            try {
                $this->db->insert(
                    "INSERT INTO mh_payments (order_id, kind, provider, provider_txn_id, amount_minor, currency, status, created_at, updated_at, settled_at) VALUES (?, 'REFUND', ?, ?, ?, ?, 'SUCCEEDED', ?, ?, ?)",
                    [$orderId, $order['provider'], $refundTxnId, (int) $order['total_minor'], $order['currency'], $nowSql, $nowSql, $nowSql]
                );
            } catch (DbException $d) {
                if (!$d->isDuplicateKey()) {
                    throw $d;
                }
            }
        }
        $entitlements = $this->entitlements->revokeForOrder($orderId, 'REFUND', $now);
        $memberships = $this->memberships->revokeForOrder($orderId, $now);
        foreach ($this->db->all('SELECT * FROM mh_commissions WHERE order_id = ? ORDER BY id FOR UPDATE', [$orderId]) as $commission) {
            if ($commission['status'] === 'REVERSED') {
                continue;
            }
            $this->ledger->postRefund($commission);
            $this->db->exec("UPDATE mh_commissions SET status = 'REVERSED', reversed_at = ? WHERE id = ?", [$nowSql, $commission['id']]);
        }
        $this->audit->record($actor, 'ORDER_REFUNDED', 'order', $orderId, ['reason' => $reason, 'refund_txn_id' => $refundTxnId, 'revoked_entitlements' => $entitlements, 'revoked_memberships' => $memberships]);
    }

    /** Update the open CHARGE row of an order (or add one when the webhook is the first we hear of it). */
    private function recordCharge(array $order, PaymentProvider $provider, ?string $txnId, string $status, ?string $failureCode, \DateTimeImmutable $now): void
    {
        $nowSql = SystemClock::sql($now);
        $open = $this->db->row("SELECT id FROM mh_payments WHERE order_id = ? AND kind = 'CHARGE' AND provider = ? AND status IN ('CREATED', 'PENDING') ORDER BY id DESC LIMIT 1 FOR UPDATE", [$order['id'], $provider->name()]);
        if ($open !== null) {
            $this->db->exec('UPDATE mh_payments SET status = ?, provider_txn_id = ?, failure_code = ?, updated_at = ?, settled_at = ? WHERE id = ?', [$status, $txnId, $failureCode, $nowSql, $nowSql, $open['id']]);
            return;
        }
        $this->db->insert(
            "INSERT INTO mh_payments (order_id, kind, provider, provider_txn_id, amount_minor, currency, status, failure_code, created_at, updated_at, settled_at) VALUES (?, 'CHARGE', ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$order['id'], $provider->name(), $txnId, (int) $order['total_minor'], $order['currency'], $status, $failureCode, $nowSql, $nowSql, $nowSql]
        );
    }

    // ------------------------------------------------------------------------------- queries ----

    /** @return array<int,array<string,mixed>> payment rows of an order, oldest first */
    public function paymentsOfOrder(int $orderId): array
    {
        return $this->db->all('SELECT * FROM mh_payments WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    /** @return array<int,array<string,mixed>> newest webhook events (admin: monitoring and mismatch triage) */
    public function recentEvents(?string $outcome = null, int $limit = 100, int $offset = 0): array
    {
        $params = [];
        $where = '';
        if ($outcome !== null && $outcome !== '') {
            $where = ' WHERE outcome = ?';
            $params[] = Validator::enum($outcome, ['PROCESSED', 'IGNORED', 'FAILED'], 'outcome');
        }
        $params[] = max(1, min(500, $limit));
        $params[] = max(0, $offset);
        return $this->db->all('SELECT id, provider, provider_event_id, event_type, order_id, outcome, detail, payload_sha256, received_at FROM mh_payment_events' . $where . ' ORDER BY id DESC LIMIT ? OFFSET ?', $params);
    }
}
