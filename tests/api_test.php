<?php
declare(strict_types=1);

/**
 * End-to-end API tests against a running instance (local Docker or a staging URL).
 *   php tests/api_test.php http://localhost:8080 <admin-username> <admin-password>
 * Creates real data (invites, users, guests). Run against a disposable database.
 */

require __DIR__ . '/lib.php';

echo "Auth & CSRF\n";
$anon = new Client($base);
[$s] = $anon->call('GET', '/api/players');
check('unauthenticated request is rejected (401)', $s === 401);
[$s, $d] = $anon->call('POST', '/api/auth/login', ['username' => $adminUser, 'password' => $adminPass], false);
check('login without CSRF token is rejected (403 csrf)', $s === 403 && ($d['code'] ?? '') === 'csrf', $d);
[$s] = $anon->call('POST', '/api/auth/login', ['username' => $adminUser, 'password' => 'wrong-password']);
check('wrong password is rejected (401)', $s === 401);

$admin = new Client($base);
[$s, $d] = $admin->call('POST', '/api/auth/login', ['username' => $adminUser, 'password' => $adminPass]);
check('admin can log in', $s === 200 && $d['user']['role'] === 'admin', $d);

echo "Invites & registration\n";
[$s, $d] = $admin->call('POST', '/api/admin/invites', ['role' => 'member', 'note' => 'test']);
check('admin creates invite', $s === 200 && str_contains($d['url'] ?? '', 'token='), $d);
$token = explode('token=', $d['url'])[1];

$member = new Client($base);
[$s] = $member->call('GET', '/api/auth/invite?token=' . $token);
check('invite token is valid', $s === 200);
[$s, $d] = $member->call('POST', '/api/auth/register', ['token' => $token, 'username' => 'a', 'display_name' => 'X', 'password' => '123']);
check('registration validates fields (422)', $s === 422 && isset($d['errors']['username'], $d['errors']['password']), $d);
[$s, $d] = $member->call('POST', '/api/auth/register', [
    'token' => $token, 'username' => "member_$suffix", 'display_name' => '<b>Member</b>', 'password' => 'memberpass1', 'primary_lane' => 'mid',
]);
check('member registers with invite', $s === 200 && $d['user']['role'] === 'member', $d);
check('display name stored as plain text (no HTML stripping/execution server-side)', ($d['user']['display_name'] ?? '') === '<b>Member</b>');
$memberId = $d['user']['id'] ?? 0;
$memberVersion = $d['user']['version'] ?? 1;

$other = new Client($base);
[$s] = $other->call('POST', '/api/auth/register', ['token' => $token, 'username' => "again_$suffix", 'display_name' => 'Again', 'password' => 'memberpass1']);
check('invite cannot be reused (410)', $s === 410);

echo "Permissions\n";
[$s] = $member->call('GET', '/api/admin/users');
check('member cannot access admin endpoints (403)', $s === 403);
[$s] = $member->call('POST', '/api/players', ['name' => 'Guest']);
check('member cannot create guest players (403)', $s === 403);
[$s, $d] = $admin->call('POST', '/api/players', ['name' => "Guest $suffix", 'primary_lane' => 'support']);
check('admin creates guest player', $s === 200 && $d['player']['is_guest'] === true, $d);
$guest = $d['player'];

echo "Optimistic locking\n";
[$s, $d] = $admin->call('PATCH', '/api/players/' . $guest['id'], ['name' => 'Guest A', 'version' => $guest['version']]);
check('first edit succeeds', $s === 200 && $d['player']['version'] === $guest['version'] + 1, $d);
[$s, $d] = $admin->call('PATCH', '/api/players/' . $guest['id'], ['name' => 'Guest B', 'version' => $guest['version']]);
check('stale edit is rejected with 409 + current data', $s === 409 && ($d['current']['name'] ?? '') === 'Guest A', $d);

echo "Profile\n";
[$s, $d] = $member->call('PATCH', '/api/me', ['display_name' => 'Member One', 'primary_lane' => 'top', 'version' => $memberVersion]);
check('member updates own profile', $s === 200 && $d['user']['display_name'] === 'Member One', $d);
[$s, $d] = $member->call('GET', '/api/players');
$names = array_column($d['players'] ?? [], 'name');
check('linked player name synced from profile', in_array('Member One', $names, true), $names);

echo "Admin: roles, reset links, deactivation\n";
[$s, $d] = $admin->call('GET', '/api/admin/users');
$u = array_values(array_filter($d['users'], fn ($x) => $x['id'] === $memberId))[0];
[$s, $d] = $admin->call('PATCH', "/api/admin/users/$memberId", ['role' => 'strategist', 'is_active' => true, 'version' => $u['version']]);
check('admin promotes member to strategist', $s === 200 && $d['user']['role'] === 'strategist', $d);
[$s, $d] = $member->call('POST', '/api/players', ['name' => "Guest2 $suffix"]);
check('promotion applies immediately (strategist creates guest)', $s === 200, $d);

[$s, $d] = $admin->call('POST', "/api/admin/users/$memberId/reset-link");
check('admin generates reset link', $s === 200 && str_contains($d['url'] ?? '', 'token='), $d);
$resetToken = explode('token=', $d['url'])[1];
$resetter = new Client($base);
[$s, $d] = $resetter->call('POST', '/api/auth/reset', ['token' => $resetToken, 'password' => 'newpassword1']);
check('password reset via link', $s === 200 && ($d['user']['id'] ?? 0) === $memberId, $d);
[$s] = $member->call('GET', '/api/players');
check('old session is signed out after password change', $s === 401);
[$s] = $resetter->call('POST', '/api/auth/reset', ['token' => $resetToken, 'password' => 'another1234']);
check('reset link is single-use (410)', $s === 410);

[$s, $d] = $admin->call('GET', '/api/admin/users');
$u = array_values(array_filter($d['users'], fn ($x) => $x['id'] === $memberId))[0];
[$s] = $admin->call('PATCH', "/api/admin/users/$memberId", ['role' => 'strategist', 'is_active' => false, 'version' => $u['version']]);
check('admin deactivates user', $s === 200);
[$s] = $resetter->call('GET', '/api/players');
check('deactivated user is signed out', $s === 401);
$again = new Client($base);
[$s] = $again->call('POST', '/api/auth/login', ['username' => "member_$suffix", 'password' => 'newpassword1']);
check('deactivated user cannot log in', $s === 401);


echo "Champion pool\n";
$myPlayer = $admin->call('GET', '/api/auth/session')[1]['user']['player_id'];
// Idempotency: clear data left by previous runs.
foreach ($admin->call('GET', "/api/pool?player_id=$myPlayer")[1]['entries'] as $e) {
    $admin->call('DELETE', "/api/pool/{$e['id']}");
}
foreach ($admin->call('GET', '/api/draft')[1]['priorities'] as $e) {
    $admin->call('DELETE', "/api/draft/{$e['id']}");
}
[$s, $d] = $admin->call('POST', "/api/players/$myPlayer/pool", ['champion_id' => 103, 'lane' => 'mid', 'mastery' => 5, 'notes' => 'comfort']);
check('add Ahri mid to own pool', $s === 200 && $d['entry']['champion_name'] === 'Ahri', $d);
$ahri = $d['entry'];
[$s] = $admin->call('POST', "/api/players/$myPlayer/pool", ['champion_id' => 103, 'lane' => 'mid']);
check('duplicate pool entry rejected (422)', $s === 422);
[$s, $d] = $admin->call('POST', "/api/players/$myPlayer/pool", ['champion_id' => 1, 'lane' => 'mid', 'mastery' => 3]);
$annie = $d['entry'];
[$s, $d] = $admin->call('PUT', "/api/players/$myPlayer/pool/order", ['lane' => 'mid', 'ids' => [$annie['id'], $ahri['id']]]);
$mid = array_values(array_filter($d['entries'] ?? [], fn ($e) => $e['lane'] === 'mid'));
check('reorder pool by priority', $s === 200 && $mid[0]['id'] === $annie['id'], $mid);
[$s] = $admin->call('POST', "/api/players/{$guest['id']}/pool", ['champion_id' => 103, 'lane' => 'mid']);
check('guest players have no pool (422)', $s === 422);
[$s, $d] = $admin->call('PATCH', "/api/pool/{$ahri['id']}", ['champion_id' => 103, 'lane' => 'mid', 'mastery' => 4, 'version' => $ahri['version']]);
check('stale pool edit after reorder is rejected (409)', $s === 409, $d);

$m2 = new Client($base);
[$s, $d] = $admin->call('POST', '/api/admin/invites', ['role' => 'member']);
$t2 = explode('token=', $d['url'])[1];
[$s, $d] = $m2->call('POST', '/api/auth/register', ['token' => $t2, 'username' => "m2_$suffix", 'display_name' => 'Member Two', 'password' => 'memberpass2']);
$m2Player = $d['user']['player_id'];
[$s] = $m2->call('POST', "/api/players/$myPlayer/pool", ['champion_id' => 64, 'lane' => 'jungle']);
check('member cannot edit another player\'s pool (403)', $s === 403);
[$s, $d] = $m2->call('GET', "/api/pool?player_id=$myPlayer");
check('member can view other pools', $s === 200 && count($d['entries']) === 2);
$strat = new Client($base);
[$s, $d] = $admin->call('POST', '/api/admin/invites', ['role' => 'strategist']);
[$s, $d] = $strat->call('POST', '/api/auth/register', ['token' => explode('token=', $d['url'])[1], 'username' => "st_$suffix", 'display_name' => 'Strategist', 'password' => 'strategist1']);
[$s, $d] = $strat->call('POST', "/api/players/$m2Player/pool", ['champion_id' => 64, 'lane' => 'jungle', 'notes' => 'added by strategist']);
check('strategist can add to another player\'s pool', $s === 200 && $d['entry']['player_id'] === $m2Player, $d);
[$s] = $strat->call('DELETE', "/api/pool/{$d['entry']['id']}");
check('strategist can remove from another player\'s pool', $s === 200);
[$s] = $strat->call('POST', "/api/players/{$guest['id']}/pool", ['champion_id' => 64, 'lane' => 'jungle']);
check('strategist still cannot give a guest a pool', $s === 403 || $s === 422);

echo "Compositions\n";
$slots = ['top' => ['champion_id' => 86], 'jungle' => ['champion_id' => 64], 'mid' => ['champion_id' => 103, 'player_id' => $myPlayer],
          'adc' => ['champion_id' => 222], 'support' => ['champion_id' => 412, 'player_id' => $guest['id']]];
[$s, $d] = $m2->call('GET', '/api/strategies');
$engage = array_values(array_filter($d['strategies'], fn ($x) => $x['name'] === 'Engage'))[0]['id'];
[$s, $d] = $m2->call('POST', '/api/compositions', ['name' => 'Best of Worlds', 'game_plan' => 'Engage at 2 drakes', 'strengths' => 'Teamfight', 'strategy_ids' => [$engage], 'slots' => $slots]);
check('member creates composition', $s === 200 && $d['composition']['slots']['mid']['champion_id'] === 103 && $d['composition']['strategies'][0]['name'] === 'Engage', $d);
$comp = $d['composition'];
[$s, $d] = $m2->call('POST', '/api/compositions', ['name' => 'Bad', 'slots' => ['top' => ['champion_id' => 86], 'mid' => ['champion_id' => 86]]]);
check('same champion twice rejected (422)', $s === 422 && isset($d['errors']['slots.mid']), $d);
[$s, $d] = $admin->call('PUT', "/api/compositions/{$comp['id']}", ['name' => 'Best of Worlds v2', 'slots' => $slots, 'strategy_ids' => [], 'version' => $comp['version']]);
check('another user edits composition (members_can_edit_all on)', $s === 200 && $d['composition']['version'] === 2, $d);
[$s, $d] = $m2->call('PUT', "/api/compositions/{$comp['id']}", ['name' => 'Overwrite attempt', 'slots' => $slots, 'version' => $comp['version']]);
check('concurrent stale edit rejected with 409 + current', $s === 409 && $d['current']['name'] === 'Best of Worlds v2', $d);
[$s, $d] = $m2->call('POST', "/api/compositions/{$comp['id']}/duplicate");
check('duplicate composition keeps original', $s === 200 && $d['composition']['parent_id'] === $comp['id'] && $d['composition']['slots']['top']['champion_id'] === 86, $d);
$dup = $d['composition'];
[$s, $d] = $m2->call('POST', "/api/compositions/{$comp['id']}/favorite");
check('favorite composition', $s === 200 && $d['composition']['is_favorite'] === true);
[$s, $d] = $admin->call('POST', '/api/compositions', ['name' => 'Admin comp', 'slots' => []]);
[$s] = $m2->call('DELETE', "/api/compositions/{$d['composition']['id']}");
check('member cannot delete others\' composition (403)', $s === 403);
[$s] = $m2->call('DELETE', "/api/compositions/{$dup['id']}");
check('member deletes own composition', $s === 200);

echo "Lineups\n";
$lslots = ['top' => ['player_id' => $m2Player, 'champion_id' => 86], 'mid' => ['player_id' => $myPlayer, 'champion_id' => 103], 'support' => ['player_id' => $guest['id'], 'champion_id' => 412]];
[$s, $d] = $admin->call('POST', '/api/lineups', ['name' => 'Clash Saturday', 'composition_id' => $comp['id'], 'slots' => $lslots]);
check('create lineup with guest + members', $s === 200 && $d['lineup']['slots']['support']['player_id'] === $guest['id'] && $d['lineup']['composition_name'] === 'Best of Worlds v2', $d);
$lineup = $d['lineup'];
[$s, $d] = $admin->call('POST', '/api/lineups', ['name' => 'Bad', 'slots' => ['top' => ['player_id' => $myPlayer], 'mid' => ['player_id' => $myPlayer]]]);
check('same player twice rejected (422)', $s === 422, $d);
[$s, $d] = $m2->call('PUT', "/api/lineups/{$lineup['id']}", ['name' => 'Clash Saturday', 'notes' => 'swap', 'slots' => $lslots, 'version' => $lineup['version']]);
check('lineup edited', $s === 200 && $d['lineup']['notes'] === 'swap');
[$s, $d] = $admin->call('PUT', "/api/lineups/{$lineup['id']}", ['name' => 'Stale edit', 'slots' => $lslots, 'version' => $lineup['version']]);
check('stale lineup edit rejected (409)', $s === 409, [$s, $d]);
[$s, $d] = $admin->call('POST', "/api/lineups/{$lineup['id']}/duplicate");
check('duplicate lineup', $s === 200 && $d['lineup']['parent_id'] === $lineup['id']);

echo "Draft priorities\n";
[$s, $d] = $m2->call('POST', '/api/draft', ['champion_id' => 238, 'kind' => 'ban', 'tier' => 1, 'reason' => 'Their mid one-trick']);
check('member adds global ban', $s === 200 && $d['priority']['champion_name'] === 'Zed', $d);
$ban = $d['priority'];
[$s] = $m2->call('POST', '/api/draft', ['champion_id' => 238, 'kind' => 'ban']);
check('duplicate ban rejected (422)', $s === 422);
[$s, $d] = $admin->call('POST', '/api/clash-events', ['name' => 'Clash Dec', 'starts_on' => '2026-12-19']);
$ev = $d['event'];
[$s, $d] = $admin->call('POST', "/api/clash-events/{$ev['id']}/matches", ['label' => 'Round 1', 'opponent' => 'Team X']);
$match = $d['match'];
check('create Clash event + match', $s === 200 && $match['clash_event_id'] === $ev['id'], $d);
[$s, $d] = $admin->call('PATCH', "/api/clash-matches/{$match['id']}", ['label' => 'Round 1', 'opponent_players' => ['Fulano #BR1', '', 'Bad name no tag', 'Ciclano Zé#1234'], 'version' => $match['version']]);
check('invalid opponent Riot ID rejected (422)', $s === 422 && isset($d['errors']['opponent_players.2']), $d);
[$s, $d] = $admin->call('PATCH', "/api/clash-matches/{$match['id']}", ['label' => 'Round 1', 'opponent_players' => ['Fulano #BR1', '', 'Ciclano Zé#1234'], 'version' => $match['version']]);
check('opponent Riot IDs saved and normalized', $s === 200 && $d['match']['opponent_players'] === ['Fulano#BR1', 'Ciclano Zé#1234'], $d);
[$s, $d] = $admin->call('POST', '/api/draft', ['champion_id' => 238, 'kind' => 'ban', 'clash_match_id' => $match['id']]);
check('same champion can be a match-specific ban', $s === 200, $d);
[$s, $d] = $admin->call('GET', '/api/draft?match_id=' . $match['id']);
check('match bans are separate from global', $s === 200 && count($d['priorities']) === 1);
[$s, $d] = $admin->call('PATCH', "/api/draft/{$ban['id']}", ['kind' => 'avoid', 'tier' => 2, 'reason' => 'meh', 'version' => $ban['version']]);
check('edit priority kind', $s === 200 && $d['priority']['kind'] === 'avoid', $d);
[$s, $d] = $admin->call('PATCH', '/api/admin/settings', ['members_can_edit_priorities' => false]);
[$s] = $m2->call('POST', '/api/draft', ['champion_id' => 1, 'kind' => 'pick']);
check('setting off: member cannot edit priorities (403)', $s === 403);
$admin->call('PATCH', '/api/admin/settings', ['members_can_edit_priorities' => true]);

echo "Activity & sync\n";
$latest = $admin->call('GET', '/api/auth/session')[1]['last_activity_id'];
[$s, $d] = $admin->call('GET', '/api/changes?since=' . ($latest - 3));
check('change feed returns entries after an id', $s === 200 && count($d['changes']) === 3 && $d['has_more'] === false, $d);
[$s, $d2] = $admin->call('GET', '/api/changes?since=' . $d['last_id']);
check('change feed is empty after last id', $s === 200 && count($d2['changes']) === 0, $d2);

echo "Rate limiting\n";
$brute = new Client($base);
$codes = [];
for ($i = 0; $i < 6; $i++) {
    $codes[] = $brute->call('POST', '/api/auth/login', ['username' => "ghost_$suffix", 'password' => 'nope'])[0];
}
check('6th failed login is throttled (429)', end($codes) === 429, $codes);

finish();
