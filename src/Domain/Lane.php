<?php
declare(strict_types=1);

namespace App\Domain;

enum Lane: string
{
    case Top = 'top';
    case Jungle = 'jungle';
    case Mid = 'mid';
    case Adc = 'adc';
    case Support = 'support';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
