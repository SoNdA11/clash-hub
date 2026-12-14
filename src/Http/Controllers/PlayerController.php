<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Auth\Gate;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Validator;
use App\Domain\Lane;
use App\Repositories\PlayerRepository;
use App\Services\ActivityLogger;
use App\Services\ChampionCatalog;

/**
 * Players = everyone who can be placed in a lineup. Account players are managed via
 * their profile; guest players are created/edited by strategists and admins.
 */
final class PlayerController
{
    public function index(Request $r): array
    {
        return ['players' => (new PlayerRepository())->list(($r->query['all'] ?? '') === '1')];
    }

    public function show(Request $r): array
    {
        return ['player' => (new PlayerRepository())->find($r->param('id')) ?? throw HttpException::notFound('Player')];
    }

    public function store(Request $r): array
    {
        Gate::authorize('manage-guests');
        $data = $this->validated($r);
        $players = new PlayerRepository();
        $id = Database::transaction(function () use ($players, $data) {
            $id = $players->create($data + ['created_by' => Auth::id(), 'updated_by' => Auth::id()]);
            ActivityLogger::record('player', $id, 'created', "Guest player {$data['name']} added");
            return $id;
        });
        return ['player' => $players->find($id)];
    }

    public function update(Request $r): array
    {
        Gate::authorize('manage-guests');
        $players = new PlayerRepository();
        $player = $players->find($r->param('id')) ?? throw HttpException::notFound('Player');
        if (!$player['is_guest']) {
            throw new HttpException(422, 'Account players are edited from their own profile.');
        }
        $v = new Validator($r->body());
        $version = $v->int('version', 1);
        $data = $this->validated($r, $v);
        Database::transaction(function () use ($players, $player, $version, $data) {
            $players->update($player['id'], $version, $data, Auth::id());
            ActivityLogger::record('player', $player['id'], 'updated', "Guest player {$data['name']} updated");
        });
        return ['player' => $players->find($player['id'])];
    }

    public function destroy(Request $r): array
    {
        Gate::authorize('manage-guests');
        $players = new PlayerRepository();
        $player = $players->find($r->param('id')) ?? throw HttpException::notFound('Player');
        if (!$player['is_guest']) {
            throw new HttpException(422, 'Account players cannot be deleted. Deactivate the user instead.');
        }
        $photo = $players->avatarFile($player['id']);
        Database::transaction(function () use ($players, $player) {
            $players->delete($player['id']);
            ActivityLogger::record('player', $player['id'], 'deleted', "Guest player {$player['name']} removed");
        });
        AvatarController::deleteFile($photo);
        return ['ok' => true];
    }

    private function validated(Request $r, ?Validator $v = null): array
    {
        $v ??= new Validator($r->body());
        $data = [
            'name' => $v->string('name', 2, 40),
            'primary_lane' => $v->enum('primary_lane', Lane::values(), false),
            'secondary_lane' => $v->enum('secondary_lane', Lane::values(), false),
            'notes' => $v->string('notes', 0, 500, false),
            'is_active' => (int) $v->bool('is_active', true),
            'avatar_champion_id' => $v->int('avatar_champion_id', 1, PHP_INT_MAX, false),
        ];
        if ($data['avatar_champion_id'] !== null && !ChampionCatalog::exists($data['avatar_champion_id'])) {
            $v->addError('avatar_champion_id', 'Unknown champion.');
        }
        $v->validate();
        return $data;
    }
}
