<?php
declare(strict_types=1);

namespace App\Core;

final class Session
{
    private const IDLE_TIMEOUT = 60 * 60 * 24 * 14; // 14 days

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = Env::get('APP_ENV') === 'production' || (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) self::IDLE_TIMEOUT);
        session_name('clashhub_sid');
        session_set_cookie_params([
            'lifetime' => self::IDLE_TIMEOUT,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        $now = time();
        if (isset($_SESSION['last_seen']) && $now - $_SESSION['last_seen'] > self::IDLE_TIMEOUT) {
            self::destroy();
            session_start();
        }
        $_SESSION['last_seen'] = $now;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    /** Call on login / privilege change to prevent session fixation. */
    public static function regenerate(): void
    {
        session_regenerate_id(true);
        unset($_SESSION['csrf']);
    }

    /** Release the session lock early so parallel requests are not serialized. */
    public static function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], '', $p['secure'], $p['httponly']);
            session_destroy();
        }
    }
}
