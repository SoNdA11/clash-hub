<?php
declare(strict_types=1);

namespace App\Repositories;

final class PasswordResetRepository extends Repository
{
    public function create(int $userId, string $tokenHash, int $createdBy, int $ttlMinutes): void
    {
        // Only one active link per user.
        $this->run('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND used_at IS NULL', [$userId]);
        $this->run(
            'INSERT INTO password_resets (user_id, token_hash, created_by, expires_at) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL ? MINUTE)',
            [$userId, $tokenHash, $createdBy, $ttlMinutes]
        );
    }

    public function findUsable(string $tokenHash, bool $lock = false): ?array
    {
        return $this->one(
            'SELECT r.*, u.username, u.display_name FROM password_resets r JOIN users u ON u.id = r.user_id
              WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > UTC_TIMESTAMP() AND u.is_active = 1'
            . ($lock ? ' FOR UPDATE' : ''),
            [$tokenHash]
        );
    }

    public function markUsed(int $id): void
    {
        $this->run('UPDATE password_resets SET used_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
    }
}
