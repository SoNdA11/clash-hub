<?php
declare(strict_types=1);

namespace App\Repositories;

final class UserRepository extends Repository
{
    private const PUBLIC_COLS = 'u.id, u.username, u.display_name, u.role, u.primary_lane, u.secondary_lane,
        u.avatar_champion_id, u.is_active, u.last_login_at, u.version, u.created_at, u.updated_at, p.id AS player_id,
        IF(u.avatar_file IS NULL, NULL, CONCAT("/api/avatars/", u.id, "?v=", LEFT(u.avatar_file, 12))) AS avatar_url';

    public function find(int $id): ?array
    {
        return $this->one('SELECT ' . self::PUBLIC_COLS . ' FROM users u LEFT JOIN players p ON p.user_id = u.id WHERE u.id = ?', [$id]);
    }

    public function avatarFile(int $id): ?string
    {
        $row = $this->one('SELECT avatar_file FROM users WHERE id = ?', [$id]);
        return $row['avatar_file'] ?? null;
    }

    /** Sets (or clears) the photo file name; returns the previous one so it can be deleted. */
    public function setAvatarFile(int $id, ?string $file): ?string
    {
        $old = $this->avatarFile($id);
        $this->run('UPDATE users SET avatar_file = ?, version = version + 1 WHERE id = ?', [$file, $id]);
        return $old;
    }

    public function findWithHash(string $username): ?array
    {
        return $this->one('SELECT id, username, password_hash, is_active FROM users WHERE username = ?', [$username]);
    }

    public function passwordHash(int $id): ?string
    {
        return $this->one('SELECT password_hash FROM users WHERE id = ?', [$id])['password_hash'] ?? null;
    }

    public function usernameExists(string $username): bool
    {
        return $this->one('SELECT 1 FROM users WHERE username = ?', [$username]) !== null;
    }

    public function list(): array
    {
        return $this->all('SELECT ' . self::PUBLIC_COLS . ' FROM users u LEFT JOIN players p ON p.user_id = u.id ORDER BY u.is_active DESC, u.display_name');
    }

    public function create(array $data): int
    {
        return $this->insert('users', $data);
    }

    public function update(int $id, int $version, array $data): void
    {
        $this->updateVersioned('users', $id, $version, $data, null, fn ($id) => $this->find($id));
    }

    public function setPassword(int $id, string $hash): void
    {
        $this->run('UPDATE users SET password_hash = ?, version = version + 1 WHERE id = ?', [$hash, $id]);
    }

    public function touchLogin(int $id): void
    {
        $this->run('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
    }

    public function countActiveAdmins(): int
    {
        return (int) $this->one("SELECT COUNT(*) AS c FROM users WHERE role = 'admin' AND is_active = 1")['c'];
    }

    public function count(): int
    {
        return (int) $this->one('SELECT COUNT(*) AS c FROM users')['c'];
    }
}
