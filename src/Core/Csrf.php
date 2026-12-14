<?php
declare(strict_types=1);

namespace App\Core;

/** Synchronizer-token CSRF protection; the token travels in the X-CSRF-Token header. */
final class Csrf
{
    public static function token(): string
    {
        $token = Session::get('csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            Session::set('csrf', $token);
        }
        return $token;
    }

    public static function verify(Request $request): void
    {
        $sent = $request->header('X-CSRF-Token') ?? '';
        $expected = Session::get('csrf');
        if (!is_string($expected) || !hash_equals($expected, $sent)) {
            throw new HttpException(403, 'Your session expired. Please reload the page.', ['code' => 'csrf']);
        }
        // Defense in depth: reject cross-origin browser requests.
        $origin = $request->header('Origin');
        $host = $request->header('Host');
        if ($origin !== null && $host !== null && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . $host, PHP_URL_HOST)) {
            throw new HttpException(403, 'Cross-origin request rejected.');
        }
    }
}
