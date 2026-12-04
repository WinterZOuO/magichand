<?php

namespace MagicBusiness\Controllers\Portal;

use MagicBusiness\Services\Money;
use MagicBusiness\Services\Roles;
use MagicBusiness\Services\ServiceException;
use MagicBusiness\Services\Settings;

/**
 * Tutor portal. Gate: a tutor role (active, or suspended = read-only). Every query is scoped to the session user's own id;
 * no tutor id or owner id is ever read from the request, and a video id from the request is checked against its owner here
 * as well as in the services. Buyers' identities are never shown.
 */
final class TutorPortal extends Portal
{
    private const VIDEO_STATUS = ['a' => 'Ready'];

    public function name(): string
    {
        return 'tutor';
    }

    protected function allows(Roles $roles): bool
    {
        return $roles->tutorStatus !== null;
    }

    /** A suspended tutor can look at everything but change nothing. */
    protected function beforeAction(string $action): void
    {
        if ($this->roles->isSuspendedTutor()) {
            throw ServiceException::forbidden('Your tutor account is suspended, so changes are not possible. Contact the administrators.');
        }
    }

    protected function pages(): array
    {
        return [
            'dashboard' => ['dashboard', 'Dashboard', true],
            'videos' => ['videos', 'My videos', true],
            'video' => ['video', 'Video', false],
            'sales' => ['sales', 'Sales', true],
            'earnings' => ['earnings', 'Earnings', true],
            'wallet' => ['wallet', 'Wallet', true],
            'payouts' => ['payouts', 'Withdrawals', true],
            'profile' => ['profile', 'Profile', true],
        ];
    }

    protected function actions(): array
    {
        return [
            'save_profile' => ['saveProfile', null],
            'save_policy' => ['savePolicy', null],
            'publish' => ['publish', null],
            'unpublish' => ['unpublish', null],
            'request_payout' => ['requestPayout', ['payout', 5, 3600]],
            'cancel_payout' => ['cancelPayout', null],
        ];
    }

    // ------------------------------------------------------------------------------- pages ----

    protected function dashboard(): array
    {
        $uid = $this->req->usersId;
        $cur = $this->currency();
        $d = $this->c->reports()->tutorDashboard($uid, $cur);
        $b = $d['balances'];
        $rule = $this->c->commissions()->ruleFor($uid, $this->c->clock()->now());
        $blocks = [];
        if ($this->roles->isSuspendedTutor()) {
            $blocks[] = self::notice('warning', 'Your tutor account is suspended. You can look at your records but not change anything. Contact the administrators.');
        }
        $blocks[] = self::kv('balances', 'Your balance', [
            ['Pending (still in the hold period)', self::money($b['pending'], $cur)],
            ['Available to withdraw', self::money($b['available'], $cur)],
            ['Reserved by withdrawal requests', self::money($b['reserved'], $cur)],
            ['Withdrawn so far', self::money($b['withdrawn'], $cur)],
        ]);
        $blocks[] = self::kv('summary', 'Summary', [
            ['Published videos', $d['videos']['PUBLISHED']],
            ['Draft videos', $d['videos']['DRAFT']],
            ['Videos sold', $d['sales_count']],
            ['Sales (gross)', self::money($d['sales_gross_minor'], $cur)],
            ['Your earnings so far', self::money($d['earned_minor'], $cur)],
            ['Earnings reversed by refunds', self::money($d['refunded_minor'], $cur)],
            ['Platform share on your sales', $this->percent($rule['bps'])],
            ['Open withdrawal requests', $d['payouts']['REQUESTED'] + $d['payouts']['APPROVED'] + $d['payouts']['PROCESSING']],
        ]);
        return [
            'title' => 'Tutor dashboard',
            'facts' => [
                'currency' => $cur, 'status' => $this->roles->tutorStatus, 'videos_published' => $d['videos']['PUBLISHED'], 'videos_draft' => $d['videos']['DRAFT'],
                'sales_count' => $d['sales_count'], 'sales_gross_minor' => $d['sales_gross_minor'], 'earned_minor' => $d['earned_minor'], 'refunded_minor' => $d['refunded_minor'],
                'pending_minor' => $b['pending'], 'available_minor' => $b['available'], 'reserved_minor' => $b['reserved'], 'withdrawn_minor' => $b['withdrawn'],
                'platform_bps' => $rule['bps'],
            ],
            'blocks' => $blocks,
        ];
    }

    protected function videos(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $list = $this->c->catalog()->videosOfTutor($this->req->usersId, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $r) {
            $v = $r['video'];
            $pr = $r['product'];
            $rows[] = [
                'title' => self::link((string) ($v['title'] !== '' ? $v['title'] : 'Video #' . (int) $v['id']), 'video', ['videos_id' => (int) $v['id']]),
                'avideo' => $this->videoStatus((string) $v['status']),
                'sale' => self::badge((string) $r['publication_status'], $r['publication_status'] === 'NONE' ? 'default' : null),
                'price' => $pr === null ? '-' : $this->priceCell($pr),
            ];
        }
        return [
            'title' => 'My videos',
            'facts' => ['videos' => count($rows)],
            'blocks' => [
                self::notice('info', 'Upload videos with the AVideo uploader (use an MP4 format), then open a video here to set its price and publish it.'),
                self::table('videos', '', ['title' => 'Video', 'avideo' => 'File', 'sale' => 'For sale', 'price' => 'Price'], $rows, 'You have no videos yet.'),
                $this->pager('videos', [], $loaded),
            ],
        ];
    }

    protected function video(): array
    {
        $video = $this->ownVideo($this->req->int('videos_id'));
        $id = (int) $video['id'];
        $pr = $this->c->catalog()->product($id);
        $cur = $pr['currency'] ?? $this->currency();
        $state = $pr['publication_status'] ?? 'NONE';
        $hasMp4 = $this->c->gateway()->hasProgressiveMp4($video);
        $blocks = [self::kv('video', '', [
            ['Title', $video['title']], ['Video id', $id], ['File', $this->videoStatus((string) $video['status'])],
            ['MP4 file available', $hasMp4 ? 'Yes' : 'No (re-encode with an MP4 format)'],
            ['For sale', self::badge($state, $state === 'NONE' ? 'default' : null)],
            ['Published (UTC)', (string) ($pr['published_at'] ?? '-')],
        ])];
        $blocks[] = self::form('policy', 'Sale policy', 'save_policy', [
            self::field('is_free', 'Free for every signed-in member', $pr !== null && (int) $pr['is_free'] === 1, 'checkbox'),
            self::field('price', 'Price (' . $cur . ')', $pr !== null && $pr['price_minor'] !== null ? Money::toMajor((int) $pr['price_minor'], $cur) : '', 'number', ['help' => 'Leave empty if the video is only for members of a tier.']),
            self::field('purchase_type', 'Access after buying', $pr['purchase_type'] ?? 'PERMANENT', 'select', ['options' => ['PERMANENT' => 'Permanent', 'TIME_LIMITED' => 'For a number of days']]),
            self::field('access_days', 'Days of access (time-limited only)', $pr['access_days'] ?? ''),
            self::field('required_tier', 'Membership tier that includes this video (optional)', $pr['required_tier'] ?? '', 'text', ['help' => 'Members of this tier or higher can watch without buying.']),
        ], 'Save policy', ['videos_id' => $id]);
        if ($pr !== null && $state === 'PUBLISHED') {
            $blocks[] = self::form('unpublish', '', 'unpublish', [], 'Take off sale', ['videos_id' => $id], 'default');
        } elseif ($pr !== null && $state !== 'ARCHIVED') {
            $blocks[] = self::form('publish', '', 'publish', [], 'Publish', ['videos_id' => $id], 'success');
        } elseif ($state === 'ARCHIVED') {
            $blocks[] = self::notice('warning', 'An administrator took this video off sale. Ask them to restore it.');
        } else {
            $blocks[] = self::notice('info', 'Save the sale policy first, then you can publish.');
        }
        return [
            'title' => 'Video: ' . ($video['title'] !== '' ? $video['title'] : '#' . $id),
            'facts' => [
                'videos_id' => $id, 'publication_status' => $state, 'has_mp4' => $hasMp4, 'is_free' => $pr !== null && (int) $pr['is_free'] === 1,
                'price_minor' => $pr !== null && $pr['price_minor'] !== null ? (int) $pr['price_minor'] : null, 'currency' => $cur,
                'purchase_type' => $pr['purchase_type'] ?? null, 'access_days' => $pr !== null && $pr['access_days'] !== null ? (int) $pr['access_days'] : null,
                'required_tier' => $pr !== null && $pr['required_tier'] !== null ? (int) $pr['required_tier'] : null,
            ],
            'blocks' => $blocks,
        ];
    }

    protected function sales(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $cur = $this->currency();
        $list = $this->c->reports()->tutorSales($this->req->usersId, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $r) {
            $rows[] = [
                'order' => (string) $r['order_no'],
                'item' => (string) $r['title'],
                'gross' => self::money((int) $r['final_minor'], (string) $r['currency']),
                'platform' => $r['platform_minor'] === null ? '-' : self::money((int) $r['platform_minor'], (string) $r['currency']),
                'yours' => $r['tutor_minor'] === null ? '-' : self::money((int) $r['tutor_minor'], (string) $r['currency']),
                'status' => self::badge((string) $r['order_status']),
                'paid' => (string) ($r['paid_at'] ?? ''),
            ];
        }
        return [
            'title' => 'Sales',
            'facts' => ['sales' => count($rows), 'currency' => $cur],
            'blocks' => [
                self::table('sales', '', ['order' => 'Order', 'item' => 'Item', 'gross' => 'Price paid', 'platform' => 'Platform share', 'yours' => 'Your share', 'status' => 'Order', 'paid' => 'Paid (UTC)'], $rows, 'No sales yet.'),
                $this->pager('sales', [], $loaded),
            ],
        ];
    }

    protected function earnings(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $list = $this->c->reports()->tutorCommissions($this->req->usersId, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $r) {
            $cur = (string) $r['currency'];
            $rows[] = [
                'order' => (string) $r['order_no'],
                'item' => (string) $r['title'],
                'gross' => self::money((int) $r['gross_minor'], $cur),
                'rate' => $this->percent((int) $r['platform_bps']),
                'platform' => self::money((int) $r['platform_minor'], $cur),
                'yours' => self::money((int) $r['tutor_minor'], $cur),
                'status' => self::badge((string) $r['status']),
                'available' => (string) ($r['available_at'] ?? ''),
            ];
        }
        return [
            'title' => 'Earnings',
            'facts' => ['commissions' => count($rows)],
            'blocks' => [
                self::notice('info', 'Earnings are pending for a hold period after each sale, then become available to withdraw. A refund reverses the earning.'),
                self::table('commissions', '', ['order' => 'Order', 'item' => 'Item', 'gross' => 'Price paid', 'rate' => 'Platform rate', 'platform' => 'Platform share', 'yours' => 'Your share', 'status' => 'State', 'available' => 'Available from (UTC)'], $rows, 'No earnings yet.'),
                $this->pager('earnings', [], $loaded),
            ],
        ];
    }

    protected function wallet(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $uid = $this->req->usersId;
        $cur = $this->currency();
        $b = $this->c->ledger()->tutorBalances($uid, $cur);
        $list = $this->c->ledger()->statement($uid, $cur, $limit + 1, $offset);
        $loaded = count($list);
        $names = ['TUTOR_PENDING' => 'Pending', 'TUTOR_AVAILABLE' => 'Available', 'TUTOR_RESERVED' => 'Reserved', 'TUTOR_WITHDRAWN' => 'Withdrawn'];
        $entry = ['SALE' => 'Sale', 'MATURITY' => 'Hold period ended', 'PAYOUT_RESERVE' => 'Withdrawal requested', 'PAYOUT_RELEASE' => 'Withdrawal cancelled or rejected', 'PAYOUT_COMPLETE' => 'Withdrawal paid', 'REFUND' => 'Refund', 'ADJUSTMENT' => 'Adjustment'];
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $l) {
            $rows[] = [
                'when' => (string) $l['created_at'],
                'what' => $entry[$l['entry_type']] ?? (string) $l['entry_type'],
                'account' => $names[$l['account_type']] ?? (string) $l['account_type'],
                'amount' => self::money((int) $l['amount'], $cur),
            ];
        }
        return [
            'title' => 'Wallet',
            'facts' => ['currency' => $cur, 'pending_minor' => $b['pending'], 'available_minor' => $b['available'], 'reserved_minor' => $b['reserved'], 'withdrawn_minor' => $b['withdrawn'], 'lines' => count($rows)],
            'blocks' => [
                self::kv('balances', 'Balances', [
                    ['Pending', self::money($b['pending'], $cur)], ['Available', self::money($b['available'], $cur)],
                    ['Reserved', self::money($b['reserved'], $cur)], ['Withdrawn', self::money($b['withdrawn'], $cur)],
                ]),
                self::table('statement', 'Statement', ['when' => 'When (UTC)', 'what' => 'What', 'account' => 'Balance', 'amount' => 'Amount'], $rows, 'No movements yet.'),
                $this->pager('wallet', [], $loaded),
            ],
        ];
    }

    protected function payouts(): array
    {
        [$p, $limit, $offset] = $this->paging();
        $uid = $this->req->usersId;
        $cur = $this->currency();
        $b = $this->c->ledger()->tutorBalances($uid, $cur);
        $min = $this->c->settings()->getInt(Settings::PAYOUT_MIN);
        $profile = $this->c->tutors()->profile($uid);
        $list = $this->c->payouts()->forTutor($uid, $limit + 1, $offset);
        $loaded = count($list);
        $rows = [];
        foreach (array_slice($list, 0, $limit) as $r) {
            $rows[] = [
                'id' => (int) $r['id'],
                'amount' => self::money((int) $r['amount_minor'], (string) $r['currency']),
                'status' => self::badge((string) $r['status']),
                'requested' => (string) $r['requested_at'],
                'note' => (string) ($r['admin_note'] ?? ''),
                'reference' => (string) ($r['payment_reference'] ?? ''),
                'paid' => (string) ($r['completed_at'] ?? ''),
                'action' => $r['status'] === 'REQUESTED' ? self::button('Cancel', 'cancel_payout', ['payout_id' => (int) $r['id']]) : '',
            ];
        }
        $blocks = [self::kv('available', 'Withdrawals', [
            ['Available to withdraw', self::money($b['available'], $cur)],
            ['Minimum per request', self::money($min, $cur)],
        ])];
        if (trim((string) ($profile['payout_instructions'] ?? '')) === '') {
            $blocks[] = self::notice('warning', 'Add your payout instructions in your profile before requesting a withdrawal.');
        }
        $blocks[] = self::form('request', 'Request a withdrawal', 'request_payout', [
            self::field('amount', 'Amount (' . $cur . ')', '', 'number', ['required' => true]),
        ], 'Request withdrawal');
        $blocks[] = self::table('payouts', 'Your requests', ['id' => 'Request', 'amount' => 'Amount', 'status' => 'Status', 'requested' => 'Requested (UTC)', 'note' => 'Note', 'reference' => 'Payment reference', 'paid' => 'Paid (UTC)', 'action' => ''], $rows, 'No withdrawal requests yet.');
        $blocks[] = $this->pager('payouts', [], $loaded);
        return [
            'title' => 'Withdrawals',
            'facts' => ['currency' => $cur, 'available_minor' => $b['available'], 'min_minor' => $min, 'payouts' => count($rows), 'latest_payout_id' => $rows ? $rows[0]['id'] : null],
            'blocks' => $blocks,
        ];
    }

    protected function profile(): array
    {
        $uid = $this->req->usersId;
        $profile = $this->c->tutors()->profile($uid);
        $rule = $this->c->commissions()->ruleFor($uid, $this->c->clock()->now());
        $blocks = [self::kv('terms', 'Your terms', [
            ['Status', self::badge(strtoupper((string) $this->roles->tutorStatus), $this->roles->isActiveTutor() ? 'success' : 'danger')],
            ['Platform share on each sale', $this->percent($rule['bps']) . ($rule['source'] === 'TUTOR_OVERRIDE' ? ' (agreed for you)' : ' (standard rate)')],
            ['Your share on each sale', $this->percent(10000 - $rule['bps'])],
        ])];
        $blocks[] = self::form('profile', 'Public profile and payout details', 'save_profile', [
            self::field('display_name', 'Public name', $profile['display_name'] ?? '', 'text', ['required' => true]),
            self::field('bio', 'About you', $profile['bio'] ?? '', 'textarea'),
            self::field('payout_instructions', 'How should we pay you?', $profile['payout_instructions'] ?? '', 'textarea', ['help' => 'Bank or FPS details. Copied into each withdrawal request; only administrators who process withdrawals can read them.']),
        ], 'Save');
        return ['title' => 'Profile', 'facts' => ['status' => $this->roles->tutorStatus, 'platform_bps' => $rule['bps'], 'rule_source' => $rule['source']], 'blocks' => $blocks];
    }

    // ----------------------------------------------------------------------------- actions ----

    protected function saveProfile(): array
    {
        $this->c->tutors()->updateProfile($this->actor, $this->req->usersId, $this->req->str('display_name', 120), $this->req->str('bio', 4000), $this->req->str('payout_instructions', 2000));
        return ['notice' => 'saved', 'page' => 'profile'];
    }

    protected function savePolicy(): array
    {
        $video = $this->ownVideo($this->req->int('videos_id'));
        $existing = $this->c->catalog()->product((int) $video['id']);
        $cur = $existing['currency'] ?? $this->currency();
        $free = $this->req->flag('is_free');
        $price = $this->req->str('price', 20);
        $days = $this->req->str('access_days', 6);
        $tier = $this->req->str('required_tier', 4);
        $this->c->catalog()->savePolicy($this->actor, (int) $video['id'], [
            'is_free' => $free ? 1 : 0,
            'price_minor' => $free || $price === '' ? null : Money::parseMajor($price, $cur),
            'currency' => $cur,
            'purchase_type' => $this->req->str('purchase_type', 20),
            'access_days' => $days === '' ? null : $days,
            'required_tier' => $tier === '' ? null : $tier,
        ]);
        return ['notice' => 'saved', 'page' => 'video', 'params' => ['videos_id' => (int) $video['id']]];
    }

    protected function publish(): array
    {
        $video = $this->ownVideo($this->req->int('videos_id'));
        $this->c->catalog()->publish($this->actor, (int) $video['id']);
        return ['notice' => 'published', 'page' => 'video', 'params' => ['videos_id' => (int) $video['id']], 'data' => ['videos_id' => (int) $video['id'], 'publication_status' => 'PUBLISHED']];
    }

    protected function unpublish(): array
    {
        $video = $this->ownVideo($this->req->int('videos_id'));
        $this->c->catalog()->unpublish($this->actor, (int) $video['id']);
        return ['notice' => 'unpublished', 'page' => 'video', 'params' => ['videos_id' => (int) $video['id']], 'data' => ['videos_id' => (int) $video['id'], 'publication_status' => 'DRAFT']];
    }

    protected function requestPayout(): array
    {
        $cur = $this->currency();
        $row = $this->c->payouts()->request($this->actor, Money::parseMajor($this->req->str('amount', 20), $cur), $cur);
        return ['notice' => 'requested', 'page' => 'payouts', 'data' => ['payout_id' => (int) $row['id'], 'amount_minor' => (int) $row['amount_minor'], 'currency' => $row['currency'], 'status' => $row['status']]];
    }

    protected function cancelPayout(): array
    {
        $row = $this->c->payouts()->cancel($this->actor, $this->req->int('payout_id'));
        return ['notice' => 'cancelled', 'page' => 'payouts', 'data' => ['payout_id' => (int) $row['id'], 'status' => $row['status']]];
    }

    // --------------------------------------------------------------------------- internals ----

    /**
     * A video of the signed-in tutor. A foreign or missing id gets the same answer, so nothing reveals which ids exist.
     * @return array<string,mixed>
     */
    private function ownVideo(int $videosId): array
    {
        $video = $videosId > 0 ? $this->c->gateway()->video($videosId) : null;
        if ($video === null || (int) $video['users_id'] !== $this->req->usersId) {
            throw ServiceException::notFound('Video not found');
        }
        return $video;
    }

    private function videoStatus(string $code): string
    {
        return self::VIDEO_STATUS[$code] ?? 'Not ready (' . $code . ')';
    }

    /** @param array<string,mixed> $product @return mixed cell */
    private function priceCell(array $product)
    {
        if ((int) $product['is_free'] === 1) {
            return 'Free';
        }
        $parts = [];
        if ($product['price_minor'] !== null) {
            $parts[] = Money::format((int) $product['price_minor'], (string) $product['currency']) . ($product['purchase_type'] === 'TIME_LIMITED' ? ' for ' . (int) $product['access_days'] . ' days' : '');
        }
        if ($product['required_tier'] !== null) {
            $parts[] = 'tier ' . (int) $product['required_tier'] . '+';
        }
        return $parts ? implode(', or ', $parts) : '-';
    }
}
