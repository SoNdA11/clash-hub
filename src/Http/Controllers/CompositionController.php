<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Auth\Gate;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Validator;
use App\Repositories\CompositionRepository;
use App\Repositories\StrategyRepository;
use App\Services\ActivityLogger;

final class CompositionController
{
    use ValidatesSlots;

    public function index(Request $r): array
    {
        return ['compositions' => (new CompositionRepository())->list(Auth::id())];
    }

    public function show(Request $r): array
    {
        return ['composition' => $this->load($r->param('id'))];
    }

    public function store(Request $r): array
    {
        [$fields, $slots, $strategies] = $this->validated(new Validator($r->body()));
        $repo = new CompositionRepository();
        $id = Database::transaction(function () use ($repo, $fields, $slots, $strategies) {
            $id = $repo->create($fields, $slots, $strategies, Auth::id());
            ActivityLogger::record('composition', $id, 'created', "New composition \"{$fields['name']}\"", ['version' => 1]);
            return $id;
        });
        return ['composition' => $repo->find($id, Auth::id())];
    }

    public function update(Request $r): array
    {
        $comp = $this->load($r->param('id'));
        Gate::authorize('edit-composition', $comp);
        $v = new Validator($r->body());
        $version = $v->int('version', 1);
        [$fields, $slots, $strategies] = $this->validated($v);
        $repo = new CompositionRepository();
        Database::transaction(function () use ($repo, $comp, $version, $fields, $slots, $strategies) {
            $repo->update($comp['id'], $version, $fields, $slots, $strategies, Auth::id());
            ActivityLogger::record('composition', $comp['id'], 'updated', "Composition \"{$fields['name']}\" edited", ['version' => $version + 1]);
        });
        return ['composition' => $repo->find($comp['id'], Auth::id())];
    }

    public function duplicate(Request $r): array
    {
        $comp = $this->load($r->param('id'));
        $repo = new CompositionRepository();
        $name = mb_substr($comp['name'] . ' (copy)', 0, 80);
        $fields = ['name' => $name] + array_intersect_key($comp, array_flip(CompositionRepository::TEXT_FIELDS));
        $id = Database::transaction(function () use ($repo, $comp, $fields, $name) {
            $id = $repo->create($fields, $comp['slots'], array_column($comp['strategies'], 'id'), Auth::id(), $comp['id']);
            ActivityLogger::record('composition', $id, 'created', "\"$name\" duplicated from \"{$comp['name']}\"", ['version' => 1]);
            return $id;
        });
        return ['composition' => $repo->find($id, Auth::id())];
    }

    public function destroy(Request $r): array
    {
        $comp = $this->load($r->param('id'));
        Gate::authorize('delete-composition', $comp);
        Database::transaction(function () use ($comp) {
            (new CompositionRepository())->delete($comp['id']);
            ActivityLogger::record('composition', $comp['id'], 'deleted', "Composition \"{$comp['name']}\" deleted");
        });
        return ['ok' => true];
    }

    public function favorite(Request $r): array
    {
        $comp = $this->load($r->param('id'));
        $fav = $r->method === 'POST';
        (new CompositionRepository())->setFavorite($comp['id'], Auth::id(), $fav);
        return ['composition' => (new CompositionRepository())->find($comp['id'], Auth::id())];
    }

    private function load(int $id): array
    {
        return (new CompositionRepository())->find($id, Auth::id()) ?? throw HttpException::notFound('Composition');
    }

    private function validated(Validator $v): array
    {
        $fields = ['name' => $v->string('name', 2, 80)];
        foreach (CompositionRepository::TEXT_FIELDS as $f) {
            $fields[$f] = $v->string($f, 0, 5000, false);
        }
        $strategyIds = $v->intList('strategy_ids', 20);
        $slots = $this->validateSlots($v, true);
        if (count((new StrategyRepository())->existingIds($strategyIds)) !== count($strategyIds)) {
            $v->addError('strategy_ids', 'Unknown strategy.');
        }
        $v->validate();
        return [$fields, $slots, $strategyIds];
    }
}
