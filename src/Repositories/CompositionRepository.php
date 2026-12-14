<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Lane;

final class CompositionRepository extends Repository
{
    public const TEXT_FIELDS = ['description', 'game_plan', 'strengths', 'weaknesses', 'win_conditions', 'notes'];

    public function list(int $viewerId): array
    {
        $rows = $this->all(
            'SELECT c.*, cu.display_name AS created_by_name, uu.display_name AS updated_by_name, p.name AS parent_name,
                    (SELECT COUNT(*) FROM favorites f WHERE f.composition_id = c.id) AS favorite_count,
                    EXISTS(SELECT 1 FROM favorites f WHERE f.composition_id = c.id AND f.user_id = ?) AS is_favorite
               FROM compositions c
               LEFT JOIN users cu ON cu.id = c.created_by
               LEFT JOIN users uu ON uu.id = c.updated_by
               LEFT JOIN compositions p ON p.id = c.parent_id
              WHERE c.archived_at IS NULL
              ORDER BY c.updated_at DESC',
            [$viewerId]
        );
        return $this->hydrate($rows);
    }

    public function find(int $id, int $viewerId = 0): ?array
    {
        $row = $this->one(
            'SELECT c.*, cu.display_name AS created_by_name, uu.display_name AS updated_by_name, p.name AS parent_name,
                    (SELECT COUNT(*) FROM favorites f WHERE f.composition_id = c.id) AS favorite_count,
                    EXISTS(SELECT 1 FROM favorites f WHERE f.composition_id = c.id AND f.user_id = ?) AS is_favorite
               FROM compositions c
               LEFT JOIN users cu ON cu.id = c.created_by
               LEFT JOIN users uu ON uu.id = c.updated_by
               LEFT JOIN compositions p ON p.id = c.parent_id
              WHERE c.id = ? AND c.archived_at IS NULL',
            [$viewerId, $id]
        );
        return $row ? $this->hydrate([$row])[0] : null;
    }

    public function create(array $fields, array $slots, array $strategyIds, int $userId, ?int $parentId = null): int
    {
        $id = $this->insert('compositions', $fields + ['parent_id' => $parentId, 'created_by' => $userId, 'updated_by' => $userId]);
        $this->saveChildren($id, $slots, $strategyIds);
        return $id;
    }

    /** Version check on the parent row protects fields, slots and strategies together. */
    public function update(int $id, int $version, array $fields, array $slots, array $strategyIds, int $userId): void
    {
        $this->updateVersioned('compositions', $id, $version, $fields, $userId, fn ($id) => $this->find($id, $userId));
        $this->run('DELETE FROM composition_slots WHERE composition_id = ?', [$id]);
        $this->run('DELETE FROM composition_strategies WHERE composition_id = ?', [$id]);
        $this->saveChildren($id, $slots, $strategyIds);
    }

    public function delete(int $id): void
    {
        $this->run('DELETE FROM compositions WHERE id = ?', [$id]);
    }

    public function setFavorite(int $id, int $userId, bool $fav): void
    {
        $fav
            ? $this->run('INSERT IGNORE INTO favorites (user_id, composition_id) VALUES (?, ?)', [$userId, $id])
            : $this->run('DELETE FROM favorites WHERE user_id = ? AND composition_id = ?', [$userId, $id]);
    }

    private function saveChildren(int $id, array $slots, array $strategyIds): void
    {
        $st = $this->db()->prepare('INSERT INTO composition_slots (composition_id, lane, champion_id, player_id, notes) VALUES (?, ?, ?, ?, ?)');
        foreach ($slots as $lane => $s) {
            $st->execute([$id, $lane, $s['champion_id'], $s['player_id'], $s['notes']]);
        }
        $st = $this->db()->prepare('INSERT INTO composition_strategies (composition_id, strategy_id) VALUES (?, ?)');
        foreach ($strategyIds as $sid) {
            $st->execute([$id, $sid]);
        }
    }

    private function hydrate(array $rows): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $slots = [];
        foreach ($this->all("SELECT composition_id, lane, champion_id, player_id, notes FROM composition_slots WHERE composition_id IN ($in)", $ids) as $s) {
            $slots[$s['composition_id']][$s['lane']] = ['champion_id' => $s['champion_id'], 'player_id' => $s['player_id'], 'notes' => $s['notes']];
        }
        $strats = [];
        foreach ($this->all("SELECT cs.composition_id, s.id, s.name, s.color FROM composition_strategies cs JOIN strategies s ON s.id = cs.strategy_id WHERE cs.composition_id IN ($in) ORDER BY s.name", $ids) as $s) {
            $strats[$s['composition_id']][] = ['id' => $s['id'], 'name' => $s['name'], 'color' => $s['color']];
        }
        foreach ($rows as &$r) {
            $r['slots'] = [];
            foreach (Lane::values() as $lane) {
                $r['slots'][$lane] = $slots[$r['id']][$lane] ?? ['champion_id' => null, 'player_id' => null, 'notes' => ''];
            }
            $r['strategies'] = $strats[$r['id']] ?? [];
            $r['is_favorite'] = (bool) $r['is_favorite'];
            unset($r['archived_at']);
        }
        return $rows;
    }
}
