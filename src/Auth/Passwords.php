<?php
declare(strict_types=1);

namespace App\Auth;

use App\Core\Validator;

final class Passwords
{
    public const MIN_LENGTH = 8;
    public const MAX_LENGTH = 72; // bcrypt limit

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function validate(Validator $v, string $field = 'password'): string
    {
        return $v->string($field, self::MIN_LENGTH, self::MAX_LENGTH);
    }
}
