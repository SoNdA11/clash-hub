<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/** Read access to the champions table (filled by ChampionSync from Riot Data Dragon). */
final class ChampionCatalog
{
    public static function exists(int $id): bool
    {
        $st = Database::pdo()->prepare('SELECT 1 FROM champions WHERE id = ?');
        $st->execute([$id]);
        return (bool) $st->fetchColumn();
    }
}
