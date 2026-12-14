<?php
declare(strict_types=1);

namespace App\Repositories;

/** Clash events (tournaments) and their matches. */
final class ClashRepository extends Repository
{
    public function events(): array
    {
        $events = $this->all('SELECT * FROM clash_events ORDER BY COALESCE(starts_on, DATE(created_at)) DESC, id DESC');
        $matches = $this->all('SELECT m.*, (SELECT COUNT(*) FROM draft_priorities d WHERE d.clash_match_id = m.id) AS priority_count
                                 FROM clash_matches m ORDER BY m.sort_order, m.id');
        $by = [];
        foreach ($matches as $m) {
            $by[$m['clash_event_id']][] = self::decode($m);
        }
        foreach ($events as &$e) {
            $e['matches'] = $by[$e['id']] ?? [];
        }
        return $events;
    }

    public function findEvent(int $id): ?array
    {
        return $this->one('SELECT * FROM clash_events WHERE id = ?', [$id]);
    }

    public function createEvent(array $data, int $userId): int
    {
        return $this->insert('clash_events', $data + ['created_by' => $userId, 'updated_by' => $userId]);
    }

    public function updateEvent(int $id, int $version, array $data, int $userId): void
    {
        $this->updateVersioned('clash_events', $id, $version, $data, $userId, fn ($id) => $this->findEvent($id));
    }

    public function deleteEvent(int $id): void
    {
        $this->run('DELETE FROM clash_events WHERE id = ?', [$id]);
    }

    public function findMatch(int $id): ?array
    {
        $m = $this->one('SELECT m.*, u.display_name AS updated_by_name FROM clash_matches m LEFT JOIN users u ON u.id = m.updated_by WHERE m.id = ?', [$id]);
        return $m ? self::decode($m) : null;
    }

    private static function decode(array $m): array
    {
        $m['opponent_players'] = json_decode((string) ($m['opponent_players'] ?? '[]'), true) ?: [];
        return $m;
    }

    public function createMatch(array $data, int $userId): int
    {
        $data['sort_order'] = (int) $this->one('SELECT COALESCE(MAX(sort_order), -1) + 1 AS n FROM clash_matches WHERE clash_event_id = ?', [$data['clash_event_id']])['n'];
        return $this->insert('clash_matches', $data + ['created_by' => $userId, 'updated_by' => $userId]);
    }

    public function updateMatch(int $id, int $version, array $data, int $userId): void
    {
        $this->updateVersioned('clash_matches', $id, $version, $data, $userId, fn ($id) => $this->findMatch($id));
    }

    public function deleteMatch(int $id): void
    {
        $this->run('DELETE FROM clash_matches WHERE id = ?', [$id]);
    }
}
