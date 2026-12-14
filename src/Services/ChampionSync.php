<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Repositories\SettingsRepository;

/**
 * Imports the champion list from Riot Data Dragon (public, no API key).
 * Only metadata + image file names are stored; portraits are loaded from Riot's CDN.
 */
final class ChampionSync
{
    private const BASE = 'https://ddragon.leagueoflegends.com';

    /** @return array{version:string, count:int, changed:bool} */
    public function sync(?int $userId = null, bool $force = false): array
    {
        $versions = $this->fetchJson(self::BASE . '/api/versions.json');
        $latest = is_array($versions) ? (string) ($versions[0] ?? '') : '';
        if (!preg_match('/^\d+\.\d+\.\d+$/', $latest)) {
            throw new HttpException(502, 'Could not read the latest Data Dragon version.');
        }
        $settings = new SettingsRepository();
        if (!$force && $settings->get('ddragon_version') === $latest) {
            return ['version' => $latest, 'count' => $this->count(), 'changed' => false];
        }

        $data = $this->fetchJson(self::BASE . "/cdn/$latest/data/en_US/champion.json");
        $list = $data['data'] ?? null;
        if (!is_array($list) || count($list) < 100) {
            throw new HttpException(502, 'Unexpected champion data from Data Dragon.');
        }

        Database::transaction(function () use ($list, $latest, $settings, $userId) {
            $st = Database::pdo()->prepare(
                'INSERT INTO champions (id, ddragon_id, name, title, tags, image, ddragon_version)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE ddragon_id = VALUES(ddragon_id), name = VALUES(name), title = VALUES(title),
                   tags = VALUES(tags), image = VALUES(image), ddragon_version = VALUES(ddragon_version)'
            );
            foreach ($list as $c) {
                $st->execute([
                    (int) $c['key'],
                    mb_substr((string) $c['id'], 0, 40),
                    mb_substr((string) $c['name'], 0, 60),
                    mb_substr((string) ($c['title'] ?? ''), 0, 120),
                    mb_substr(implode(',', (array) ($c['tags'] ?? [])), 0, 120),
                    mb_substr((string) ($c['image']['full'] ?? $c['id'] . '.png'), 0, 80),
                    $latest,
                ]);
            }
            $settings->set('ddragon_version', $latest, $userId);
            ActivityLogger::record('champions', null, 'updated', 'Champion list synced to patch ' . $latest);
        });

        return ['version' => $latest, 'count' => $this->count(), 'changed' => true];
    }

    private function count(): int
    {
        return (int) Database::pdo()->query('SELECT COUNT(*) FROM champions')->fetchColumn();
    }

    private function fetchJson(string $url): mixed
    {
        $ctx = stream_context_create(['http' => [
            'timeout' => 20,
            'header' => "Accept: application/json\r\nUser-Agent: ClashHub/1.0\r\n",
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            throw new HttpException(502, 'Could not reach Riot Data Dragon.');
        }
        return json_decode($raw, true);
    }
}
