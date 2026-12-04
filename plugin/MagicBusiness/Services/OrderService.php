<?php

namespace MagicBusiness\Services;

/**
 * Orders: an immutable snapshot of what was offered at what price, created PENDING for the signed-in buyer.
 * Orders never grant anything by themselves: access, commissions and ledger entries are created only when a verified
 * payment event settles the order (PaymentService). One order = one item in Phase 1 (a video or a membership term).
 */
final class OrderService
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var AvideoGateway */
    private $gateway;
    /** @var RoleService */
    private $roles;
    /** @var EntitlementService */
    private $entitlements;
    /** @var CatalogService */
    private $catalog;
    /** @var Settings */
    private $settings;
    /** @var AuditLog */
    private $audit;

    public function __construct(Db $db, Clock $clock, AvideoGateway $gateway, RoleService $roles, EntitlementService $entitlements, CatalogService $catalog, Settings $settings, AuditLog $audit)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->gateway = $gateway;
        $this->roles = $roles;
        $this->entitlements = $entitlements;
        $this->catalog = $catalog;
        $this->settings = $settings;
        $this->audit = $audit;
    }

    /**
     * Start (or resume) the purchase of one video. Only PUBLISHED, priced products of active tutors can be bought;
     * a buyer cannot buy their own video or something they can already watch.
     * @return array<string,mixed> order row with 'items'
     */
    public function createVideoOrder(Actor $buyer, int $videosId): array
    {
        $this->requireBuyer($buyer);
        $videosId = Validator::id($videosId, 'video');
        $product = $this->catalog->product($videosId);
        $video = $this->gateway->video($videosId);
        if ($product === null || $video === null || $product['publication_status'] !== 'PUBLISHED') {
            throw ServiceException::notFound('This video is not for sale');
        }
        $owner = $this->roles->resolve((int) $product['owner_users_id']);
        if (!$owner->isActiveTutor() && !$owner->isAdmin) {
            throw ServiceException::notFound('This video is not for sale');
        }
        if ((int) $product['is_free'] === 1) {
            throw ServiceException::state('This video is free, no purchase is needed');
        }
        if ($product['price_minor'] === null) {
            throw ServiceException::state('This video is only available through a membership');
        }
        if ((int) $product['owner_users_id'] === $buyer->usersId) {
            throw ServiceException::state('You cannot buy your own video');
        }
        $price = (int) $product['price_minor'];
        $currency = (string) $product['currency'];
        $item = [
            'item_type' => 'VIDEO', 'videos_id' => $videosId, 'plan_id' => null, 'tutor_users_id' => (int) $product['owner_users_id'],
            'title' => $this->title((string) $video['title']), 'unit_price_minor' => $price, 'currency' => $currency,
            'purchase_type' => (string) $product['purchase_type'], 'access_days' => $product['access_days'] === null ? null : (int) $product['access_days'],
            'term_interval' => null, 'tier_level' => null,
        ];
        return $this->db->transaction(function () use ($buyer, $videosId, $item) {
            $this->lockBuyer($buyer->usersId);
            $decision = $this->entitlements->decide($buyer->usersId, $videosId);
            if ($decision->allowed) {
                throw ServiceException::conflict('You already have access to this video');
            }
            return $this->resumeOrCreate($buyer, $item, 'VIDEO', 'videos_id', $videosId);
        });
    }

    /** Start (or resume) the purchase of one membership term. Renewal = buying again; the new term queues behind the current one. */
    public function createMembershipOrder(Actor $buyer, int $planId): array
    {
        $this->requireBuyer($buyer);
        $plan = $this->catalog->plan(Validator::id($planId, 'plan'));
        if ($plan === null || $plan['status'] !== 'ACTIVE' || (int) $plan['tier_level'] < 1 || (int) $plan['price_minor'] < 1) {
            throw ServiceException::notFound('This plan is not available');
        }
        $item = [
            'item_type' => 'MEMBERSHIP', 'videos_id' => null, 'plan_id' => (int) $plan['id'], 'tutor_users_id' => null,
            'title' => $this->title((string) $plan['name']), 'unit_price_minor' => (int) $plan['price_minor'], 'currency' => (string) $plan['currency'],
            'purchase_type' => 'MEMBERSHIP_TERM', 'access_days' => null, 'term_interval' => (string) $plan['billing_interval'], 'tier_level' => (int) $plan['tier_level'],
        ];
        return $this->db->transaction(function () use ($buyer, $item, $plan) {
            $this->lockBuyer($buyer->usersId);
            return $this->resumeOrCreate($buyer, $item, 'MEMBERSHIP', 'plan_id', (int) $plan['id']);
        });
    }

    /** @return array<string,mixed>|null order with 'items' */
    public function order(int $orderId): ?array
    {
        return $this->withItems($this->db->row('SELECT * FROM mh_orders WHERE id = ?', [$orderId]));
    }

    /** The buyer's own order by its public number; other users get "not found" (no existence leak). */
    public function orderForBuyer(string $orderNo, int $usersId): array
    {
        $order = $this->withItems($this->db->row('SELECT * FROM mh_orders WHERE order_no = ? AND users_id = ?', [Validator::token($orderNo, 6, 20, 'order'), $usersId]));
        if ($order === null) {
            throw ServiceException::notFound('Order not found');
        }
        return $order;
    }

    /** @return array<string,mixed>|null */
    public function orderByNo(string $orderNo): ?array
    {
        return $this->withItems($this->db->row('SELECT * FROM mh_orders WHERE order_no = ?', [$orderNo]));
    }

    /** @return array<int,array<string,mixed>> the buyer's orders, newest first, one level of items */
    public function ordersOfBuyer(int $usersId, int $limit = 50, int $offset = 0): array
    {
        $rows = $this->db->all('SELECT * FROM mh_orders WHERE users_id = ? ORDER BY id DESC LIMIT ? OFFSET ?', [$usersId, max(1, min(200, $limit)), max(0, $offset)]);
        return array_map(function ($row) {
            return $this->withItems($row);
        }, $rows);
    }

    /**
     * Admin listing with optional filters (status, buyer, tutor, order number fragment).
     * @param array{status?:string,users_id?:int,tutor_users_id?:int,q?:string} $filters
     * @return array<int,array<string,mixed>>
     */
    public function search(array $filters, int $limit = 50, int $offset = 0): array
    {
        $where = [];
        $params = [];
        if (!empty($filters['status'])) {
            $where[] = 'o.status = ?';
            $params[] = Validator::enum($filters['status'], ['PENDING', 'PAID', 'FAILED', 'CANCELLED', 'REFUNDED'], 'status');
        }
        if (!empty($filters['users_id'])) {
            $where[] = 'o.users_id = ?';
            $params[] = Validator::id($filters['users_id'], 'user');
        }
        if (!empty($filters['tutor_users_id'])) {
            $where[] = 'EXISTS (SELECT 1 FROM mh_order_items i WHERE i.order_id = o.id AND i.tutor_users_id = ?)';
            $params[] = Validator::id($filters['tutor_users_id'], 'tutor');
        }
        if (!empty($filters['q'])) {
            $where[] = 'o.order_no LIKE ?';
            $params[] = '%' . addcslashes(Validator::token($filters['q'], 1, 20, 'search'), '%_\\') . '%';
        }
        $params[] = max(1, min(200, $limit));
        $params[] = max(0, $offset);
        $rows = $this->db->all('SELECT o.* FROM mh_orders o' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY o.id DESC LIMIT ? OFFSET ?', $params);
        return array_map(function ($row) {
            return $this->withItems($row);
        }, $rows);
    }

    /** The buyer (or an admin) abandons a PENDING order. */
    public function cancel(Actor $actor, int $orderId): array
    {
        return $this->db->transaction(function () use ($actor, $orderId) {
            $order = $this->db->row('SELECT * FROM mh_orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($order === null || (!$actor->isAdmin() && (int) $order['users_id'] !== $actor->usersId)) {
                throw ServiceException::notFound('Order not found');
            }
            if ($order['status'] !== 'PENDING') {
                throw ServiceException::state('Only an unpaid order can be cancelled');
            }
            $this->cancelRow((int) $order['id']);
            $this->audit->record($actor, 'ORDER_CANCELLED', 'order', $order['id']);
            return $this->order((int) $order['id']);
        });
    }

    /**
     * Housekeeping: abandon PENDING orders older than the configured lifetime. A payment that still arrives later is
     * honoured (settlement accepts CANCELLED orders: the customer's money has been received).
     * @return int number of orders cancelled
     */
    public function expirePending(?\DateTimeImmutable $now = null): int
    {
        $now = $now ?? $this->clock->now();
        $cutoff = $now->modify('-' . max(1, $this->settings->getInt(Settings::ORDER_TTL)) . ' minutes');
        $n = $this->db->exec(
            "UPDATE mh_orders SET status = 'CANCELLED', cancelled_at = ?, updated_at = ? WHERE status = 'PENDING' AND created_at < ?",
            [SystemClock::sql($now), SystemClock::sql($now), SystemClock::sql($cutoff)]
        );
        if ($n > 0) {
            $this->audit->record(Actor::system(), 'ORDERS_EXPIRED', 'order', '', ['count' => $n]);
        }
        return $n;
    }

    // ----------------------------------------------------------------------------- internals ----

    private function requireBuyer(Actor $buyer): void
    {
        if ($buyer->usersId <= 0 || !in_array($buyer->role, [Actor::MEMBER, Actor::TUTOR, Actor::ADMIN], true)) {
            throw ServiceException::forbidden('Sign in to buy');
        }
    }

    /** Serialise concurrent purchase attempts of one buyer (guarantees at most one PENDING order per item). */
    private function lockBuyer(int $usersId): void
    {
        $this->roles->ensureMember($usersId);
        $this->db->row("SELECT id FROM mh_user_roles WHERE users_id = ? AND role = 'MEMBER' FOR UPDATE", [$usersId]);
    }

    /**
     * @param array<string,mixed> $item snapshot values
     * @return array<string,mixed>
     */
    private function resumeOrCreate(Actor $buyer, array $item, string $type, string $column, int $refId): array
    {
        $now = $this->clock->now();
        $pending = $this->db->row(
            "SELECT o.id, i.unit_price_minor, i.currency FROM mh_orders o JOIN mh_order_items i ON i.order_id = o.id
             WHERE o.users_id = ? AND o.status = 'PENDING' AND i.item_type = ? AND i.$column = ? ORDER BY o.id DESC LIMIT 1 FOR UPDATE",
            [$buyer->usersId, $type, $refId]
        );
        if ($pending !== null) {
            if ((int) $pending['unit_price_minor'] === $item['unit_price_minor'] && $pending['currency'] === $item['currency']) {
                return $this->order((int) $pending['id']);
            }
            $this->cancelRow((int) $pending['id']);   // the price changed: the buyer must see (and accept) the new one
        }
        $nowSql = SystemClock::sql($now);
        $orderId = null;
        for ($attempt = 0; $attempt < 3 && $orderId === null; $attempt++) {
            $orderNo = 'MH' . $now->format('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            try {
                $orderId = $this->db->insert(
                    "INSERT INTO mh_orders (order_no, users_id, status, currency, subtotal_minor, discount_minor, total_minor, payment_status, created_at, updated_at)
                     VALUES (?, ?, 'PENDING', ?, ?, 0, ?, 'NONE', ?, ?)",
                    [$orderNo, $buyer->usersId, $item['currency'], $item['unit_price_minor'], $item['unit_price_minor'], $nowSql, $nowSql]
                );
            } catch (DbException $e) {
                if (!$e->isDuplicateKey() || $attempt === 2) {
                    throw $e;
                }
            }
        }
        $this->db->insert(
            'INSERT INTO mh_order_items (order_id, item_type, videos_id, plan_id, tutor_users_id, title, unit_price_minor, discount_minor, final_minor, currency, purchase_type, access_days, term_interval, tier_level)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)',
            [$orderId, $item['item_type'], $item['videos_id'], $item['plan_id'], $item['tutor_users_id'], $item['title'], $item['unit_price_minor'],
                $item['unit_price_minor'], $item['currency'], $item['purchase_type'], $item['access_days'], $item['term_interval'], $item['tier_level']]
        );
        $this->audit->record($buyer, 'ORDER_CREATED', 'order', $orderId, ['order_no' => $orderNo, 'type' => $type, 'total_minor' => $item['unit_price_minor'], 'currency' => $item['currency']]);
        return $this->order($orderId);
    }

    private function cancelRow(int $orderId): void
    {
        $now = SystemClock::sql($this->clock->now());
        $this->db->exec("UPDATE mh_orders SET status = 'CANCELLED', cancelled_at = ?, updated_at = ? WHERE id = ? AND status = 'PENDING'", [$now, $now, $orderId]);
    }

    /** @param array<string,mixed>|null $order */
    private function withItems(?array $order): ?array
    {
        if ($order === null) {
            return null;
        }
        $order['items'] = $this->db->all('SELECT * FROM mh_order_items WHERE order_id = ? ORDER BY id', [$order['id']]);
        return $order;
    }

    private function title(string $title): string
    {
        $title = trim($title) === '' ? 'Untitled' : trim($title);
        return function_exists('mb_substr') ? mb_substr($title, 0, 190, 'UTF-8') : substr($title, 0, 190);
    }
}
