<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Core\HttpException;
use PDO;

/** Shared helpers. All SQL uses prepared statements; identifiers only ever come from code. */
abstract class Repository
{
    protected function db(): PDO
    {
        return Database::pdo();
    }

    protected function one(string $sql, array $params = []): ?array
    {
        $st = $this->db()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    protected function all(string $sql, array $params = []): array
    {
        $st = $this->db()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    protected function run(string $sql, array $params = []): int
    {
        $st = $this->db()->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }

    protected function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $cols),
            implode(', ', array_fill(0, count($cols), '?'))
        );
        $this->run($sql, array_values($data));
        return (int) $this->db()->lastInsertId();
    }

    /**
     * Optimistic-locking update: succeeds only if the row still has $expectedVersion.
     * Throws 409 (with the current row) when someone else saved first, 404 if gone.
     */
    protected function updateVersioned(string $table, int $id, int $expectedVersion, array $data, ?int $userId, callable $fetchCurrent): void
    {
        $sets = [];
        foreach (array_keys($data) as $col) {
            $sets[] = "$col = ?";
        }
        $sets[] = 'version = version + 1';
        $params = array_values($data);
        if ($userId !== null && $table !== 'users') {
            $sets[] = 'updated_by = ?';
            $params[] = $userId;
        }
        $params[] = $id;
        $params[] = $expectedVersion;
        $sql = sprintf('UPDATE %s SET %s WHERE id = ? AND version = ?', $table, implode(', ', $sets));
        if ($this->run($sql, $params) === 0) {
            $current = $fetchCurrent($id);
            if ($current === null) {
                throw HttpException::notFound();
            }
            throw HttpException::conflict($current);
        }
    }

    /** Bumps the version of a parent row whose children (slots, tags) changed. */
    protected function bumpVersion(string $table, int $id, int $expectedVersion, int $userId, callable $fetchCurrent): void
    {
        $this->updateVersioned($table, $id, $expectedVersion, [], $userId, $fetchCurrent);
    }
}
