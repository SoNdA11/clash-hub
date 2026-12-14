<?php
declare(strict_types=1);

namespace App\Domain;

enum Role: string
{
    case Member = 'member';
    case Strategist = 'strategist';
    case Admin = 'admin';

    private function rank(): int
    {
        return match ($this) {
            self::Member => 1,
            self::Strategist => 2,
            self::Admin => 3,
        };
    }

    public function atLeast(self $other): bool
    {
        return $this->rank() >= $other->rank();
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
