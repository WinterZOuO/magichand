<?php

use MagicBusiness\Services\Actor;
use MagicBusiness\Services\Container;
use MagicBusiness\Services\Decision;
use MagicBusiness\Services\Payments\Signature;
use MagicBusiness\Services\Payments\SimulatorProvider;

/**
 * Settlement through verified webhooks: success, failure, duplicates, replays, bad signatures, mismatches, refunds,
 * memberships. Everything runs through the real services against the real schema (spec section 4: payment tests).
 */
final class PaymentSettlementTest extends CommerceTestCase
{
    public function testVerifiedSuccessSettlesTheOrderExactlyOnce(): void
    {
        $order = $this->startedOrder($this->buyer);
        $this->assertSame(['PENDING', 'simulator', 'PENDING'], [$order['status'], $order['provider'], $order['payment_status']]);
        $this->assertSame(0, $this->rows('mh_entitlements'), 'starting a checkout grants nothing');

        $r = $this->deliver('payment.succeeded', $order, null, null, 'evt_ok_1', 'sim_txn_1');
        $this->assertSame('processed', $r['status']);

        $paid = $this->c->orders()->order((int) $order['id']);
        $this->assertSame(['PAID', 'SUCCEEDED', 'sim_txn_1', '2026-12-04 08:00:00'], [$paid['status'], $paid['payment_status'], $paid['payment_txn_id'], $paid['paid_at']]);
        $d = $this->c->entitlements()->decide($this->buyer, $this->video);
        $this->assertSame([true, Decision::PURCHASE_PERMANENT], [$d->allowed, $d->reason]);

        $c = $this->commissionOf((int) $order['id']);
        $this->assertSame([3000, 3000, 7000, 'DEFAULT', 'PENDING', 7, '2026-12-11 08:00:00'], [(int) $c['platform_bps'], (int) $c['platform_minor'], (int) $c['tutor_minor'], $c['rule_source'], $c['status'], (int) $c['hold_days'], $c['available_at']]);
        $this->assertSame(['pending' => 7000, 'available' => 0, 'reserved' => 0, 'withdrawn' => 0], $this->c->ledger()->tutorBalances($this->tutor, 'HKD'));

        $this->assertSame(1, $this->rows('mh_payments', "kind = 'CHARGE' AND status = 'SUCCEEDED' AND provider_txn_id = 'sim_txn_1'"));
        $this->assertSame(1, $this->rows('mh_payment_events', "provider_event_id = 'evt_ok_1' AND outcome = 'PROCESSED'"));
        $this->assertSame(1, $this->rows('mh_audit_logs', "action = 'ORDER_PAID'"));
        $this->assertTrue($this->c->reconciliation()->run()['ok']);
    }

    public function testTimedPurchaseStartsAtPaymentTime(): void
    {
        $v = $this->publishedVideo($this->tutor, ['price_minor' => 5800, 'purchase_type' => 'TIME_LIMITED', 'access_days' => 7]);
        $order = $this->startedOrder($this->buyer, $v);
        $this->clock->set('2026-12-04 10:30:00');   // paid later than the order was created
        $this->pay($order);
        $d = $this->c->entitlements()->decide($this->buyer, $v);
        $this->assertSame([true, Decision::PURCHASE_TIMED, '2026-12-11T10:30:00Z'], [$d->allowed, $d->reason, $d->toArray()['expiresAt']]);
    }

    public function testDuplicateDeliveryOfTheSameEventIsAcknowledgedWithoutEffect(): void
    {
        $order = $this->startedOrder($this->buyer);
        $d = $this->simulator()->signedDelivery('payment.succeeded', $order['order_no'], 10000, 'HKD', 'sim_txn_dup', 'evt_dup', $this->clock->now()->getTimestamp());
        $first = $this->c->payments()->handleWebhook('simulator', $d['body'], $d['headers']);
        $again = $this->c->payments()->handleWebhook('simulator', $d['body'], $d['headers']);
        $this->assertSame(['processed', 'duplicate'], [$first['status'], $again['status']]);
        $this->assertSame([1, 1, 1, 1], [$this->rows('mh_entitlements'), $this->rows('mh_commissions'), $this->rows('mh_ledger_txns'), $this->rows('mh_payment_events')]);
    }

    public function testASecondEventForAnAlreadyPaidOrderIsIgnored(): void
    {
        $order = $this->paidPurchase();
        $r = $this->deliver('payment.succeeded', $order, null, null, 'evt_replay_new_id', 'sim_txn_other');
        $this->assertSame('ignored', $r['status']);
        $this->assertSame([1, 1, 1], [$this->rows('mh_entitlements'), $this->rows('mh_commissions'), $this->rows('mh_ledger_txns')], 'no double grant, no double commission, no double ledger posting');
        $this->assertSame(1, $this->rows('mh_payment_events', "outcome = 'IGNORED'"));
        $this->assertSame(1, $this->rows('mh_payment_events', "outcome = 'PROCESSED'"));
    }

    public function testBadSignaturesAreRejectedBeforeAnythingIsWritten(): void
    {
        $order = $this->startedOrder($this->buyer);
        $now = $this->clock->now()->getTimestamp();
        $good = $this->simulator()->signedDelivery('payment.succeeded', $order['order_no'], 10000, 'HKD', 'sim_txn_x', 'evt_x', $now);
        $header = SimulatorProvider::SIGNATURE_HEADER;
        $body = $good['body'];
        $cases = [
            'no header' => [$body, []],
            'empty header' => [$body, [$header => '']],
            'garbage header' => [$body, [$header => 'garbage']],
            'tampered amount' => [str_replace('"amount_minor":10000', '"amount_minor":1', $body), $good['headers']],
            'signed with another secret' => [$body, [$header => Signature::header(str_repeat('z', 32), $body, $now)]],
            'stale timestamp' => [$body, [$header => Signature::header($this->env['MH_PAYSIM_SECRET'], $body, $now - 301)]],
            'future timestamp' => [$body, [$header => Signature::header($this->env['MH_PAYSIM_SECRET'], $body, $now + 301)]],
            'non-hex signature' => [$body, [$header => 't=' . $now . ',v1=' . str_repeat('g', 64)]],
            'missing timestamp' => [$body, [$header => 'v1=' . str_repeat('a', 64)]],
            'valid signature for another body' => [$body, [$header => Signature::header($this->env['MH_PAYSIM_SECRET'], $body . ' ', $now)]],
        ];
        foreach ($cases as $label => [$rawBody, $headers]) {
            $this->assertServiceCode('bad_request', function () use ($rawBody, $headers) {
                $this->c->payments()->handleWebhook('simulator', $rawBody, $headers);
            }, $label);
        }
        $this->assertSame([0, 0, 0], [$this->rows('mh_payment_events'), $this->rows('mh_entitlements'), $this->rows('mh_ledger_txns')], 'rejected deliveries leave no trace in the payment tables');
        $this->assertSame('PENDING', $this->c->orders()->order((int) $order['id'])['status']);

        // The tolerance boundary: exactly 300 seconds old is still accepted.
        $edge = $this->simulator()->signedDelivery('payment.succeeded', $order['order_no'], 10000, 'HKD', 'sim_txn_edge', 'evt_edge', $now - 300);
        $this->assertSame('processed', $this->c->payments()->handleWebhook('simulator', $edge['body'], $edge['headers'])['status']);
    }

    public function testMalformedBodiesWithAValidSignatureAreRejected(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $sign = function (string $body) use ($now): array {
            return [SimulatorProvider::SIGNATURE_HEADER => Signature::header($this->env['MH_PAYSIM_SECRET'], $body, $now)];
        };
        $bodies = [
            'not json' => 'hello', 'json scalar' => '"x"', 'no id' => '{"type":"payment.succeeded"}', 'bad id' => '{"id":"a b","type":"payment.succeeded"}',
            'missing amount' => '{"id":"evt_m1","type":"payment.succeeded","order_no":"MH261204-AAAAAAAA","txn_id":"t123","currency":"HKD"}',
            'float amount' => '{"id":"evt_m2","type":"payment.succeeded","order_no":"MH261204-AAAAAAAA","txn_id":"t123","currency":"HKD","amount_minor":100.5}',
            'string amount' => '{"id":"evt_m3","type":"payment.succeeded","order_no":"MH261204-AAAAAAAA","txn_id":"t123","currency":"HKD","amount_minor":"100"}',
            'negative amount' => '{"id":"evt_m4","type":"payment.succeeded","order_no":"MH261204-AAAAAAAA","txn_id":"t123","currency":"HKD","amount_minor":-5}',
            'unknown currency' => '{"id":"evt_m5","type":"payment.succeeded","order_no":"MH261204-AAAAAAAA","txn_id":"t123","currency":"XXX","amount_minor":100}',
        ];
        foreach ($bodies as $label => $body) {
            $this->assertServiceCode('bad_request', function () use ($body, $sign) {
                $this->c->payments()->handleWebhook('simulator', $body, $sign($body));
            }, $label);
        }
        $this->assertSame(0, $this->rows('mh_payment_events'));
        $unknown = '{"id":"evt_unknown_type","type":"something.else"}';
        $this->assertSame('ignored', $this->c->payments()->handleWebhook('simulator', $unknown, $sign($unknown))['status'], 'unknown event types are acknowledged and ignored');
    }

    public function testAmountOrCurrencyMismatchIsRecordedAndDoesNotSettle(): void
    {
        $order = $this->startedOrder($this->buyer);
        $short = $this->deliver('payment.succeeded', $order, 9999);
        $usd = $this->deliver('payment.succeeded', $order, null, 'USD');
        $this->assertSame(['failed', 'failed'], [$short['status'], $usd['status']]);
        $this->assertStringContainsString('does not match', (string) $short['detail']);
        $this->assertSame('PENDING', $this->c->orders()->order((int) $order['id'])['status']);
        $this->assertSame([0, 2, 2], [$this->rows('mh_entitlements'), $this->rows('mh_payment_events', "outcome = 'FAILED'"), $this->rows('mh_audit_logs', "action = 'PAYMENT_MISMATCH'")]);
        $this->pay($order);   // the right amount still settles
        $this->assertSame(1, $this->rows('mh_entitlements'));
    }

    public function testUnknownOrderAndProviderMismatchAreRecordedAsFailures(): void
    {
        $ghost = ['order_no' => 'MH261204-DEADBEEF', 'total_minor' => 100, 'currency' => 'HKD', 'id' => 0];
        $this->assertSame('failed', $this->deliver('payment.succeeded', $ghost)['status']);

        // an order whose checkout was never started has no provider: a "payment" for it cannot settle it
        $unstarted = $this->c->orders()->createVideoOrder($this->member($this->buyer), $this->video);
        $r = $this->deliver('payment.succeeded', $unstarted);
        $this->assertSame(['failed', 'checkout was not started with this provider'], [$r['status'], $r['detail']]);
        $this->assertSame(0, $this->rows('mh_entitlements'));

        // an order started with Stripe cannot be settled by a (correctly signed) simulator event
        $this->c->orders()->cancel($this->member($this->buyer), (int) $unstarted['id']);
        $order = $this->startedOrder($this->buyer);
        $this->db->query("UPDATE mh_orders SET provider = 'stripe' WHERE id = {$order['id']}");
        $this->assertSame('failed', $this->deliver('payment.succeeded', $order)['status']);
        $this->assertSame(0, $this->rows('mh_entitlements'));
    }

    public function testTheSameProviderTransactionCannotSettleTwoOrders(): void
    {
        $this->paidPurchase();
        $other = $this->addUser('other');
        $second = $this->startedOrder($other);
        // the first order settled with a random provider transaction id; a delivery for the second order reuses it
        $first = $this->db->query("SELECT payment_txn_id FROM mh_orders WHERE status = 'PAID'")->fetch_row()[0];
        $d = $this->simulator()->signedDelivery('payment.succeeded', $second['order_no'], 10000, 'HKD', $first, 'evt_same_txn_2', $this->clock->now()->getTimestamp());
        $r = $this->c->payments()->handleWebhook('simulator', $d['body'], $d['headers']);
        $this->assertSame(['failed', 'provider transaction already used by another order'], [$r['status'], $r['detail']]);
        $this->assertSame('PENDING', $this->c->orders()->order((int) $second['id'])['status']);
        $this->assertSame(1, $this->rows('mh_entitlements'));
        $this->assertSame(1, $this->rows('mh_ledger_txns'));
    }

    public function testFailedPaymentCanBeRetried(): void
    {
        $order = $this->startedOrder($this->buyer);
        $this->assertSame('processed', $this->deliver('payment.failed', $order)['status']);
        $failed = $this->c->orders()->order((int) $order['id']);
        $this->assertSame(['FAILED', 'FAILED'], [$failed['status'], $failed['payment_status']]);
        $this->assertSame(0, $this->rows('mh_entitlements'));
        $this->assertFalse($this->c->entitlements()->decide($this->buyer, $this->video)->allowed);

        $this->c->payments()->startCheckout($this->member($this->buyer), $order['order_no'], 'simulator', ['return' => 'https://x.test/r', 'cancel' => 'https://x.test/c', 'simulator' => 'https://x.test/s']);
        $this->assertSame('PENDING', $this->c->orders()->order((int) $order['id'])['status'], 'a failed order can go back to checkout');
        $this->pay($order);
        $this->assertSame('ignored', $this->deliver('payment.failed', $order)['status'], 'a late failure event cannot undo a paid order');
        $this->assertSame('PAID', $this->c->orders()->order((int) $order['id'])['status']);
    }

    public function testPaymentArrivingAfterTheOrderExpiredIsHonoured(): void
    {
        $order = $this->startedOrder($this->buyer);
        $this->clock->advance('+2 days');
        $this->assertSame(1, $this->c->orders()->expirePending());
        $this->assertSame('CANCELLED', $this->c->orders()->order((int) $order['id'])['status']);
        $this->pay($order);
        $this->assertTrue($this->c->entitlements()->decide($this->buyer, $this->video)->allowed, 'the customer paid, so the customer gets access');
    }

    public function testNothingButPaymentServiceMarksOrdersPaid(): void
    {
        // The browser return page and every other code path may only READ orders. Static guard over the shipped code.
        $offenders = [];
        foreach (['Services', 'Controllers', 'view', 'API', 'Models', 'Objects'] as $dir) {
            if (!is_dir(MB_PLUGIN_DIR . '/' . $dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(MB_PLUGIN_DIR . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->getExtension() !== 'php' || $file->getFilename() === 'PaymentService.php') {
                    continue;
                }
                if (preg_match("/UPDATE\\s+mh_orders[^;]*status\\s*=\\s*'(PAID|REFUNDED)'/is", (string) file_get_contents($file->getPathname()))) {
                    $offenders[] = $file->getPathname();
                }
            }
        }
        $this->assertSame([], $offenders, 'only PaymentService may settle or refund an order');
    }

    public function testBrowserReturnNeverSettlesAnOrder(): void
    {
        $order = $this->startedOrder($this->buyer);
        for ($i = 0; $i < 3; $i++) {
            $this->c->orders()->orderForBuyer($order['order_no'], $this->buyer);   // what the return page does: read only
        }
        $this->assertSame('PENDING', $this->c->orders()->order((int) $order['id'])['status']);
        $this->assertSame([0, 0, 0], [$this->rows('mh_entitlements'), $this->rows('mh_payment_events'), $this->rows('mh_ledger_txns')]);
    }

    public function testDisabledSimulatorRefusesEverything(): void
    {
        $order = $this->startedOrder($this->buyer);
        $off = new Container($this->wrapped, $this->clock, $this->c->gateway(), array_merge($this->env, ['MH_DEV_PAYMENT_SIMULATOR' => '0']));
        $d = $this->simulator()->signedDelivery('payment.succeeded', $order['order_no'], 10000, 'HKD', 'sim_txn_off', 'evt_off', $this->clock->now()->getTimestamp());
        $this->assertServiceCode('not_found', function () use ($off, $d) {
            $off->payments()->handleWebhook('simulator', $d['body'], $d['headers']);
        }, 'webhook endpoint of a disabled simulator');
        $this->assertServiceCode('provider', function () use ($off, $order) {
            $off->payments()->startCheckout($this->member($this->buyer), $order['order_no'], 'simulator', ['return' => 'x', 'cancel' => 'x', 'simulator' => 'x']);
        }, 'checkout with a disabled simulator');
        $short = new Container($this->wrapped, $this->clock, $this->c->gateway(), array_merge($this->env, ['MH_PAYSIM_SECRET' => 'short']));
        $this->assertServiceCode('not_found', function () use ($short, $d) {
            $short->payments()->handleWebhook('simulator', $d['body'], $d['headers']);
        }, 'a secret shorter than 16 characters disables the simulator');
        $names = function (Container $c): array {
            return array_map(static function ($p) {
                return $p->name();
            }, $c->providers()->checkoutProviders());
        };
        $this->assertSame(['simulator', 'stripe'], $names($this->c), 'PayPal is never offered (stub)');
        $this->assertSame(['stripe'], $names($off));
    }

    /** Review fix A1: the flag alone never enables the simulator; a production host (marker unset, "production" or a typo) refuses it. */
    public function testTheSimulatorIsRefusedWithoutTheDevelopmentMarkerEvenWithItsFlagAndAValidSignature(): void
    {
        $order = $this->startedOrder($this->buyer);
        $d = $this->simulator()->signedDelivery('payment.succeeded', $order['order_no'], 10000, 'HKD', 'sim_txn_prod', 'evt_prod', $this->clock->now()->getTimestamp());
        $unset = $this->env;
        unset($unset['MH_ENV']);
        $environments = [
            'unset' => $unset,
            'production' => array_merge($this->env, ['MH_ENV' => 'production']),
            'misspelt' => array_merge($this->env, ['MH_ENV' => 'Development']),
        ];
        foreach ($environments as $label => $env) {
            $this->assertSame('1', $env['MH_DEV_PAYMENT_SIMULATOR'], 'the flag is on in every case: only the marker differs');
            $prod = new Container($this->wrapped, $this->clock, $this->c->gateway(), $env);
            $this->assertServiceCode('not_found', function () use ($prod, $d) {
                $prod->payments()->handleWebhook('simulator', $d['body'], $d['headers']);
            }, 'webhook endpoint, MH_ENV ' . $label);
            $this->assertServiceCode('provider', function () use ($prod, $order) {
                $prod->payments()->startCheckout($this->member($this->buyer), $order['order_no'], 'simulator', ['return' => 'x', 'cancel' => 'x', 'simulator' => 'x']);
            }, 'checkout, MH_ENV ' . $label);
            $offered = array_map(static function ($p) {
                return $p->name();
            }, $prod->providers()->checkoutProviders());
            $this->assertSame(['stripe'], $offered, 'MH_ENV ' . $label);
        }
        $this->assertSame([0, 0, 0], [$this->rows('mh_entitlements'), $this->rows('mh_payment_events'), $this->rows('mh_ledger_txns')], 'nothing was settled');
    }

    // ------------------------------------------------------------------------------ refunds ----

    public function testAdminRefundReversesEverything(): void
    {
        $order = $this->paidPurchase();
        $r = $this->c->payments()->refund($this->admin($this->root), (int) $order['id'], 'customer request');
        $this->assertSame('refunded', $r['status']);

        $after = $this->c->orders()->order((int) $order['id']);
        $this->assertSame(['REFUNDED', 'REFUNDED'], [$after['status'], $after['payment_status']]);
        $this->assertNotNull($after['refunded_at']);
        $d = $this->c->entitlements()->decide($this->buyer, $this->video);
        $this->assertSame([false, Decision::REVOKED], [$d->allowed, $d->reason], 'access ends with the refund');
        $this->assertSame('REVERSED', $this->commissionOf((int) $order['id'])['status']);
        $this->assertSame(['pending' => 0, 'available' => 0, 'reserved' => 0, 'withdrawn' => 0], $this->c->ledger()->tutorBalances($this->tutor, 'HKD'));
        $this->assertSame(2, $this->rows('mh_ledger_txns'), 'the sale and its compensating entry; nothing was edited or deleted');
        $this->assertSame([1, 1], [$this->rows('mh_payments', "kind = 'CHARGE' AND status = 'SUCCEEDED'"), $this->rows('mh_payments', "kind = 'REFUND' AND status = 'SUCCEEDED'")]);
        $this->assertSame(1, $this->rows('mh_audit_logs', "action = 'ORDER_REFUNDED'"));
        $this->assertTrue($this->c->reconciliation()->run()['ok']);

        $this->assertServiceCode('state', function () use ($order) {
            $this->c->payments()->refund($this->admin($this->root), (int) $order['id'], 'again');
        }, 'second refund');
        $this->assertSame('ignored', $this->deliver('refund.succeeded', $order, null, null, 'evt_late_refund', 'sim_rf_late')['status'], 'a provider refund event after the admin refund changes nothing');
    }

    public function testRefundAfterTheHoldTakesTheMoneyFromTheAvailableBalance(): void
    {
        $order = $this->paidPurchase();
        $this->clock->advance('+8 days');
        $this->assertSame(1, $this->c->maturity()->matureDue());
        $this->assertSame(7000, $this->c->ledger()->tutorBalances($this->tutor, 'HKD')['available']);
        $this->c->payments()->refund($this->admin($this->root), (int) $order['id'], 'goodwill');
        $this->assertSame(['pending' => 0, 'available' => 0, 'reserved' => 0, 'withdrawn' => 0], $this->c->ledger()->tutorBalances($this->tutor, 'HKD'));
        $this->assertTrue($this->c->reconciliation()->run()['ok']);
    }

    public function testProviderRefundEventReversesTheOrderOnce(): void
    {
        $order = $this->paidPurchase();
        $partial = $this->deliver('refund.succeeded', $order, 5000, null, 'evt_partial', 'sim_rf_p');
        $this->assertSame(['failed', 'PAID'], [$partial['status'], $this->c->orders()->order((int) $order['id'])['status']], 'partial refunds are not supported and need attention');
        $this->assertSame('processed', $this->deliver('refund.succeeded', $order, null, null, 'evt_full', 'sim_rf_full')['status']);
        $this->assertSame('REFUNDED', $this->c->orders()->order((int) $order['id'])['status']);
        $this->assertSame('ignored', $this->deliver('refund.succeeded', $order, null, null, 'evt_full_again', 'sim_rf_full_2')['status']);
        $this->assertSame(2, $this->rows('mh_ledger_txns'));
        $this->assertFalse($this->c->entitlements()->decide($this->buyer, $this->video)->allowed);
    }

    public function testRefundOfAnUnpaidOrderEventFailsAndRefundNeedsAdminAndPaidOrder(): void
    {
        $order = $this->startedOrder($this->buyer);
        $this->assertSame('failed', $this->deliver('refund.succeeded', $order, null, null, 'evt_unpaid_refund', 'sim_rf_x')['status']);
        $this->assertServiceCode('state', function () use ($order) {
            $this->c->payments()->refund($this->admin($this->root), (int) $order['id'], 'not paid yet');
        });
        $paid = $this->pay($order);
        foreach ([new Actor($this->tutor, Actor::TUTOR), new Actor($this->buyer, Actor::MEMBER)] as $actor) {
            $this->assertServiceCode('forbidden', function () use ($actor, $paid) {
                $this->c->payments()->refund($actor, (int) $paid['id'], 'sneaky');
            });
        }
        $this->assertServiceCode('not_found', function () {
            $this->c->payments()->refund($this->admin($this->root), 999999, 'ghost');
        });
        $this->assertServiceCode('validation', function () use ($paid) {
            $this->c->payments()->refund($this->admin($this->root), (int) $paid['id'], ' ');
        });
        $this->assertSame('PAID', $this->c->orders()->order((int) $paid['id'])['status']);
    }

    // ------------------------------------------------------------------------------ memberships ----

    public function testMembershipPurchaseIsPlatformRevenueAndUnlocksItsTier(): void
    {
        $tierVideo = $this->publishedVideo($this->tutor, ['required_tier' => 2]);
        $this->assertFalse($this->c->entitlements()->decide($this->buyer, $tierVideo)->allowed);
        $gold = (int) $this->db->query("SELECT id FROM mh_membership_plans WHERE code = 'gold'")->fetch_row()[0];
        $order = $this->c->orders()->createMembershipOrder($this->member($this->buyer), $gold);
        $this->c->payments()->startCheckout($this->member($this->buyer), $order['order_no'], 'simulator', ['return' => 'x', 'cancel' => 'x', 'simulator' => 'x']);
        $this->pay($order);

        $m = $this->db->query('SELECT * FROM mh_memberships')->fetch_assoc();
        $this->assertSame(['2', 'ACTIVE', '2026-12-04 08:00:00', '2027-01-04 08:00:00'], [$m['tier_level'], $m['status'], $m['starts_at'], $m['expires_at']]);
        $d = $this->c->entitlements()->decide($this->buyer, $tierVideo);
        $this->assertSame([true, Decision::MEMBERSHIP], [$d->allowed, $d->reason]);

        $c = $this->commissionOf((int) $order['id']);
        $this->assertSame(['0', '10000', '9800', '0', 'PLATFORM_ONLY', 'AVAILABLE'], [$c['tutor_users_id'], $c['platform_bps'], $c['platform_minor'], $c['tutor_minor'], $c['rule_source'], $c['status']]);
        $this->assertNotNull($c['matured_at']);
        $this->assertSame(['pending' => 0, 'available' => 0, 'reserved' => 0, 'withdrawn' => 0], $this->c->ledger()->tutorBalances($this->tutor, 'HKD'), 'no tutor earns from a membership');
        $this->assertSame(9800, (int) $this->db->query("SELECT SUM(l.amount) FROM mh_wallet_ledger l JOIN mh_wallet_accounts a ON a.id = l.account_id WHERE a.account_type = 'PLATFORM_REVENUE'")->fetch_row()[0]);
        $this->assertTrue($this->c->reconciliation()->run()['ok']);
    }

    public function testRenewalQueuesBehindTheCurrentTermAndRefundRevokesIt(): void
    {
        $tierVideo = $this->publishedVideo($this->tutor, ['required_tier' => 1]);
        $silver = (int) $this->db->query("SELECT id FROM mh_membership_plans WHERE code = 'silver'")->fetch_row()[0];
        $buy = function () use ($silver): array {
            $o = $this->c->orders()->createMembershipOrder($this->member($this->buyer), $silver);
            $this->c->payments()->startCheckout($this->member($this->buyer), $o['order_no'], 'simulator', ['return' => 'x', 'cancel' => 'x', 'simulator' => 'x']);
            return $this->pay($o);
        };
        $first = $buy();
        $second = $buy();
        $terms = $this->db->query('SELECT starts_at, expires_at FROM mh_memberships ORDER BY id')->fetch_all(MYSQLI_ASSOC);
        $this->assertSame(['2026-12-04 08:00:00', '2027-01-04 08:00:00'], [$terms[0]['starts_at'], $terms[0]['expires_at']]);
        $this->assertSame(['2027-01-04 08:00:00', '2027-02-04 08:00:00'], [$terms[1]['starts_at'], $terms[1]['expires_at']], 'renewal extends the expiry, it does not overlap');

        $this->clock->set('2027-01-10 00:00:00');
        $this->assertTrue($this->c->entitlements()->decide($this->buyer, $tierVideo)->allowed, 'the renewal term is running');
        $this->clock->set('2027-02-04 08:00:00');
        $this->assertFalse($this->c->entitlements()->decide($this->buyer, $tierVideo)->allowed, 'fixed term: it simply ends, nothing renews automatically');

        $this->clock->set('2026-12-10 00:00:00');
        $this->c->payments()->refund($this->admin($this->root), (int) $first['id'], 'refund first term');
        $this->assertSame(1, $this->rows('mh_memberships', "status = 'REVOKED'"));
        $this->assertFalse($this->c->entitlements()->decide($this->buyer, $tierVideo)->allowed, 'the refunded term no longer gives access (the queued renewal starts later)');
        $this->assertSame('PAID', $this->c->orders()->order((int) $second['id'])['status']);
    }
}
