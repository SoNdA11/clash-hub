<?php
declare(strict_types=1);

namespace App\Repositories;

final class StrategyRepository extends Repository
{
    public function list(): array
    {
        return $this->all('SELECT s.id, s.name, s.color, (SELECT COUNT(*) FROM composition_strategies cs WHERE cs.strategy_id = s.id) AS usage_count FROM strategies s ORDER BY s.name');
    }

    public function findByName(string $name): ?array
    {
        return $this->one('SELECT id, name, color FROM strategies WHERE name = ?', [$name]);
    }

    public function create(string $name, string $color, int $userId): int
    {
        return $this->insert('strategies', ['name' => $name, 'color' => $color, 'created_by' => $userId]);
    }

    public function delete(int $id): int
    {
        return $this->run('DELETE FROM strategies WHERE id = ?', [$id]);
    }

    /** @param list<int> $ids */
    public function existingIds(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return array_map('intval', array_column($this->all("SELECT id FROM strategies WHERE id IN ($in)", $ids), 'id'));
    }
}
