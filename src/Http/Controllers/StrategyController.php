<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Auth\Gate;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Validator;
use App\Repositories\StrategyRepository;
use App\Services\ActivityLogger;

/** Strategy categories (open list). Anyone can add one; strategists/admins can delete unused ones. */
final class StrategyController
{
    public function index(Request $r): array
    {
        return ['strategies' => (new StrategyRepository())->list()];
    }

    public function store(Request $r): array
    {
        $v = new Validator($r->body());
        $name = $v->string('name', 2, 40);
        $color = $v->string('color', 7, 7, false, '/^#[0-9a-fA-F]{6}$/', '#c8aa6e');
        $v->validate();
        $repo = new StrategyRepository();
        if ($existing = $repo->findByName($name)) {
            return ['strategy' => $existing];
        }
        $id = Database::transaction(function () use ($repo, $name, $color) {
            $id = $repo->create($name, $color, Auth::id());
            ActivityLogger::record('strategy', $id, 'created', "New strategy \"$name\"");
            return $id;
        });
        return ['strategy' => ['id' => $id, 'name' => $name, 'color' => $color]];
    }

    public function destroy(Request $r): array
    {
        Gate::authorize('manage-guests'); // strategists & admins
        $id = $r->param('id');
        $list = array_column((new StrategyRepository())->list(), null, 'id');
        $s = $list[$id] ?? throw HttpException::notFound('Strategy');
        if ((int) $s['usage_count'] > 0) {
            throw new HttpException(422, 'This strategy is used by compositions.');
        }
        Database::transaction(function () use ($id, $s) {
            (new StrategyRepository())->delete($id);
            ActivityLogger::record('strategy', $id, 'deleted', "Strategy \"{$s['name']}\" removed");
        });
        return ['ok' => true];
    }
}
