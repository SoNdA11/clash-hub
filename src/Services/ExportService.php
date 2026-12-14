<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/** Full JSON export of the group's data (no password hashes or tokens). Used by the admin
 *  download and by the daily backup cron. */
final class ExportService
{
    private const TABLES = [
        'users' => 'SELECT id, username, display_name, role, primary_lane, secondary_lane, avatar_champion_id, is_active, created_at FROM users',
        'players' => 'SELECT * FROM players',
        'champion_pool_entries' => 'SELECT * FROM champion_pool_entries',
        'strategies' => 'SELECT * FROM strategies',
        'compositions' => 'SELECT * FROM compositions',
        'composition_strategies' => 'SELECT * FROM composition_strategies',
        'composition_slots' => 'SELECT * FROM composition_slots',
        'favorites' => 'SELECT * FROM favorites',
        'clash_events' => 'SELECT * FROM clash_events',
        'clash_matches' => 'SELECT * FROM clash_matches',
        'lineups' => 'SELECT * FROM lineups',
        'lineup_slots' => 'SELECT * FROM lineup_slots',
        'draft_priorities' => 'SELECT * FROM draft_priorities',
        'settings' => 'SELECT name, value FROM settings',
    ];

    public static function json(): string
    {
        $out = ['exported_at' => gmdate('c'), 'format' => 'clash-hub-export-v1'];
        $pdo = Database::pdo();
        foreach (self::TABLES as $name => $sql) {
            $out[$name] = $pdo->query($sql)->fetchAll();
        }
        return json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
