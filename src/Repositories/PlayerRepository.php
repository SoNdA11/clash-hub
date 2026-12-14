<?php
declare(strict_types=1);

namespace App\Repositories;

final class PlayerRepository extends Repository
{
    private const COLS = 'p.id, p.user_id, p.name, p.primary_lane, p.secondary_lane, p.notes, p.is_active,
        p.version, p.created_by, p.updated_by, p.created_at, p.updated_at,
        (p.user_id IS NULL) AS is_guest, u.role,
        IF(p.user_id IS NULL, p.avatar_champion_id, u.avatar_champion_id) AS avatar_champion_id,
        CASE WHEN u.avatar_file IS NOT NULL THEN CONCAT("/api/avatars/", u.id, "?v=", LEFT(u.avatar_file, 12))
             WHEN p.user_id IS NULL AND p.avatar_file IS NOT NULL THEN CONCAT("/api/players/", p.id, "/avatar?v=", LEFT(p.avatar_file, 12))
        END AS avatar_url';

    public function find(int $id): ?array
    {
        return $this->normalize($this->one('SELECT ' . self::COLS . ' FROM players p LEFT JOIN users u ON u.id = p.user_id WHERE p.id = ?', [$id]));
    }

    public function findByUser(int $userId): ?array
    {
        return $this->normalize($this->one('SELECT ' . self::COLS . ' FROM players p LEFT JOIN users u ON u.id = p.user_id WHERE p.user_id = ?', [$userId]));
    }

    public function list(bool $includeInactive = false): array
    {
        $where = $includeInactive ? '' : 'WHERE p.is_active = 1';
        $rows = $this->all('SELECT ' . self::COLS . " FROM players p LEFT JOIN users u ON u.id = p.user_id $where ORDER BY is_guest, p.name");
        return array_map(fn ($r) => $this->normalize($r), $rows);
    }

    public function create(array $data): int
    {
        return $this->insert('players', $data);
    }

    public function update(int $id, int $version, array $data, int $userId): void
    {
        $this->updateVersioned('players', $id, $version, $data, $userId, fn ($id) => $this->find($id));
    }

    /** Keeps the linked player row in sync with the user's profile (no version check: system-owned). */
    public function syncFromUser(int $userId, array $data): void
    {
        $sets = implode(', ', array_map(fn ($c) => "$c = ?", array_keys($data)));
        $this->run("UPDATE players SET $sets, version = version + 1 WHERE user_id = ?", [...array_values($data), $userId]);
    }

    /** Uploaded photo of a guest player (account players' photos live on users). */
    public function avatarFile(int $id): ?string
    {
        $row = $this->one('SELECT avatar_file FROM players WHERE id = ?', [$id]);
        return $row['avatar_file'] ?? null;
    }

    /** Sets or clears a guest's photo and returns the previous file name (to delete it after commit). */
    public function setAvatarFile(int $id, ?string $file, int $userId): ?string
    {
        $old = $this->avatarFile($id);
        $this->run('UPDATE players SET avatar_file = ?, version = version + 1, updated_by = ? WHERE id = ?', [$file, $userId, $id]);
        return $old;
    }

    public function delete(int $id): void
    {
        $this->run('DELETE FROM players WHERE id = ?', [$id]);
    }

    private function normalize(?array $r): ?array
    {
        if ($r !== null) {
            $r['is_guest'] = (bool) $r['is_guest'];
            $r['is_active'] = (bool) $r['is_active'];
        }
        return $r;
    }
}
