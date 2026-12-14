<?php
declare(strict_types=1);

namespace App\Auth;

use App\Core\Session;
use App\Domain\Role;
use App\Repositories\UserRepository;

/** Current-request authentication state. The user is reloaded from the DB on every request,
 *  so role changes and deactivations take effect immediately. */
final class Auth
{
    private static ?array $user = null;
    private static bool $loaded = false;

    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $id = Session::get('user_id');
            if (is_int($id)) {
                $repo = new UserRepository();
                $user = $repo->find($id);
                // The stamp changes whenever the password changes, which signs out every other session.
                $stampOk = $user !== null && hash_equals(self::stamp((string) $repo->passwordHash($id)), (string) Session::get('auth_stamp'));
                if ($user !== null && (int) $user['is_active'] === 1 && $stampOk) {
                    self::$user = $user;
                } else {
                    Session::destroy();
                }
            }
        }
        return self::$user;
    }

    public static function id(): int
    {
        return (int) (self::user()['id'] ?? 0);
    }

    public static function role(): Role
    {
        return Role::from(self::user()['role'] ?? 'member');
    }

    public static function login(int $userId): void
    {
        Session::regenerate();
        Session::set('user_id', $userId);
        Session::set('auth_stamp', self::stamp((string) (new UserRepository())->passwordHash($userId)));
        self::$loaded = false;
    }

    private static function stamp(string $passwordHash): string
    {
        return substr(hash('sha256', $passwordHash), 0, 32);
    }

    public static function logout(): void
    {
        Session::destroy();
        self::$user = null;
        self::$loaded = true;
    }
}
