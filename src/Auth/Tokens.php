<?php
declare(strict_types=1);

namespace App\Auth;

/** One-time tokens (invites, password resets). Only the SHA-256 hash is stored. */
final class Tokens
{
    /** @return array{0:string,1:string} [rawToken, hash] */
    public static function generate(): array
    {
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        return [$raw, self::hash($raw)];
    }

    public static function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }
}
