<?php

namespace MagicBusiness\Controllers\Portal;

use MagicBusiness\Services\Money;
use MagicBusiness\Services\Roles;
use MagicBusiness\Services\ServiceException;
use MagicBusiness\Services\Settings;
use MagicBusiness\Services\Validator;

/**
 * Administrator portal. Gate: AVideo core administrator or the MagicHand ADMIN role (resolved from the database).
 * Services re-check the admin role on every operation; this class only maps forms to service calls.
 */
final class AdminPortal extends Portal
{
    /** Settings an administrator can change here (the currency is fixed at installation; referral commissions are not implemented). */
    private const EDITABLE_SETTINGS = [
        Settings::HOLD_DAYS => ['Hold period before earnings become available (days)', 'Earnings stay pending this long after a sale, so refunds can still be absorbed.'],
        Settings::PAYOUT_MIN => ['Minimum withdrawal (minor units, e.g. cents)', '5000 means 50.00 in a two-decimal currency.'],
        Settings::PAYOUT_MAX_OPEN => ['Open withdrawal requests allowed per tutor', ''],
        Settings::ORDER_TTL => ['Unpaid orders expire after (minutes)', ''],
    ];

    public function name(): string
    {
        return 'admin';
    }

    protected function allows(Roles $roles): bool
    {
        return $roles->isAdmin;
    }

    protected function pages(): array
    {
        return [
            'dashboard' => ['dashboard', 'Dashboard', true],
            'members' => ['members', 'Members', true],
            'member' => ['member', 'Member', false],
            'tutors' => ['tutors', 'Tutors', true],
            'applications' => ['applications', 'Applications', true],
            'tutor' => ['tutor', 'Tutor', false],
            'videos' => ['videos', 'Videos', true],
            'plans' => ['plans', 'Plans', true],
            'orders' => ['orders', 'Orders', true],
            'order' => ['order', 'Order', false],
            'payments' => ['payments', 'Payment events', true],
            'transactions' => ['transactions', 'Ledger', true],
            'commissions' => ['commissions', 'Commissions', true],
            'payouts' => ['payouts', 'Payouts', true],
            'payout' => ['payout', 'Payout', false],
            'referrals' => ['referrals', 'Referrals', true],
            'settings' => ['settings', 'Settings', true],
            'reconciliation' => ['reconciliation', 'Reconciliation', true],
            'audit' => ['audit', 'Audit log', true],
        ];
    }

    protected function actions(): array
    {
        $review = ['payout-review', 100, 3600];
        return [
            'create_tutor' => ['createTutor', ['admin-tutor', 30, 3600]],
            'approve_tutor' => ['approveTutor', ['admin-tutor', 30, 3600]],
            'reject_tutor' => ['rejectTutor', ['admin-tutor', 30, 3600]],
            'suspend_tutor' => ['suspendTutor', ['admin-tutor', 30, 3600]],
            'reactivate_tutor' => ['reactivateTutor', ['admin-tutor', 30, 3600]],
            'set_commission' => ['setCommission', ['admin-commission', 30, 3600]],
            'save_plan' => ['savePlan', null],
            'set_plan_status' => ['setPlanStatus', null],
            'admin_publish' => ['adminPublish', null],
            'admin_unpublish' => ['adminUnpublish', null],
            'admin_archive' => ['adminArchive', null],
            'grant_access' => ['grantAccess', ['admin-access', 60, 3600]],
            'revoke_access' => ['revokeAccess', ['admin-access', 60, 3600]],
            'refund_order' => ['refundOrder', ['refund', 20, 3600]],
            'payout_approve' => ['payoutApprove', $review],
            'payout_reject' => ['payoutReject', $review],
            'payout_processing' => ['payoutProcessing', $review],
            'payout_complete' => ['payoutComplete', $review],
            'payout_fail' => ['payoutFail', $review],
            'save_settings' => ['saveSettings', ['admin-settings', 20, 3600]],
            'run_maintenance' => ['runMaintenance', ['admin-maintenance', 30, 3600]],
            'grant_admin' => ['grantAdmin', ['role-change', 10, 3600]],
            'revoke_admin' => ['revokeAdmin', ['role-change', 10, 3600]],
        ];
    }

    // ------------------------------------------------------------------------------- pages ----

    protected function dashboard(): array
    {
        $cur = $this->currency();
        $d = $this->c->reports()->adminDashboard($cur);
        $last = $this->c->maintenance()->lastRun();
        $age = $last === null ? null : $this->c->clock()->now()->getTimestamp() - (int) strtotime($last);
        $stale = $age === null || $age > 300;
        $blocks = [];
        if ($stale) {
            $blocks[] = self::notice('warning', 'The scheduled maintenance job has not run in the last 5 minutes (last run: ' . ($last ?? 'never') . '). Earnings do not become available and unpaid orders do not expire until it runs. Check the AVideo Scheduler cron, or run it now below.');
        }
        $open = $d['payouts_open'];
        $blocks[] = self::kv('people', 'People and catalogue', [
            ['Registered members', $d['members_total']],
            ['Tutors (approved / suspended / applied)', $d['tutors']['APPROVED'] . ' / ' . $d['tutors']['SUSPENDED'] . ' / ' . $d['tutors']['APPLIED']],
            ['Videos on sale', $d['products_published']],
        ]);
        $blocks[] = self::kv('sales', 'Orders and sales (' . $cur . ')', [
            ['Orders paid / waiting / refunded', $d['orders']['PAID'] . ' / ' . $d['orders']['PENDING'] . ' / ' . $d['orders']['REFUNDED']],
            ['Video sales', $d['video_sales']['count'] . ' for ' . Money::format($d['video_sales']['gross_minor'], $cur)],
            ['Membership sales', $d['membership_sales']['count'] . ' for ' . Money::format($d['membership_sales']['gross_minor'], $cur)],
            ['Platform revenue', self::money($d['platform_revenue_minor'], $cur)],
            ['Owed to tutors (pending, available, reserved)', self::money($d['tutor_liability_minor'], $cur)],
            ['Paid out to tutors', self::money($d['withdrawn_minor'], $cur)],
            ['Open withdrawal requests', $open['count'] . ' for ' . Money::format($open['amount_minor'], $cur)],
        ]);
        $blocks[] = self::kv('system', 'System', [['Maintenance job last ran (UTC)', $last ?? 'never']]);
        $blocks[] = self::form('maintenance', '', 'run_maintenance', [], 'Run maintenance now', [], 'default');
        return [
            'title' => 'Administration',
            'facts' => [
                'currency' => $cur, 'members_total' => $d['members_total'], 'tutors_approved' => $d['tutors']['APPROVED'], 'applications_pending' => $d['applications_pending'],
                'products_published' => $d['products_published'], 'orders_paid' => $d['orders']['PAID'], 'orders_pending' => $d['orders']['PENDING'], 'orders_refunded' => $d['orders']['REFUNDED'],
                'platform_revenue_minor' => $d['platform_revenue_minor'], 'tutor_liability_minor' => $d['tutor_liability_minor'], 'withdrawn_minor' => $d['withdrawn_minor'],
                'payouts_awaiting_review' => $d['payouts_awaiting_review'], 'maintenance_last_run' => $last, 'maintenance_stale' => $stale,
            ],
            'blocks' => $blocks,
        ];
    }

    protected function members(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $q = $this->req->str('q', 80);
        $list = $this->c->reports()->members($q, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $u) {
            $rows[] = [
                'id' => self::link((string) $u['users_id'], 'member', ['users_id' => (int) $u['users_id']]),
                'login' => $u['login'], 'name' => $u['name'], 'email' => $u['email'],
                'tutor' => $u['tutor_status'] === null ? '' : self::badge((string) $u['tutor_status']),
                'admin' => $u['avideo_admin'] ? 'AVideo admin' : ($u['admin_role'] ? 'Admin role' : ''),
            ];
        }
        return [
            'title' => 'Members',
            'facts' => ['members' => count($rows), 'q' => $q],
            'blocks' => [
                self::filter('members', [self::field('q', 'Name, login, e-mail or id', $q)]),
                self::table('members', '', ['id' => 'Id', 'login' => 'Login', 'name' => 'Name', 'email' => 'E-mail', 'tutor' => 'Tutor', 'admin' => 'Admin'], $rows, 'No members found.'),
                $this->pager('members', ['q' => $q], $loaded),
            ],
        ];
    }

    protected function member(): array
    {
        $id = $this->req->int('users_id');
        $user = $id > 0 ? $this->c->gateway()->user($id) : null;
        if ($user === null) {
            throw ServiceException::notFound('Member not found');
        }
        $roles = $this->c->roles()->resolve($id);
        $tier = $this->c->memberships()->currentTier($id);
        $orders = [];
        foreach ($this->c->orders()->ordersOfBuyer($id, 50) as $o) {
            $orders[] = [
                'order' => self::link((string) $o['order_no'], 'order', ['order_no' => (string) $o['order_no']]),
                'items' => implode(', ', array_map(static function ($i) {
                    return (string) $i['title'];
                }, $o['items'])),
                'total' => self::money((int) $o['total_minor'], (string) $o['currency']),
                'status' => self::badge((string) $o['status']),
                'created' => (string) $o['created_at'],
            ];
        }
        $ents = $this->c->entitlements()->allForUser($id);
        $videos = $this->c->gateway()->videosByIds(array_map('intval', array_column($ents, 'videos_id')));
        $entRows = [];
        foreach ($ents as $e) {
            $entRows[] = [
                'video' => (string) (($videos[(int) $e['videos_id']]['title'] ?? '') !== '' ? $videos[(int) $e['videos_id']]['title'] : 'Video #' . (int) $e['videos_id']),
                'source' => $e['source_type'] === 'PURCHASE' ? 'Purchase' : 'Granted by an administrator',
                'since' => (string) $e['granted_at'], 'until' => $e['expires_at'] === null ? 'Permanent' : (string) $e['expires_at'],
                'status' => self::badge((string) $e['status']),
                'action' => $e['status'] === 'ACTIVE' ? self::button('Revoke', 'revoke_access', ['entitlement_id' => (int) $e['id'], 'users_id' => $id], 'danger') : (string) ($e['revoke_reason'] ?? ''),
            ];
        }
        $terms = [];
        foreach ($this->c->memberships()->historyFor($id) as $m) {
            $terms[] = ['plan' => (string) $m['plan_name'], 'tier' => (int) $m['tier_level'], 'starts' => (string) $m['starts_at'], 'expires' => (string) $m['expires_at'], 'status' => self::badge((string) $m['status'])];
        }
        $refs = [];
        foreach ($this->c->referrals()->search($this->actor, (string) $id, 50) as $r) {
            $refs[] = ['referrer' => $this->userLink((int) $r['referrer_users_id'], (string) $r['referrer_name']), 'referred' => $this->userLink((int) $r['referred_users_id'], (string) $r['referred_name']), 'code' => (string) $r['code'], 'source' => (string) $r['source'], 'since' => (string) $r['created_at']];
        }
        $blocks = [self::kv('account', 'Account', [
            ['User id', $id], ['Login', $user['user']], ['Name', $user['name']], ['E-mail', $user['email']],
            ['AVideo administrator', $user['isAdmin'] ? 'Yes' : 'No'],
            ['MagicHand admin role', $roles->isAdmin && !$user['isAdmin'] ? 'Yes' : 'No'],
            ['Tutor', $roles->tutorStatus === null ? 'No' : self::link(strtolower($roles->tutorStatus), 'tutor', ['users_id' => $id])],
            ['Membership tier now', $tier],
        ])];
        if ($this->c->gateway()->isCoreAdmin($this->req->usersId) && !$user['isAdmin']) {
            $blocks[] = $roles->isAdmin
                ? self::form('revoke-admin', '', 'revoke_admin', [], 'Remove the admin role', ['users_id' => $id], 'danger')
                : self::form('grant-admin', '', 'grant_admin', [], 'Make administrator', ['users_id' => $id], 'default');
        }
        $blocks[] = self::table('orders', 'Orders', ['order' => 'Order', 'items' => 'What', 'total' => 'Total', 'status' => 'Status', 'created' => 'Created (UTC)'], $orders, 'No orders.');
        $blocks[] = self::table('entitlements', 'Video access', ['video' => 'Video', 'source' => 'How', 'since' => 'Since (UTC)', 'until' => 'Until (UTC)', 'status' => 'Status', 'action' => ''], $entRows, 'No video access.');
        $blocks[] = self::form('grant', 'Give access to a video', 'grant_access', [
            self::field('videos_id', 'Video id', '', 'text', ['required' => true]),
            self::field('days', 'Days (empty = permanent)', ''),
            self::field('reason', 'Reason', '', 'text'),
        ], 'Grant access', ['users_id' => $id]);
        $blocks[] = self::table('memberships', 'Memberships', ['plan' => 'Plan', 'tier' => 'Tier', 'starts' => 'Starts (UTC)', 'expires' => 'Expires (UTC)', 'status' => 'Status'], $terms, 'No membership terms.');
        $blocks[] = self::table('referrals', 'Referrals', ['referrer' => 'Referrer', 'referred' => 'Referred member', 'code' => 'Code', 'source' => 'Source', 'since' => 'Since (UTC)'], $refs, 'No referral relationships.');
        return ['title' => 'Member: ' . $user['name'], 'facts' => ['users_id' => $id, 'orders' => count($orders), 'entitlements' => count($entRows), 'tier' => $tier, 'tutor_status' => $roles->tutorStatus], 'blocks' => $blocks];
    }

    protected function tutors(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $status = $this->req->str('status', 12);
        $q = $this->req->str('q', 80);
        $list = $this->c->tutors()->listTutors($status === '' ? null : $status, $q === '' ? null : $q, $limit + 1, $offset);
        $loaded = count($list);
        $counts = $this->c->tutors()->countByStatus();
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $t) {
            $rows[] = [
                'id' => self::link((string) $t['users_id'], 'tutor', ['users_id' => (int) $t['users_id']]),
                'name' => (string) $t['display_name'], 'status' => self::badge((string) $t['status']),
                'applied' => (string) $t['applied_at'], 'reviewed' => (string) ($t['reviewed_at'] ?? ''),
            ];
        }
        return [
            'title' => 'Tutors',
            'facts' => ['tutors' => count($rows), 'applied' => $counts['APPLIED'], 'approved' => $counts['APPROVED'], 'suspended' => $counts['SUSPENDED'], 'rejected' => $counts['REJECTED']],
            'blocks' => [
                self::filter('tutors', [
                    self::field('status', 'Status', $status, 'select', ['options' => ['' => 'Any', 'APPLIED' => 'Applied', 'APPROVED' => 'Approved', 'SUSPENDED' => 'Suspended', 'REJECTED' => 'Rejected']]),
                    self::field('q', 'Name or id', $q),
                ]),
                self::table('tutors', '', ['id' => 'User id', 'name' => 'Name', 'status' => 'Status', 'applied' => 'Applied (UTC)', 'reviewed' => 'Reviewed (UTC)'], $rows, 'No tutors found.'),
                $this->pager('tutors', ['status' => $status, 'q' => $q], $loaded),
                self::form('create', 'Create a tutor from an existing member', 'create_tutor', [
                    self::field('users_id', 'Member id', '', 'text', ['required' => true, 'help' => 'Find the id on the Members page. The member keeps their login; they get the tutor role immediately.']),
                    self::field('display_name', 'Public name', '', 'text', ['required' => true]),
                    self::field('bio', 'About', '', 'textarea'),
                    self::field('payout_instructions', 'Payout instructions', '', 'textarea'),
                ], 'Create tutor'),
            ],
        ];
    }

    protected function applications(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $list = $this->c->tutors()->listTutors('APPLIED', null, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $t) {
            $rows[] = [
                'id' => self::link((string) $t['users_id'], 'tutor', ['users_id' => (int) $t['users_id']]),
                'name' => (string) $t['display_name'],
                'bio' => mb_substr((string) ($t['bio'] ?? ''), 0, 160, 'UTF-8'),
                'applied' => (string) $t['applied_at'],
                'action' => self::button('Approve', 'approve_tutor', ['users_id' => (int) $t['users_id']], 'success'),
            ];
        }
        return [
            'title' => 'Tutor applications',
            'facts' => ['applications' => count($rows)],
            'blocks' => [
                self::table('applications', '', ['id' => 'User id', 'name' => 'Name', 'bio' => 'About', 'applied' => 'Applied (UTC)', 'action' => ''], $rows, 'No applications are waiting.'),
                $this->pager('applications', [], $loaded),
            ],
        ];
    }

    protected function tutor(): array
    {
        $id = $this->req->int('users_id');
        $t = $id > 0 ? $this->c->tutors()->profile($id) : null;
        if ($t === null) {
            throw ServiceException::notFound('Tutor not found');
        }
        $cur = $this->currency();
        $rule = $this->c->commissions()->ruleFor($id, $this->c->clock()->now());
        $bal = $this->c->ledger()->tutorBalances($id, $cur);
        $blocks = [self::kv('profile', 'Profile', [
            ['User id', $this->userLink($id, (string) $this->c->gateway()->displayName($id))], ['Public name', (string) $t['display_name']], ['Status', self::badge((string) $t['status'])],
            ['Applied (UTC)', (string) $t['applied_at']], ['Reviewed (UTC)', (string) ($t['reviewed_at'] ?? '-')], ['Review note', (string) ($t['review_note'] ?? '')],
            ['About', (string) ($t['bio'] ?? '')], ['Payout instructions', (string) ($t['payout_instructions'] ?? '')],
        ])];
        $fixed = ['users_id' => $id];
        $status = (string) $t['status'];
        $note = [self::field('note', 'Note', '')];
        if ($status === 'APPLIED') {
            $blocks[] = self::form('approve', '', 'approve_tutor', $note, 'Approve', $fixed, 'success');
            $blocks[] = self::form('reject', '', 'reject_tutor', $note, 'Reject', $fixed, 'danger');
        } elseif ($status === 'APPROVED') {
            $blocks[] = self::form('suspend', '', 'suspend_tutor', $note, 'Suspend', $fixed, 'danger');
        } elseif ($status === 'SUSPENDED') {
            $blocks[] = self::form('reactivate', '', 'reactivate_tutor', $note, 'Reactivate', $fixed, 'success');
        }
        $blocks[] = self::kv('commission', 'Commission', [
            ['Platform share now', $this->percent($rule['bps']) . ($rule['source'] === 'TUTOR_OVERRIDE' ? ' (override for this tutor)' : ' (platform default)')],
            ['Tutor share now', $this->percent(10000 - $rule['bps'])],
        ]);
        $blocks[] = self::form('commission', 'Set a platform share for this tutor', 'set_commission', [
            self::field('percent', 'Platform share (%)', '', 'text', ['help' => 'Empty removes the override and the platform default applies again. Existing sales keep the rate they were made at.']),
            self::field('note', 'Note', ''),
        ], 'Save', ['scope' => 'tutor', 'users_id' => $id]);
        $blocks[] = self::kv('balances', 'Wallet (' . $cur . ')', [
            ['Pending', self::money($bal['pending'], $cur)], ['Available', self::money($bal['available'], $cur)],
            ['Reserved', self::money($bal['reserved'], $cur)], ['Withdrawn', self::money($bal['withdrawn'], $cur)],
        ]);
        $videos = [];
        foreach ($this->c->catalog()->videosOfTutor($id, 50) as $r) {
            $videos[] = ['id' => (int) $r['video']['id'], 'title' => (string) $r['video']['title'], 'status' => self::badge((string) $r['publication_status'])];
        }
        $blocks[] = self::table('videos', 'Videos', ['id' => 'Id', 'title' => 'Title', 'status' => 'For sale'], $videos, 'No videos.');
        $pay = [];
        foreach ($this->c->payouts()->forTutor($id, 20) as $r) {
            $pay[] = ['id' => self::link('#' . (int) $r['id'], 'payout', ['payout_id' => (int) $r['id']]), 'amount' => self::money((int) $r['amount_minor'], (string) $r['currency']), 'status' => self::badge((string) $r['status']), 'requested' => (string) $r['requested_at']];
        }
        $blocks[] = self::table('payouts', 'Withdrawal requests', ['id' => 'Request', 'amount' => 'Amount', 'status' => 'Status', 'requested' => 'Requested (UTC)'], $pay, 'No withdrawal requests.');
        return [
            'title' => 'Tutor: ' . $t['display_name'],
            'facts' => ['users_id' => $id, 'status' => $status, 'platform_bps' => $rule['bps'], 'rule_source' => $rule['source'], 'pending_minor' => $bal['pending'], 'available_minor' => $bal['available'], 'reserved_minor' => $bal['reserved'], 'withdrawn_minor' => $bal['withdrawn']],
            'blocks' => $blocks,
        ];
    }

    protected function videos(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $status = $this->req->str('status', 12);
        $list = $this->c->catalog()->allProducts($status === '' ? null : $status, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $r) {
            $vid = (int) $r['videos_id'];
            $state = (string) $r['publication_status'];
            $buttons = [];
            if ($state !== 'PUBLISHED') {
                $buttons[] = self::button('Publish', 'admin_publish', ['videos_id' => $vid], 'success');
            }
            if ($state === 'PUBLISHED') {
                $buttons[] = self::button('Unpublish', 'admin_unpublish', ['videos_id' => $vid]);
            }
            if ($state !== 'ARCHIVED') {
                $buttons[] = self::button('Archive', 'admin_archive', ['videos_id' => $vid], 'danger');
            }
            $rows[] = [
                'id' => $vid,
                'title' => (string) ($r['video']['title'] ?? ''),
                'owner' => $this->userLink((int) $r['owner_users_id'], $this->c->gateway()->displayName((int) $r['owner_users_id'])),
                'state' => self::badge($state),
                'price' => (int) $r['is_free'] === 1 ? 'Free' : ($r['price_minor'] === null ? '-' : self::money((int) $r['price_minor'], (string) $r['currency'])),
                'tier' => $r['required_tier'] === null ? '' : (int) $r['required_tier'],
                'action' => $buttons[0] ?? '',
                'action2' => $buttons[1] ?? '',
            ];
        }
        return [
            'title' => 'Videos',
            'facts' => ['videos' => count($rows)],
            'blocks' => [
                self::filter('videos', [self::field('status', 'Status', $status, 'select', ['options' => ['' => 'Any', 'DRAFT' => 'Draft', 'PUBLISHED' => 'Published', 'ARCHIVED' => 'Archived']])]),
                self::table('videos', '', ['id' => 'Id', 'title' => 'Title', 'owner' => 'Tutor', 'state' => 'For sale', 'price' => 'Price', 'tier' => 'Tier', 'action' => '', 'action2' => ''], $rows, 'No videos have a sale policy yet.'),
                $this->pager('videos', ['status' => $status], $loaded),
            ],
        ];
    }

    protected function plans(): array
    {
        $editId = $this->req->int('id');
        $edit = $editId > 0 ? $this->c->catalog()->plan($editId) : null;
        $cur = $edit['currency'] ?? $this->currency();
        $rows = [];
        foreach ($this->c->catalog()->plans(false) as $pl) {
            $active = $pl['status'] === 'ACTIVE';
            $rows[] = [
                'code' => self::link((string) $pl['code'], 'plans', ['id' => (int) $pl['id']]), 'name' => (string) $pl['name'], 'tier' => (int) $pl['tier_level'],
                'price' => self::money((int) $pl['price_minor'], (string) $pl['currency']), 'term' => (string) $pl['billing_interval'], 'status' => self::badge((string) $pl['status']),
                'action' => self::button($active ? 'Deactivate' : 'Activate', 'set_plan_status', ['id' => (int) $pl['id'], 'status' => $active ? 'INACTIVE' : 'ACTIVE']),
            ];
        }
        $fields = [
            self::field('code', 'Code', $edit['code'] ?? '', 'text', ['required' => true, 'help' => 'Letters, digits, dash or underscore. Used in references.']),
            self::field('name', 'Name', $edit['name'] ?? '', 'text', ['required' => true]),
            self::field('description', 'What it includes', $edit['description'] ?? ''),
            self::field('tier_level', 'Tier level', $edit['tier_level'] ?? '1', 'text', ['required' => true, 'help' => '0 is the free Basic tier; paid plans use 1 or higher.']),
            self::field('price', 'Price (' . $cur . ')', $edit !== null ? Money::toMajor((int) $edit['price_minor'], $cur) : '', 'number', ['required' => true]),
            self::field('billing_interval', 'Term', $edit['billing_interval'] ?? 'MONTH', 'select', ['options' => ['MONTH' => '1 month', 'QUARTER' => '3 months', 'YEAR' => '1 year']]),
            self::field('status', 'Status', $edit['status'] ?? 'ACTIVE', 'select', ['options' => ['ACTIVE' => 'Active', 'INACTIVE' => 'Inactive']]),
            self::field('sort_order', 'Sort order', $edit['sort_order'] ?? '0'),
        ];
        return [
            'title' => 'Membership plans',
            'facts' => ['plans' => count($rows)],
            'blocks' => [
                self::table('plans', '', ['code' => 'Code', 'name' => 'Name', 'tier' => 'Tier', 'price' => 'Price', 'term' => 'Term', 'status' => 'Status', 'action' => ''], $rows, 'No plans yet.'),
                self::form('plan', $edit === null ? 'Create a plan' : 'Edit plan ' . $edit['code'], 'save_plan', $fields, $edit === null ? 'Create plan' : 'Save plan', $edit === null ? [] : ['id' => (int) $edit['id']]),
            ],
        ];
    }

    protected function orders(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $status = $this->req->str('status', 12);
        $q = $this->req->str('q', 20);
        $filters = [];
        if ($status !== '') {
            $filters['status'] = $status;
        }
        if ($q !== '') {
            $filters['q'] = $q;
        }
        $uid = $this->req->int('users_id');
        if ($uid > 0) {
            $filters['users_id'] = $uid;
        }
        $list = $this->c->orders()->search($filters, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $o) {
            $rows[] = [
                'order' => self::link((string) $o['order_no'], 'order', ['order_no' => (string) $o['order_no']]),
                'buyer' => self::link((string) $o['users_id'], 'member', ['users_id' => (int) $o['users_id']]),
                'items' => implode(', ', array_map(static function ($i) {
                    return (string) $i['title'];
                }, $o['items'])),
                'total' => self::money((int) $o['total_minor'], (string) $o['currency']),
                'status' => self::badge((string) $o['status']), 'provider' => (string) ($o['provider'] ?? ''), 'created' => (string) $o['created_at'],
            ];
        }
        return [
            'title' => 'Orders',
            'facts' => ['orders' => count($rows)],
            'blocks' => [
                self::filter('orders', [
                    self::field('status', 'Status', $status, 'select', ['options' => ['' => 'Any', 'PENDING' => 'Waiting for payment', 'PAID' => 'Paid', 'FAILED' => 'Failed', 'CANCELLED' => 'Cancelled', 'REFUNDED' => 'Refunded']]),
                    self::field('q', 'Order number', $q),
                ]),
                self::table('orders', '', ['order' => 'Order', 'buyer' => 'Member', 'items' => 'What', 'total' => 'Total', 'status' => 'Status', 'provider' => 'Provider', 'created' => 'Created (UTC)'], $rows, 'No orders found.'),
                $this->pager('orders', ['status' => $status, 'q' => $q], $loaded),
            ],
        ];
    }

    protected function order(): array
    {
        $order = $this->c->orders()->orderByNo(Validator::token($this->req->str('order_no', 20), 6, 20, 'order'));
        if ($order === null) {
            throw ServiceException::notFound('Order not found');
        }
        $cur = (string) $order['currency'];
        $trail = $this->c->reports()->orderTrail((int) $order['id']);
        $items = [];
        foreach ($order['items'] as $i) {
            $items[] = [
                'title' => (string) $i['title'], 'type' => (string) $i['item_type'],
                'tutor' => $i['tutor_users_id'] === null ? '' : $this->userLink((int) $i['tutor_users_id'], $this->c->gateway()->displayName((int) $i['tutor_users_id'])),
                'list' => self::money((int) $i['unit_price_minor'], $cur), 'final' => self::money((int) $i['final_minor'], $cur),
            ];
        }
        $pays = [];
        foreach ($trail['payments'] as $x) {
            $pays[] = ['id' => (int) $x['id'], 'kind' => (string) $x['kind'], 'provider' => (string) $x['provider'], 'txn' => (string) ($x['provider_txn_id'] ?? ''), 'amount' => self::money((int) $x['amount_minor'], (string) $x['currency']), 'status' => self::badge((string) $x['status']), 'failure' => (string) ($x['failure_code'] ?? ''), 'settled' => (string) ($x['settled_at'] ?? '')];
        }
        $events = [];
        foreach ($trail['events'] as $x) {
            $events[] = ['id' => (int) $x['id'], 'provider' => (string) $x['provider'], 'event' => (string) $x['provider_event_id'], 'type' => (string) $x['event_type'], 'outcome' => self::badge((string) $x['outcome']), 'detail' => (string) ($x['detail'] ?? ''), 'received' => (string) $x['received_at']];
        }
        $comm = [];
        foreach ($trail['commissions'] as $x) {
            $comm[] = ['item' => (string) $x['title'], 'tutor' => $this->userLink((int) $x['tutor_users_id'], $this->c->gateway()->displayName((int) $x['tutor_users_id'])), 'gross' => self::money((int) $x['gross_minor'], (string) $x['currency']), 'rate' => $this->percent((int) $x['platform_bps']), 'platform' => self::money((int) $x['platform_minor'], (string) $x['currency']), 'tutorShare' => self::money((int) $x['tutor_minor'], (string) $x['currency']), 'source' => (string) $x['rule_source'], 'status' => self::badge((string) $x['status'])];
        }
        $ledger = [];
        foreach ($trail['ledger'] as $x) {
            $ledger[] = ['key' => (string) $x['txn_key'], 'type' => (string) $x['entry_type'], 'lines' => $this->lines($x['lines'], (string) $x['currency']), 'when' => (string) $x['created_at']];
        }
        $blocks = [
            self::kv('order', '', [
                ['Order', $order['order_no']], ['Status', self::badge((string) $order['status'])], ['Member', self::link((string) $order['users_id'], 'member', ['users_id' => (int) $order['users_id']])],
                ['Total', self::money((int) $order['total_minor'], $cur)], ['Provider', (string) ($order['provider'] ?? '-')], ['Created (UTC)', (string) $order['created_at']], ['Paid (UTC)', (string) ($order['paid_at'] ?? '-')],
            ]),
            self::table('items', 'Items', ['title' => 'Item', 'type' => 'Type', 'tutor' => 'Tutor', 'list' => 'List price', 'final' => 'Charged'], $items),
            self::table('payments', 'Payments', ['id' => 'Id', 'kind' => 'Kind', 'provider' => 'Provider', 'txn' => 'Provider transaction', 'amount' => 'Amount', 'status' => 'Status', 'failure' => 'Failure', 'settled' => 'Settled (UTC)'], $pays, 'No payment attempts.'),
            self::table('events', 'Provider events', ['id' => 'Id', 'provider' => 'Provider', 'event' => 'Event id', 'type' => 'Type', 'outcome' => 'Outcome', 'detail' => 'Detail', 'received' => 'Received (UTC)'], $events, 'No provider events.'),
            self::table('commissions', 'Commission split', ['item' => 'Item', 'tutor' => 'Tutor', 'gross' => 'Gross', 'rate' => 'Platform rate', 'platform' => 'Platform', 'tutorShare' => 'Tutor', 'source' => 'Rule', 'status' => 'State'], $comm, 'No commission recorded.'),
            self::table('ledger', 'Ledger entries', ['key' => 'Key', 'type' => 'Type', 'lines' => 'Lines', 'when' => 'When (UTC)'], $ledger, 'No ledger entries.'),
        ];
        if ($order['status'] === 'PAID') {
            $blocks[] = self::form('refund', 'Refund this order in full', 'refund_order', [self::field('reason', 'Reason', '', 'text', ['required' => true])], 'Refund in full', ['order_no' => $order['order_no']], 'danger');
        }
        return [
            'title' => 'Order ' . $order['order_no'],
            'facts' => ['order_no' => $order['order_no'], 'status' => $order['status'], 'users_id' => (int) $order['users_id'], 'total_minor' => (int) $order['total_minor'], 'currency' => $cur, 'payments' => count($pays), 'events' => count($events), 'ledger_entries' => count($ledger)],
            'blocks' => $blocks,
        ];
    }

    protected function payments(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $outcome = $this->req->str('outcome', 10);
        $list = $this->c->payments()->recentEvents($outcome === '' ? null : $outcome, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $e) {
            $rows[] = ['id' => (int) $e['id'], 'provider' => (string) $e['provider'], 'event' => (string) $e['provider_event_id'], 'type' => (string) $e['event_type'], 'order' => (string) ($e['order_id'] ?? ''), 'outcome' => self::badge((string) $e['outcome']), 'detail' => (string) ($e['detail'] ?? ''), 'received' => (string) $e['received_at']];
        }
        return [
            'title' => 'Payment events',
            'facts' => ['events' => count($rows)],
            'blocks' => [
                self::filter('payments', [self::field('outcome', 'Outcome', $outcome, 'select', ['options' => ['' => 'Any', 'PROCESSED' => 'Processed', 'IGNORED' => 'Ignored', 'FAILED' => 'Failed']])]),
                self::table('events', '', ['id' => 'Id', 'provider' => 'Provider', 'event' => 'Event id', 'type' => 'Type', 'order' => 'Order id', 'outcome' => 'Outcome', 'detail' => 'Detail', 'received' => 'Received (UTC)'], $rows, 'No provider events yet.'),
                $this->pager('payments', ['outcome' => $outcome], $loaded),
            ],
        ];
    }

    protected function transactions(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $type = $this->req->str('entry_type', 20);
        $orderNo = $this->req->str('order_no', 20);
        $tutor = $this->req->int('tutor_users_id');
        $filters = [];
        if ($type !== '') {
            $filters['entry_type'] = $type;
        }
        if ($orderNo !== '') {
            $filters['order_no'] = $orderNo;
        }
        if ($tutor > 0) {
            $filters['tutor_users_id'] = $tutor;
        }
        $list = $this->c->reports()->transactions($filters, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $t) {
            $rows[] = [
                'id' => (int) $t['id'], 'key' => (string) $t['txn_key'], 'type' => (string) $t['entry_type'],
                'order' => $t['order_no'] === null ? '' : self::link((string) $t['order_no'], 'order', ['order_no' => (string) $t['order_no']]),
                'lines' => $this->lines($t['lines'], (string) $t['currency']), 'when' => (string) $t['created_at'],
            ];
        }
        return [
            'title' => 'Ledger',
            'facts' => ['transactions' => count($rows)],
            'blocks' => [
                self::filter('transactions', [
                    self::field('entry_type', 'Type', $type, 'select', ['options' => ['' => 'Any', 'SALE' => 'Sale', 'MATURITY' => 'Maturity', 'PAYOUT_RESERVE' => 'Payout reserve', 'PAYOUT_RELEASE' => 'Payout release', 'PAYOUT_COMPLETE' => 'Payout complete', 'REFUND' => 'Refund', 'ADJUSTMENT' => 'Adjustment']]),
                    self::field('order_no', 'Order', $orderNo),
                    self::field('tutor_users_id', 'Tutor id', $tutor > 0 ? (string) $tutor : ''),
                ]),
                self::table('transactions', '', ['id' => 'Id', 'key' => 'Key', 'type' => 'Type', 'order' => 'Order', 'lines' => 'Lines (minor units shown as decimals)', 'when' => 'When (UTC)'], $rows, 'No ledger transactions.'),
                $this->pager('transactions', ['entry_type' => $type, 'order_no' => $orderNo, 'tutor_users_id' => $tutor > 0 ? (string) $tutor : ''], $loaded),
            ],
        ];
    }

    protected function commissions(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $status = $this->req->str('status', 12);
        $tutor = $this->req->int('tutor_users_id');
        $filters = [];
        if ($status !== '') {
            $filters['status'] = $status;
        }
        if ($tutor > 0) {
            $filters['tutor_users_id'] = $tutor;
        }
        $list = $this->c->reports()->commissions($filters, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $r) {
            $cur = (string) $r['currency'];
            $rows[] = [
                'order' => self::link((string) $r['order_no'], 'order', ['order_no' => (string) $r['order_no']]), 'item' => (string) $r['title'],
                'tutor' => self::link((string) $r['tutor_users_id'], 'tutor', ['users_id' => (int) $r['tutor_users_id']]),
                'gross' => self::money((int) $r['gross_minor'], $cur), 'rate' => $this->percent((int) $r['platform_bps']),
                'platform' => self::money((int) $r['platform_minor'], $cur), 'tutorShare' => self::money((int) $r['tutor_minor'], $cur),
                'rule' => (string) $r['rule_source'], 'status' => self::badge((string) $r['status']), 'available' => (string) ($r['available_at'] ?? ''),
            ];
        }
        $rules = [];
        foreach ($this->c->commissions()->history($tutor > 0 ? $tutor : null) as $r) {
            $rules[] = ['id' => (int) $r['id'], 'scope' => (string) $r['scope'], 'tutor' => (int) $r['tutor_users_id'] > 0 ? (int) $r['tutor_users_id'] : '', 'platform' => $r['platform_bps'] === null ? 'removed' : $this->percent((int) $r['platform_bps']), 'from' => (string) $r['effective_from'], 'note' => (string) ($r['note'] ?? '')];
        }
        return [
            'title' => 'Commissions',
            'facts' => ['commissions' => count($rows), 'rules' => count($rules)],
            'blocks' => [
                self::filter('commissions', [
                    self::field('status', 'State', $status, 'select', ['options' => ['' => 'Any', 'PENDING' => 'Pending', 'AVAILABLE' => 'Available', 'REVERSED' => 'Reversed']]),
                    self::field('tutor_users_id', 'Tutor id', $tutor > 0 ? (string) $tutor : ''),
                ]),
                self::table('commissions', '', ['order' => 'Order', 'item' => 'Item', 'tutor' => 'Tutor', 'gross' => 'Gross', 'rate' => 'Platform rate', 'platform' => 'Platform', 'tutorShare' => 'Tutor', 'rule' => 'Rule', 'status' => 'State', 'available' => 'Available from (UTC)'], $rows, 'No commissions found.'),
                $this->pager('commissions', ['status' => $status, 'tutor_users_id' => $tutor > 0 ? (string) $tutor : ''], $loaded),
                self::table('rules', 'Commission rules (newest first)', ['id' => 'Id', 'scope' => 'Scope', 'tutor' => 'Tutor', 'platform' => 'Platform share', 'from' => 'Effective from (UTC)', 'note' => 'Note'], $rules, 'No rules.'),
            ],
        ];
    }

    protected function payouts(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $status = $this->req->str('status', 12);
        $list = $this->c->payouts()->queue($this->actor, $status === '' ? null : $status, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $r) {
            $rows[] = [
                'id' => self::link('#' . (int) $r['id'], 'payout', ['payout_id' => (int) $r['id']]),
                'tutor' => self::link((string) ($r['display_name'] ?? $r['tutor_users_id']), 'tutor', ['users_id' => (int) $r['tutor_users_id']]),
                'amount' => self::money((int) $r['amount_minor'], (string) $r['currency']), 'status' => self::badge((string) $r['status']),
                'requested' => (string) $r['requested_at'], 'note' => (string) ($r['admin_note'] ?? ''), 'reference' => (string) ($r['payment_reference'] ?? ''),
            ];
        }
        return [
            'title' => 'Withdrawal requests',
            'facts' => ['payouts' => count($rows), 'status' => $status],
            'blocks' => [
                self::filter('payouts', [self::field('status', 'Status', $status, 'select', ['options' => ['' => 'Any', 'REQUESTED' => 'Requested', 'APPROVED' => 'Approved', 'PROCESSING' => 'Processing', 'COMPLETED' => 'Completed', 'REJECTED' => 'Rejected', 'FAILED' => 'Failed']])]),
                self::table('payouts', '', ['id' => 'Request', 'tutor' => 'Tutor', 'amount' => 'Amount', 'status' => 'Status', 'requested' => 'Requested (UTC)', 'note' => 'Note', 'reference' => 'Payment reference'], $rows, 'No withdrawal requests.'),
                $this->pager('payouts', ['status' => $status], $loaded),
            ],
        ];
    }

    protected function payout(): array
    {
        $id = $this->req->int('payout_id');
        $p = $this->c->payouts()->get($this->actor, $id);
        $cur = (string) $p['currency'];
        $status = (string) $p['status'];
        $own = (int) $p['tutor_users_id'] === $this->req->usersId;
        $fixed = ['payout_id' => (int) $p['id']];
        $note = [self::field('note', 'Note', '')];
        $noteRequired = [self::field('note', 'Reason (shown to the tutor)', '', 'text', ['required' => true])];
        $blocks = [self::kv('payout', '', [
            ['Request', '#' . (int) $p['id']], ['Tutor', $this->userLink((int) $p['tutor_users_id'], $this->c->gateway()->displayName((int) $p['tutor_users_id']))],
            ['Amount', self::money((int) $p['amount_minor'], $cur)], ['Status', self::badge($status)],
            ['Requested (UTC)', (string) $p['requested_at']], ['Reviewed (UTC)', (string) ($p['reviewed_at'] ?? '-')], ['Note', (string) ($p['admin_note'] ?? '')],
            ['Payment reference', (string) ($p['payment_reference'] ?? '')], ['Completed (UTC)', (string) ($p['completed_at'] ?? '-')],
            ['Pay to (instructions at the time of the request)', (string) ($p['instructions'] ?? '')],
        ])];
        if ($own) {
            $blocks[] = self::notice('warning', 'This is your own withdrawal request. Another administrator has to review it.');
        } elseif ($status === 'REQUESTED') {
            $blocks[] = self::form('approve', '', 'payout_approve', $note, 'Approve', $fixed, 'success');
            $blocks[] = self::form('reject', '', 'payout_reject', $noteRequired, 'Reject and release the money', $fixed, 'danger');
        } elseif ($status === 'APPROVED') {
            $blocks[] = self::form('processing', '', 'payout_processing', $note, 'Mark as being paid', $fixed, 'default');
            $blocks[] = self::form('complete', '', 'payout_complete', [self::field('reference', 'Payment reference (bank or FPS reference)', '', 'text', ['required' => true]), self::field('note', 'Note', '')], 'Record payment', $fixed, 'success');
            $blocks[] = self::form('reject', '', 'payout_reject', $noteRequired, 'Reject and release the money', $fixed, 'danger');
        } elseif ($status === 'PROCESSING') {
            $blocks[] = self::form('complete', '', 'payout_complete', [self::field('reference', 'Payment reference (bank or FPS reference)', '', 'text', ['required' => true]), self::field('note', 'Note', '')], 'Record payment', $fixed, 'success');
            $blocks[] = self::form('fail', '', 'payout_fail', $noteRequired, 'The payment failed: release the money', $fixed, 'danger');
        }
        return [
            'title' => 'Withdrawal request #' . (int) $p['id'],
            'facts' => ['payout_id' => (int) $p['id'], 'tutor_users_id' => (int) $p['tutor_users_id'], 'status' => $status, 'amount_minor' => (int) $p['amount_minor'], 'currency' => $cur, 'own' => $own],
            'blocks' => $blocks,
        ];
    }

    protected function referrals(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $q = $this->req->str('q', 80);
        $stats = $this->c->referrals()->stats($this->actor);
        $list = $this->c->referrals()->search($this->actor, $q === '' ? null : $q, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $r) {
            $rows[] = ['referrer' => $this->userLink((int) $r['referrer_users_id'], (string) $r['referrer_name']), 'referred' => $this->userLink((int) $r['referred_users_id'], (string) $r['referred_name']), 'code' => (string) $r['code'], 'source' => (string) $r['source'], 'since' => (string) $r['created_at']];
        }
        $top = [];
        foreach ($stats['top_referrers'] as $t) {
            $top[] = ['member' => $this->userLink($t['users_id'], (string) $t['display_name']), 'referred' => $t['referred']];
        }
        return [
            'title' => 'Referrals',
            'facts' => ['total' => $stats['total'], 'signup' => $stats['by_source']['SIGNUP'], 'portal' => $stats['by_source']['PORTAL'], 'listed' => count($rows)],
            'blocks' => [
                self::kv('stats', 'Totals', [['Referral relationships', $stats['total']], ['Made at sign-up', $stats['by_source']['SIGNUP']], ['Entered later in the portal', $stats['by_source']['PORTAL']], ['Referral commissions', 'Disabled (not part of Phase 1)']]),
                self::table('top', 'Top referrers', ['member' => 'Member', 'referred' => 'Members referred'], $top, 'No referrals yet.'),
                self::filter('referrals', [self::field('q', 'Member id, name, e-mail or referral code', $q)]),
                self::table('referrals', '', ['referrer' => 'Referrer', 'referred' => 'Referred member', 'code' => 'Code', 'source' => 'Source', 'since' => 'Since (UTC)'], $rows, 'No referral relationships found.'),
                $this->pager('referrals', ['q' => $q], $loaded),
            ],
        ];
    }

    protected function settings(): array
    {
        $s = $this->c->settings();
        $fields = [];
        foreach (self::EDITABLE_SETTINGS as $key => $def) {
            $fields[] = self::field('s_' . str_replace('.', '_', $key), $def[0], $s->get($key), 'text', $def[1] === '' ? [] : ['help' => $def[1]]);
        }
        $rule = $this->c->commissions()->ruleFor(null, $this->c->clock()->now());
        return [
            'title' => 'Settings',
            'facts' => ['currency' => $s->get(Settings::CURRENCY), 'hold_days' => $s->getInt(Settings::HOLD_DAYS), 'payout_min_minor' => $s->getInt(Settings::PAYOUT_MIN), 'payout_max_open' => $s->getInt(Settings::PAYOUT_MAX_OPEN), 'order_ttl_minutes' => $s->getInt(Settings::ORDER_TTL), 'default_platform_bps' => $rule['bps']],
            'blocks' => [
                self::kv('fixed', 'Fixed at installation', [['Currency', $s->get(Settings::CURRENCY)], ['Referral commissions', 'Disabled']]),
                self::form('settings', 'Business rules', 'save_settings', $fields, 'Save settings'),
                self::kv('commission', 'Default commission', [['Platform share', $this->percent($rule['bps'])], ['Tutor share', $this->percent(10000 - $rule['bps'])]]),
                self::form('commission', 'Change the default platform share', 'set_commission', [
                    self::field('percent', 'Platform share (%)', '', 'text', ['required' => true, 'help' => 'Applies to sales made from now on. Tutors with their own override keep it. Existing sales keep the rate they were made at.']),
                    self::field('note', 'Note', ''),
                ], 'Change default', ['scope' => 'default']),
            ],
        ];
    }

    protected function reconciliation(): array
    {
        $r = $this->c->reconciliation()->run();
        $rows = [];
        foreach ($r['checks'] as $check) {
            $rows[] = ['check' => (string) $check['name'], 'result' => self::badge($check['ok'] ? 'OK' : 'FAILED', $check['ok'] ? 'success' : 'danger'), 'detail' => (string) $check['detail']];
        }
        return [
            'title' => 'Reconciliation',
            'facts' => ['ok' => $r['ok'], 'checks' => count($rows), 'failed' => count(array_filter($r['checks'], static function ($c) {
                return !$c['ok'];
            })), 'generated_at' => $r['generated_at']],
            'blocks' => [
                self::notice($r['ok'] ? 'success' : 'danger', $r['ok'] ? 'Every check passed.' : 'At least one check failed. Do not approve payouts until this is explained.'),
                self::table('checks', 'Checks (' . $r['generated_at'] . ')', ['check' => 'Check', 'result' => 'Result', 'detail' => 'Detail'], $rows),
            ],
        ];
    }

    protected function audit(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $action = $this->req->str('action', 64);
        $type = $this->req->str('entity_type', 32);
        $entity = $this->req->str('entity', 64);
        $list = $this->c->audit()->search($action, $type, $entity, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $a) {
            $rows[] = [
                'id' => (int) $a['id'], 'when' => (string) $a['created_at'], 'actor' => ($a['actor_users_id'] === null ? '-' : '#' . (int) $a['actor_users_id']) . ' (' . $a['actor_role'] . ')',
                'action' => (string) $a['action'], 'entity' => $a['entity_type'] . ' ' . $a['entity_id'], 'details' => mb_substr((string) ($a['details'] ?? ''), 0, 300, 'UTF-8'), 'ip' => (string) ($a['ip'] ?? ''),
            ];
        }
        return [
            'title' => 'Audit log',
            'facts' => ['entries' => count($rows)],
            'blocks' => [
                self::filter('audit', [self::field('action', 'Action', $action), self::field('entity_type', 'Entity type', $type), self::field('entity', 'Entity id', $entity)]),
                self::table('audit', '', ['id' => 'Id', 'when' => 'When (UTC)', 'actor' => 'Actor', 'action' => 'Action', 'entity' => 'Entity', 'details' => 'Details', 'ip' => 'IP'], $rows, 'No entries.'),
                $this->pager('audit', ['action' => $action, 'entity_type' => $type, 'entity' => $entity], $loaded),
            ],
        ];
    }

    // ----------------------------------------------------------------------------- actions ----

    protected function createTutor(): array
    {
        $uid = $this->req->int('users_id');
        $row = $this->c->tutors()->adminCreate($this->actor, $uid, $this->req->str('display_name', 80), $this->orNull($this->req->str('bio', 4000)), $this->orNull($this->req->str('payout_instructions', 2000)));
        return $this->tutorDone('created', $uid, $row);
    }

    protected function approveTutor(): array
    {
        $uid = $this->req->int('users_id');
        return $this->tutorDone('done', $uid, $this->c->tutors()->approve($this->actor, $uid, $this->orNull($this->req->str('note', 255))));
    }

    protected function rejectTutor(): array
    {
        $uid = $this->req->int('users_id');
        return $this->tutorDone('done', $uid, $this->c->tutors()->reject($this->actor, $uid, $this->orNull($this->req->str('note', 255))));
    }

    protected function suspendTutor(): array
    {
        $uid = $this->req->int('users_id');
        return $this->tutorDone('done', $uid, $this->c->tutors()->suspend($this->actor, $uid, $this->orNull($this->req->str('note', 255))));
    }

    protected function reactivateTutor(): array
    {
        $uid = $this->req->int('users_id');
        return $this->tutorDone('done', $uid, $this->c->tutors()->reactivate($this->actor, $uid, $this->orNull($this->req->str('note', 255))));
    }

    protected function setCommission(): array
    {
        $scope = $this->req->str('scope', 10);
        $percent = $this->req->str('percent', 7);
        $note = $this->orNull($this->req->str('note', 255));
        if ($scope === 'default') {
            $this->c->commissions()->setDefault(Money::parsePercent($percent), $note, $this->actor);
            return ['notice' => 'saved', 'page' => 'settings'];
        }
        if ($scope === 'tutor') {
            $uid = $this->req->int('users_id');
            $this->c->commissions()->setTutorOverride($uid, $percent === '' ? null : Money::parsePercent($percent), $note, $this->actor);
            return ['notice' => 'saved', 'page' => 'tutor', 'params' => ['users_id' => $uid]];
        }
        throw ServiceException::validation('Unknown commission scope');
    }

    protected function savePlan(): array
    {
        $cur = $this->currency();
        $plan = $this->c->catalog()->savePlan($this->actor, [
            'id' => $this->req->str('id', 18), 'code' => $this->req->str('code', 32), 'name' => $this->req->str('name', 80), 'description' => $this->req->str('description', 255),
            'tier_level' => $this->req->str('tier_level', 4), 'price_minor' => Money::parseMajor($this->req->str('price', 20), $cur), 'currency' => $cur,
            'billing_interval' => $this->req->str('billing_interval', 10), 'status' => $this->req->str('status', 10), 'sort_order' => $this->req->str('sort_order', 6) === '' ? 0 : $this->req->str('sort_order', 6),
        ]);
        return ['notice' => 'saved', 'page' => 'plans', 'data' => ['plan_id' => (int) $plan['id'], 'code' => $plan['code']]];
    }

    protected function setPlanStatus(): array
    {
        $plan = $this->c->catalog()->setPlanStatus($this->actor, $this->req->int('id'), $this->req->str('status', 10));
        return ['notice' => 'saved', 'page' => 'plans', 'data' => ['plan_id' => (int) $plan['id'], 'status' => $plan['status']]];
    }

    protected function adminPublish(): array
    {
        $r = $this->c->catalog()->publish($this->actor, $this->req->int('videos_id'));
        return ['notice' => 'published', 'page' => 'videos', 'data' => ['videos_id' => (int) $r['videos_id'], 'publication_status' => $r['publication_status']]];
    }

    protected function adminUnpublish(): array
    {
        $r = $this->c->catalog()->unpublish($this->actor, $this->req->int('videos_id'));
        return ['notice' => 'unpublished', 'page' => 'videos', 'data' => ['videos_id' => (int) $r['videos_id'], 'publication_status' => $r['publication_status']]];
    }

    protected function adminArchive(): array
    {
        $r = $this->c->catalog()->archive($this->actor, $this->req->int('videos_id'));
        return ['notice' => 'done', 'page' => 'videos', 'data' => ['videos_id' => (int) $r['videos_id'], 'publication_status' => $r['publication_status']]];
    }

    protected function grantAccess(): array
    {
        $uid = $this->req->int('users_id');
        $days = $this->req->str('days', 5);
        $id = $this->c->entitlements()->adminGrant($this->actor, $uid, $this->req->int('videos_id'), $days === '' ? null : Validator::intRange($days, 1, 3650, 'days'), $this->orNull($this->req->str('reason', 200)));
        return ['notice' => 'done', 'page' => 'member', 'params' => ['users_id' => $uid], 'data' => ['entitlement_id' => $id]];
    }

    protected function revokeAccess(): array
    {
        $uid = $this->req->int('users_id');
        $reason = $this->req->str('reason', 40);
        $this->c->entitlements()->revoke($this->actor, $this->req->int('entitlement_id'), $reason === '' ? 'revoked by administrator' : $reason);
        return ['notice' => 'done', 'page' => 'member', 'params' => ['users_id' => $uid]];
    }

    protected function refundOrder(): array
    {
        $order = $this->c->orders()->orderByNo(Validator::token($this->req->str('order_no', 20), 6, 20, 'order'));
        if ($order === null) {
            throw ServiceException::notFound('Order not found');
        }
        $res = $this->c->payments()->refund($this->actor, (int) $order['id'], $this->req->str('reason', 200));
        return ['notice' => 'done', 'page' => 'order', 'params' => ['order_no' => $order['order_no']], 'data' => ['order_no' => $order['order_no'], 'refund_status' => $res['status']]];
    }

    protected function payoutApprove(): array
    {
        return $this->payoutDone($this->c->payouts()->approve($this->actor, $this->req->int('payout_id'), $this->orNull($this->req->str('note', 255))));
    }

    protected function payoutReject(): array
    {
        return $this->payoutDone($this->c->payouts()->reject($this->actor, $this->req->int('payout_id'), $this->req->str('note', 255)));
    }

    protected function payoutProcessing(): array
    {
        return $this->payoutDone($this->c->payouts()->startProcessing($this->actor, $this->req->int('payout_id'), $this->orNull($this->req->str('note', 255))));
    }

    protected function payoutComplete(): array
    {
        return $this->payoutDone($this->c->payouts()->complete($this->actor, $this->req->int('payout_id'), $this->req->str('reference', 120), $this->orNull($this->req->str('note', 255))));
    }

    protected function payoutFail(): array
    {
        return $this->payoutDone($this->c->payouts()->fail($this->actor, $this->req->int('payout_id'), $this->req->str('note', 255)));
    }

    protected function saveSettings(): array
    {
        $changed = [];
        $this->c->db()->transaction(function () use (&$changed) {
            $settings = $this->c->settings();
            foreach (array_keys(self::EDITABLE_SETTINGS) as $key) {
                $raw = $this->req->str('s_' . str_replace('.', '_', $key), 12);
                if ($raw !== '' && $raw !== $settings->get($key)) {
                    $settings->set($key, $raw, $this->actor, $this->c->audit());
                    $changed[] = $key;
                }
            }
        });
        return ['notice' => 'saved', 'page' => 'settings', 'data' => ['changed' => $changed]];
    }

    protected function runMaintenance(): array
    {
        $r = $this->c->maintenance()->minute();
        return ['notice' => 'done', 'page' => 'dashboard', 'data' => ['matured' => $r['matured'], 'expired' => $r['expired'], 'purged' => $r['purged'], 'errors' => $r['errors']]];
    }

    protected function grantAdmin(): array
    {
        $uid = $this->req->int('users_id');
        $this->c->roles()->grantAdmin(Validator::id($uid, 'member'), $this->actor);
        return ['notice' => 'done', 'page' => 'member', 'params' => ['users_id' => $uid]];
    }

    protected function revokeAdmin(): array
    {
        $uid = $this->req->int('users_id');
        if ($uid === $this->req->usersId) {
            throw ServiceException::forbidden('You cannot remove your own administrator role');
        }
        $this->c->roles()->revokeAdmin(Validator::id($uid, 'member'), $this->actor);
        return ['notice' => 'done', 'page' => 'member', 'params' => ['users_id' => $uid]];
    }

    // --------------------------------------------------------------------------- internals ----

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function tutorDone(string $notice, int $uid, array $row): array
    {
        return ['notice' => $notice, 'page' => 'tutor', 'params' => ['users_id' => $uid], 'data' => ['users_id' => $uid, 'status' => $row['status']]];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function payoutDone(array $row): array
    {
        return ['notice' => 'done', 'page' => 'payout', 'params' => ['payout_id' => (int) $row['id']], 'data' => ['payout_id' => (int) $row['id'], 'status' => $row['status']]];
    }

    private function orNull(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /** @return array<string,mixed> link to the member page */
    private function userLink(int $usersId, string $name)
    {
        return self::link($name !== '' ? $name : '#' . $usersId, 'member', ['users_id' => $usersId]);
    }

    /** "TUTOR_PENDING #3 +70.00; PLATFORM_REVENUE +30.00; EXTERNAL -100.00" @param array<int,array<string,mixed>> $lines */
    private function lines(array $lines, string $currency): string
    {
        $parts = [];
        foreach ($lines as $l) {
            $amount = (int) $l['amount'];
            $parts[] = $l['account_type'] . ((int) $l['owner_users_id'] > 0 ? ' #' . (int) $l['owner_users_id'] : '') . ' ' . ($amount > 0 ? '+' : '') . Money::toMajor($amount, $currency);
        }
        return implode('; ', $parts);
    }
}
