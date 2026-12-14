<?php
declare(strict_types=1);

namespace App\Repositories;

final class InviteRepository extends Repository
{
    public function create(string $tokenHash, string $role, string $note, int $createdBy, int $ttlHours): int
    {
        $this->run(
            'INSERT INTO invites (token_hash, role, note, created_by, expires_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ? HOUR)',
            [$tokenHash, $role, $note, $createdBy, $ttlHours]
        );
        return (int) $this->db()->lastInsertId();
    }

    /** A usable invite: not used, not revoked, not expired. Locks the row when inside a transaction. */
    public function findUsable(string $tokenHash, bool $lock = false): ?array
    {
        return $this->one(
            'SELECT * FROM invites WHERE token_hash = ? AND used_at IS NULL AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()'
            . ($lock ? ' FOR UPDATE' : ''),
            [$tokenHash]
        );
    }

    public function markUsed(int $id, int $userId): void
    {
        $this->run('UPDATE invites SET used_at = UTC_TIMESTAMP(), used_by = ? WHERE id = ?', [$userId, $id]);
    }

    public function revoke(int $id): int
    {
        return $this->run('UPDATE invites SET revoked_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL AND revoked_at IS NULL', [$id]);
    }

    public function list(): array
    {
        return $this->all(
            "SELECT i.id, i.role, i.note, i.expires_at, i.used_at, i.revoked_at, i.created_at,
                    c.display_name AS created_by_name, u.display_name AS used_by_name,
                    CASE WHEN i.used_at IS NOT NULL THEN 'used'
                         WHEN i.revoked_at IS NOT NULL THEN 'revoked'
                         WHEN i.expires_at <= UTC_TIMESTAMP() THEN 'expired'
                         ELSE 'pending' END AS status
               FROM invites i
               JOIN users c ON c.id = i.created_by
               LEFT JOIN users u ON u.id = i.used_by
              ORDER BY i.created_at DESC LIMIT 100"
        );
    }
}
