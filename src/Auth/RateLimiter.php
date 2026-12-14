<?php
declare(strict_types=1);

namespace App\Auth;

use App\Core\Database;

/** Login throttling backed by the login_attempts table (works on any shared host). */
final class RateLimiter
{
    private const WINDOW_MINUTES = 15;
    private const MAX_PER_USER = 5;
    private const MAX_PER_IP = 20;

    public function tooManyAttempts(string $username, string $ip): bool
    {
        $st = Database::pdo()->prepare(
            'SELECT
               SUM(username = ? AND success = 0) AS by_user,
               SUM(ip = ? AND success = 0)       AS by_ip
             FROM login_attempts
             WHERE created_at > UTC_TIMESTAMP() - INTERVAL ' . self::WINDOW_MINUTES . ' MINUTE
               AND (username = ? OR ip = ?)'
        );
        $st->execute([$username, $ip, $username, $ip]);
        $row = $st->fetch();
        return (int) $row['by_user'] >= self::MAX_PER_USER || (int) $row['by_ip'] >= self::MAX_PER_IP;
    }

    public function hit(string $username, string $ip, bool $success): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO login_attempts (username, ip, success) VALUES (?, ?, ?)')
            ->execute([mb_substr($username, 0, 64), $ip, (int) $success]);
        if ($success) {
            // A successful login clears this user's failure streak.
            $pdo->prepare('DELETE FROM login_attempts WHERE username = ? AND success = 0')->execute([$username]);
        }
        if (random_int(1, 50) === 1) {
            $pdo->exec('DELETE FROM login_attempts WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
        }
    }

    public static function windowMinutes(): int
    {
        return self::WINDOW_MINUTES;
    }
}
