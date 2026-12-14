<?php
declare(strict_types=1);

namespace App\Repositories;

final class DraftRepository extends Repository
{
    private const SELECT = 'SELECT d.*, c.name AS champion_name, u.display_name AS updated_by_name
          FROM draft_priorities d JOIN champions c ON c.id = d.champion_id LEFT JOIN users u ON u.id = d.updated_by';

    /** $matchId null = group-wide priorities. */
    public function list(?int $matchId): array
    {
        return $matchId === null
            ? $this->all(self::SELECT . ' WHERE d.clash_match_id IS NULL ORDER BY d.kind, d.tier, d.sort_order, c.name')
            : $this->all(self::SELECT . ' WHERE d.clash_match_id = ? ORDER BY d.kind, d.tier, d.sort_order, c.name', [$matchId]);
    }

    public function find(int $id): ?array
    {
        return $this->one(self::SELECT . ' WHERE d.id = ?', [$id]);
    }

    public function duplicateExists(?int $matchId, int $championId, string $kind, int $exceptId = 0): bool
    {
        return $this->one(
            'SELECT 1 FROM draft_priorities WHERE clash_match_id <=> ? AND champion_id = ? AND kind = ? AND id <> ?',
            [$matchId, $championId, $kind, $exceptId]
        ) !== null;
    }

    public function create(array $data, int $userId): int
    {
        $data['sort_order'] = (int) $this->one(
            'SELECT COALESCE(MAX(sort_order), -1) + 1 AS n FROM draft_priorities WHERE clash_match_id <=> ? AND kind = ?',
            [$data['clash_match_id'], $data['kind']]
        )['n'];
        return $this->insert('draft_priorities', $data + ['created_by' => $userId, 'updated_by' => $userId]);
    }

    public function update(int $id, int $version, array $data, int $userId): void
    {
        $this->updateVersioned('draft_priorities', $id, $version, $data, $userId, fn ($id) => $this->find($id));
    }

    public function delete(int $id): void
    {
        $this->run('DELETE FROM draft_priorities WHERE id = ?', [$id]);
    }
}
