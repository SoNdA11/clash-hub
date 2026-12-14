<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Domain\Lane;

final class LineupRepository extends Repository
{
    private const SELECT = 'SELECT l.*, cu.display_name AS created_by_name, uu.display_name AS updated_by_name,
            c.name AS composition_name, e.name AS clash_event_name
          FROM lineups l
          LEFT JOIN users cu ON cu.id = l.created_by
          LEFT JOIN users uu ON uu.id = l.updated_by
          LEFT JOIN compositions c ON c.id = l.composition_id
          LEFT JOIN clash_events e ON e.id = l.clash_event_id';

    public function list(): array
    {
        return $this->hydrate($this->all(self::SELECT . ' WHERE l.archived_at IS NULL ORDER BY l.updated_at DESC'));
    }

    public function find(int $id): ?array
    {
        $row = $this->one(self::SELECT . ' WHERE l.id = ? AND l.archived_at IS NULL', [$id]);
        return $row ? $this->hydrate([$row])[0] : null;
    }

    public function create(array $fields, array $slots, int $userId, ?int $parentId = null): int
    {
        $id = $this->insert('lineups', $fields + ['parent_id' => $parentId, 'created_by' => $userId, 'updated_by' => $userId]);
        $this->saveSlots($id, $slots);
        return $id;
    }

    public function update(int $id, int $version, array $fields, array $slots, int $userId): void
    {
        $this->updateVersioned('lineups', $id, $version, $fields, $userId, fn ($id) => $this->find($id));
        $this->run('DELETE FROM lineup_slots WHERE lineup_id = ?', [$id]);
        $this->saveSlots($id, $slots);
    }

    public function delete(int $id): void
    {
        $this->run('DELETE FROM lineups WHERE id = ?', [$id]);
    }

    private function saveSlots(int $id, array $slots): void
    {
        $st = $this->db()->prepare('INSERT INTO lineup_slots (lineup_id, lane, player_id, champion_id, notes) VALUES (?, ?, ?, ?, ?)');
        foreach ($slots as $lane => $s) {
            $st->execute([$id, $lane, $s['player_id'], $s['champion_id'], $s['notes']]);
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
        foreach ($this->all("SELECT lineup_id, lane, player_id, champion_id, notes FROM lineup_slots WHERE lineup_id IN ($in)", $ids) as $s) {
            $slots[$s['lineup_id']][$s['lane']] = ['player_id' => $s['player_id'], 'champion_id' => $s['champion_id'], 'notes' => $s['notes']];
        }
        foreach ($rows as &$r) {
            $r['slots'] = [];
            foreach (Lane::values() as $lane) {
                $r['slots'][$lane] = $slots[$r['id']][$lane] ?? ['player_id' => null, 'champion_id' => null, 'notes' => ''];
            }
            unset($r['archived_at']);
        }
        return $rows;
    }
}
