<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Validator;
use App\Domain\Lane;
use App\Repositories\PlayerRepository;
use App\Services\ChampionCatalog;

/** Validates the 5 position slots shared by compositions and lineups. */
trait ValidatesSlots
{
    /** @return array<string, array{champion_id:?int, player_id:?int, notes:string}> */
    private function validateSlots(Validator $v, bool $uniquePlayers): array
    {
        $raw = $v->array('slots');
        $slots = [];
        $champs = [];
        $players = [];
        $playerRepo = new PlayerRepository();
        foreach (Lane::values() as $lane) {
            $s = is_array($raw[$lane] ?? null) ? $raw[$lane] : [];
            $sv = new Validator($s);
            $champion = $sv->int('champion_id', 1, PHP_INT_MAX, false);
            $player = $sv->int('player_id', 1, PHP_INT_MAX, false);
            $notes = $sv->string('notes', 0, 255, false);
            try {
                $sv->validate();
            } catch (\Throwable) {
                $v->addError("slots.$lane", 'Invalid slot.');
                continue;
            }
            if ($champion !== null) {
                if (!ChampionCatalog::exists($champion)) {
                    $v->addError("slots.$lane", 'Unknown champion.');
                } elseif (in_array($champion, $champs, true)) {
                    $v->addError("slots.$lane", 'This champion is already used in another position.');
                }
                $champs[] = $champion;
            }
            if ($player !== null) {
                $p = $playerRepo->find($player);
                if ($p === null || !$p['is_active']) {
                    $v->addError("slots.$lane", 'Unknown player.');
                } elseif ($uniquePlayers && in_array($player, $players, true)) {
                    $v->addError("slots.$lane", 'This player is already in another position.');
                }
                $players[] = $player;
            }
            $slots[$lane] = ['champion_id' => $champion, 'player_id' => $player, 'notes' => $notes];
        }
        return $slots;
    }

    private static function slotsSummary(array $slots): int
    {
        return count(array_filter($slots, fn ($s) => $s['champion_id'] !== null));
    }
}
