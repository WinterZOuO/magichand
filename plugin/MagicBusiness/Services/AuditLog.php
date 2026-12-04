<?php

namespace MagicBusiness\Services;

/**
 * Append-only audit trail (table mh_audit_logs, protected by triggers). Every privileged or financial action
 * calls record(). Details pass through Redactor, so secrets and payout instructions never reach the table.
 */
final class AuditLog
{
    /** @var Db */
    private $db;
    /** @var Clock */
    private $clock;

    public function __construct(Db $db, Clock $clock)
    {
        $this->db = $db;
        $this->clock = $clock;
    }

    /**
     * @param string|int $entityId
     */
    public function record(Actor $actor, string $action, string $entityType, $entityId, array $details = []): void
    {
        $json = $details ? json_encode(Redactor::value($details), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null;
        if ($json !== null && strlen($json) > 60000) {
            $json = substr($json, 0, 60000);
        }
        $this->db->insert(
            'INSERT INTO mh_audit_logs (created_at, actor_users_id, actor_role, action, entity_type, entity_id, details, ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                SystemClock::sql($this->clock->now()),
                $actor->usersId > 0 ? $actor->usersId : null,
                $actor->role,
                substr($action, 0, 64),
                substr($entityType, 0, 32),
                substr((string) $entityId, 0, 64),
                $json,
                $actor->ip !== null ? substr($actor->ip, 0, 45) : null,
            ]
        );
    }

    /** @return array<int,array<string,mixed>> newest first */
    public function search(?string $action = null, ?string $entityType = null, ?string $entityId = null, int $limit = 100, int $offset = 0): array
    {
        $where = [];
        $params = [];
        if ($action !== null && $action !== '') {
            $where[] = 'action = ?';
            $params[] = $action;
        }
        if ($entityType !== null && $entityType !== '') {
            $where[] = 'entity_type = ?';
            $params[] = $entityType;
        }
        if ($entityId !== null && $entityId !== '') {
            $where[] = 'entity_id = ?';
            $params[] = $entityId;
        }
        $params[] = max(1, min(500, $limit));
        $params[] = max(0, $offset);
        return $this->db->all(
            'SELECT * FROM mh_audit_logs' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT ? OFFSET ?',
            $params
        );
    }
}
