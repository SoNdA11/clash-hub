<?php
declare(strict_types=1);

namespace App\Repositories;

final class PoolRepository extends Repository
{
    private const COLS = 'e.id, e.player_id, e.champion_id, e.lane, e.mastery, e.priority, e.notes, e.version,
        e.created_by, e.updated_by, e.created_at, e.updated_at, c.name AS champion_name,
        (SELECT display_name FROM users WHERE id = e.updated_by) AS updated_by_name';

    public function find(int $id): ?array
    {
        return $this->one('SELECT ' . self::COLS . ' FROM champion_pool_entries e JOIN champions c ON c.id = e.champion_id WHERE e.id = ?', [$id]);
    }

    /** All entries of active players (optionally one player), ordered for display. */
    public function list(?int $playerId = null): array
    {
        $sql = 'SELECT ' . self::COLS . ' FROM champion_pool_entries e
                  JOIN champions c ON c.id = e.champion_id
                  JOIN players p ON p.id = e.player_id AND p.is_active = 1';
        $params = [];
        if ($playerId !== null) {
            $sql .= ' WHERE e.player_id = ?';
            $params[] = $playerId;
        }
        return $this->all($sql . ' ORDER BY e.player_id, FIELD(e.lane, "top","jungle","mid","adc","support"), e.priority, c.name', $params);
    }

    public function exists(int $playerId, int $championId, string $lane, ?int $exceptId = null): bool
    {
        return $this->one(
            'SELECT 1 FROM champion_pool_entries WHERE player_id = ? AND champion_id = ? AND lane = ? AND id <> ?',
            [$playerId, $championId, $lane, $exceptId ?? 0]
        ) !== null;
    }

    public function nextPriority(int $playerId, string $lane): int
    {
        return (int) $this->one('SELECT COALESCE(MAX(priority), -1) + 1 AS n FROM champion_pool_entries WHERE player_id = ? AND lane = ?', [$playerId, $lane])['n'];
    }

    public function create(array $data): int
    {
        return $this->insert('champion_pool_entries', $data);
    }

    public function update(int $id, int $version, array $data, int $userId): void
    {
        $this->updateVersioned('champion_pool_entries', $id, $version, $data, $userId, fn ($id) => $this->find($id));
    }

    public function delete(int $id): void
    {
        $this->run('DELETE FROM champion_pool_entries WHERE id = ?', [$id]);
    }

    /** Sets priorities from an ordered id list (only ids of this player+lane are touched). */
    public function reorder(int $playerId, string $lane, array $ids, int $userId): void
    {
        $st = $this->db()->prepare('UPDATE champion_pool_entries SET priority = ?, version = version + 1, updated_by = ? WHERE id = ? AND player_id = ? AND lane = ?');
        foreach (array_values($ids) as $i => $id) {
            $st->execute([$i, $userId, $id, $playerId, $lane]);
        }
    }

    /** Champions per lane for a player (used to suggest picks in lineups). */
    public function summary(): array
    {
        return $this->all(
            'SELECT e.player_id, e.lane, COUNT(*) AS count FROM champion_pool_entries e
               JOIN players p ON p.id = e.player_id AND p.is_active = 1 GROUP BY e.player_id, e.lane'
        );
    }
}
