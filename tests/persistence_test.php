<?php
declare(strict_types=1);

/**
 * Persistence tests: what is saved comes back exactly (from a fresh session), audit fields are
 * kept, and deletes clean up (or keep) related data as intended.
 *   php tests/persistence_test.php [base-url] [admin-username] [admin-password]
 */

require __DIR__ . '/lib.php';

$admin = adminClient();
[$alice, $aliceUser] = newUser($admin, 'member', 'palice');
[$bob, $bobUser] = newUser($admin, 'strategist', 'pbob');
[, $g] = $admin->call('POST', '/api/players', ['name' => "Persist guest $suffix", 'primary_lane' => 'support']);
$guest = $g['player'];

/** A brand-new session for the same account: proves data came from the database, not memory. */
function fresh(string $label): Client
{
    global $base, $suffix;
    $c = new Client($base);
    $c->login("{$label}_$suffix", "{$label}pass123");
    return $c;
}

section('Round trip: everything saved comes back exactly');
$text = "Multi-line plan:\n1) Engage at drake 🐉\n2) Açaí & “quotes” <b>not html</b> — ok";
$strategies = array_column($alice->call('GET', '/api/strategies')[1]['strategies'], 'id', 'name');
$slots = [
    'top' => ['champion_id' => 516, 'player_id' => $aliceUser['player_id'], 'notes' => 'TP bot'],
    'jungle' => ['champion_id' => 113],
    'mid' => ['champion_id' => 61, 'notes' => 'Shockwave'],
    'adc' => ['champion_id' => 498],
    'support' => ['champion_id' => 497, 'player_id' => $guest['id']],
];
$payload = ['name' => "Persist comp $suffix", 'description' => $text, 'game_plan' => $text, 'strengths' => 'Teamfight', 'weaknesses' => 'Poke',
    'win_conditions' => 'Hold Baron vision', 'notes' => 'ç ñ ü 中文', 'strategy_ids' => [$strategies['Engage'], $strategies['Team Fight']], 'slots' => $slots];
[$s, $d] = $alice->call('POST', '/api/compositions', $payload);
$comp = $d['composition'];
[, $d] = fresh('pbob')->call('GET', "/api/compositions/{$comp['id']}");
$got = $d['composition'];
$fieldsOk = true;
foreach (['name', 'description', 'game_plan', 'strengths', 'weaknesses', 'win_conditions', 'notes'] as $f) {
    $fieldsOk = $fieldsOk && $got[$f] === $payload[$f];
}
check('composition text fields (unicode, emoji, line breaks) are stored exactly', $s === 200 && $fieldsOk, $got);
$slotsOk = true;
foreach ($slots as $lane => $slot) {
    $slotsOk = $slotsOk && $got['slots'][$lane]['champion_id'] === $slot['champion_id']
        && $got['slots'][$lane]['player_id'] === ($slot['player_id'] ?? null)
        && ($got['slots'][$lane]['notes'] ?? '') === ($slot['notes'] ?? '');
}
check('all 5 slots keep champion, player and note', $slotsOk, $got['slots']);
$names = array_column($got['strategies'], 'name');
sort($names);
check('strategies are kept', $names === ['Engage', 'Team Fight'], $names);

[$s, $d] = $alice->call('POST', "/api/players/{$aliceUser['player_id']}/pool", ['champion_id' => 103, 'lane' => 'mid', 'mastery' => 4, 'notes' => 'Into AP 🔥']);
$entry = $d['entry'];
[, $d] = fresh('pbob')->call('GET', "/api/pool?player_id={$aliceUser['player_id']}");
$e = array_values(array_filter($d['entries'], fn ($x) => $x['id'] === $entry['id']))[0] ?? [];
check('pool entry keeps lane, mastery and notes', ($e['lane'] ?? '') === 'mid' && ($e['mastery'] ?? 0) === 4 && ($e['notes'] ?? '') === 'Into AP 🔥', $e);

[, $d] = $bob->call('POST', '/api/clash-events', ['name' => "Persist cup $suffix", 'starts_on' => '2027-01-09', 'notes' => 'Bring snacks']);
$event = $d['event'];
[, $d] = $bob->call('POST', "/api/clash-events/{$event['id']}/matches", ['label' => 'Round 1', 'opponent' => 'Night Owls', 'opponent_players' => ['Fulano #BR1', 'Ciclano Zé#1234']]);
$match = $d['match'];
[, $d] = $bob->call('POST', '/api/draft', ['champion_id' => 238, 'kind' => 'ban', 'tier' => 1, 'reason' => 'Their one-trick', 'clash_match_id' => $match['id']]);
$ban = $d['priority'];
[, $d] = fresh('palice')->call('GET', '/api/clash-events');
$ev = array_values(array_filter($d['events'], fn ($x) => $x['id'] === $event['id']))[0] ?? [];
$m = $ev['matches'][0] ?? [];
check('Clash event and match keep date, opponent and normalized Riot IDs', ($ev['starts_on'] ?? '') === '2027-01-09' && ($m['opponent'] ?? '') === 'Night Owls'
    && ($m['opponent_players'] ?? null) === ['Fulano#BR1', 'Ciclano Zé#1234'], $ev);

[$s, $d] = $bob->call('POST', '/api/lineups', ['name' => "Persist lineup $suffix", 'notes' => 'Sat 8pm', 'composition_id' => $comp['id'], 'clash_event_id' => $event['id'],
    'slots' => ['top' => ['player_id' => $aliceUser['player_id'], 'champion_id' => 516], 'support' => ['player_id' => $guest['id'], 'champion_id' => 497]]]);
$lineup = $d['lineup'];
[, $d] = fresh('palice')->call('GET', "/api/lineups/{$lineup['id']}");
$l = $d['lineup'];
check('lineup keeps composition, event, players (incl. guest) and champions', $l['composition_id'] === $comp['id'] && $l['clash_event_id'] === $event['id']
    && $l['slots']['support']['player_id'] === $guest['id'] && $l['slots']['top']['champion_id'] === 516 && $l['notes'] === 'Sat 8pm', $l);

section('Audit fields');
[, $d] = $bob->call('PUT', "/api/compositions/{$comp['id']}", $payload + ['version' => $comp['version']]);
[, $d] = $alice->call('PUT', "/api/compositions/{$comp['id']}", ['name' => $payload['name'] . ' v3', 'slots' => $slots, 'strategy_ids' => [], 'version' => $d['composition']['version']]);
$after = $d['composition'];
check('version increases by exactly 1 per save', $after['version'] === $comp['version'] + 2, [$comp['version'], $after['version']]);
check('creator is kept; last editor is updated', $after['created_by'] === $aliceUser['id'] && $after['updated_by'] === $aliceUser['id'] && ($after['created_by_name'] ?? '') === 'Palice', $after);
[, $d] = $admin->call('GET', '/api/activity');
$mine = array_filter($d['activity'], fn ($a) => $a['entity_type'] === 'composition' && $a['entity_id'] === $comp['id']);
$actors = array_values(array_unique(array_column($mine, 'actor_name')));
sort($actors);
check('activity log records who did each change', count($mine) >= 3 && $actors === ['Palice', 'Pbob'], $actors);

section('Deleting things');
[, $d] = $admin->call('GET', '/api/admin/users');
$u = array_values(array_filter($d['users'], fn ($x) => $x['id'] === $aliceUser['id']))[0];
$admin->call('PATCH', "/api/admin/users/{$u['id']}", ['role' => 'member', 'is_active' => false, 'version' => $u['version']]);
[, $d] = $bob->call('GET', "/api/compositions/{$comp['id']}");
check('removing a member keeps their compositions and authorship', ($d['composition']['created_by_name'] ?? '') === 'Palice', $d['composition'] ?? $d);

[$s] = $bob->call('DELETE', "/api/players/{$guest['id']}");
[, $d] = $bob->call('GET', "/api/lineups/{$lineup['id']}");
check('deleting a guest frees their lineup slot but keeps the champion', $s === 200 && $d['lineup']['slots']['support']['player_id'] === null && $d['lineup']['slots']['support']['champion_id'] === 497, $d['lineup']['slots']['support'] ?? $d);

[$s] = $bob->call('DELETE', "/api/compositions/{$comp['id']}");
[$s2] = $bob->call('GET', "/api/compositions/{$comp['id']}");
[, $d] = $bob->call('GET', "/api/lineups/{$lineup['id']}");
check('deleting a composition removes it (404) …', $s === 200 && $s2 === 404, [$s, $s2]);
check('… and lineups built from it stay, just unlinked', array_key_exists('composition_id', $d['lineup'] ?? []) && $d['lineup']['composition_id'] === null && $d['lineup']['slots']['top']['champion_id'] === 516, $d['lineup'] ?? $d);

[$s] = $bob->call('DELETE', "/api/clash-events/{$event['id']}");
[, $d] = $bob->call('GET', '/api/draft');
$left = array_filter($d['priorities'], fn ($p) => $p['id'] === $ban['id']);
[, $dl] = $bob->call('GET', "/api/lineups/{$lineup['id']}");
check('deleting a Clash event removes its matches and match-specific bans', $s === 200 && !$left);
check('… and lineups planned for it stay, just unlinked', array_key_exists('clash_event_id', $dl['lineup'] ?? []) && $dl['lineup']['clash_event_id'] === null, $dl['lineup'] ?? $dl);
$bob->call('DELETE', "/api/lineups/{$lineup['id']}");

section('Settings & export');
setSetting($admin, 'group_name', "Persist group $suffix");
[, $d] = fresh('pbob')->call('GET', '/api/auth/session');
check('group settings persist and reach new sessions', $d['group_name'] === "Persist group $suffix", $d['group_name'] ?? null);
setSetting($admin, 'group_name', 'Clash Hub');
[$s, $d] = $admin->call('GET', '/api/admin/export');
$tables = ['users', 'players', 'champion_pool_entries', 'compositions', 'composition_slots', 'lineups', 'lineup_slots', 'clash_events', 'clash_matches', 'draft_priorities', 'settings'];
check('admin export contains every data table', $s === 200 && ($d['format'] ?? '') === 'clash-hub-export-v1' && !array_diff($tables, array_keys($d)), array_keys($d));
$leak = str_contains(json_encode($d), 'password_hash') || str_contains(json_encode($d), '$2y$');
check('export never includes password hashes', !$leak);

finish();
