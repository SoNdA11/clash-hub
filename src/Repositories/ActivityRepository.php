<?php
declare(strict_types=1);

namespace App\Repositories;

final class ActivityRepository extends Repository
{
    public function create(?int $actorId, string $type, ?int $entityId, string $action, string $summary): int
    {
        return $this->insert('activity_log', [
            'actor_id' => $actorId,
            'entity_type' => $type,
            'entity_id' => $entityId,
            'action' => $action,
            'summary' => mb_substr($summary, 0, 255),
        ]);
    }

    public function recent(int $limit = 30): array
    {
        return $this->all(
            'SELECT a.id, a.actor_id, u.display_name AS actor_name, a.entity_type, a.entity_id, a.action, a.summary, a.created_at
               FROM activity_log a LEFT JOIN users u ON u.id = a.actor_id
              ORDER BY a.id DESC LIMIT ' . max(1, min(100, $limit))
        );
    }

    /** Changes after a given log id (used by clients to catch up / poll). */
    public function since(int $afterId, int $limit = 200): array
    {
        return $this->all(
            'SELECT a.id, a.actor_id, u.display_name AS actor_name, a.entity_type, a.entity_id, a.action, a.summary, a.created_at
               FROM activity_log a LEFT JOIN users u ON u.id = a.actor_id
              WHERE a.id > ? ORDER BY a.id ASC LIMIT ' . max(1, min(500, $limit)),
            [$afterId]
        );
    }

    public function lastId(): int
    {
        return (int) ($this->one('SELECT MAX(id) AS m FROM activity_log')['m'] ?? 0);
    }
}
