<?php

use MagicBusiness\Services\Actor;

/**
 * Manual payouts: reservation, the REQUESTED/APPROVED/REJECTED/PROCESSING/COMPLETED/FAILED state machine, overdraw
 * protection, authorization, scoping and the ledger/reconciliation invariants across the whole life cycle.
 */
final class PayoutServiceTest extends CommerceTestCase
{
    private const BANK = 'FPS 91234567 (test payee)';

    protected function setUp(): void
    {
        parent::setUp();
        $this->c->tutors()->updateProfile($this->asTutor($this->tutor), $this->tutor, 'Tutor', null, self::BANK);
    }

    private function asTutor(int $usersId): Actor
    {
        return new Actor($usersId, Actor::TUTOR, '203.0.113.9');
    }

    /** $sales sales of HKD 100.00 by distinct buyers (HKD 70.00 net each at the default 30 percent), then past the hold. @return int net total */
    private function fund(int $sales = 3): int
    {
        for ($i = 1; $i <= $sales; $i++) {
            $this->paidPurchase($this->addUser('fund' . $i . '_' . $this->rows('users')));
        }
        $this->clock->advance('+8 days');
        $this->assertSame($sales, $this->c->maturity()->matureDue());
        return $sales * 7000;
    }

    private function balances(?int $tutor = null): array
    {
        return $this->c->ledger()->tutorBalances($tutor ?? $this->tutor, 'HKD');
    }

    private function request(int $amount = 5000, ?int $tutor = null): array
    {
        return $this->c->payouts()->request($this->asTutor($tutor ?? $this->tutor), $amount);
    }

    private function assertReconciled(): void
    {
        $r = $this->c->reconciliation()->run();
        $this->assertTrue($r['ok'], json_encode($r['checks']));
    }

    // ------------------------------------------------------------------------------ request ----

    public function testRequestReservesTheAmountImmediately(): void
    {
        $this->fund();
        $p = $this->request(5000);
        $this->assertSame(['REQUESTED', 5000, 'HKD', $this->tutor], [$p['status'], (int) $p['amount_minor'], $p['currency'], (int) $p['tutor_users_id']]);
        $this->assertArrayNotHasKey('instructions', $p, 'the snapshot is for administrators only');
        $this->assertSame(['pending' => 0, 'available' => 16000, 'reserved' => 5000, 'withdrawn' => 0], $this->balances());
        $txn = $this->db->query("SELECT entry_type, payout_id, line_count FROM mh_ledger_txns WHERE txn_key = 'payout:{$p['id']}:reserve'")->fetch_assoc();
        $this->assertSame(['PAYOUT_RESERVE', (string) $p['id'], '2'], [$txn['entry_type'], $txn['payout_id'], $txn['line_count']]);
        $this->assertSame(1, $this->rows('mh_audit_logs', "action = 'PAYOUT_REQUESTED'"));
        $this->assertReconciled();
    }

    public function testRequestRules(): void
    {
        $this->fund();   // 21000 available
        $svc = $this->c->payouts();
        $me = $this->asTutor($this->tutor);
        $this->assertServiceCode('validation', function () use ($svc, $me) {
            $svc->request($me, 4999);
        }, 'below the minimum of 5000');
        foreach ([0, -5000] as $bad) {
            $this->assertServiceCode('validation', function () use ($svc, $me, $bad) {
                $svc->request($me, $bad);
            }, "amount $bad");
        }
        $this->assertServiceCode('validation', function () use ($svc, $me) {
            $svc->request($me, 5000, 'XXX');
        }, 'unsupported currency');
        $this->assertServiceCode('state', function () use ($svc, $me) {
            $svc->request($me, 21001);
        }, 'more than available');
        $this->assertServiceCode('state', function () use ($svc, $me) {
            $svc->request($me, 5000, 'USD');
        }, 'no USD balance');
        $this->assertSame(0, $this->rows('mh_payout_requests'), 'refused requests leave nothing behind');
        $this->assertSame(0, $this->balances()['reserved']);

        $all = $svc->request($me, 21000);
        $this->assertSame(['pending' => 0, 'available' => 0, 'reserved' => 21000, 'withdrawn' => 0], $this->balances(), 'the whole available balance can be requested');
        $this->assertServiceCode('state', function () use ($svc, $me) {
            $svc->request($me, 5000);
        }, 'nothing left');
        $this->assertSame('REQUESTED', $all['status']);
        $this->assertReconciled();
    }

    public function testMinimumIsConfigurable(): void
    {
        $this->fund(1);   // 7000
        $this->c->settings()->set('payout.min_minor', 7000, $this->admin($this->root), $this->c->audit());
        $this->assertServiceCode('validation', function () {
            $this->request(6999);
        });
        $this->assertSame('REQUESTED', $this->request(7000)['status']);
    }

    public function testRepeatedRequestsCanNeverOverdrawTheBalance(): void
    {
        $this->fund();   // 21000
        $this->request(12000);
        $this->assertServiceCode('state', function () {
            $this->request(12000);
        }, 'only 9000 left');
        $this->request(9000);
        $this->assertSame(['pending' => 0, 'available' => 0, 'reserved' => 21000, 'withdrawn' => 0], $this->balances());
        $this->assertSame(2, $this->rows('mh_payout_requests'));
        $this->assertReconciled();
    }

    public function testNumberOfOpenRequestsIsCapped(): void
    {
        $this->fund();   // 21000 -> three requests of 5000 fit, a fourth is refused by the cap (not by the balance)
        for ($i = 0; $i < 3; $i++) {
            $this->request(5000);
        }
        $this->assertServiceCode('state', function () {
            $this->request(5000);
        }, 'cap of 3 open requests');
        // a finished request no longer counts
        $first = (int) $this->db->query('SELECT MIN(id) FROM mh_payout_requests')->fetch_row()[0];
        $this->c->payouts()->reject($this->admin($this->root), $first, 'not now');
        $this->assertSame('REQUESTED', $this->request(5000)['status']);
    }

    public function testOnlyActiveTutorsWithInstructionsCanRequest(): void
    {
        $this->fund();
        $svc = $this->c->payouts();
        $this->assertServiceCode('forbidden', function () use ($svc) {
            $svc->request(new Actor($this->buyer, Actor::MEMBER), 5000);
        }, 'a plain member');
        $this->assertServiceCode('forbidden', function () use ($svc) {
            $svc->request(new Actor(0, Actor::MEMBER), 5000);
        }, 'anonymous');
        $this->assertServiceCode('forbidden', function () use ($svc) {
            $svc->request(new Actor($this->buyer, Actor::TUTOR), 5000);
        }, 'a claimed TUTOR role is not enough: the role is resolved from the database');

        $noInstructions = $this->makeTutor('noinstr');
        $this->assertServiceCode('validation', function () use ($svc, $noInstructions) {
            $svc->request($this->asTutor($noInstructions), 5000);
        }, 'no payout instructions on the profile');

        $this->c->tutors()->suspend($this->admin($this->root), $this->tutor, 'review');
        $this->assertServiceCode('forbidden', function () use ($svc) {
            $svc->request($this->asTutor($this->tutor), 5000);
        }, 'suspended tutor');
        $this->assertSame(0, $this->rows('mh_payout_requests'));
    }

    public function testInstructionsAreSnapshottedAndNeverWrittenToTheAuditLog(): void
    {
        $this->fund();
        $p = $this->request(5000);
        $this->c->tutors()->updateProfile($this->asTutor($this->tutor), $this->tutor, 'Tutor', null, 'A different account 99999999');
        $seen = $this->c->payouts()->get($this->admin($this->root), (int) $p['id']);
        $this->assertSame(self::BANK, $seen['instructions'], 'the admin pays what the tutor asked for when requesting');
        $audit = (string) json_encode($this->db->query('SELECT details FROM mh_audit_logs')->fetch_all(MYSQLI_ASSOC));
        $this->assertStringNotContainsString('91234567', $audit);
        $this->assertStringNotContainsString('99999999', $audit);
    }

    // ------------------------------------------------------------------------- life cycle ----

    public function testApproveProcessAndCompleteMoveTheMoneyToWithdrawn(): void
    {
        $this->fund();
        $admin = $this->admin($this->root);
        $svc = $this->c->payouts();
        $id = (int) $this->request(5000)['id'];

        $a = $svc->approve($admin, $id, 'looks fine');
        $this->assertSame(['APPROVED', 'looks fine', $this->root], [$a['status'], $a['admin_note'], (int) $a['reviewed_by']]);
        $this->assertSame(5000, $this->balances()['reserved'], 'approval does not move money');

        $svc->startProcessing($admin, $id);
        $this->clock->advance('+1 hour');
        $done = $svc->complete($admin, $id, 'FPS-REF-20261204-001', 'paid by FPS');
        $this->assertSame(['COMPLETED', 'FPS-REF-20261204-001', '2026-12-12 09:00:00'], [$done['status'], $done['payment_reference'], $done['completed_at']]);
        $this->assertArrayNotHasKey('instructions', $done);
        $this->assertSame(['pending' => 0, 'available' => 16000, 'reserved' => 0, 'withdrawn' => 5000], $this->balances());
        $this->assertSame(['payout:' . $id . ':complete', 'payout:' . $id . ':reserve'], array_column($this->db->query("SELECT txn_key FROM mh_ledger_txns WHERE payout_id = $id ORDER BY txn_key")->fetch_all(MYSQLI_ASSOC), 'txn_key'));
        foreach (['PAYOUT_REQUESTED', 'PAYOUT_APPROVED', 'PAYOUT_PROCESSING', 'PAYOUT_COMPLETED'] as $action) {
            $this->assertSame(1, $this->rows('mh_audit_logs', "action = '$action' AND entity_id = '$id'"), $action);
        }
        $this->assertReconciled();
    }

    public function testAnApprovedPayoutCanBeCompletedWithoutTheProcessingStep(): void
    {
        $this->fund(1);
        $admin = $this->admin($this->root);
        $id = (int) $this->request(7000)['id'];
        $this->c->payouts()->approve($admin, $id);
        $this->assertSame('COMPLETED', $this->c->payouts()->complete($admin, $id, 'REF-2')['status']);
        $this->assertSame(['pending' => 0, 'available' => 0, 'reserved' => 0, 'withdrawn' => 7000], $this->balances());
    }

    public function testRejectionAndFailureReleaseTheReservation(): void
    {
        $this->fund();
        $admin = $this->admin($this->root);
        $svc = $this->c->payouts();

        $one = (int) $this->request(5000)['id'];
        $this->assertServiceCode('validation', function () use ($svc, $admin, $one) {
            $svc->reject($admin, $one, '');
        }, 'a rejection needs a reason');
        $this->assertSame(5000, $this->balances()['reserved']);
        $r = $svc->reject($admin, $one, 'wrong account');
        $this->assertSame(['REJECTED', 'wrong account'], [$r['status'], $r['admin_note']]);
        $this->assertSame(['pending' => 0, 'available' => 21000, 'reserved' => 0, 'withdrawn' => 0], $this->balances());

        $two = (int) $this->request(6000)['id'];
        $svc->approve($admin, $two);
        $svc->startProcessing($admin, $two);
        $this->assertServiceCode('validation', function () use ($svc, $admin, $two) {
            $svc->fail($admin, $two, ' ');
        });
        $f = $svc->fail($admin, $two, 'bank returned the transfer');
        $this->assertSame('FAILED', $f['status']);
        $this->assertSame(['pending' => 0, 'available' => 21000, 'reserved' => 0, 'withdrawn' => 0], $this->balances());

        $three = (int) $this->request(5000)['id'];
        $svc->approve($admin, $three);
        $this->assertSame('REJECTED', $svc->reject($admin, $three, 'changed our mind')['status'], 'an approved request can still be rejected');
        $this->assertSame(21000, $this->balances()['available']);
        $this->assertSame([3, 3], [$this->rows('mh_ledger_txns', "entry_type = 'PAYOUT_RESERVE'"), $this->rows('mh_ledger_txns', "entry_type = 'PAYOUT_RELEASE'")], 'every reservation was released exactly once');
        $this->assertReconciled();
    }

    public function testTransitionsFollowTheStateMachine(): void
    {
        $this->fund();
        $admin = $this->admin($this->root);
        $svc = $this->c->payouts();
        $id = (int) $this->request(5000)['id'];

        foreach (['startProcessing' => [], 'complete' => ['REF-X'], 'fail' => ['too early']] as $method => $args) {
            $this->assertServiceCode('state', function () use ($svc, $admin, $id, $method, $args) {
                $svc->$method($admin, $id, ...$args);
            }, "$method from REQUESTED");
        }
        $svc->approve($admin, $id);
        $this->assertServiceCode('state', function () use ($svc, $admin, $id) {
            $svc->approve($admin, $id);
        }, 'approving twice');
        $svc->complete($admin, $id, 'REF-OK');
        foreach (['approve' => [], 'reject' => ['late'], 'startProcessing' => [], 'complete' => ['REF-AGAIN'], 'fail' => ['late']] as $method => $args) {
            $this->assertServiceCode('state', function () use ($svc, $admin, $id, $method, $args) {
                $svc->$method($admin, $id, ...$args);
            }, "$method from COMPLETED");
        }
        $this->assertSame(1, $this->rows('mh_ledger_txns', "txn_key = 'payout:$id:complete'"), 'a finished payout is never paid twice');
        $this->assertSame(['pending' => 0, 'available' => 16000, 'reserved' => 0, 'withdrawn' => 5000], $this->balances());

        $rejected = (int) $this->request(5000)['id'];
        $svc->reject($admin, $rejected, 'no');
        foreach (['approve', 'startProcessing'] as $method) {
            $this->assertServiceCode('state', function () use ($svc, $admin, $rejected, $method) {
                $svc->$method($admin, $rejected);
            }, "$method from REJECTED");
        }
        $this->assertServiceCode('not_found', function () use ($svc, $admin) {
            $svc->approve($admin, 987654);
        });
        $this->assertServiceCode('validation', function () use ($svc, $admin) {
            $svc->approve($admin, 0);
        });
    }

    public function testPaymentReferenceIsRequiredAndBounded(): void
    {
        $this->fund(1);
        $admin = $this->admin($this->root);
        $id = (int) $this->request(7000)['id'];
        $this->c->payouts()->approve($admin, $id);
        foreach (['', ' ', 'x', str_repeat('r', 121)] as $bad) {
            $this->assertServiceCode('validation', function () use ($admin, $id, $bad) {
                $this->c->payouts()->complete($admin, $id, $bad);
            }, 'reference "' . substr($bad, 0, 5) . '"');
        }
        $this->assertSame('APPROVED', $this->c->payouts()->get($admin, $id)['status']);
        $this->assertSame(0, $this->balances()['withdrawn']);
    }

    public function testTutorCanCancelOwnRequestOnlyBeforeApproval(): void
    {
        $this->fund();
        $svc = $this->c->payouts();
        $id = (int) $this->request(5000)['id'];

        $other = $this->makeTutor('other_tutor');
        $this->assertServiceCode('not_found', function () use ($svc, $other, $id) {
            $svc->cancel($this->asTutor($other), $id);
        }, "somebody else's request looks like a missing one");
        $this->assertServiceCode('not_found', function () use ($svc, $id) {
            $svc->cancel(new Actor($this->buyer, Actor::MEMBER), $id);
        });
        $this->assertSame('REQUESTED', $svc->get($this->admin($this->root), $id)['status']);

        $c = $svc->cancel($this->asTutor($this->tutor), $id);
        $this->assertSame(['REJECTED', 'cancelled by the tutor'], [$c['status'], $c['admin_note']]);
        $this->assertNull($c['reviewed_by']);
        $this->assertSame(['pending' => 0, 'available' => 21000, 'reserved' => 0, 'withdrawn' => 0], $this->balances());

        $second = (int) $this->request(5000)['id'];
        $svc->approve($this->admin($this->root), $second);
        $this->assertServiceCode('state', function () use ($svc, $second) {
            $svc->cancel($this->asTutor($this->tutor), $second);
        }, 'once approved only an administrator can stop it');
        $this->assertReconciled();
    }

    // ------------------------------------------------------------------------- authorization ----

    public function testOnlyAdministratorsReviewPayouts(): void
    {
        $this->fund();
        $svc = $this->c->payouts();
        $id = (int) $this->request(5000)['id'];
        $actors = ['tutor' => $this->asTutor($this->tutor), 'member' => new Actor($this->buyer, Actor::MEMBER), 'anonymous' => new Actor(0, Actor::MEMBER)];
        foreach ($actors as $who => $actor) {
            $calls = [
                'approve' => function () use ($svc, $actor, $id) {
                    $svc->approve($actor, $id);
                },
                'reject' => function () use ($svc, $actor, $id) {
                    $svc->reject($actor, $id, 'nope');
                },
                'startProcessing' => function () use ($svc, $actor, $id) {
                    $svc->startProcessing($actor, $id);
                },
                'complete' => function () use ($svc, $actor, $id) {
                    $svc->complete($actor, $id, 'REF-1');
                },
                'fail' => function () use ($svc, $actor, $id) {
                    $svc->fail($actor, $id, 'nope');
                },
                'queue' => function () use ($svc, $actor) {
                    $svc->queue($actor);
                },
            ];
            foreach ($calls as $name => $call) {
                $this->assertServiceCode('forbidden', $call, "$who -> $name");
            }
        }
        $this->assertSame('REQUESTED', $svc->get($this->admin($this->root), $id)['status']);
        $this->assertSame(5000, $this->balances()['reserved']);
    }

    public function testAnAdministratorCannotReviewTheirOwnPayout(): void
    {
        $adminTutor = $this->addUser('admin_tutor', true);
        $this->c->tutors()->adminCreate($this->admin($this->root), $adminTutor, 'Admin Tutor', null, 'Own bank account');
        $video = $this->publishedVideo($adminTutor, ['price_minor' => 10000]);
        $this->pay($this->startedOrder($this->buyer, $video));
        $this->clock->advance('+8 days');
        $this->c->maturity()->matureDue();

        $svc = $this->c->payouts();
        $id = (int) $svc->request(new Actor($adminTutor, Actor::TUTOR), 5000)['id'];
        foreach (['approve' => [], 'reject' => ['mine'], 'complete' => ['REF-SELF']] as $method => $args) {
            $this->assertServiceCode('forbidden', function () use ($svc, $adminTutor, $id, $method, $args) {
                $svc->$method($this->admin($adminTutor), $id, ...$args);
            }, "own payout -> $method");
        }
        $this->assertSame('REQUESTED', $svc->get($this->admin($this->root), $id)['status']);
        $this->assertSame('APPROVED', $svc->approve($this->admin($this->root), $id)['status'], 'a different administrator can');
    }

    public function testViewsAreScopedAndInstructionsStayWithAdministrators(): void
    {
        $this->fund();
        $other = $this->makeTutor('tutor_b');
        $this->c->tutors()->updateProfile($this->asTutor($other), $other, 'Tutor B', null, 'B account');
        $v = $this->publishedVideo($other, ['price_minor' => 20000]);
        $this->pay($this->startedOrder($this->addUser('buyer_b'), $v));
        $this->clock->advance('+8 days');
        $this->c->maturity()->matureDue();

        $svc = $this->c->payouts();
        $mine = (int) $this->request(5000)['id'];
        $theirs = (int) $svc->request($this->asTutor($other), 6000)['id'];

        $own = $svc->get($this->asTutor($this->tutor), $mine);
        $this->assertSame($mine, (int) $own['id']);
        $this->assertArrayNotHasKey('instructions', $own);
        $this->assertServiceCode('not_found', function () use ($svc, $theirs) {
            $svc->get($this->asTutor($this->tutor), $theirs);
        });
        $this->assertServiceCode('not_found', function () use ($svc, $mine) {
            $svc->get(new Actor(0, Actor::MEMBER), $mine);
        });
        $this->assertServiceCode('not_found', function () use ($svc) {
            $svc->get($this->admin($this->root), 424242);
        });
        $this->assertSame(self::BANK, $svc->get($this->admin($this->root), $mine)['instructions']);

        $list = $svc->forTutor($this->tutor);
        $this->assertSame([$mine], array_map('intval', array_column($list, 'id')));
        $this->assertArrayNotHasKey('instructions', $list[0]);

        $queue = $svc->queue($this->admin($this->root));
        $this->assertSame([$theirs, $mine], array_map('intval', array_column($queue, 'id')));
        $this->assertSame(['Tutor B', 'Tutor'], array_column($queue, 'display_name'));
        $this->assertArrayNotHasKey('instructions', $queue[0], 'the list never carries payee details; only the detail view does');
        $svc->approve($this->admin($this->root), $mine);
        $this->assertSame([$mine], array_map('intval', array_column($svc->queue($this->admin($this->root), 'APPROVED'), 'id')));
        $this->assertServiceCode('validation', function () use ($svc) {
            $svc->queue($this->admin($this->root), 'DONE');
        });
    }

    // ------------------------------------------------------------------ refunds after payout ----

    public function testRefundAfterAPayoutLeavesTheTutorInDebtAndBlocksNewRequests(): void
    {
        $order = $this->paidPurchase();
        $this->clock->advance('+8 days');
        $this->c->maturity()->matureDue();
        $admin = $this->admin($this->root);
        $id = (int) $this->request(7000)['id'];
        $this->c->payouts()->approve($admin, $id);
        $this->c->payouts()->complete($admin, $id, 'REF-PAID');
        $this->assertSame(['pending' => 0, 'available' => 0, 'reserved' => 0, 'withdrawn' => 7000], $this->balances());

        $this->c->payments()->refund($admin, (int) $order['id'], 'customer complaint');
        $this->assertSame(['pending' => 0, 'available' => -7000, 'reserved' => 0, 'withdrawn' => 7000], $this->balances(), 'the platform is owed what was already paid out');
        $this->assertServiceCode('state', function () {
            $this->request(5000);
        }, 'a negative balance cannot be withdrawn');
        $this->assertReconciled();

        // later earnings first repay the debt
        $this->paidPurchase($this->addUser('buyer2'));
        $this->clock->advance('+8 days');
        $this->c->maturity()->matureDue();
        $this->assertSame(0, $this->balances()['available']);
        $this->assertServiceCode('state', function () {
            $this->request(5000);
        });
        $this->assertReconciled();
    }

    public function testRefundWhileAPayoutIsOpenKeepsTheReservationIntact(): void
    {
        $order = $this->paidPurchase();
        $this->clock->advance('+8 days');
        $this->c->maturity()->matureDue();
        $admin = $this->admin($this->root);
        $id = (int) $this->request(7000)['id'];
        $this->c->payments()->refund($admin, (int) $order['id'], 'fraud');
        $this->assertSame(['pending' => 0, 'available' => -7000, 'reserved' => 7000, 'withdrawn' => 0], $this->balances());
        // The administrator sees the shortfall and rejects the request: the money comes back and nets to zero.
        $this->c->payouts()->reject($admin, $id, 'the sale was refunded');
        $this->assertSame(['pending' => 0, 'available' => 0, 'reserved' => 0, 'withdrawn' => 0], $this->balances());
        $this->assertReconciled();
    }
}
