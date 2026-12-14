<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Repositories\SettingsRepository;
use App\Services\ChampionSync;

final class ChampionController
{
    public function index(Request $r): array
    {
        $rows = Database::pdo()->query('SELECT id, ddragon_id, name, title, tags, image, ddragon_version FROM champions ORDER BY name')->fetchAll();
        foreach ($rows as &$row) {
            $row['tags'] = $row['tags'] === '' ? [] : explode(',', $row['tags']);
        }
        return ['version' => (new SettingsRepository())->get('ddragon_version'), 'champions' => $rows];
    }

    public function sync(Request $r): array
    {
        return (new ChampionSync())->sync(Auth::id(), ($r->body()['force'] ?? false) === true);
    }
}
