<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                Env::get('DB_HOST', 'localhost'),
                (int) Env::get('DB_PORT', '3306'),
                Env::get('DB_NAME', '')
            );
            self::$pdo = new PDO($dsn, Env::get('DB_USER', ''), Env::get('DB_PASS', ''), [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ]);
            self::$pdo->exec("SET time_zone = '+00:00'");
        }
        return self::$pdo;
    }

    /**
     * Runs $fn inside a transaction. Callbacks registered with afterCommit()
     * (e.g. realtime notifications) run only once the data is durable.
     */
    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            self::$afterCommit = [];
            throw $e;
        }
        $callbacks = self::$afterCommit;
        self::$afterCommit = [];
        foreach ($callbacks as $cb) {
            $cb();
        }
        return $result;
    }

    private static array $afterCommit = [];

    /**
     * Runs $fn while holding a named database lock, so "check then insert" sequences from
     * simultaneous requests run one at a time (e.g. two friends banning the same champion).
     * Taken outside any transaction so the check inside sees rows committed by the previous holder.
     * Lock names are server-wide, and shared hosts share the server, so they are scoped to this database.
     */
    public static function withLock(string $name, callable $fn): mixed
    {
        $pdo = self::pdo();
        $st = $pdo->prepare('SELECT GET_LOCK(CONCAT(DATABASE(), ?), 10)');
        $st->execute([':' . $name]);
        if ((int) $st->fetchColumn() !== 1) {
            throw new HttpException(503, 'The server is busy. Please try again.');
        }
        try {
            return $fn();
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(CONCAT(DATABASE(), ?))')->execute([':' . $name]);
        }
    }

    /** True for a unique-key violation (a duplicate that slipped past an application check). */
    public static function isDuplicateKey(\Throwable $e): bool
    {
        return $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    public static function afterCommit(callable $cb): void
    {
        if (self::pdo()->inTransaction()) {
            self::$afterCommit[] = $cb;
        } else {
            $cb();
        }
    }
}
