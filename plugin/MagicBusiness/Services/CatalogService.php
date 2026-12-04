<?php

namespace MagicBusiness\Services;

/**
 * Sellable things: per-video sale policy (mh_video_products) and membership plans (mh_membership_plans).
 * One product row per AVideo video (no duplicate video record); the owner is always the AVideo user who owns the
 * video. Tutors can only touch their own videos; admins any.
 */
final class CatalogService
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;
    /** @var AvideoGateway */
    private $gateway;
    /** @var RoleService */
    private $roles;
    /** @var Settings */
    private $settings;
    /** @var AuditLog */
    private $audit;

    public function __construct(Db $db, Clock $clock, AvideoGateway $gateway, RoleService $roles, Settings $settings, AuditLog $audit)
    {
        $this->db = $db;
        $this->clock = $clock;
        $this->gateway = $gateway;
        $this->roles = $roles;
        $this->settings = $settings;
        $this->audit = $audit;
    }

    // ------------------------------------------------------------------ video products ----

    public function product(int $videosId): ?array
    {
        return $this->db->row('SELECT * FROM mh_video_products WHERE videos_id = ?', [$videosId]);
    }

    /**
     * Create or change the sale policy of a video. $input keys: is_free, price_minor, currency, purchase_type,
     * access_days, required_tier. Publication status is NOT changed here (publish/unpublish/archive do that).
     * @return array<string,mixed> the stored product row
     */
    public function savePolicy(Actor $actor, int $videosId, array $input): array
    {
        $video = $this->requireManageableVideo($actor, $videosId);
        $free = Validator::flag($input['is_free'] ?? 0);
        $price = $this->nullableInt($input['price_minor'] ?? null, 1, Money::MAX_MINOR, 'price');
        $currency = Validator::currency($input['currency'] ?? $this->settings->get(Settings::CURRENCY));
        $type = Validator::enum($input['purchase_type'] ?? 'PERMANENT', ['PERMANENT', 'TIME_LIMITED'], 'purchase type');
        $days = $this->nullableInt($input['access_days'] ?? null, 1, 3650, 'access days');
        $tier = $this->nullableInt($input['required_tier'] ?? null, 1, 100, 'required tier');
        if ($free) {
            $price = null;
            $tier = null;
            $type = 'PERMANENT';
            $days = null;
        }
        if ($type === 'PERMANENT') {
            $days = null;
        } elseif ($days === null) {
            throw ServiceException::validation('A time-limited product needs the number of access days');
        } elseif ($price === null) {
            throw ServiceException::validation('A time-limited product needs a price');
        }
        $now = SystemClock::sql($this->clock->now());
        return $this->db->transaction(function () use ($actor, $video, $free, $price, $currency, $type, $days, $tier, $now) {
            $this->db->exec(
                "INSERT INTO mh_video_products (videos_id, owner_users_id, is_free, price_minor, currency, purchase_type, access_days, required_tier, publication_status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'DRAFT', ?, ?)
                 ON DUPLICATE KEY UPDATE owner_users_id = VALUES(owner_users_id), is_free = VALUES(is_free), price_minor = VALUES(price_minor), currency = VALUES(currency),
                   purchase_type = VALUES(purchase_type), access_days = VALUES(access_days), required_tier = VALUES(required_tier), updated_at = VALUES(updated_at)",
                [$video['id'], $video['users_id'], $free, $price, $currency, $type, $days, $tier, $now, $now]
            );
            $this->audit->record($actor, 'PRODUCT_POLICY_SAVED', 'video', $video['id'], [
                'is_free' => $free, 'price_minor' => $price, 'currency' => $currency, 'purchase_type' => $type, 'access_days' => $days, 'required_tier' => $tier,
            ]);
            return $this->product($video['id']);
        });
    }

    /** DRAFT/ARCHIVED -> PUBLISHED. Requires a policy, an active video with a progressive MP4, and an active tutor (or admin) owner. */
    public function publish(Actor $actor, int $videosId): array
    {
        $video = $this->requireManageableVideo($actor, $videosId);
        return $this->db->transaction(function () use ($actor, $video) {
            $p = $this->db->row('SELECT * FROM mh_video_products WHERE videos_id = ? FOR UPDATE', [$video['id']]);
            if ($p === null) {
                throw ServiceException::state('Configure the sale policy before publishing');
            }
            if ($p['publication_status'] === 'ARCHIVED' && !$actor->isAdmin()) {
                // Archiving is an administrative decision: the owner cannot undo it.
                throw ServiceException::forbidden('An administrator took this video off sale; ask them to restore it');
            }
            if (!(int) $p['is_free'] && $p['price_minor'] === null && $p['required_tier'] === null) {
                throw ServiceException::state('A published video must be free, purchasable or part of a membership tier');
            }
            if ($video['status'] !== 'a') {
                throw ServiceException::state('The video is not active in AVideo (encoding unfinished or disabled)');
            }
            if (!$this->gateway->hasProgressiveMp4($video)) {
                throw ServiceException::state('No progressive MP4 file exists for this video; MagicHand delivers MP4 only (re-encode with an MP4 format)');
            }
            $owner = $this->roles->resolve((int) $video['users_id']);
            if (!$owner->isActiveTutor() && !$owner->isAdmin) {
                throw ServiceException::state('The video owner is not an active tutor');
            }
            $now = SystemClock::sql($this->clock->now());
            $this->db->exec(
                "UPDATE mh_video_products SET publication_status = 'PUBLISHED', published_at = COALESCE(published_at, ?), owner_users_id = ?, updated_at = ? WHERE videos_id = ?",
                [$now, $video['users_id'], $now, $video['id']]
            );
            $this->audit->record($actor, 'PRODUCT_PUBLISHED', 'video', $video['id']);
            return $this->product($video['id']);
        });
    }

    /** PUBLISHED -> DRAFT: hidden from everyone but the owner and admins until published again. */
    public function unpublish(Actor $actor, int $videosId): array
    {
        return $this->setStatus($actor, $videosId, 'DRAFT', 'PRODUCT_UNPUBLISHED', false);
    }

    /** Admin only: stop selling but keep access for existing buyers. */
    public function archive(Actor $actor, int $videosId): array
    {
        return $this->setStatus($actor, $videosId, 'ARCHIVED', 'PRODUCT_ARCHIVED', true);
    }

    /**
     * Products of one tutor joined with AVideo video data (title, status), newest video first. Videos without a
     * product row are listed too (status NONE) so the tutor can configure them.
     * @return array<int,array<string,mixed>>
     */
    public function videosOfTutor(int $tutorUsersId, int $limit = 200, int $offset = 0): array
    {
        $videos = $this->gateway->videosOwnedBy($tutorUsersId, $limit, $offset);
        $products = [];
        if ($videos) {
            $ids = array_column($videos, 'id');
            $marks = implode(',', array_fill(0, count($ids), '?'));
            foreach ($this->db->all("SELECT * FROM mh_video_products WHERE videos_id IN ($marks)", $ids) as $p) {
                $products[(int) $p['videos_id']] = $p;
            }
        }
        $out = [];
        foreach ($videos as $v) {
            $p = $products[$v['id']] ?? null;
            $out[] = ['video' => $v, 'product' => $p, 'publication_status' => $p['publication_status'] ?? 'NONE'];
        }
        return $out;
    }

    /**
     * The public catalogue: PUBLISHED products whose owner is an active tutor (or an admin), newest first.
     * @return array<int,array<string,mixed>>
     */
    public function catalog(int $limit = 100, int $offset = 0): array
    {
        $rows = $this->db->all(
            "SELECT p.*, tp.display_name AS tutor_name FROM mh_video_products p
             LEFT JOIN mh_tutor_profiles tp ON tp.users_id = p.owner_users_id
             WHERE p.publication_status = 'PUBLISHED'
               AND (EXISTS (SELECT 1 FROM mh_user_roles r WHERE r.users_id = p.owner_users_id AND r.role = 'TUTOR' AND r.status = 'ACTIVE')
                    OR EXISTS (SELECT 1 FROM mh_user_roles r2 WHERE r2.users_id = p.owner_users_id AND r2.role = 'ADMIN' AND r2.status = 'ACTIVE'))
             ORDER BY p.id DESC LIMIT ? OFFSET ?",
            [max(1, min(200, $limit)), max(0, $offset)]
        );
        $videos = $this->gateway->videosByIds(array_map('intval', array_column($rows, 'videos_id')));
        foreach ($rows as &$r) {
            $r['video'] = $videos[(int) $r['videos_id']] ?? null;
        }
        unset($r);
        return $rows;
    }

    /** @return array<int,array<string,mixed>> every product (admin overview), newest first */
    public function allProducts(?string $status = null, int $limit = 200, int $offset = 0): array
    {
        $params = [];
        $where = '';
        if ($status !== null && $status !== '') {
            $where = ' WHERE publication_status = ?';
            $params[] = Validator::enum($status, ['DRAFT', 'PUBLISHED', 'ARCHIVED'], 'status');
        }
        $params[] = max(1, min(500, $limit));
        $params[] = max(0, $offset);
        $rows = $this->db->all('SELECT * FROM mh_video_products' . $where . ' ORDER BY id DESC LIMIT ? OFFSET ?', $params);
        $videos = $this->gateway->videosByIds(array_map('intval', array_column($rows, 'videos_id')));
        foreach ($rows as &$r) {
            $r['video'] = $videos[(int) $r['videos_id']] ?? null;
        }
        unset($r);
        return $rows;
    }

    // ----------------------------------------------------------------------------- plans ----

    /** @return array<int,array<string,mixed>> */
    public function plans(bool $onlyActive = false): array
    {
        return $this->db->all('SELECT * FROM mh_membership_plans' . ($onlyActive ? " WHERE status = 'ACTIVE'" : '') . ' ORDER BY sort_order, id');
    }

    public function plan(int $id): ?array
    {
        return $this->db->row('SELECT * FROM mh_membership_plans WHERE id = ?', [$id]);
    }

    /**
     * Create (no id) or edit (id) a plan. Basic (tier 0) is free and implicit; every paid plan needs tier >= 1 and a price.
     * Editing a price never changes existing orders (they snapshot the price).
     */
    public function savePlan(Actor $admin, array $input): array
    {
        if (!$admin->isAdmin()) {
            throw ServiceException::forbidden();
        }
        $code = strtolower(Validator::token($input['code'] ?? '', 2, 32, 'code'));
        $name = Validator::text($input['name'] ?? '', 2, 80, 'name');
        $desc = Validator::optionalText($input['description'] ?? null, 255, 'description') ?? '';
        $tier = Validator::intRange($input['tier_level'] ?? null, 0, 100, 'tier level');
        $price = Validator::intRange($input['price_minor'] ?? null, 0, Money::MAX_MINOR, 'price');
        $currency = Validator::currency($input['currency'] ?? $this->settings->get(Settings::CURRENCY));
        $interval = Validator::enum($input['billing_interval'] ?? '', ['MONTH', 'QUARTER', 'YEAR'], 'billing interval');
        $status = Validator::enum($input['status'] ?? 'ACTIVE', ['ACTIVE', 'INACTIVE'], 'status');
        $sort = Validator::intRange($input['sort_order'] ?? 0, 0, 100000, 'sort order');
        if ($tier === 0 && $price !== 0) {
            throw ServiceException::validation('The Basic plan (tier 0) is free');
        }
        if ($tier > 0 && $price <= 0) {
            throw ServiceException::validation('A paid plan needs a price');
        }
        $now = SystemClock::sql($this->clock->now());
        $id = isset($input['id']) && $input['id'] !== '' ? Validator::id($input['id'], 'plan') : null;
        try {
            return $this->db->transaction(function () use ($admin, $id, $code, $name, $desc, $tier, $price, $currency, $interval, $status, $sort, $now) {
                if ($id === null) {
                    $id = $this->db->insert(
                        'INSERT INTO mh_membership_plans (code, name, description, tier_level, price_minor, currency, billing_interval, status, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$code, $name, $desc, $tier, $price, $currency, $interval, $status, $sort, $now, $now]
                    );
                    $this->audit->record($admin, 'PLAN_CREATED', 'plan', $id, ['code' => $code, 'price_minor' => $price, 'tier_level' => $tier]);
                } else {
                    if ($this->plan($id) === null) {
                        throw ServiceException::notFound('Plan not found');
                    }
                    $this->db->exec(
                        'UPDATE mh_membership_plans SET code = ?, name = ?, description = ?, tier_level = ?, price_minor = ?, currency = ?, billing_interval = ?, status = ?, sort_order = ?, updated_at = ? WHERE id = ?',
                        [$code, $name, $desc, $tier, $price, $currency, $interval, $status, $sort, $now, $id]
                    );
                    $this->audit->record($admin, 'PLAN_UPDATED', 'plan', $id, ['code' => $code, 'price_minor' => $price, 'tier_level' => $tier, 'status' => $status]);
                }
                return $this->plan($id);
            });
        } catch (DbException $e) {
            if ($e->isDuplicateKey()) {
                throw ServiceException::conflict('A plan with this code already exists');
            }
            throw $e;
        }
    }

    public function setPlanStatus(Actor $admin, int $id, string $status): array
    {
        if (!$admin->isAdmin()) {
            throw ServiceException::forbidden();
        }
        $status = Validator::enum($status, ['ACTIVE', 'INACTIVE'], 'status');
        if ($this->plan($id) === null) {
            throw ServiceException::notFound('Plan not found');
        }
        $this->db->exec('UPDATE mh_membership_plans SET status = ?, updated_at = ? WHERE id = ?', [$status, SystemClock::sql($this->clock->now()), $id]);
        $this->audit->record($admin, 'PLAN_STATUS_SET', 'plan', $id, ['status' => $status]);
        return $this->plan($id);
    }

    // -------------------------------------------------------------------------- internals ----

    private function setStatus(Actor $actor, int $videosId, string $to, string $auditAction, bool $adminOnly): array
    {
        if ($adminOnly && !$actor->isAdmin()) {
            throw ServiceException::forbidden();
        }
        $video = $this->requireManageableVideo($actor, $videosId);
        $n = $this->db->exec('UPDATE mh_video_products SET publication_status = ?, updated_at = ? WHERE videos_id = ?', [$to, SystemClock::sql($this->clock->now()), $video['id']]);
        if ($n === 0 && $this->product($video['id']) === null) {
            throw ServiceException::notFound('This video has no sale policy yet');
        }
        $this->audit->record($actor, $auditAction, 'video', $video['id']);
        return $this->product($video['id']);
    }

    /** The video must exist; the actor must be an admin, or an ACTIVE tutor who owns it. */
    private function requireManageableVideo(Actor $actor, int $videosId): array
    {
        $video = $this->gateway->video(Validator::id($videosId, 'video'));
        if ($video === null) {
            throw ServiceException::notFound('Video not found');
        }
        if ($actor->isAdmin()) {
            return $video;
        }
        $mine = $actor->usersId > 0 && $video['users_id'] === $actor->usersId;
        if (!$mine || !$this->roles->resolve($actor->usersId)->isActiveTutor()) {
            // Same answer as "not found" for foreign videos: do not reveal that the id exists.
            throw ServiceException::forbidden();
        }
        return $video;
    }

    private function nullableInt($value, int $min, int $max, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        return Validator::intRange($value, $min, $max, $field);
    }
}
