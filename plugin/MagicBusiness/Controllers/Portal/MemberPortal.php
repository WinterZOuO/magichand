<?php

namespace MagicBusiness\Controllers\Portal;

use MagicBusiness\Services\Money;
use MagicBusiness\Services\Payments\SimulatorProvider;
use MagicBusiness\Services\Roles;
use MagicBusiness\Services\ServiceException;
use MagicBusiness\Services\Validator;

/**
 * Member area: any signed-in AVideo user. Everything is scoped to the session user; no user id is read from the request.
 */
final class MemberPortal extends Portal
{
    public function name(): string
    {
        return 'member';
    }

    protected function allows(Roles $roles): bool
    {
        return $roles->isSignedIn();
    }

    protected function pages(): array
    {
        return [
            'dashboard' => ['dashboard', 'Dashboard', true],
            'catalog' => ['catalog', 'Videos', true],
            'plans' => ['plans', 'Memberships', true],
            'purchases' => ['purchases', 'My videos', true],
            'subscriptions' => ['subscriptions', 'My memberships', true],
            'orders' => ['orders', 'Orders', true],
            'order' => ['order', 'Order', false],
            'profile' => ['profile', 'Profile', true],
            'referral' => ['referral', 'Referrals', true],
            'checkout_return' => ['checkoutReturn', 'Payment status', false],
            'simulator' => ['simulatorPage', 'Payment simulator', false],
        ];
    }

    protected function actions(): array
    {
        return [
            'buy_video' => ['buyVideo', ['checkout', 10, 60]],
            'buy_plan' => ['buyPlan', ['checkout', 10, 60]],
            'pay_order' => ['payOrder', ['checkout', 10, 60]],
            'cancel_order' => ['cancelOrder', null],
            'apply_referral' => ['applyReferral', ['referral', 10, 3600]],
            'apply_tutor' => ['applyTutor', ['tutor-apply', 3, 86400]],
            'simulate' => ['simulate', ['simulate', 30, 3600]],
            'watch' => ['watch', null],
        ];
    }

    // ------------------------------------------------------------------------------- pages ----

    protected function dashboard(): array
    {
        $uid = $this->req->usersId;
        $d = $this->c->reports()->memberDashboard($uid);
        $orders = $this->c->orders()->ordersOfBuyer($uid, 5);
        return [
            'title' => 'My dashboard',
            'facts' => ['membership_tier' => $d['membership_tier'], 'entitlements_active' => $d['entitlements_active'], 'orders_paid' => $d['orders']['PAID'], 'orders_pending' => $d['orders']['PENDING']],
            'blocks' => [
                self::kv('summary', 'Summary', [
                    ['Membership', $this->tierName($uid, $d['membership_tier'])],
                    ['Membership valid until (UTC)', $d['membership_expires_at'] ?? '-'],
                    ['Videos I can watch (bought or granted)', $d['entitlements_active']],
                    ['Paid orders', $d['orders']['PAID']],
                    ['Orders waiting for payment', $d['orders']['PENDING']],
                ]),
                $this->ordersTable('recent-orders', 'Recent orders', $orders),
            ],
        ];
    }

    protected function catalog(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $uid = $this->req->usersId;
        $rows = $this->c->catalog()->catalog($limit + 1, $offset);
        $loaded = count($rows);
        $provider = $this->defaultProvider();
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $r) {
            $videoId = (int) $r['videos_id'];
            $decision = $this->c->entitlements()->decide($uid, $videoId);
            $free = (int) $r['is_free'] === 1;
            if ($decision->allowed) {
                $action = self::button('Watch', 'watch', ['videos_id' => $videoId], 'success');
            } elseif ($r['price_minor'] !== null && $provider !== null) {
                $action = self::button('Buy', 'buy_video', ['videos_id' => $videoId, 'provider' => $provider], 'primary');
            } elseif ($r['price_minor'] === null && $r['required_tier'] !== null) {
                $action = 'Included in membership tier ' . (int) $r['required_tier'];
            } else {
                $action = $free ? 'Sign-in required' : 'Payments are not available yet';
            }
            $out[] = [
                'video' => (string) ($r['video']['title'] ?? 'Video #' . $videoId),
                'tutor' => (string) ($r['tutor_name'] ?? ''),
                'price' => $free ? 'Free' : ($r['price_minor'] === null ? '-' : self::money((int) $r['price_minor'], (string) $r['currency'])),
                'access' => $free ? 'Free' : ($r['purchase_type'] === 'TIME_LIMITED' ? (int) $r['access_days'] . ' days' : 'Permanent')
                    . ($r['required_tier'] !== null ? ', or membership tier ' . (int) $r['required_tier'] : ''),
                'action' => $action,
            ];
        }
        return [
            'title' => 'Videos',
            'facts' => ['videos' => count($out)],
            'blocks' => [
                self::table('videos', '', ['video' => 'Video', 'tutor' => 'Tutor', 'price' => 'Price', 'access' => 'Access', 'action' => ''], $out, 'No videos are on sale yet.'),
                $this->pager('catalog', [], $loaded),
            ],
        ];
    }

    protected function plans(): array
    {
        $uid = $this->req->usersId;
        $tier = $this->c->memberships()->currentTier($uid);
        $provider = $this->defaultProvider();
        $rows = [];
        foreach ($this->c->catalog()->plans(true) as $plan) {
            if ((int) $plan['tier_level'] < 1) {
                continue;   // Basic is free and implicit
            }
            $rows[] = [
                'plan' => (string) $plan['name'],
                'tier' => (int) $plan['tier_level'],
                'term' => ['MONTH' => '1 month', 'QUARTER' => '3 months', 'YEAR' => '1 year'][$plan['billing_interval']] ?? (string) $plan['billing_interval'],
                'price' => self::money((int) $plan['price_minor'], (string) $plan['currency']),
                'description' => (string) $plan['description'],
                'action' => $provider === null ? 'Payments are not available yet'
                    : self::button($tier >= (int) $plan['tier_level'] ? 'Extend' : 'Buy', 'buy_plan', ['plan_id' => (int) $plan['id'], 'provider' => $provider], 'primary'),
            ];
        }
        return [
            'title' => 'Memberships',
            'facts' => ['current_tier' => $tier, 'plans' => count($rows)],
            'blocks' => [
                self::notice('info', 'Memberships run for a fixed term and do not renew by themselves; buy again to extend.'),
                self::table('plans', '', ['plan' => 'Plan', 'tier' => 'Tier', 'term' => 'Term', 'price' => 'Price', 'description' => 'Includes', 'action' => ''], $rows, 'No plans are available.'),
            ],
        ];
    }

    protected function purchases(): array
    {
        $rows = [];
        foreach ($this->c->entitlements()->activeForUser($this->req->usersId) as $e) {
            $rows[] = [
                'video' => (string) ($e['video']['title'] ?? 'Video #' . (int) $e['videos_id']),
                'source' => $e['source_type'] === 'PURCHASE' ? 'Purchase' : 'Granted by an administrator',
                'since' => (string) $e['granted_at'],
                'until' => $e['expires_at'] === null ? 'Permanent' : (string) $e['expires_at'],
                'action' => self::button('Watch', 'watch', ['videos_id' => (int) $e['videos_id']], 'success'),
            ];
        }
        return [
            'title' => 'My videos',
            'facts' => ['videos' => count($rows)],
            'blocks' => [self::table('purchases', '', ['video' => 'Video', 'source' => 'How', 'since' => 'Since (UTC)', 'until' => 'Until (UTC)', 'action' => ''], $rows, 'You have not bought any video yet.')],
        ];
    }

    protected function subscriptions(): array
    {
        $now = $this->c->clock()->now()->format('Y-m-d H:i:s');
        $rows = [];
        foreach ($this->c->memberships()->historyFor($this->req->usersId) as $m) {
            $state = $m['status'] === 'REVOKED' ? 'REVOKED' : ((string) $m['expires_at'] <= $now ? 'EXPIRED' : ((string) $m['starts_at'] > $now ? 'QUEUED' : 'ACTIVE'));
            $rows[] = ['plan' => (string) $m['plan_name'], 'tier' => (int) $m['tier_level'], 'starts' => (string) $m['starts_at'], 'expires' => (string) $m['expires_at'], 'state' => self::badge($state, $state === 'ACTIVE' ? 'success' : ($state === 'QUEUED' ? 'warning' : 'default'))];
        }
        return [
            'title' => 'My memberships',
            'facts' => ['terms' => count($rows)],
            'blocks' => [self::table('memberships', '', ['plan' => 'Plan', 'tier' => 'Tier', 'starts' => 'Starts (UTC)', 'expires' => 'Expires (UTC)', 'state' => 'State'], $rows, 'You have no membership. Basic access is free.')],
        ];
    }

    protected function orders(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $orders = $this->c->orders()->ordersOfBuyer($this->req->usersId, $limit + 1, $offset);
        $loaded = count($orders);
        return [
            'title' => 'Orders',
            'facts' => ['orders' => min($loaded, $limit)],
            'blocks' => [$this->ordersTable('orders', '', array_slice($orders, 0, $limit)), $this->pager('orders', [], $loaded)],
        ];
    }

    protected function order(): array
    {
        $order = $this->c->orders()->orderForBuyer($this->req->str('order_no', 20), $this->req->usersId);
        return $this->orderView($order, 'Order ' . $order['order_no']);
    }

    /** Where the payment page sends the browser back to. Read-only: only a verified provider event can mark an order paid. */
    protected function checkoutReturn(): array
    {
        $order = $this->c->orders()->orderForBuyer($this->req->str('order_no', 20), $this->req->usersId);
        if ($order['status'] === 'PAID') {
            foreach ($order['items'] as $item) {
                if ($item['item_type'] === 'VIDEO' && $item['videos_id'] !== null) {
                    $this->purgeVerdict($this->req->usersId, (int) $item['videos_id']);   // the session may still hold a cached "no"
                }
            }
        }
        $view = $this->orderView($order, 'Payment status');
        $note = [
            'PAID' => self::notice('success', 'Payment received. Your access is active.'),
            'PENDING' => self::notice('warning', 'We are waiting for the payment provider to confirm your payment. This page does not grant access by itself; reload it in a moment.'),
            'FAILED' => self::notice('danger', 'The payment did not go through. You can try again below.'),
            'CANCELLED' => self::notice('danger', 'This order was cancelled.'),
            'REFUNDED' => self::notice('info', 'This order was refunded and the access it gave has ended.'),
        ][$order['status']] ?? self::notice('info', 'Order status: ' . $order['status']);
        array_unshift($view['blocks'], $note);
        return $view;
    }

    /**
     * Development-only stand-in for the provider's payment page (only when MH_ENV=development, MH_DEV_PAYMENT_SIMULATOR=1 and a
     * secret is set; otherwise 404). It pays by sending the same SIGNED webhook a real provider would send, through the same settlement code.
     */
    protected function simulatorPage(): array
    {
        $this->simulatorProvider();
        $order = $this->c->orders()->orderForBuyer($this->req->str('order_no', 20), $this->req->usersId);
        $blocks = [
            self::notice('warning', 'Development payment simulator: no real money moves. Pressing a button sends a signed provider event for this order.'),
            self::kv('order', '', [['Order', $order['order_no']], ['Status', self::badge((string) $order['status'])], ['Total', self::money((int) $order['total_minor'], (string) $order['currency'])]]),
        ];
        if (in_array($order['status'], ['PENDING', 'FAILED'], true) && ($order['provider'] ?? '') === SimulatorProvider::NAME) {
            $blocks[] = self::form('sim-pay', '', 'simulate', [], 'Pay ' . Money::format((int) $order['total_minor'], (string) $order['currency']), ['order_no' => $order['order_no'], 'outcome' => 'success'], 'success');
            $blocks[] = self::form('sim-fail', '', 'simulate', [], 'Decline the payment', ['order_no' => $order['order_no'], 'outcome' => 'fail'], 'danger');
        } else {
            $blocks[] = self::notice('info', 'This order is not waiting for a simulated payment.');
        }
        return ['title' => 'Payment simulator', 'facts' => ['order_no' => $order['order_no'], 'status' => $order['status']], 'blocks' => $blocks];
    }

    protected function profile(): array
    {
        $uid = $this->req->usersId;
        $user = $this->c->gateway()->user($uid);
        $tutor = $this->c->tutors()->profile($uid);
        $blocks = [self::kv('account', 'Account', [
            ['Name', $user['name'] ?? ''], ['Login', $user['user'] ?? ''], ['E-mail', $user['email'] ?? ''],
            ['Business roles', 'Member' . ($this->roles->tutorStatus !== null ? ', tutor (' . strtolower($this->roles->tutorStatus) . ')' : '') . ($this->roles->isAdmin ? ', administrator' : '')],
        ]), self::text('Edit your name, e-mail, password and channel in the AVideo profile editor.', 'profile-note')];
        $status = $tutor['status'] ?? null;
        if ($status === 'APPLIED') {
            $blocks[] = self::notice('info', 'Your tutor application is waiting for review.');
        } elseif ($status === 'APPROVED' || $status === 'SUSPENDED') {
            $blocks[] = self::notice($status === 'APPROVED' ? 'success' : 'warning', $status === 'APPROVED' ? 'You are an approved tutor: open the Tutor portal from the menu.' : 'Your tutor account is suspended. Contact the administrators.');
        } else {
            if ($status === 'REJECTED') {
                $blocks[] = self::notice('warning', 'Your previous application was not approved' . (!empty($tutor['review_note']) ? ': ' . $tutor['review_note'] : '') . '. You can apply again.');
            }
            $blocks[] = self::form('apply-tutor', 'Apply to become a tutor', 'apply_tutor', [
                self::field('display_name', 'Public name', $user['name'] ?? '', 'text', ['required' => true]),
                self::field('bio', 'About you', '', 'textarea'),
                self::field('payout_instructions', 'How should we pay you?', '', 'textarea', ['help' => 'Bank or FPS details. Only administrators who process your withdrawals can read this.']),
            ], 'Send application');
        }
        return ['title' => 'Profile', 'facts' => ['tutor_status' => $status ?? 'NONE'], 'blocks' => $blocks];
    }

    protected function referral(): array
    {
        $s = $this->c->referrals()->summaryFor($this->req->usersId);
        $link = rtrim($this->base, '/') . '/plugin/MagicBusiness/Controllers/ref.php?code=' . rawurlencode($s['code']);
        $rows = array_map(static function ($r) {
            return ['member' => $r['display_name'], 'since' => $r['created_at']];
        }, $s['referred']);
        $blocks = [
            self::kv('mine', 'Your code', [['Code', $s['code']], ['Link to share', $link], ['Members you referred', $s['referred_count']]]),
            self::table('referred', 'Members you referred', ['member' => 'Member', 'since' => 'Since (UTC)'], $rows, 'Nobody yet.'),
        ];
        if ($s['referrer'] === null) {
            $blocks[] = self::form('apply-code', 'Were you referred by someone?', 'apply_referral', [self::field('code', 'Their referral code', '', 'text', ['required' => true])], 'Apply code');
        } else {
            $blocks[] = self::kv('referrer', 'You were referred by', [['Member', $s['referrer']['display_name']], ['Since (UTC)', $s['referrer']['since']]]);
        }
        return ['title' => 'Referrals', 'facts' => ['code' => $s['code'], 'referred_count' => $s['referred_count'], 'has_referrer' => $s['referrer'] !== null], 'blocks' => $blocks];
    }

    // ----------------------------------------------------------------------------- actions ----

    protected function buyVideo(): array
    {
        $order = $this->c->orders()->createVideoOrder($this->actor, $this->req->int('videos_id'));
        return $this->checkout($order['order_no']);
    }

    protected function buyPlan(): array
    {
        $order = $this->c->orders()->createMembershipOrder($this->actor, $this->req->int('plan_id'));
        return $this->checkout($order['order_no']);
    }

    /** Pay (again) an order that is still open, maybe with another provider. */
    protected function payOrder(): array
    {
        $order = $this->c->orders()->orderForBuyer($this->req->str('order_no', 20), $this->req->usersId);
        return $this->checkout($order['order_no']);
    }

    protected function cancelOrder(): array
    {
        $order = $this->c->orders()->orderForBuyer($this->req->str('order_no', 20), $this->req->usersId);
        $this->c->orders()->cancel($this->actor, (int) $order['id']);
        return ['notice' => 'cancelled', 'page' => 'orders', 'data' => ['order_no' => $order['order_no']]];
    }

    protected function applyReferral(): array
    {
        $this->c->referrals()->applyFromPortal($this->actor, $this->req->str('code', 40));
        return ['notice' => 'applied', 'page' => 'referral'];
    }

    protected function applyTutor(): array
    {
        $this->c->tutors()->apply($this->actor, $this->req->str('display_name', 120), $this->req->str('bio', 4000), $this->req->str('payout_instructions', 2000));
        return ['notice' => 'applied', 'page' => 'profile'];
    }

    /** Deliver the simulator's signed event for the member's own order. */
    protected function simulate(): array
    {
        $sim = $this->simulatorProvider();
        $order = $this->c->orders()->orderForBuyer($this->req->str('order_no', 20), $this->req->usersId);
        if (!in_array($order['status'], ['PENDING', 'FAILED'], true) || ($order['provider'] ?? '') !== SimulatorProvider::NAME) {
            throw ServiceException::state('This order is not waiting for a simulated payment');
        }
        $fail = $this->req->str('outcome', 8) === 'fail';
        $delivery = $sim->signedDelivery($fail ? 'payment.failed' : 'payment.succeeded', (string) $order['order_no'], (int) $order['total_minor'], (string) $order['currency'], null, null, $this->c->clock()->now()->getTimestamp(), $fail ? 'simulated_decline' : null);
        $result = $this->c->payments()->handleWebhook(SimulatorProvider::NAME, $delivery['body'], $delivery['headers']);
        return ['notice' => 'done', 'page' => 'checkout_return', 'params' => ['order_no' => $order['order_no']], 'data' => ['order_no' => $order['order_no'], 'settlement' => $result['status'], 'event_id' => $result['event_id']]];
    }

    protected function watch(): array
    {
        $videosId = $this->req->int('videos_id');
        $decision = $this->c->entitlements()->decide($this->req->usersId, Validator::id($videosId, 'video'));
        if (!$decision->allowed) {
            throw ServiceException::forbidden('You do not have access to this video');
        }
        $this->purgeVerdict($this->req->usersId, $videosId);
        return ['external' => rtrim($this->base, '/') . '/view/modeYoutube.php?v=' . $videosId, 'data' => ['videos_id' => $videosId, 'allowed' => true, 'reason' => $decision->reason]];
    }

    // --------------------------------------------------------------------------- internals ----

    /** Start the provider checkout of an order and send the buyer there. */
    private function checkout(string $orderNo): array
    {
        $provider = $this->req->str('provider', 20);
        $urls = [
            'return' => $this->url('member', 'checkout_return', ['order_no' => $orderNo]),
            'cancel' => $this->url('member', 'order', ['order_no' => $orderNo]),
            'simulator' => $this->url('member', 'simulator', ['order_no' => $orderNo]),
        ];
        $started = $this->c->payments()->startCheckout($this->actor, $orderNo, $provider, $urls);
        return ['notice' => 'ordered', 'external' => $started['redirectUrl'], 'data' => ['order_no' => $orderNo, 'provider' => $started['provider']]];
    }

    /** The simulator provider, or 404 when it is not switched on (it must not exist outside development). */
    private function simulatorProvider(): SimulatorProvider
    {
        $p = $this->c->providers()->get(SimulatorProvider::NAME);
        if (!$p instanceof SimulatorProvider || !$p->canCheckout()) {
            throw ServiceException::notFound('Not found');
        }
        return $p;
    }

    private function defaultProvider(): ?string
    {
        $all = $this->c->providers()->checkoutProviders();
        return $all ? $all[0]->name() : null;
    }

    /** Name of the membership the member has now. */
    private function tierName(int $uid, int $tier): string
    {
        if ($tier < 1) {
            return 'Basic (free)';
        }
        $now = $this->c->clock()->now()->format('Y-m-d H:i:s');
        foreach ($this->c->memberships()->activeFor($uid) as $m) {
            if ((int) $m['tier_level'] === $tier && (string) $m['starts_at'] <= $now) {
                return (string) $m['plan_name'] . ' (tier ' . $tier . ')';
            }
        }
        return 'Tier ' . $tier;
    }

    /** @param array<int,array<string,mixed>> $orders @return array<string,mixed> */
    private function ordersTable(string $id, string $title, array $orders): array
    {
        $rows = [];
        foreach ($orders as $o) {
            $rows[] = [
                'order' => self::link((string) $o['order_no'], 'order', ['order_no' => (string) $o['order_no']]),
                'items' => implode(', ', array_map(static function ($i) {
                    return (string) $i['title'];
                }, $o['items'])),
                'total' => self::money((int) $o['total_minor'], (string) $o['currency']),
                'status' => self::badge((string) $o['status']),
                'created' => (string) $o['created_at'],
            ];
        }
        return self::table($id, $title, ['order' => 'Order', 'items' => 'What', 'total' => 'Total', 'status' => 'Status', 'created' => 'Created (UTC)'], $rows, 'No orders yet.');
    }

    /** @param array<string,mixed> $order with items @return array<string,mixed> */
    private function orderView(array $order, string $title): array
    {
        $items = [];
        foreach ($order['items'] as $i) {
            $items[] = [
                'title' => (string) $i['title'],
                'kind' => $i['item_type'] === 'VIDEO' ? ($i['purchase_type'] === 'TIME_LIMITED' ? 'Video, ' . (int) $i['access_days'] . ' days' : 'Video, permanent') : 'Membership',
                'price' => self::money((int) $i['final_minor'], (string) $i['currency']),
                'action' => $order['status'] === 'PAID' && $i['item_type'] === 'VIDEO' ? self::button('Watch', 'watch', ['videos_id' => (int) $i['videos_id']], 'success') : '',
            ];
        }
        $blocks = [
            self::kv('order', '', [
                ['Order', $order['order_no']], ['Status', self::badge((string) $order['status'])], ['Total', self::money((int) $order['total_minor'], (string) $order['currency'])],
                ['Payment method', (string) ($order['provider'] ?? '-')], ['Created (UTC)', (string) $order['created_at']], ['Paid (UTC)', (string) ($order['paid_at'] ?? '-')],
            ]),
            self::table('items', 'Items', ['title' => 'Item', 'kind' => 'Type', 'price' => 'Price', 'action' => ''], $items),
        ];
        if (in_array($order['status'], ['PENDING', 'FAILED'], true)) {
            foreach ($this->c->providers()->checkoutProviders() as $p) {
                $blocks[] = self::form('pay-' . $p->name(), '', 'pay_order', [], 'Pay with ' . $p->label(), ['order_no' => $order['order_no'], 'provider' => $p->name()]);
            }
            if ($order['status'] === 'PENDING') {
                $blocks[] = self::form('cancel', '', 'cancel_order', [], 'Cancel this order', ['order_no' => $order['order_no']], 'default');
            }
        }
        return ['title' => $title, 'facts' => ['order_no' => $order['order_no'], 'status' => $order['status'], 'total_minor' => (int) $order['total_minor'], 'currency' => $order['currency']], 'blocks' => $blocks];
    }

    /** @return array<string,mixed> */
    private static function text(string $text, string $id): array
    {
        return ['type' => 'text', 'id' => $id, 'text' => $text];
    }
}
