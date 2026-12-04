<?php

use MagicBusiness\Controllers\Portal\Request;
use MagicBusiness\Services\Container;

/**
 * The business workflow driven through the three portals only (no direct service calls except to read back the result),
 * as the browser does it: administrator creates a tutor, tutor sells a video, member buys and watches, tutor is paid,
 * administrator pays out and refunds. The acceptance script runs the same steps against the live stack.
 */
final class PortalFlowTest extends PortalTestCase
{
    public function testTheWholeWorkflowThroughThePortals(): void
    {
        // 1. The administrator creates a tutor from an existing member.
        $fiona = $this->addUser('fiona');
        $d = $this->data($this->post('admin', 'create_tutor', $this->root, ['users_id' => $fiona, 'display_name' => 'Fiona Teacher', 'bio' => 'Piano', 'payout_instructions' => 'FPS 12345678']));
        $this->assertSame('APPROVED', $d['status']);

        // 2. The tutor signs in to the tutor portal, sets a sale policy for an uploaded video and publishes it.
        $this->assertSame('ACTIVE', $this->facts($this->get('tutor', 'dashboard', $fiona))['status']);
        $video = $this->addVideo($fiona, null, 'a', 'Piano lesson one');
        $videos = $this->rowsOf($this->data($this->get('tutor', 'videos', $fiona)), 'videos');
        $this->assertSame('Piano lesson one', $videos[0]['title']);
        $this->assertSame('NONE', $videos[0]['sale']);
        $this->assertSame('NONE', $this->facts($this->get('tutor', 'video', $fiona, ['videos_id' => $video]))['publication_status']);
        $this->data($this->post('tutor', 'save_policy', $fiona, ['videos_id' => $video, 'price' => '100', 'purchase_type' => 'PERMANENT']));
        $f = $this->facts($this->get('tutor', 'video', $fiona, ['videos_id' => $video]));
        $this->assertSame(10000, $f['price_minor']);
        $this->assertSame('DRAFT', $f['publication_status']);
        $this->assertTrue($f['has_mp4']);
        $this->assertSame('PUBLISHED', $this->data($this->post('tutor', 'publish', $fiona, ['videos_id' => $video]))['publication_status']);

        // 3. A member sees it in the catalogue, buys it with the simulator, and may watch it only after payment.
        $row = null;
        foreach ($this->rowsOf($this->data($this->get('member', 'catalog', $this->buyer)), 'videos') as $r) {
            if ($r['video'] === 'Piano lesson one') {
                $row = $r;
            }
        }
        $this->assertSame('Buy', $row['action']);
        $this->assertRefused($this->post('member', 'watch', $this->buyer, ['videos_id' => $video]), 403, 'forbidden', 'not before paying');
        $buy = $this->data($this->post('member', 'buy_video', $this->buyer, ['videos_id' => $video, 'provider' => 'simulator']));
        $orderNo = $buy['order_no'];
        $this->assertSame('PENDING', $this->facts($this->get('member', 'order', $this->buyer, ['order_no' => $orderNo]))['status']);
        $this->assertRefused($this->post('member', 'watch', $this->buyer, ['videos_id' => $video]), 403, 'forbidden', 'a pending order grants nothing');
        $this->assertSame('PENDING', $this->facts($this->get('member', 'checkout_return', $this->buyer, ['order_no' => $orderNo]))['status'], 'the browser coming back does not settle the order');

        // 4. The payment is verified (signed event) and the entitlement exists; the member can watch.
        $pay = $this->data($this->post('member', 'simulate', $this->buyer, ['order_no' => $orderNo, 'outcome' => 'success']));
        $this->assertSame('processed', $pay['settlement']);
        $this->assertSame('PAID', $this->facts($this->get('member', 'checkout_return', $this->buyer, ['order_no' => $orderNo]))['status']);
        $this->assertContains($this->buyer . ':' . $video, $this->purged, 'the cached "no" of the AVideo session is dropped');
        $watch = $this->data($this->post('member', 'watch', $this->buyer, ['videos_id' => $video]));
        $this->assertSame(self::BASE . 'view/modeYoutube.php?v=' . $video, $watch['redirect_url']);
        $this->assertSame('Piano lesson one', $this->rowsOf($this->data($this->get('member', 'purchases', $this->buyer)), 'purchases')[0]['video']);
        $this->assertSame($this->buyer, (int) $this->db->query('SELECT users_id FROM mh_entitlements WHERE videos_id = ' . $video)->fetch_row()[0]);

        // 5. The tutor sees the sale and the correct earning (70% of HKD 100.00), pending for the hold period.
        $sale = $this->rowsOf($this->data($this->get('tutor', 'sales', $fiona)), 'sales');
        $this->assertCount(1, $sale);
        $this->assertSame([$orderNo, 'HKD 100.00', 'HKD 30.00', 'HKD 70.00'], [$sale[0]['order'], $sale[0]['gross'], $sale[0]['platform'], $sale[0]['yours']]);
        $w = $this->facts($this->get('tutor', 'wallet', $fiona));
        $this->assertSame([7000, 0, 0, 0], [$w['pending_minor'], $w['available_minor'], $w['reserved_minor'], $w['withdrawn_minor']]);
        $this->assertRefused($this->post('tutor', 'request_payout', $fiona, ['amount' => '50']), 409, 'state', 'nothing is available during the hold period');

        // 6. After the hold period the maintenance job releases the earning; the tutor requests a withdrawal.
        $this->clock->advance('+8 days');
        $job = $this->data($this->post('admin', 'run_maintenance', $this->root));
        $this->assertSame(1, $job['matured']);
        $w = $this->facts($this->get('tutor', 'wallet', $fiona));
        $this->assertSame([0, 7000], [$w['pending_minor'], $w['available_minor']]);
        $req = $this->data($this->post('tutor', 'request_payout', $fiona, ['amount' => '50']));
        $this->assertSame('REQUESTED', $req['status']);
        $w = $this->facts($this->get('tutor', 'wallet', $fiona));
        $this->assertSame([2000, 5000], [$w['available_minor'], $w['reserved_minor']]);
        $payoutId = $req['payout_id'];
        $this->assertStringNotContainsString('FPS 12345678', json_encode($this->data($this->get('tutor', 'payouts', $fiona))), 'the instructions snapshot is for administrators');

        // 7. The administrator inspects the records and processes the withdrawal.
        $dash = $this->facts($this->get('admin', 'dashboard', $this->root));
        $this->assertSame(1, $dash['payouts_awaiting_review']);
        $this->assertSame(3000, $dash['platform_revenue_minor']);
        $this->assertSame(7000, $dash['tutor_liability_minor']);
        $this->assertSame(1, $dash['orders_paid']);
        $order = $this->data($this->get('admin', 'order', $this->root, ['order_no' => $orderNo]));
        $this->assertCount(1, $this->rowsOf($order, 'payments'));
        $this->assertCount(1, $this->rowsOf($order, 'events'));
        $this->assertCount(1, $this->rowsOf($order, 'commissions'));
        $this->assertGreaterThanOrEqual(2, count($this->rowsOf($order, 'ledger')), 'sale and maturity entries');
        $this->assertCount(1, $this->rowsOf($this->data($this->get('admin', 'commissions', $this->root, ['tutor_users_id' => $fiona])), 'commissions'));
        $this->assertNotEmpty($this->rowsOf($this->data($this->get('admin', 'transactions', $this->root, ['order_no' => $orderNo])), 'transactions'));
        $pd = $this->data($this->get('admin', 'payout', $this->root, ['payout_id' => $payoutId]));
        $this->assertStringContainsString('FPS 12345678', json_encode($pd), 'administrators see where to pay');
        $this->assertRefused($this->post('admin', 'payout_complete', $this->root, ['payout_id' => $payoutId, 'reference' => 'X-1']), 409, 'state', 'payment cannot be recorded before approval');
        $this->assertSame('APPROVED', $this->data($this->post('admin', 'payout_approve', $this->root, ['payout_id' => $payoutId]))['status']);
        $this->assertSame('PROCESSING', $this->data($this->post('admin', 'payout_processing', $this->root, ['payout_id' => $payoutId]))['status']);
        $this->assertRefused($this->post('admin', 'payout_complete', $this->root, ['payout_id' => $payoutId, 'reference' => '']), 422, 'validation');
        $this->assertSame('COMPLETED', $this->data($this->post('admin', 'payout_complete', $this->root, ['payout_id' => $payoutId, 'reference' => 'FPS-REF-0001']))['status']);
        $w = $this->facts($this->get('tutor', 'wallet', $fiona));
        $this->assertSame([2000, 0, 5000], [$w['available_minor'], $w['reserved_minor'], $w['withdrawn_minor']]);
        $mine = $this->rowsOf($this->data($this->get('tutor', 'payouts', $fiona)), 'payouts');
        $this->assertSame(['COMPLETED', 'FPS-REF-0001'], [$mine[0]['status'], $mine[0]['reference']]);
        $this->assertTrue($this->facts($this->get('admin', 'reconciliation', $this->root))['ok']);

        // 8. A refund ends the member's access and reverses the tutor's earning (a debt, because it was already paid out).
        $this->assertRefused($this->post('admin', 'refund_order', $this->buyer, ['order_no' => $orderNo, 'reason' => 'x']), 403, 'forbidden');
        $this->data($this->post('admin', 'refund_order', $this->root, ['order_no' => $orderNo, 'reason' => 'Member asked for a refund']));
        $this->assertSame('REFUNDED', $this->facts($this->get('member', 'order', $this->buyer, ['order_no' => $orderNo]))['status']);
        $this->assertRefused($this->post('member', 'watch', $this->buyer, ['videos_id' => $video]), 403, 'forbidden', 'access ended with the refund');
        $this->assertSame([], $this->rowsOf($this->data($this->get('member', 'purchases', $this->buyer)), 'purchases'));
        $w = $this->facts($this->get('tutor', 'wallet', $fiona));
        $this->assertSame(-5000, $w['available_minor']);
        $this->assertTrue($this->facts($this->get('admin', 'reconciliation', $this->root))['ok']);

        // The audit log recorded who did what.
        foreach (['TUTOR_CREATED', 'PRODUCT_PUBLISHED', 'PAYOUT_REQUESTED', 'PAYOUT_COMPLETED', 'ORDER_REFUNDED'] as $action) {
            $this->assertNotEmpty($this->rowsOf($this->data($this->get('admin', 'audit', $this->root, ['action' => $action])), 'audit'), $action);
        }
    }

    public function testTutorApplicationAndApproval(): void
    {
        $applicant = $this->addUser('applicant');
        $this->assertRefused($this->get('tutor', 'dashboard', $applicant), 403, 'forbidden');
        $this->data($this->post('member', 'apply_tutor', $applicant, ['display_name' => 'Ann Applicant', 'bio' => 'Violin', 'payout_instructions' => 'Bank 123']));
        $this->assertSame('APPLIED', $this->facts($this->get('member', 'profile', $applicant))['tutor_status']);
        $this->assertRefused($this->post('member', 'apply_tutor', $applicant, ['display_name' => 'Ann Again']), 409, 'conflict');
        $this->assertRefused($this->get('tutor', 'dashboard', $applicant), 403, 'forbidden', 'applying is not approval');
        $queue = $this->rowsOf($this->data($this->get('admin', 'applications', $this->root)), 'applications');
        $this->assertCount(1, $queue);
        $this->assertSame('Ann Applicant', $queue[0]['name']);
        $this->data($this->post('admin', 'approve_tutor', $this->root, ['users_id' => $applicant, 'note' => 'Welcome']));
        $this->assertSame('ACTIVE', $this->facts($this->get('tutor', 'dashboard', $applicant))['status']);
        $this->assertSame('SUSPENDED', $this->data($this->post('admin', 'suspend_tutor', $this->root, ['users_id' => $applicant, 'note' => 'Policy']))['status']);
        $this->assertRefused($this->post('tutor', 'save_profile', $applicant, ['display_name' => 'x']), 403, 'forbidden');
        $this->assertSame('APPROVED', $this->data($this->post('admin', 'reactivate_tutor', $this->root, ['users_id' => $applicant]))['status']);
        $this->assertSame('Ann Applicant', $this->db->query('SELECT display_name FROM mh_tutor_profiles WHERE users_id = ' . $applicant)->fetch_row()[0]);

        $second = $this->addUser('second_applicant');
        $this->data($this->post('member', 'apply_tutor', $second, ['display_name' => 'Sam Second']));
        $this->assertSame('REJECTED', $this->data($this->post('admin', 'reject_tutor', $this->root, ['users_id' => $second, 'note' => 'Not now']))['status']);
        $this->assertRefused($this->get('tutor', 'dashboard', $second), 403, 'forbidden');
    }

    public function testMembershipPurchaseUnlocksTierVideos(): void
    {
        // The installation ships Silver (tier 1), Gold (tier 2) and VIP (tier 3); administrators can add and change plans.
        $gold = (int) $this->db->query("SELECT id FROM mh_membership_plans WHERE code = 'gold'")->fetch_row()[0];
        $tierVideo = $this->addVideo($this->tutor, null, 'a', 'Gold lesson');
        $this->data($this->post('tutor', 'save_policy', $this->tutor, ['videos_id' => $tierVideo, 'required_tier' => '2', 'purchase_type' => 'PERMANENT']));
        $this->data($this->post('tutor', 'publish', $this->tutor, ['videos_id' => $tierVideo]));
        $this->assertRefused($this->post('member', 'watch', $this->buyer, ['videos_id' => $tierVideo]), 403, 'forbidden');

        $plans = [];
        foreach ($this->rowsOf($this->data($this->get('member', 'plans', $this->buyer)), 'plans') as $row) {
            $plans[$row['plan']] = $row;
        }
        $this->assertSame(['Silver', 'Gold', 'VIP'], array_keys($plans));
        $this->assertSame('Buy', $plans['Gold']['action']);
        $buy = $this->data($this->post('member', 'buy_plan', $this->buyer, ['plan_id' => $gold, 'provider' => 'simulator']));
        $this->data($this->post('member', 'simulate', $this->buyer, ['order_no' => $buy['order_no'], 'outcome' => 'success']));
        $this->assertSame(2, $this->facts($this->get('member', 'dashboard', $this->buyer))['membership_tier']);
        $terms = $this->rowsOf($this->data($this->get('member', 'subscriptions', $this->buyer)), 'memberships');
        $this->assertSame(['Gold', 2, 'ACTIVE'], [$terms[0]['plan'], $terms[0]['tier'], $terms[0]['state']]);
        $this->data($this->post('member', 'watch', $this->buyer, ['videos_id' => $tierVideo]));
        $this->assertSame(9800, (int) $this->db->query('SELECT total_minor FROM mh_orders WHERE order_no = \'' . $buy['order_no'] . '\'')->fetch_row()[0]);

        // A plan switched off cannot be bought; when the term ends the access ends with it.
        $this->data($this->post('admin', 'set_plan_status', $this->root, ['id' => $gold, 'status' => 'INACTIVE']));
        $this->assertArrayNotHasKey('Gold', array_column($this->rowsOf($this->data($this->get('member', 'plans', $this->buyer)), 'plans'), null, 'plan'));
        $this->assertRefused($this->post('member', 'buy_plan', $this->tutor, ['plan_id' => $gold, 'provider' => 'simulator']), 404, 'not_found');
        $this->clock->advance('+32 days');
        $this->assertRefused($this->post('member', 'watch', $this->buyer, ['videos_id' => $tierVideo]), 403, 'forbidden', 'the term ended');
        $this->assertSame(0, $this->facts($this->get('member', 'dashboard', $this->buyer))['membership_tier']);
    }

    public function testAdministratorCreatesAndEditsPlans(): void
    {
        $fields = ['code' => 'diamond', 'name' => 'Diamond', 'description' => 'Everything', 'tier_level' => '4', 'price' => '300.50', 'billing_interval' => 'YEAR', 'status' => 'ACTIVE', 'sort_order' => '9'];
        $id = $this->data($this->post('admin', 'save_plan', $this->root, $fields))['plan_id'];
        $this->assertSame(30050, (int) $this->db->query('SELECT price_minor FROM mh_membership_plans WHERE id = ' . $id)->fetch_row()[0]);
        $this->assertRefused($this->post('admin', 'save_plan', $this->root, $fields), 409, 'conflict', 'codes are unique');
        $this->data($this->post('admin', 'save_plan', $this->root, ['id' => $id, 'price' => '250', 'name' => 'Diamond Plus'] + $fields));
        $this->assertSame([25000, 'Diamond Plus'], [(int) $this->db->query('SELECT price_minor FROM mh_membership_plans WHERE id = ' . $id)->fetch_row()[0], $this->db->query('SELECT name FROM mh_membership_plans WHERE id = ' . $id)->fetch_row()[0]]);
        $this->assertRefused($this->post('admin', 'save_plan', $this->root, ['price' => '0'] + $fields + ['code' => 'free-gold']), 422, 'validation', 'a paid tier needs a price');
        $this->assertRefused($this->post('admin', 'save_plan', $this->root, ['price' => '1.234'] + $fields), 422, 'validation', 'no fractions of a cent');
        $this->assertRefused($this->post('admin', 'save_plan', $this->tutor, $fields), 403, 'forbidden');
        $edit = $this->data($this->get('admin', 'plans', $this->root, ['id' => $id]));
        $this->assertSame('Edit plan diamond', $this->block($edit, 'plan')['title']);
    }

    public function testDeclinedPaymentGrantsNothingAndCanBeRetried(): void
    {
        $buy = $this->data($this->post('member', 'buy_video', $this->buyer, ['videos_id' => $this->video, 'provider' => 'simulator']));
        $no = $buy['order_no'];
        $this->assertSame('processed', $this->data($this->post('member', 'simulate', $this->buyer, ['order_no' => $no, 'outcome' => 'fail']))['settlement']);
        $this->assertSame('FAILED', $this->facts($this->get('member', 'order', $this->buyer, ['order_no' => $no]))['status']);
        $this->assertRefused($this->post('member', 'watch', $this->buyer, ['videos_id' => $this->video]), 403, 'forbidden');
        $this->data($this->post('member', 'pay_order', $this->buyer, ['order_no' => $no, 'provider' => 'simulator']));
        $this->data($this->post('member', 'simulate', $this->buyer, ['order_no' => $no, 'outcome' => 'success']));
        $this->assertSame('PAID', $this->facts($this->get('member', 'order', $this->buyer, ['order_no' => $no]))['status']);
        $this->assertRefused($this->post('member', 'simulate', $this->buyer, ['order_no' => $no, 'outcome' => 'success']), 409, 'state', 'paid orders cannot be paid again');
        $this->assertSame(1, $this->rows('mh_commissions'));
    }

    public function testCancellingAnOrderIsTheBuyersOwnDecision(): void
    {
        $buy = $this->data($this->post('member', 'buy_video', $this->buyer, ['videos_id' => $this->video, 'provider' => 'simulator']));
        $this->data($this->post('member', 'cancel_order', $this->buyer, ['order_no' => $buy['order_no']]));
        $this->assertSame('CANCELLED', $this->facts($this->get('member', 'order', $this->buyer, ['order_no' => $buy['order_no']]))['status']);
        $this->assertRefused($this->post('member', 'simulate', $this->buyer, ['order_no' => $buy['order_no'], 'outcome' => 'success']), 409, 'state');
    }

    public function testCommissionRulesAndSettingsAreChangedByAdministratorsOnly(): void
    {
        $this->data($this->post('admin', 'set_commission', $this->root, ['scope' => 'tutor', 'users_id' => $this->tutor, 'percent' => '20', 'note' => 'Founding tutor']));
        $this->assertSame(2000, $this->facts($this->get('tutor', 'profile', $this->tutor))['platform_bps']);
        $this->buyThroughPortal($this->buyer);
        $split = $this->db->query('SELECT platform_minor, tutor_minor FROM mh_commissions')->fetch_assoc();
        $this->assertSame([2000, 8000], [(int) $split['platform_minor'], (int) $split['tutor_minor']]);
        $this->data($this->post('admin', 'set_commission', $this->root, ['scope' => 'tutor', 'users_id' => $this->tutor, 'percent' => '']));
        $this->assertSame(3000, $this->facts($this->get('tutor', 'profile', $this->tutor))['platform_bps'], 'removing the override restores the default');
        $this->data($this->post('admin', 'set_commission', $this->root, ['scope' => 'default', 'percent' => '12.5']));
        $this->assertSame(1250, $this->facts($this->get('admin', 'settings', $this->root))['default_platform_bps']);
        $this->assertRefused($this->post('admin', 'set_commission', $this->root, ['scope' => 'default', 'percent' => '101']), 422, 'validation');
        $this->assertRefused($this->post('admin', 'set_commission', $this->root, ['scope' => 'default', 'percent' => '-1']), 422, 'validation');
        $this->assertRefused($this->post('admin', 'set_commission', $this->root, ['scope' => 'nowhere', 'percent' => '10']), 422, 'validation');
        // The paid sale keeps the rate it was made at.
        $this->assertSame(2000, (int) $this->db->query('SELECT platform_minor FROM mh_commissions')->fetch_row()[0]);

        $this->data($this->post('admin', 'save_settings', $this->root, ['s_ledger_hold_days' => '0', 's_payout_min_minor' => '1000']));
        $s = $this->facts($this->get('admin', 'settings', $this->root));
        $this->assertSame([0, 1000, 'HKD'], [$s['hold_days'], $s['payout_min_minor'], $s['currency']]);
        $this->assertRefused($this->post('admin', 'save_settings', $this->root, ['s_ledger_hold_days' => '999']), 422, 'validation');
        $this->assertSame(0, $this->facts($this->get('admin', 'settings', $this->root))['hold_days'], 'a rejected value changes nothing');
        $this->assertRefused($this->post('admin', 'save_settings', $this->tutor, ['s_ledger_hold_days' => '30']), 403, 'forbidden');
    }

    public function testAdministratorGrantsAndRevokesVideoAccess(): void
    {
        $this->assertRefused($this->post('member', 'watch', $this->buyer, ['videos_id' => $this->video]), 403, 'forbidden');
        $this->data($this->post('admin', 'grant_access', $this->root, ['users_id' => $this->buyer, 'videos_id' => $this->video, 'days' => '30', 'reason' => 'Support case']));
        $this->data($this->post('member', 'watch', $this->buyer, ['videos_id' => $this->video]));
        $rows = $this->rowsOf($this->data($this->get('admin', 'member', $this->root, ['users_id' => $this->buyer])), 'entitlements');
        $this->assertSame(['Granted by an administrator', 'ACTIVE', 'Revoke'], [$rows[0]['source'], $rows[0]['status'], $rows[0]['action']]);
        $id = (int) $this->db->query('SELECT id FROM mh_entitlements')->fetch_row()[0];
        $this->data($this->post('admin', 'revoke_access', $this->root, ['users_id' => $this->buyer, 'entitlement_id' => $id]));
        $this->assertRefused($this->post('member', 'watch', $this->buyer, ['videos_id' => $this->video]), 403, 'forbidden');
    }

    public function testReferralsThroughThePortals(): void
    {
        $alice = $this->addUser('alice');
        $bob = $this->addUser('bob');
        $code = $this->facts($this->get('member', 'referral', $alice))['code'];
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{8}$/', $code);
        $this->assertGreaterThanOrEqual(400, $this->post('member', 'apply_referral', $alice, ['code' => $code])->status, 'no self-referral');
        $this->data($this->post('member', 'apply_referral', $bob, ['code' => strtolower($code)]));
        $this->assertTrue($this->facts($this->get('member', 'referral', $bob))['has_referrer']);
        $this->assertGreaterThanOrEqual(400, $this->post('member', 'apply_referral', $bob, ['code' => $code])->status, 'immutable');
        $this->assertSame(1, $this->facts($this->get('member', 'referral', $alice))['referred_count']);
        $list = $this->rowsOf($this->data($this->get('admin', 'referrals', $this->root, ['q' => $code])), 'referrals');
        $this->assertCount(1, $list);
        $this->assertSame(1, $this->facts($this->get('admin', 'referrals', $this->root))['portal']);
        $this->assertRefused($this->get('admin', 'referrals', $alice), 403, 'forbidden');
    }

    public function testAdministratorListsAndSearches(): void
    {
        $this->buyThroughPortal($this->buyer);
        $this->assertGreaterThanOrEqual(3, count($this->rowsOf($this->data($this->get('admin', 'members', $this->root)), 'members')));
        $found = $this->rowsOf($this->data($this->get('admin', 'members', $this->root, ['q' => 'buyer'])), 'members');
        $this->assertCount(1, $found);
        $this->assertSame('buyer', $found[0]['login']);
        $this->assertCount(1, $this->rowsOf($this->data($this->get('admin', 'orders', $this->root, ['status' => 'PAID'])), 'orders'));
        $this->assertCount(0, $this->rowsOf($this->data($this->get('admin', 'orders', $this->root, ['status' => 'REFUNDED'])), 'orders'));
        $this->assertCount(1, $this->rowsOf($this->data($this->get('admin', 'payments', $this->root, ['outcome' => 'PROCESSED'])), 'events'));
        $this->assertRefused($this->get('admin', 'orders', $this->root, ['status' => 'BOGUS']), 422, 'validation');
        $m = $this->data($this->get('admin', 'member', $this->root, ['users_id' => $this->buyer]));
        $this->assertCount(1, $this->rowsOf($m, 'orders'));
        $t = $this->data($this->get('admin', 'tutor', $this->root, ['users_id' => $this->tutor]));
        $this->assertSame(7000, (int) $t['facts']->pending_minor);
        $this->assertNotEmpty($this->rowsOf($this->data($this->get('admin', 'videos', $this->root)), 'videos'));
        $this->assertNotEmpty($this->rowsOf($this->data($this->get('admin', 'tutors', $this->root, ['status' => 'APPROVED'])), 'tutors'));
        $this->assertTrue($this->facts($this->get('admin', 'reconciliation', $this->root))['ok']);
    }

    public function testArchivedVideosStayOffSaleUntilAnAdministratorRestoresThem(): void
    {
        $this->assertSame('ARCHIVED', $this->data($this->post('admin', 'admin_archive', $this->root, ['videos_id' => $this->video]))['publication_status']);
        $this->assertRefused($this->post('tutor', 'publish', $this->tutor, ['videos_id' => $this->video]), 403, 'forbidden', 'the tutor cannot undo an administrative decision');
        $this->assertSame('PUBLISHED', $this->data($this->post('admin', 'admin_publish', $this->root, ['videos_id' => $this->video]))['publication_status']);
        $this->assertSame('DRAFT', $this->data($this->post('tutor', 'unpublish', $this->tutor, ['videos_id' => $this->video]))['publication_status']);
        $this->assertSame('PUBLISHED', $this->data($this->post('tutor', 'publish', $this->tutor, ['videos_id' => $this->video]))['publication_status']);
    }

    public function testThePaymentSimulatorDoesNotExistWhenItIsSwitchedOff(): void
    {
        $this->c = new Container($this->wrapped, $this->clock, $this->c->gateway(), ['MH_DEV_PAYMENT_SIMULATOR' => '0', 'MH_STRIPE_SECRET_KEY' => '', 'MH_STRIPE_WEBHOOK_SECRET' => ''] + $this->env);
        $this->assertRefused($this->post('member', 'buy_video', $this->buyer, ['videos_id' => $this->video, 'provider' => 'simulator']), 502, 'provider');
        $this->assertRefused($this->get('member', 'simulator', $this->buyer, ['order_no' => 'MH-ANY-12345']), 404, 'not_found');
        $this->assertRefused($this->post('member', 'simulate', $this->buyer, ['order_no' => 'MH-ANY-12345', 'outcome' => 'success']), 404, 'not_found');
        $this->assertSame(['Payments are not available yet'], array_values(array_unique(array_column($this->rowsOf($this->data($this->get('member', 'plans', $this->buyer)), 'plans'), 'action'))));
        $this->assertSame('Payments are not available yet', $this->rowsOf($this->data($this->get('member', 'catalog', $this->buyer)), 'videos')[0]['action']);
    }

    public function testWebPagesRenderAndEscapeUserText(): void
    {
        $xss = '<script>alert(1)</script>"\'><img src=x onerror=alert(2)>';
        $this->c->tutors()->updateProfile($this->member($this->tutor), $this->tutor, 'Tutor ' . $xss, $xss, $xss);
        foreach (['dashboard', 'profile', 'videos', 'payouts'] as $page) {
            $r = $this->portal('tutor')->handle($this->request('GET', [Request::PAGE_PARAM => $page], [], $this->tutor, false));
            $this->assertSame(200, $r->status, $page);
            $html = \MagicBusiness\Controllers\Portal\Html::page($r->view);
            $this->assertStringNotContainsString('<script>', $html, $page);
            $this->assertStringNotContainsString('<img src=x', $html, $page);
        }
        $profile = \MagicBusiness\Controllers\Portal\Html::page($this->portal('tutor')->handle($this->request('GET', [Request::PAGE_PARAM => 'profile'], [], $this->tutor, false))->view);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $profile);
        $this->assertStringContainsString('name="csrf"', $profile);
        $admin = \MagicBusiness\Controllers\Portal\Html::page($this->portal('admin')->handle($this->request('GET', [Request::PAGE_PARAM => 'tutors'], [], $this->root, false))->view);
        $this->assertStringNotContainsString('<script>', $admin);
        $this->assertStringContainsString('&lt;script&gt;', $admin);
    }
}
