<?php

namespace MagicBusiness\Services;

/**
 * Manual payouts. A tutor requests a withdrawal of AVAILABLE balance; the amount is reserved in the ledger at once
 * (so it cannot be requested twice); an admin approves or rejects; after paying the tutor outside the system the admin
 * records the payment reference and completes it. Rejection or failure releases the reservation.
 *
 *   REQUESTED  -> APPROVED | REJECTED
 *   APPROVED   -> PROCESSING | COMPLETED | REJECTED
 *   PROCESSING -> COMPLETED | FAILED
 *   REJECTED, FAILED and COMPLETED are final.
 *
 * A tutor can withdraw a REQUESTED request (it becomes REJECTED, "cancelled by the tutor"). Rejection and failure
 * release the reservation; completion moves it to the tutor's "withdrawn" account.
 *
 * Every transition locks the payout row, checks the previous state, posts its ledger entry with a per-step idempotency
 * key and writes an audit record, all in one transaction. An admin cannot review their own payout.
 */
final class PayoutService
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var RoleService */
    private $roles;
    /** @var Ledger */
    private $ledger;
    /** @var Settings */
    private $settings;
    /** @var AuditLog */
    private $audit;

    public function __construct(Db $db, Clock $clock, RoleService $roles, Ledger $ledger, Settings $settings, AuditLog $audit)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->roles = $roles;
        $this->ledger = $ledger;
        $this->settings = $settings;
        $this->audit = $audit;
    }

    // --------------------------------------------------------------------------------- tutor ----

    /**
     * Request a withdrawal. Reserves the amount immediately.
     * @return array<string,mixed> the payout row (without the payout instructions snapshot)
     */
    public function request(Actor $tutor, int $amountMinor, ?string $currency = null): array
    {
        if (!$this->roles->resolve($tutor->usersId)->isActiveTutor()) {
            throw ServiceException::forbidden('Only an approved tutor can request a payout');
        }
        $currency = Validator::currency($currency ?? $this->settings->get(Settings::CURRENCY));
        $amount = Validator::intRange($amountMinor, 1, Money::MAX_MINOR, 'amount');
        $min = $this->settings->getInt(Settings::PAYOUT_MIN);
        if ($amount < $min) {
            throw ServiceException::validation('The minimum withdrawal is ' . Money::format($min, $currency));
        }
        $row = $this->db->transaction(function () use ($tutor, $amount, $currency) {
            $accountId = $this->ledger->account($tutor->usersId, Ledger::TUTOR_AVAILABLE, $currency);
            // Serialise this tutor's requests: lock the account, then read the balance with a locking read.
            $this->db->row('SELECT id FROM mh_wallet_accounts WHERE id = ? FOR UPDATE', [$accountId]);
            $profile = $this->db->row('SELECT payout_instructions FROM mh_tutor_profiles WHERE users_id = ?', [$tutor->usersId]);
            $instructions = trim((string) ($profile['payout_instructions'] ?? ''));
            if ($instructions === '') {
                throw ServiceException::validation('Add your payout instructions to your profile before requesting a withdrawal');
            }
            $open = (int) $this->db->value("SELECT COUNT(*) FROM mh_payout_requests WHERE tutor_users_id = ? AND status IN ('REQUESTED', 'APPROVED', 'PROCESSING') FOR UPDATE", [$tutor->usersId]);
            $maxOpen = $this->settings->getInt(Settings::PAYOUT_MAX_OPEN);
            if ($open >= $maxOpen) {
                throw ServiceException::state('You already have ' . $open . ' open withdrawal requests; wait for them to be processed');
            }
            $available = $this->ledger->balance($accountId, true);
            if ($amount > $available) {
                throw ServiceException::state('The amount is more than your available balance (' . Money::format(max(0, $available), $currency) . ')');
            }
            $now = SystemClock::sql($this->clock->now());
            $id = $this->db->insert(
                "INSERT INTO mh_payout_requests (tutor_users_id, amount_minor, currency, status, instructions, requested_at, updated_at) VALUES (?, ?, ?, 'REQUESTED', ?, ?, ?)",
                [$tutor->usersId, $amount, $currency, $instructions, $now, $now]
            );
            $payout = $this->db->row('SELECT * FROM mh_payout_requests WHERE id = ?', [$id]);
            $this->ledger->postPayoutReserve($payout);
            $this->audit->record($tutor, 'PAYOUT_REQUESTED', 'payout', $id, ['amount_minor' => $amount, 'currency' => $currency]);
            return $payout;
        });
        unset($row['instructions']);
        return $row;
    }

    /** A tutor withdraws their own request before an admin has looked at it. */
    public function cancel(Actor $tutor, int $payoutId): array
    {
        return $this->db->transaction(function () use ($tutor, $payoutId) {
            $p = $this->lock($payoutId);
            if ((int) $p['tutor_users_id'] !== $tutor->usersId) {
                throw ServiceException::notFound('Payout request not found');
            }
            if ($p['status'] !== 'REQUESTED') {
                throw ServiceException::state('Only a request that has not been approved can be cancelled');
            }
            $this->setStatus($p, 'REJECTED', null, 'cancelled by the tutor', null);
            $this->ledger->postPayoutRelease($p);
            $this->audit->record($tutor, 'PAYOUT_CANCELLED', 'payout', $payoutId);
            return $this->publicRow($payoutId);
        });
    }

    // ---------------------------------------------------------------------------------- admin ----

    public function approve(Actor $admin, int $payoutId, ?string $note = null): array
    {
        return $this->review($admin, $payoutId, ['REQUESTED'], 'APPROVED', 'PAYOUT_APPROVED', Validator::optionalText($note, 500, 'note'), null, false);
    }

    public function reject(Actor $admin, int $payoutId, string $note): array
    {
        return $this->review($admin, $payoutId, ['REQUESTED', 'APPROVED'], 'REJECTED', 'PAYOUT_REJECTED', Validator::text($note, 2, 500, 'note'), null, true);
    }

    public function startProcessing(Actor $admin, int $payoutId, ?string $note = null): array
    {
        return $this->review($admin, $payoutId, ['APPROVED'], 'PROCESSING', 'PAYOUT_PROCESSING', Validator::optionalText($note, 500, 'note'), null, false);
    }

    /** The money has been paid to the tutor outside the system; record the payment reference. */
    public function complete(Actor $admin, int $payoutId, string $paymentReference, ?string $note = null): array
    {
        $reference = Validator::text($paymentReference, 2, 120, 'payment reference');
        return $this->review($admin, $payoutId, ['APPROVED', 'PROCESSING'], 'COMPLETED', 'PAYOUT_COMPLETED', Validator::optionalText($note, 500, 'note'), $reference, false);
    }

    public function fail(Actor $admin, int $payoutId, string $note): array
    {
        return $this->review($admin, $payoutId, ['PROCESSING'], 'FAILED', 'PAYOUT_FAILED', Validator::text($note, 2, 500, 'note'), null, true);
    }

    // --------------------------------------------------------------------------------- queries ----

    /** @return array<int,array<string,mixed>> the tutor's own payouts (no instructions), newest first */
    public function forTutor(int $tutorUsersId, int $limit = 50, int $offset = 0): array
    {
        return $this->db->all(
            'SELECT id, tutor_users_id, amount_minor, currency, status, requested_at, reviewed_at, admin_note, payment_reference, completed_at
             FROM mh_payout_requests WHERE tutor_users_id = ? ORDER BY id DESC LIMIT ? OFFSET ?',
            [$tutorUsersId, max(1, min(200, $limit)), max(0, $offset)]
        );
    }

    /**
     * Admin work queue with the tutor's display name.
     * @return array<int,array<string,mixed>>
     */
    public function queue(Actor $admin, ?string $status = null, int $limit = 100, int $offset = 0): array
    {
        $this->requireAdmin($admin);
        $params = [];
        $where = '';
        if ($status !== null && $status !== '') {
            $where = ' WHERE p.status = ?';
            $params[] = Validator::enum($status, ['REQUESTED', 'APPROVED', 'REJECTED', 'PROCESSING', 'COMPLETED', 'FAILED'], 'status');
        }
        $params[] = max(1, min(500, $limit));
        $params[] = max(0, $offset);
        return $this->db->all(
            'SELECT p.id, p.tutor_users_id, tp.display_name, p.amount_minor, p.currency, p.status, p.requested_at, p.reviewed_by, p.reviewed_at, p.admin_note, p.payment_reference, p.completed_at
             FROM mh_payout_requests p LEFT JOIN mh_tutor_profiles tp ON tp.users_id = p.tutor_users_id' . $where . ' ORDER BY p.id DESC LIMIT ? OFFSET ?',
            $params
        );
    }

    /** One payout. Admins also get the instructions snapshot; a tutor gets only their own and never the snapshot. */
    public function get(Actor $viewer, int $payoutId): array
    {
        $row = $this->db->row('SELECT * FROM mh_payout_requests WHERE id = ?', [$payoutId]);
        if ($row === null) {
            throw ServiceException::notFound('Payout request not found');
        }
        if ($viewer->isAdmin()) {
            return $row;
        }
        if ((int) $row['tutor_users_id'] !== $viewer->usersId || $viewer->usersId <= 0) {
            throw ServiceException::notFound('Payout request not found');
        }
        unset($row['instructions']);
        return $row;
    }

    // -------------------------------------------------------------------------------- internals ----

    /**
     * @param string[] $from allowed current states
     * @param bool $release true when the transition returns the reserved money to the available balance
     */
    private function review(Actor $admin, int $payoutId, array $from, string $to, string $auditAction, ?string $note, ?string $reference, bool $release): array
    {
        $this->requireAdmin($admin);
        return $this->db->transaction(function () use ($admin, $payoutId, $from, $to, $auditAction, $note, $reference, $release) {
            $p = $this->lock($payoutId);
            if ((int) $p['tutor_users_id'] === $admin->usersId) {
                throw ServiceException::forbidden('You cannot review your own payout request');
            }
            if (!in_array($p['status'], $from, true)) {
                throw ServiceException::state('A payout request that is ' . strtolower((string) $p['status']) . ' cannot become ' . strtolower($to));
            }
            $this->setStatus($p, $to, $admin->usersId, $note, $reference);
            if ($release) {
                $this->ledger->postPayoutRelease($p);
            } elseif ($to === 'COMPLETED') {
                $this->ledger->postPayoutComplete($p);
            }
            $this->audit->record($admin, $auditAction, 'payout', $payoutId, ['from' => $p['status'], 'to' => $to, 'amount_minor' => (int) $p['amount_minor'], 'currency' => $p['currency']]);
            return $this->publicRow($payoutId);
        });
    }

    /** @return array<string,mixed> */
    private function lock(int $payoutId): array
    {
        $p = $this->db->row('SELECT * FROM mh_payout_requests WHERE id = ? FOR UPDATE', [Validator::id($payoutId, 'payout')]);
        if ($p === null) {
            throw ServiceException::notFound('Payout request not found');
        }
        return $p;
    }

    private function setStatus(array $p, string $to, ?int $reviewer, ?string $note, ?string $reference): void
    {
        $now = SystemClock::sql($this->clock->now());
        $this->db->exec(
            'UPDATE mh_payout_requests SET status = ?, reviewed_by = COALESCE(?, reviewed_by), reviewed_at = ?, admin_note = COALESCE(?, admin_note),
               payment_reference = COALESCE(?, payment_reference), completed_at = ?, updated_at = ? WHERE id = ?',
            [$to, $reviewer, $now, $note, $reference, $to === 'COMPLETED' ? $now : null, $now, $p['id']]
        );
    }

    /** @return array<string,mixed> */
    private function publicRow(int $payoutId): array
    {
        $row = $this->db->row('SELECT * FROM mh_payout_requests WHERE id = ?', [$payoutId]);
        unset($row['instructions']);
        return $row;
    }

    private function requireAdmin(Actor $actor): void
    {
        if (!$actor->isAdmin()) {
            throw ServiceException::forbidden();
        }
    }
}
