<?php

/** Dashboards and listings behind the portals: numbers are derived from orders, commissions and the ledger. */
final class ReportsTest extends CommerceTestCase
{
    public function testEmptyInstallationReportsZeros(): void
    {
        $d = $this->c->reports()->adminDashboard('HKD');
        $this->assertSame(0, $d['platform_revenue_minor']);
        $this->assertSame(0, $d['tutor_liability_minor']);
        $this->assertSame(['PENDING' => 0, 'PAID' => 0, 'FAILED' => 0, 'CANCELLED' => 0, 'REFUNDED' => 0], $d['orders']);
        $this->assertSame(1, $d['tutors']['APPROVED']);
        $this->assertSame(1, $d['products_published']);
        $this->assertSame(3, $d['members_total'], 'AVideo users: root, the tutor and the buyer');
        $t = $this->c->reports()->tutorDashboard($this->tutor, 'HKD');
        $this->assertSame([0, 0, 0], [$t['sales_count'], $t['earned_minor'], $t['refunded_minor']]);
        $this->assertSame(1, $t['videos']['PUBLISHED']);
        $m = $this->c->reports()->memberDashboard($this->buyer);
        $this->assertSame([0, 0, null], [$m['membership_tier'], $m['entitlements_active'], $m['membership_expires_at']]);
    }

    public function testSaleRefundAndPayoutShowUpInEveryReport(): void
    {
        $paid = $this->paidPurchase();
        $r = $this->c->reports();
        $a = $r->adminDashboard('HKD');
        $this->assertSame([1, 3000, 7000], [$a['orders']['PAID'], $a['platform_revenue_minor'], $a['tutor_liability_minor']]);
        $this->assertSame(['count' => 1, 'gross_minor' => 10000], $a['video_sales']);
        $t = $r->tutorDashboard($this->tutor, 'HKD');
        $this->assertSame([1, 10000, 7000], [$t['sales_count'], $t['sales_gross_minor'], $t['earned_minor']]);
        $this->assertSame(7000, $t['balances']['pending']);
        $this->assertSame(1, $this->c->reports()->memberDashboard($this->buyer)['entitlements_active']);

        $sales = $r->tutorSales($this->tutor);
        $this->assertCount(1, $sales);
        $this->assertSame(['PAID', 10000, 3000, 7000], [$sales[0]['order_status'], (int) $sales[0]['final_minor'], (int) $sales[0]['platform_minor'], (int) $sales[0]['tutor_minor']]);
        $this->assertArrayNotHasKey('users_id', $sales[0], 'the buyer is not part of the tutor report');
        $this->assertCount(1, $r->tutorCommissions($this->tutor));
        $this->assertCount(1, $r->commissions(['status' => 'PENDING']));
        $this->assertCount(0, $r->commissions(['status' => 'REVERSED']));
        $this->assertCount(0, $r->commissions(['tutor_users_id' => $this->buyer]));
        $trail = $r->orderTrail((int) $paid['id']);
        $this->assertSame([1, 1, 1, 1], [count($trail['payments']), count($trail['events']), count($trail['commissions']), count($trail['ledger'])]);
        $this->assertCount(3, $trail['ledger'][0]['lines']);
        $this->assertSame(0, array_sum(array_column($trail['ledger'][0]['lines'], 'amount')));

        $this->c->payments()->refund($this->admin($this->root), (int) $paid['id'], 'test');
        $a = $r->adminDashboard('HKD');
        $this->assertSame([0, 1, 0, 0], [$a['orders']['PAID'], $a['orders']['REFUNDED'], $a['platform_revenue_minor'], $a['tutor_liability_minor']]);
        $t = $r->tutorDashboard($this->tutor, 'HKD');
        $this->assertSame([0, 7000], [$t['earned_minor'], $t['refunded_minor']]);
        $this->assertCount(1, $r->commissions(['status' => 'REVERSED']));
        $this->assertCount(2, $r->transactions(), 'sale and refund');
        $this->assertCount(1, $r->transactions(['entry_type' => 'REFUND']));
        $this->assertCount(2, $r->transactions(['order_no' => $paid['order_no']]));
        $this->assertCount(2, $r->transactions(['tutor_users_id' => $this->tutor]));
        $this->assertCount(0, $r->transactions(['tutor_users_id' => $this->buyer]));
    }

    public function testMembersListCombinesAvideoUsersAndBusinessRoles(): void
    {
        $rows = $this->c->reports()->members('tutor');
        $this->assertCount(1, $rows);
        $this->assertSame([$this->tutor, 'ACTIVE', false], [$rows[0]['users_id'], $rows[0]['tutor_status'], $rows[0]['admin_role']]);
        $this->assertNull($this->c->reports()->members('buyer')[0]['tutor_status']);
        $this->assertCount(0, $this->c->reports()->members('no-such-person'));
        $this->assertTrue($this->c->reports()->members('root')[0]['avideo_admin']);
    }

    public function testListFiltersRejectBadValues(): void
    {
        foreach ([['status' => 'NOPE'], ['tutor_users_id' => 'x']] as $f) {
            $this->assertServiceCode('validation', function () use ($f) {
                $this->c->reports()->commissions($f);
            });
        }
        $this->assertServiceCode('validation', function () {
            $this->c->reports()->transactions(['entry_type' => 'NOPE']);
        });
        $this->assertServiceCode('validation', function () {
            $this->c->reports()->transactions(['order_no' => "x'; DROP TABLE mh_orders;--"]);
        });
        $this->assertSame(0, $this->rows('mh_orders'));
    }
}
