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
use App\Repositories\PoolRepository;
use App\Services\ActivityLogger;
use App\Services\ChampionCatalog;

final class PoolController
{
    public function index(Request $r): array
    {
        $playerId = isset($r->query['player_id']) ? (int) $r->query['player_id'] : null;
        return ['entries' => (new PoolRepository())->list($playerId)];
    }

    public function show(Request $r): array
    {
        return ['entry' => (new PoolRepository())->find($r->param('id')) ?? throw HttpException::notFound('Pool entry')];
    }

    public function store(Request $r): array
    {
        $player = $this->player($r->param('id'));
        Gate::authorize('edit-pool', $player);
        $v = new Validator($r->body());
        $data = $this->validated($v);
        $pool = new PoolRepository();
        // One writer per pool at a time: the duplicate check and the next pick priority stay correct
        // when several people add champions at once.
        $id = Database::withLock("pool:{$player['id']}", function () use ($pool, $player, $data, $v) {
            if ($pool->exists($player['id'], $data['champion_id'], $data['lane'])) {
                $v->addError('champion_id', 'Already in this pool for that lane.');
                $v->validate();
            }
            return Database::transaction(function () use ($pool, $player, $data) {
                $id = $pool->create($data + [
                    'player_id' => $player['id'],
                    'priority' => $pool->nextPriority($player['id'], $data['lane']),
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);
                $entry = $pool->find($id);
                ActivityLogger::record('pool', $id, 'created', "{$player['name']} added {$entry['champion_name']} ({$data['lane']})", ['player_id' => $player['id']]);
                return $id;
            });
        });
        return ['entry' => $pool->find($id)];
    }

    public function update(Request $r): array
    {
        $pool = new PoolRepository();
        $entry = $pool->find($r->param('id')) ?? throw HttpException::notFound('Pool entry');
        $player = $this->player($entry['player_id']);
        Gate::authorize('edit-pool', $player);
        $v = new Validator($r->body());
        $version = $v->int('version', 1);
        $data = $this->validated($v);
        Database::withLock("pool:{$player['id']}", function () use ($pool, $entry, $version, $data, $player, $v) {
            if ($pool->exists($player['id'], $data['champion_id'], $data['lane'], $entry['id'])) {
                $v->addError('champion_id', 'Already in this pool for that lane.');
                $v->validate();
            }
            if ($data['lane'] !== $entry['lane']) {
                $data['priority'] = $pool->nextPriority($player['id'], $data['lane']);
            }
            Database::transaction(function () use ($pool, $entry, $version, $data, $player) {
                $pool->update($entry['id'], $version, $data, Auth::id());
                ActivityLogger::record('pool', $entry['id'], 'updated', "{$player['name']} updated {$entry['champion_name']}", ['player_id' => $player['id']]);
            });
        });
        return ['entry' => $pool->find($entry['id'])];
    }

    public function destroy(Request $r): array
    {
        $pool = new PoolRepository();
        $entry = $pool->find($r->param('id')) ?? throw HttpException::notFound('Pool entry');
        $player = $this->player($entry['player_id']);
        Gate::authorize('edit-pool', $player);
        Database::transaction(function () use ($pool, $entry, $player) {
            $pool->delete($entry['id']);
            ActivityLogger::record('pool', $entry['id'], 'deleted', "{$player['name']} removed {$entry['champion_name']} ({$entry['lane']})", ['player_id' => $player['id']]);
        });
        return ['ok' => true];
    }

    /** PUT /api/players/{id}/pool/order  {lane, ids:[...]} */
    public function reorder(Request $r): array
    {
        $player = $this->player($r->param('id'));
        Gate::authorize('edit-pool', $player);
        $v = new Validator($r->body());
        $lane = $v->enum('lane', Lane::values());
        $ids = $v->intList('ids', 200);
        $v->validate();
        $pool = new PoolRepository();
        Database::transaction(function () use ($pool, $player, $lane, $ids) {
            $pool->reorder($player['id'], $lane, $ids, Auth::id());
            ActivityLogger::record('pool', null, 'updated', "{$player['name']} reordered their $lane picks", ['player_id' => $player['id']]);
        });
        return ['entries' => $pool->list($player['id'])];
    }

    private function player(int $id): array
    {
        $p = (new PlayerRepository())->find($id) ?? throw HttpException::notFound('Player');
        if ($p['is_guest']) {
            throw new HttpException(422, 'Guest players have no champion pool.');
        }
        return $p;
    }

    private function validated(Validator $v): array
    {
        $data = [
            'champion_id' => $v->int('champion_id', 1),
            'lane' => $v->enum('lane', Lane::values()),
            'mastery' => $v->int('mastery', 1, 5, false, 3),
            'notes' => $v->string('notes', 0, 500, false),
        ];
        if ($data['champion_id'] !== null && !ChampionCatalog::exists($data['champion_id'])) {
            $v->addError('champion_id', 'Unknown champion.');
        }
        $v->validate();
        return $data;
    }
}
