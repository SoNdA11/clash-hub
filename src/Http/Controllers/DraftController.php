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
use App\Repositories\ClashRepository;
use App\Repositories\DraftRepository;
use App\Services\ActivityLogger;
use App\Services\ChampionCatalog;

/** Bans & priorities (group-wide or per Clash match) + Clash events/matches. */
final class DraftController
{
    private const KINDS = ['ban', 'pick', 'situational', 'avoid'];

    public function index(Request $r): array
    {
        $matchId = ($r->query['match_id'] ?? '') !== '' ? (int) $r->query['match_id'] : null;
        return [
            'priorities' => (new DraftRepository())->list($matchId),
            'can_edit' => Gate::allows('edit-priorities'),
        ];
    }

    public function store(Request $r): array
    {
        Gate::authorize('edit-priorities');
        $v = new Validator($r->body());
        $data = $this->validated($v, true);
        $repo = new DraftRepository();
        // One writer per list (global or per match) at a time, so simultaneous bans of the same
        // champion store it once. A NULL match id can't be covered by a unique key, hence the lock.
        $id = Database::withLock($this->lockName($data['clash_match_id']), function () use ($repo, $data, $v) {
            if ($repo->duplicateExists($data['clash_match_id'], $data['champion_id'], $data['kind'])) {
                $v->addError('champion_id', 'Already in this list.');
                $v->validate();
            }
            return Database::transaction(function () use ($repo, $data) {
                $id = $repo->create($data, Auth::id());
                $p = $repo->find($id);
                ActivityLogger::record('draft', $id, 'created', "{$p['champion_name']} added to {$data['kind']}s" . $this->scopeLabel($data['clash_match_id']), ['match_id' => $data['clash_match_id']]);
                return $id;
            });
        });
        return ['priority' => $repo->find($id)];
    }

    public function update(Request $r): array
    {
        Gate::authorize('edit-priorities');
        $repo = new DraftRepository();
        $p = $repo->find($r->param('id')) ?? throw HttpException::notFound('Priority');
        $v = new Validator($r->body());
        $version = $v->int('version', 1);
        $data = $this->validated($v, false);
        Database::withLock($this->lockName($p['clash_match_id']), function () use ($repo, $p, $version, $data, $v) {
            if ($repo->duplicateExists($p['clash_match_id'], $p['champion_id'], $data['kind'], $p['id'])) {
                $v->addError('kind', 'This champion is already in that list.');
                $v->validate();
            }
            Database::transaction(function () use ($repo, $p, $version, $data) {
                $repo->update($p['id'], $version, $data, Auth::id());
                ActivityLogger::record('draft', $p['id'], 'updated', "{$p['champion_name']} ({$data['kind']}) updated" . $this->scopeLabel($p['clash_match_id']), ['match_id' => $p['clash_match_id']]);
            });
        });
        return ['priority' => $repo->find($p['id'])];
    }

    public function destroy(Request $r): array
    {
        Gate::authorize('edit-priorities');
        $repo = new DraftRepository();
        $p = $repo->find($r->param('id')) ?? throw HttpException::notFound('Priority');
        Database::transaction(function () use ($repo, $p) {
            $repo->delete($p['id']);
            ActivityLogger::record('draft', $p['id'], 'deleted', "{$p['champion_name']} removed from {$p['kind']}s" . $this->scopeLabel($p['clash_match_id']), ['match_id' => $p['clash_match_id']]);
        });
        return ['ok' => true];
    }

    // ---- Clash events & matches ----

    public function events(Request $r): array
    {
        return ['events' => (new ClashRepository())->events()];
    }

    public function storeEvent(Request $r): array
    {
        Gate::authorize('edit-priorities');
        $data = $this->eventData(new Validator($r->body()));
        $repo = new ClashRepository();
        $id = Database::transaction(function () use ($repo, $data) {
            $id = $repo->createEvent($data, Auth::id());
            ActivityLogger::record('clash_event', $id, 'created', "Clash \"{$data['name']}\" created");
            return $id;
        });
        return ['event' => $repo->findEvent($id)];
    }

    public function updateEvent(Request $r): array
    {
        Gate::authorize('edit-priorities');
        $repo = new ClashRepository();
        $e = $repo->findEvent($r->param('id')) ?? throw HttpException::notFound('Clash event');
        $v = new Validator($r->body());
        $version = $v->int('version', 1);
        $data = $this->eventData($v);
        Database::transaction(function () use ($repo, $e, $version, $data) {
            $repo->updateEvent($e['id'], $version, $data, Auth::id());
            ActivityLogger::record('clash_event', $e['id'], 'updated', "Clash \"{$data['name']}\" updated");
        });
        return ['event' => $repo->findEvent($e['id'])];
    }

    public function destroyEvent(Request $r): array
    {
        Gate::authorize('edit-priorities');
        $repo = new ClashRepository();
        $e = $repo->findEvent($r->param('id')) ?? throw HttpException::notFound('Clash event');
        Database::transaction(function () use ($repo, $e) {
            $repo->deleteEvent($e['id']);
            ActivityLogger::record('clash_event', $e['id'], 'deleted', "Clash \"{$e['name']}\" deleted");
        });
        return ['ok' => true];
    }

    public function storeMatch(Request $r): array
    {
        Gate::authorize('edit-priorities');
        $repo = new ClashRepository();
        $e = $repo->findEvent($r->param('id')) ?? throw HttpException::notFound('Clash event');
        $data = $this->matchData(new Validator($r->body())) + ['clash_event_id' => $e['id']];
        $id = Database::transaction(function () use ($repo, $data, $e) {
            $id = $repo->createMatch($data, Auth::id());
            ActivityLogger::record('clash_match', $id, 'created', "Match \"{$data['label']}\" added to {$e['name']}");
            return $id;
        });
        return ['match' => $repo->findMatch($id)];
    }

    public function updateMatch(Request $r): array
    {
        Gate::authorize('edit-priorities');
        $repo = new ClashRepository();
        $m = $repo->findMatch($r->param('id')) ?? throw HttpException::notFound('Match');
        $v = new Validator($r->body());
        $version = $v->int('version', 1);
        $data = $this->matchData($v);
        Database::transaction(function () use ($repo, $m, $version, $data) {
            $repo->updateMatch($m['id'], $version, $data, Auth::id());
            ActivityLogger::record('clash_match', $m['id'], 'updated', "Match \"{$data['label']}\" updated");
        });
        return ['match' => $repo->findMatch($m['id'])];
    }

    public function destroyMatch(Request $r): array
    {
        Gate::authorize('edit-priorities');
        $repo = new ClashRepository();
        $m = $repo->findMatch($r->param('id')) ?? throw HttpException::notFound('Match');
        Database::transaction(function () use ($repo, $m) {
            $repo->deleteMatch($m['id']);
            ActivityLogger::record('clash_match', $m['id'], 'deleted', "Match \"{$m['label']}\" deleted");
        });
        return ['ok' => true];
    }

    private function validated(Validator $v, bool $creating): array
    {
        $data = [
            'kind' => $v->enum('kind', self::KINDS),
            'lane' => $v->enum('lane', Lane::values(), false),
            'tier' => $v->int('tier', 1, 3, false, 2),
            'reason' => $v->string('reason', 0, 500, false),
        ];
        if ($creating) {
            $data['champion_id'] = $v->int('champion_id', 1);
            $data['clash_match_id'] = $v->int('clash_match_id', 1, PHP_INT_MAX, false);
            if ($data['champion_id'] !== null && !ChampionCatalog::exists($data['champion_id'])) {
                $v->addError('champion_id', 'Unknown champion.');
            }
            if ($data['clash_match_id'] !== null && !(new ClashRepository())->findMatch($data['clash_match_id'])) {
                $v->addError('clash_match_id', 'Unknown match.');
            }
        }
        $v->validate();
        return $data;
    }

    private function eventData(Validator $v): array
    {
        $data = [
            'name' => $v->string('name', 2, 80),
            'starts_on' => $v->string('starts_on', 0, 10, false, '/^\d{4}-\d{2}-\d{2}$/') ?: null,
            'notes' => $v->string('notes', 0, 5000, false),
        ];
        $v->validate();
        return $data;
    }

    private function matchData(Validator $v): array
    {
        $data = [
            'label' => $v->string('label', 1, 80),
            'opponent' => $v->string('opponent', 0, 80, false),
            'notes' => $v->string('notes', 0, 5000, false),
        ];
        if ($v->has('opponent_players')) {
            $data['opponent_players'] = json_encode($this->riotIds($v), JSON_UNESCAPED_UNICODE);
        }
        $v->validate();
        return $data;
    }

    /** Up to 5 Riot IDs ("GameName#TAG"); blanks are dropped. */
    private function riotIds(Validator $v): array
    {
        $out = [];
        foreach (array_slice($v->array('opponent_players'), 0, 5) as $i => $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $id = trim(preg_replace('/\s*#\s*/u', '#', preg_replace('/\s+/u', ' ', $raw) ?? '') ?? '');
            if ($id === '') {
                continue;
            }
            if (!preg_match('/^[^#]{3,16}#[\p{L}\p{N}]{2,5}$/u', $id)) {
                $v->addError("opponent_players.$i", 'Use the Riot ID format: Name#TAG');
                continue;
            }
            $out[] = $id;
        }
        return $out;
    }

    private function scopeLabel(?int $matchId): string
    {
        if ($matchId === null) {
            return '';
        }
        $m = (new ClashRepository())->findMatch($matchId);
        return $m ? " for {$m['label']}" : '';
    }

    private function lockName(?int $matchId): string
    {
        return 'draft:' . ($matchId ?? 'global');
    }
}
