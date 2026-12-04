<?php

namespace MagicBusiness\Services;

/**
 * Referrals (Phase 1: tracking only, referral commissions are disabled and nothing here touches money).
 *
 *   - Every member has one referral code, created the first time it is needed.
 *   - A member can have exactly one referrer, set once and never changed (the table's triggers reject UPDATE and DELETE;
 *     UNIQUE(referred_users_id) and CHECK(referrer <> referred) back the rules below up in the database).
 *   - The code is applied at signup (cookie set by the referral link) or once from the member portal.
 *   - Rejected: unknown or malformed codes, your own code, a second referrer, referral loops (A refers B, then B's code
 *     applied by A), and codes of users that do not exist or are inactive.
 *
 * All applications are serialised by a row lock on a settings row, so two requests cannot race each other into a loop.
 */
final class ReferralService
{
    /** No 0/O/1/I: codes are read aloud and typed by people. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 8;
    private const MAX_CHAIN = 500;

    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var AvideoGateway */
    private $gateway;
    /** @var AuditLog */
    private $audit;

    public function __construct(Db $db, Clock $clock, AvideoGateway $gateway, AuditLog $audit)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->gateway = $gateway;
        $this->audit = $audit;
    }

    /** Upper-case, trimmed code, or null when the input cannot be a code. */
    public static function normalize($input): ?string
    {
        if (!is_string($input)) {
            return null;
        }
        $code = strtoupper(trim($input));
        return preg_match('/^[A-Z0-9]{4,16}$/', $code) === 1 ? $code : null;
    }

    // ------------------------------------------------------------------------------- codes ----

    /** The member's own code (created on first use). */
    public function codeFor(int $usersId): string
    {
        $usersId = Validator::id($usersId, 'user');
        $row = $this->db->row('SELECT code FROM mh_referral_codes WHERE users_id = ?', [$usersId]);
        if ($row !== null) {
            return (string) $row['code'];
        }
        if ($this->gateway->user($usersId) === null) {
            throw ServiceException::notFound('User not found');
        }
        $now = SystemClock::sql($this->clock->now());
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $code = self::generate();
            try {
                $this->db->insert('INSERT INTO mh_referral_codes (users_id, code, created_at) VALUES (?, ?, ?)', [$usersId, $code, $now]);
                return $code;
            } catch (DbException $e) {
                if (!$e->isDuplicateKey()) {
                    throw $e;
                }
                // Either this member got a code in the meantime (a concurrent request) or the random code collided.
                $existing = $this->db->row('SELECT code FROM mh_referral_codes WHERE users_id = ? LOCK IN SHARE MODE', [$usersId]);
                if ($existing !== null) {
                    return (string) $existing['code'];
                }
            }
        }
        throw new \RuntimeException('could not allocate a referral code');
    }

    /** Owner of a code, or null. Does not reveal anything else about the owner. */
    public function ownerOf(string $code): ?int
    {
        $normal = self::normalize($code);
        if ($normal === null) {
            return null;
        }
        $row = $this->db->row('SELECT users_id FROM mh_referral_codes WHERE code = ?', [$normal]);
        return $row === null ? null : (int) $row['users_id'];
    }

    // ----------------------------------------------------------------------------- applying ----

    /** A signed-in member applies someone's code to their own account (once). */
    public function applyFromPortal(Actor $member, string $code): array
    {
        if ($member->usersId <= 0) {
            throw ServiceException::forbidden();
        }
        return $this->link($member, $member->usersId, $code, 'PORTAL');
    }

    /**
     * Called when an account is created through a referral link. Never throws for business reasons (a bad code must not
     * break registration): the reason is logged and null returned.
     * @return array<string,mixed>|null the relationship, or null when nothing was recorded
     */
    public function applyAtSignup(int $usersId, ?string $rawCode, ?string $ip = null): ?array
    {
        if ($rawCode === null || trim($rawCode) === '' || $usersId <= 0) {
            return null;
        }
        try {
            return $this->link(new Actor($usersId, Actor::MEMBER, $ip), $usersId, $rawCode, 'SIGNUP');
        } catch (ServiceException $e) {
            Logger::info('referral at signup ignored', ['users_id' => $usersId, 'reason' => $e->errorCode()]);
            return null;
        }
    }

    /**
     * @return array<string,mixed> the new relationship row
     * @throws ServiceException validation (malformed code, own code), not_found (unknown code or user), conflict (already referred, loop)
     */
    private function link(Actor $actor, int $referredId, string $rawCode, string $source): array
    {
        $code = self::normalize($rawCode);
        if ($code === null) {
            throw ServiceException::validation('Invalid referral code');
        }
        $now = SystemClock::sql($this->clock->now());
        return $this->db->transaction(function () use ($actor, $referredId, $code, $source, $now) {
            // Serialise every application (and so every loop check): the first statement of the transaction.
            $this->db->row("SELECT setting_value FROM mh_settings WHERE setting_key = ? FOR UPDATE", [Settings::REFERRAL_COMMISSION]);

            $owner = $this->db->row('SELECT users_id FROM mh_referral_codes WHERE code = ? LOCK IN SHARE MODE', [$code]);
            $referrerUser = $owner === null ? null : $this->gateway->user((int) $owner['users_id']);
            if ($owner === null || $referrerUser === null || $referrerUser['status'] !== 'a') {
                throw ServiceException::notFound('Unknown referral code');
            }
            $referrerId = (int) $owner['users_id'];
            if ($referrerId === $referredId) {
                throw ServiceException::validation('You cannot use your own referral code');
            }
            if ($this->gateway->user($referredId) === null) {
                throw ServiceException::notFound('User not found');
            }
            if ($this->db->row('SELECT id FROM mh_referrals WHERE referred_users_id = ? FOR UPDATE', [$referredId]) !== null) {
                throw ServiceException::conflict('A referrer is already set for this account');
            }
            // Loop check: walk up from the referrer; meeting the referred member means the new link would close a loop.
            $cursor = $referrerId;
            for ($i = 0; ; $i++) {
                if ($i > self::MAX_CHAIN) {
                    throw ServiceException::conflict('The referral chain is too long');
                }
                $up = $this->db->row('SELECT referrer_users_id FROM mh_referrals WHERE referred_users_id = ? FOR UPDATE', [$cursor]);
                if ($up === null) {
                    break;
                }
                $cursor = (int) $up['referrer_users_id'];
                if ($cursor === $referredId) {
                    throw ServiceException::conflict('This would create a referral loop');
                }
            }
            try {
                $id = $this->db->insert(
                    'INSERT INTO mh_referrals (referrer_users_id, referred_users_id, code, source, created_at) VALUES (?, ?, ?, ?, ?)',
                    [$referrerId, $referredId, $code, $source, $now]
                );
            } catch (DbException $e) {
                if ($e->isDuplicateKey()) {
                    throw ServiceException::conflict('A referrer is already set for this account');
                }
                throw $e;
            }
            $this->audit->record($actor, 'REFERRAL_APPLIED', 'referral', $id, ['referrer_users_id' => $referrerId, 'referred_users_id' => $referredId, 'source' => $source]);
            return $this->db->row('SELECT * FROM mh_referrals WHERE id = ?', [$id]);
        });
    }

    // ------------------------------------------------------------------------------ reading ----

    /**
     * The member's own view: their code, who referred them, and the members they referred (display names only).
     * @return array{code:string,referrer:array<string,mixed>|null,referred_count:int,referred:array<int,array<string,mixed>>}
     */
    public function summaryFor(int $usersId, int $limit = 50): array
    {
        $code = $this->codeFor($usersId);
        $mine = $this->db->row('SELECT referrer_users_id, created_at FROM mh_referrals WHERE referred_users_id = ?', [$usersId]);
        $referrer = $mine === null ? null : [
            'users_id' => (int) $mine['referrer_users_id'],
            'display_name' => $this->gateway->displayName((int) $mine['referrer_users_id']),
            'since' => (string) $mine['created_at'],
        ];
        $count = (int) $this->db->value('SELECT COUNT(*) FROM mh_referrals WHERE referrer_users_id = ?', [$usersId]);
        $referred = [];
        foreach ($this->db->all('SELECT referred_users_id, created_at, source FROM mh_referrals WHERE referrer_users_id = ? ORDER BY id DESC LIMIT ?', [$usersId, max(1, min(200, $limit))]) as $r) {
            $referred[] = [
                'users_id' => (int) $r['referred_users_id'],
                'display_name' => $this->gateway->displayName((int) $r['referred_users_id']),
                'created_at' => (string) $r['created_at'],
                'source' => (string) $r['source'],
            ];
        }
        return ['code' => $code, 'referrer' => $referrer, 'referred_count' => $count, 'referred' => $referred];
    }

    // ------------------------------------------------------------------------------- admin ----

    /**
     * Admin search. $query: empty (newest first), a user id (as referrer or referred), a referral code (relationships made
     * with it or by its owner) or text matched against user names, logins and emails.
     * @return array<int,array<string,mixed>>
     */
    public function search(Actor $admin, ?string $query = null, int $limit = 100, int $offset = 0): array
    {
        $this->requireAdmin($admin);
        $query = trim((string) $query);
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $where = '';
        $params = [];
        if ($query !== '') {
            $owner = !ctype_digit($query) && $this->looksLikeCode($query) ? $this->ownerOf($query) : null;
            if (ctype_digit($query)) {
                // A number is a user id (as referrer or as referred member).
                $where = ' WHERE referrer_users_id = ? OR referred_users_id = ?';
                $params = [(int) $query, (int) $query];
            } elseif ($owner !== null) {
                // An existing code: the relationships made with it.
                $where = ' WHERE code = ?';
                $params = [(string) self::normalize($query)];
            } else {
                $ids = array_map('intval', array_column($this->gateway->searchUsers($query, 100), 'id'));
                if (!$ids) {
                    return [];
                }
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $where = " WHERE referrer_users_id IN ($marks) OR referred_users_id IN ($marks)";
                $params = array_merge($ids, $ids);
            }
        }
        $params[] = $limit;
        $params[] = $offset;
        $rows = $this->db->all('SELECT id, referrer_users_id, referred_users_id, code, source, created_at FROM mh_referrals' . $where . ' ORDER BY id DESC LIMIT ? OFFSET ?', $params);
        foreach ($rows as &$r) {
            $r['referrer_name'] = $this->gateway->displayName((int) $r['referrer_users_id']);
            $r['referred_name'] = $this->gateway->displayName((int) $r['referred_users_id']);
        }
        unset($r);
        return $rows;
    }

    /**
     * Who owns a code (admin lookup).
     * @return array{users_id:int,display_name:string,code:string}|null
     */
    public function codeOwner(Actor $admin, string $code): ?array
    {
        $this->requireAdmin($admin);
        $owner = $this->ownerOf($code);
        return $owner === null ? null : ['users_id' => $owner, 'display_name' => $this->gateway->displayName($owner), 'code' => (string) self::normalize($code)];
    }

    /**
     * Totals for the admin dashboard.
     * @return array{total:int,by_source:array<string,int>,top_referrers:array<int,array<string,mixed>>}
     */
    public function stats(Actor $admin): array
    {
        $this->requireAdmin($admin);
        $by = ['SIGNUP' => 0, 'PORTAL' => 0];
        foreach ($this->db->all('SELECT source, COUNT(*) AS n FROM mh_referrals GROUP BY source') as $r) {
            $by[(string) $r['source']] = (int) $r['n'];
        }
        $top = [];
        foreach ($this->db->all('SELECT referrer_users_id, COUNT(*) AS n FROM mh_referrals GROUP BY referrer_users_id ORDER BY n DESC, referrer_users_id ASC LIMIT 10') as $r) {
            $top[] = ['users_id' => (int) $r['referrer_users_id'], 'display_name' => $this->gateway->displayName((int) $r['referrer_users_id']), 'referred' => (int) $r['n']];
        }
        return ['total' => array_sum($by), 'by_source' => $by, 'top_referrers' => $top];
    }

    // ------------------------------------------------------------------------------ internals ----

    private static function generate(): string
    {
        $out = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }
        return $out;
    }

    /** A query is treated as a code only when it has the shape of one we generate (so names like "Mary" still search users). */
    private function looksLikeCode(string $query): bool
    {
        return preg_match('/^[A-HJ-NP-Za-hj-np-z2-9]{' . self::CODE_LENGTH . '}$/', $query) === 1;
    }

    private function requireAdmin(Actor $actor): void
    {
        if (!$actor->isAdmin()) {
            throw ServiceException::forbidden();
        }
    }
}
