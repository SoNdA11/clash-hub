<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Auth\Gate;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Validator;
use App\Repositories\ClashRepository;
use App\Repositories\CompositionRepository;
use App\Repositories\LineupRepository;
use App\Services\ActivityLogger;

final class LineupController
{
    use ValidatesSlots;

    public function index(Request $r): array
    {
        return ['lineups' => (new LineupRepository())->list()];
    }

    public function show(Request $r): array
    {
        return ['lineup' => $this->load($r->param('id'))];
    }

    public function store(Request $r): array
    {
        [$fields, $slots] = $this->validated(new Validator($r->body()));
        $repo = new LineupRepository();
        $id = Database::transaction(function () use ($repo, $fields, $slots) {
            $id = $repo->create($fields, $slots, Auth::id());
            ActivityLogger::record('lineup', $id, 'created', "New lineup \"{$fields['name']}\"", ['version' => 1]);
            return $id;
        });
        return ['lineup' => $repo->find($id)];
    }

    public function update(Request $r): array
    {
        $lineup = $this->load($r->param('id'));
        Gate::authorize('edit-lineup', $lineup);
        $v = new Validator($r->body());
        $version = $v->int('version', 1);
        [$fields, $slots] = $this->validated($v);
        $repo = new LineupRepository();
        Database::transaction(function () use ($repo, $lineup, $version, $fields, $slots) {
            $repo->update($lineup['id'], $version, $fields, $slots, Auth::id());
            ActivityLogger::record('lineup', $lineup['id'], 'updated', "Lineup \"{$fields['name']}\" edited", ['version' => $version + 1]);
        });
        return ['lineup' => $repo->find($lineup['id'])];
    }

    public function duplicate(Request $r): array
    {
        $l = $this->load($r->param('id'));
        $repo = new LineupRepository();
        $name = mb_substr($l['name'] . ' (copy)', 0, 80);
        $id = Database::transaction(function () use ($repo, $l, $name) {
            $id = $repo->create(
                ['name' => $name, 'notes' => $l['notes'], 'composition_id' => $l['composition_id'], 'clash_event_id' => $l['clash_event_id']],
                $l['slots'], Auth::id(), $l['id']
            );
            ActivityLogger::record('lineup', $id, 'created', "\"$name\" duplicated from \"{$l['name']}\"", ['version' => 1]);
            return $id;
        });
        return ['lineup' => $repo->find($id)];
    }

    public function destroy(Request $r): array
    {
        $l = $this->load($r->param('id'));
        Gate::authorize('delete-lineup', $l);
        Database::transaction(function () use ($l) {
            (new LineupRepository())->delete($l['id']);
            ActivityLogger::record('lineup', $l['id'], 'deleted', "Lineup \"{$l['name']}\" deleted");
        });
        return ['ok' => true];
    }

    private function load(int $id): array
    {
        return (new LineupRepository())->find($id) ?? throw HttpException::notFound('Lineup');
    }

    private function validated(Validator $v): array
    {
        $fields = [
            'name' => $v->string('name', 2, 80),
            'notes' => $v->string('notes', 0, 5000, false),
            'composition_id' => $v->int('composition_id', 1, PHP_INT_MAX, false),
            'clash_event_id' => $v->int('clash_event_id', 1, PHP_INT_MAX, false),
        ];
        if ($fields['composition_id'] !== null && !(new CompositionRepository())->find($fields['composition_id'])) {
            $v->addError('composition_id', 'Unknown composition.');
        }
        if ($fields['clash_event_id'] !== null && !(new ClashRepository())->findEvent($fields['clash_event_id'])) {
            $v->addError('clash_event_id', 'Unknown Clash event.');
        }
        $slots = $this->validateSlots($v, true);
        $v->validate();
        return [$fields, $slots];
    }
}
