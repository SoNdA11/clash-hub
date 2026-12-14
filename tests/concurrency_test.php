<?php
declare(strict_types=1);

/**
 * Concurrency tests: requests fired at the same instant (curl_multi), as when several friends
 * click "save" together. Checks that no edit is silently lost and single-use things stay single-use.
 *   php tests/concurrency_test.php [base-url] [admin-username] [admin-password]
 */

require __DIR__ . '/lib.php';

$admin = adminClient();
$users = [];
for ($i = 1; $i <= 4; $i++) {
    $users[] = newUser($admin, $i === 1 ? 'strategist' : 'member', "conc$i")[0];
}
$all = [$admin, ...$users];
// PHP locks the session for the length of a request, so requests sharing one session run one after
// another. Real concurrency needs separate sessions: several sign-ins of the same admin account.
$admins = [$admin, adminClient(), adminClient(), adminClient()];
setSetting($admin, 'members_can_edit_all_compositions', true);
setSetting($admin, 'members_can_edit_priorities', true);

/** Count statuses: [200 => n, 409 => n, ...] */
function tally(array $results): array
{
    $t = [];
    foreach ($results as [$s]) {
        $t[$s] = ($t[$s] ?? 0) + 1;
    }
    ksort($t);
    return $t;
}

section('Optimistic locking under simultaneous saves');
$rounds = 5;
$exactlyOne = 0;
$lost = [];
for ($r = 0; $r < $rounds; $r++) {
    [, $d] = $admin->call('POST', '/api/compositions', ['name' => "Race $suffix $r", 'slots' => []]);
    $comp = $d['composition'];
    $reqs = [];
    foreach ($all as $i => $c) {
        $reqs[] = [$c, $c->handle('PUT', "/api/compositions/{$comp['id']}", ['name' => "Race $suffix $r by $i", 'slots' => [], 'version' => $comp['version']])];
    }
    $res = parallel($reqs);
    $t = tally($res);
    if (($t[200] ?? 0) === 1 && ($t[409] ?? 0) === count($all) - 1) {
        $exactlyOne++;
    } else {
        $lost[] = $t;
    }
    // The saved row must be the winner's, with the version bumped exactly once.
    $winner = array_values(array_filter($res, fn ($x) => $x[0] === 200))[0][1]['composition'] ?? null;
    [, $now] = $admin->call('GET', "/api/compositions/{$comp['id']}");
    if (!$winner || $now['composition']['name'] !== $winner['name'] || $now['composition']['version'] !== $comp['version'] + 1) {
        $lost[] = ['stored' => $now['composition']['name'] ?? null, 'version' => $now['composition']['version'] ?? null];
    }
    $admin->call('DELETE', "/api/compositions/{$comp['id']}");
}
check("5 users save the same composition at once: exactly one wins, the rest get 409 ($exactlyOne/$rounds rounds)", $exactlyOne === $rounds && !$lost, $lost);
$conflictBody = $res[array_key_first(array_filter($res, fn ($x) => $x[0] === 409))][1] ?? [];
check('the 409 carries the current saved version so the client can merge', isset($conflictBody['current']['version']), array_keys($conflictBody));

[, $d] = $admin->call('POST', '/api/lineups', ['name' => "Lineup race $suffix", 'slots' => []]);
$l = $d['lineup'];
$res = parallel(array_map(fn ($c) => [$c, $c->handle('PUT', "/api/lineups/{$l['id']}", ['name' => 'L ' . spl_object_id($c), 'slots' => [], 'version' => $l['version']])], $all));
$t = tally($res);
check('simultaneous lineup saves: exactly one wins', ($t[200] ?? 0) === 1 && ($t[409] ?? 0) === count($all) - 1, $t);
$admin->call('DELETE', "/api/lineups/{$l['id']}");

section('Sequential edits from different users never overwrite each other');
[, $d] = $admin->call('POST', '/api/compositions', ['name' => "Chain $suffix", 'slots' => []]);
$comp = $d['composition'];
$ok = true;
foreach ($all as $i => $c) {
    [, $cur] = $c->call('GET', "/api/compositions/{$comp['id']}");
    [$s] = $c->call('PUT', "/api/compositions/{$comp['id']}", ['name' => "Chain $suffix", 'game_plan' => ($cur['composition']['game_plan'] ?? '') . "[$i]", 'slots' => [], 'version' => $cur['composition']['version']]);
    $ok = $ok && $s === 200;
}
[, $now] = $admin->call('GET', "/api/compositions/{$comp['id']}");
check('each user re-reads then saves: all 5 contributions are kept', $ok && $now['composition']['game_plan'] === '[0][1][2][3][4]', $now['composition']['game_plan'] ?? null);
$admin->call('DELETE', "/api/compositions/{$comp['id']}");

section('Duplicates under simultaneous inserts');
$champs = array_column($admin->call('GET', '/api/champions')[1]['champions'], 'id');
$existing = array_column($admin->call('GET', '/api/draft')[1]['priorities'], 'champion_id');
$free = array_values(array_diff($champs, $existing));
$champ = $free[array_rand($free)];
$res = parallel(array_map(fn ($c) => [$c, $c->handle('POST', '/api/draft', ['champion_id' => $champ, 'kind' => 'ban', 'reason' => 'race'])], $all));
$t = tally($res);
$rows = array_filter($admin->call('GET', '/api/draft')[1]['priorities'], fn ($p) => $p['champion_id'] === $champ && $p['kind'] === 'ban' && $p['clash_match_id'] === null);
check('5 users ban the same champion at once: stored once, others get 422', count($rows) === 1 && ($t[200] ?? 0) === 1 && ($t[422] ?? 0) === count($all) - 1, ['statuses' => $t, 'rows' => count($rows)]);
foreach ($rows as $p) {
    $admin->call('DELETE', "/api/draft/{$p['id']}");
}

$myPlayer = $admin->call('GET', '/api/auth/session')[1]['user']['player_id'];
foreach ($admin->call('GET', "/api/pool?player_id=$myPlayer")[1]['entries'] as $e) {
    if ($e['lane'] === 'support') {
        $admin->call('DELETE', "/api/pool/{$e['id']}");
    }
}
$res = parallel(array_map(fn ($c) => [$c, $c->handle('POST', "/api/players/$myPlayer/pool", ['champion_id' => 412, 'lane' => 'support'])], $admins));
$t = tally($res);
$entries = array_filter($admin->call('GET', "/api/pool?player_id=$myPlayer")[1]['entries'], fn ($e) => $e['lane'] === 'support');
check('same champion added to a pool 4× at once: stored once, others get 422', count($entries) === 1 && ($t[200] ?? 0) === 1 && ($t[422] ?? 0) === 3, ['statuses' => $t, 'rows' => count($entries)]);

$res = parallel(array_map(fn ($c, $ch) => [$c, $c->handle('POST', "/api/players/$myPlayer/pool", ['champion_id' => $ch, 'lane' => 'support'])], $admins, [497, 89, 117, 111]));
$entries = array_values(array_filter($admin->call('GET', "/api/pool?player_id=$myPlayer")[1]['entries'], fn ($e) => $e['lane'] === 'support'));
$prios = array_column($entries, 'priority');
check('different champions added at once get distinct pick priorities', tally($res) === [200 => 4] && count($prios) === 5 && count(array_unique($prios)) === 5, ['statuses' => tally($res), 'priorities' => $prios]);

$ids = array_column($entries, 'id');
$orders = [$ids, array_reverse($ids)];
$res = parallel([[$admin, $admin->handle('PUT', "/api/players/$myPlayer/pool/order", ['lane' => 'support', 'ids' => $orders[0]])],
                 [$users[0], $users[0]->handle('PUT', "/api/players/$myPlayer/pool/order", ['lane' => 'support', 'ids' => $orders[1]])]]);
$after = array_values(array_filter($admin->call('GET', "/api/pool?player_id=$myPlayer")[1]['entries'], fn ($e) => $e['lane'] === 'support'));
usort($after, fn ($a, $b) => $a['priority'] <=> $b['priority']);
$final = array_column($after, 'id');
check('two simultaneous reorders leave one complete, consistent order', in_array($final, $orders, true) && count(array_unique(array_column($after, 'priority'))) === 5, ['final' => $final, 'statuses' => tally($res)]);
foreach ($after as $e) {
    $admin->call('DELETE', "/api/pool/{$e['id']}");
}

[, $d] = $admin->call('POST', '/api/compositions', ['name' => "Fav race $suffix", 'slots' => []]);
$cid = $d['composition']['id'];
parallel(array_map(fn ($c) => [$c, $c->handle('POST', "/api/compositions/$cid/favorite")], $admins));
[, $d] = $admin->call('GET', "/api/compositions/$cid");
check('favoriting 4× at once counts once', (int) $d['composition']['favorite_count'] === 1, $d['composition']['favorite_count'] ?? null);
$admin->call('DELETE', "/api/compositions/$cid");

section('Single-use links under simultaneous use');
[, $inv] = $admin->call('POST', '/api/admin/invites', ['role' => 'member']);
$token = explode('token=', $inv['url'])[1];
$clients = array_map(fn () => new Client($base), range(1, 4));
$res = parallel(array_map(fn ($c, $i) => [$c, $c->handle('POST', '/api/auth/register', ['token' => $token, 'username' => "dup{$i}_$suffix", 'display_name' => "Dup $i", 'password' => 'duplicate123'])], $clients, array_keys($clients)));
$t = tally($res);
check('one invite used by 4 people at once creates exactly one account', ($t[200] ?? 0) === 1 && ($t[410] ?? 0) === 3, $t);

[$victim, $victimUser] = newUser($admin, 'member', 'concreset');
[, $rl] = $admin->call('POST', "/api/admin/users/{$victimUser['id']}/reset-link");
$rtoken = explode('token=', $rl['url'])[1];
$clients = array_map(fn () => new Client($base), range(1, 3));
$res = parallel(array_map(fn ($c, $i) => [$c, $c->handle('POST', '/api/auth/reset', ['token' => $rtoken, 'password' => "resetpass{$i}99"])], $clients, array_keys($clients)));
$t = tally($res);
check('one reset link used 3× at once changes the password exactly once', ($t[200] ?? 0) === 1 && ($t[410] ?? 0) === 2, $t);

$tokens = array_map(fn () => explode('token=', $admin->call('POST', '/api/admin/invites', ['role' => 'member'])[1]['url'])[1], range(1, 3));
$clients = array_map(fn () => new Client($base), $tokens);
$res = parallel(array_map(fn ($c, $t) => [$c, $c->handle('POST', '/api/auth/register', ['token' => $t, 'username' => "same_$suffix", 'display_name' => 'Same', 'password' => 'samename123'])], $clients, $tokens));
$t = tally($res);
check('same username registered 3× at once: one account, others get 422 (not a server error)', ($t[200] ?? 0) === 1 && ($t[422] ?? 0) === 2, $t);

section('Change feed under simultaneous writes');
$since = $admin->call('GET', '/api/changes?since=0')[1]['last_id'] ?? 0;
[$s, $d] = $admin->call('GET', '/api/auth/session');
$since = $d['last_activity_id'];
$res = parallel(array_map(fn ($c, $i) => [$c, $c->handle('POST', '/api/compositions', ['name' => "Feed $suffix $i", 'slots' => []])], $all, array_keys($all)));
[, $feed] = $admin->call('GET', "/api/changes?since=$since");
$created = array_filter($feed['changes'], fn ($ch) => $ch['entity_type'] === 'composition' && $ch['action'] === 'created');
$ids = array_column($feed['changes'], 'id');
$sorted = $ids;
sort($sorted);
check('every simultaneous write appears in the change feed exactly once', tally($res) === [200 => count($all)] && count($created) === count($all), ['feed' => count($created)]);
check('change feed ids are strictly increasing (clients never skip an event)', $ids === $sorted && count($ids) === count(array_unique($ids)));
foreach ($res as [, $d]) {
    $admin->call('DELETE', "/api/compositions/{$d['composition']['id']}");
}

finish();
