<?php
declare(strict_types=1);

/**
 * Permission matrix: every role against every protected action, with the group settings on and off.
 * Mirrors the table in docs/ARCHITECTURE.md ("Roles & permissions").
 *   php tests/permissions_test.php [base-url] [admin-username] [admin-password]
 */

require __DIR__ . '/lib.php';

$admin = adminClient();
[$owner, $ownerUser] = newUser($admin, 'member', 'owner');       // creates the resources others act on
[$member, $memberUser] = newUser($admin, 'member', 'pmember');
[$strat, $stratUser] = newUser($admin, 'strategist', 'pstrat');
$roles = ['member' => $member, 'strategist' => $strat, 'admin' => $admin];

setSetting($admin, 'members_can_edit_all_compositions', true);
setSetting($admin, 'members_can_edit_priorities', true);

/** Fresh resources owned by $owner, so each attempt is independent. */
function comp(Client $c): array
{
    global $suffix;
    return $c->call('POST', '/api/compositions', ['name' => 'Perm comp ' . $suffix . random_int(1, 999999), 'slots' => []])[1]['composition'];
}
function lineup(Client $c): array
{
    global $suffix;
    return $c->call('POST', '/api/lineups', ['name' => 'Perm lineup ' . $suffix . random_int(1, 999999), 'slots' => []])[1]['lineup'];
}
function guest(Client $c): array
{
    return $c->call('POST', '/api/players', ['name' => 'Perm guest ' . random_int(1, 999999)])[1]['player'];
}
function event(Client $c): array
{
    return $c->call('POST', '/api/clash-events', ['name' => 'Perm event ' . random_int(1, 999999)])[1]['event'];
}
function prio(Client $c): array
{
    // A different champion every call: the same champion twice in one list is (correctly) rejected,
    // and earlier runs may have left some behind, so retry on a duplicate.
    static $ids = null;
    $ids ??= array_column($c->call('GET', '/api/champions')[1]['champions'], 'id');
    shuffle($ids);
    for ($try = 0; $try < 10 && $ids; $try++) {
        [$s, $d] = $c->call('POST', '/api/draft', ['champion_id' => array_pop($ids), 'kind' => 'situational', 'reason' => 'perm']);
        if ($s === 200) {
            return $d['priority'];
        }
    }
    return [];
}

/**
 * Each action: fn(Client $actor) => HTTP status. $expect: role => allowed?
 * @var array<string, array{0: callable, 1: array<string,bool>}>
 */
$ownerPlayer = $ownerUser['player_id'];
$guestFor = guest($admin);
$actions = [
    'edit another member\'s composition' => [function (Client $a) use ($owner) {
        $c = comp($owner);
        return $a->call('PUT', "/api/compositions/{$c['id']}", ['name' => $c['name'] . ' x', 'slots' => [], 'version' => $c['version']])[0];
    }, ['member' => true, 'strategist' => true, 'admin' => true]],
    'delete another member\'s composition' => [function (Client $a) use ($owner) {
        return $a->call('DELETE', '/api/compositions/' . comp($owner)['id'])[0];
    }, ['member' => false, 'strategist' => true, 'admin' => true]],
    'edit another member\'s lineup' => [function (Client $a) use ($owner) {
        $l = lineup($owner);
        return $a->call('PUT', "/api/lineups/{$l['id']}", ['name' => $l['name'] . ' x', 'slots' => [], 'version' => $l['version']])[0];
    }, ['member' => true, 'strategist' => true, 'admin' => true]],
    'delete another member\'s lineup' => [function (Client $a) use ($owner) {
        return $a->call('DELETE', '/api/lineups/' . lineup($owner)['id'])[0];
    }, ['member' => false, 'strategist' => true, 'admin' => true]],
    'add to another player\'s pool' => [function (Client $a) use ($ownerPlayer) {
        [$s, $d] = $a->call('POST', "/api/players/$ownerPlayer/pool", ['champion_id' => 103, 'lane' => 'mid']);
        if ($s === 200) {
            $a->call('DELETE', "/api/pool/{$d['entry']['id']}");
        }
        return $s;
    }, ['member' => false, 'strategist' => true, 'admin' => true]],
    'edit another player\'s pool entry' => [function (Client $a) use ($owner, $ownerPlayer) {
        [, $d] = $owner->call('POST', "/api/players/$ownerPlayer/pool", ['champion_id' => 222, 'lane' => 'adc']);
        $e = $d['entry'];
        $s = $a->call('PATCH', "/api/pool/{$e['id']}", ['champion_id' => 222, 'lane' => 'adc', 'mastery' => 2, 'version' => $e['version']])[0];
        $owner->call('DELETE', "/api/pool/{$e['id']}");
        return $s;
    }, ['member' => false, 'strategist' => true, 'admin' => true]],
    'create guest player' => [function (Client $a) {
        [$s, $d] = $a->call('POST', '/api/players', ['name' => 'Guest ' . random_int(1, 999999)]);
        return $s;
    }, ['member' => false, 'strategist' => true, 'admin' => true]],
    'edit guest player' => [function (Client $a) use ($admin) {
        $g = guest($admin);
        return $a->call('PATCH', "/api/players/{$g['id']}", ['name' => 'Renamed ' . random_int(1, 999999), 'version' => $g['version']])[0];
    }, ['member' => false, 'strategist' => true, 'admin' => true]],
    'delete guest player' => [function (Client $a) use ($admin) {
        return $a->call('DELETE', '/api/players/' . guest($admin)['id'])[0];
    }, ['member' => false, 'strategist' => true, 'admin' => true]],
    'add ban/priority' => [function (Client $a) {
        [$s, $d] = $a->call('POST', '/api/draft', ['champion_id' => 7, 'kind' => 'avoid', 'reason' => 'perm ' . random_int(1, 999999)]);
        if ($s === 200) {
            $a->call('DELETE', "/api/draft/{$d['priority']['id']}");
        }
        return $s;
    }, ['member' => true, 'strategist' => true, 'admin' => true]],
    'delete someone else\'s ban/priority' => [function (Client $a) use ($owner) {
        $p = prio($owner);
        return $p ? $a->call('DELETE', "/api/draft/{$p['id']}")[0] : 0;
    }, ['member' => true, 'strategist' => true, 'admin' => true]],
    'create Clash event' => [function (Client $a) {
        return $a->call('POST', '/api/clash-events', ['name' => 'Ev ' . random_int(1, 999999)])[0];
    }, ['member' => true, 'strategist' => true, 'admin' => true]],
    'edit Clash event' => [function (Client $a) use ($owner) {
        $e = event($owner);
        return $a->call('PATCH', "/api/clash-events/{$e['id']}", ['name' => 'Ev edit ' . random_int(1, 999999), 'version' => $e['version']])[0];
    }, ['member' => true, 'strategist' => true, 'admin' => true]],
    'add match / opponents' => [function (Client $a) use ($owner) {
        $e = event($owner);
        return $a->call('POST', "/api/clash-events/{$e['id']}/matches", ['label' => 'R1', 'opponent_players' => ['Someone#BR1']])[0];
    }, ['member' => true, 'strategist' => true, 'admin' => true]],
    'list users (admin area)' => [fn (Client $a) => $a->call('GET', '/api/admin/users')[0],
        ['member' => false, 'strategist' => false, 'admin' => true]],
    'create invite' => [fn (Client $a) => $a->call('POST', '/api/admin/invites', ['role' => 'member'])[0],
        ['member' => false, 'strategist' => false, 'admin' => true]],
    'change a user\'s role' => [function (Client $a) use ($admin, $ownerUser) {
        $u = array_values(array_filter($admin->call('GET', '/api/admin/users')[1]['users'], fn ($x) => $x['id'] === $ownerUser['id']))[0];
        return $a->call('PATCH', "/api/admin/users/{$u['id']}", ['role' => 'member', 'is_active' => true, 'version' => $u['version']])[0];
    }, ['member' => false, 'strategist' => false, 'admin' => true]],
    'generate a password reset link' => [fn (Client $a) => $a->call('POST', "/api/admin/users/{$ownerUser['id']}/reset-link")[0],
        ['member' => false, 'strategist' => false, 'admin' => true]],
    'read group settings' => [fn (Client $a) => $a->call('GET', '/api/admin/settings')[0],
        ['member' => false, 'strategist' => false, 'admin' => true]],
    'export data' => [fn (Client $a) => $a->call('GET', '/api/admin/export')[0],
        ['member' => false, 'strategist' => false, 'admin' => true]],
];

/** Runs one row of the matrix and reports any role that got the wrong answer. */
function row(string $name, callable $fn, array $expect, array $roles): void
{
    $got = [];
    $wrong = [];
    foreach ($expect as $role => $allowed) {
        $status = $fn($roles[$role]);
        $got[$role] = $status;
        $ok = $allowed ? $status === 200 : $status === 403;
        if (!$ok) {
            $wrong[$role] = $status;
        }
    }
    $label = implode(' ', array_map(fn ($r, $a) => ($a ? '✓' : '✗') . $r, array_keys($expect), $expect));
    check(sprintf('%-40s %s', $name, $label), !$wrong, ['unexpected' => $wrong, 'all' => $got]);
}

section('Default group settings (members can edit everything collaborative)');
foreach ($actions as $name => [$fn, $expect]) {
    row($name, $fn, $expect, $roles);
}

section('Own resources are always editable by their creator');
$mine = comp($member);
[$s] = $member->call('PUT', "/api/compositions/{$mine['id']}", ['name' => $mine['name'] . ' y', 'slots' => [], 'version' => $mine['version']]);
check('member edits own composition', $s === 200);
[$s] = $member->call('DELETE', "/api/compositions/{$mine['id']}");
check('member deletes own composition', $s === 200);
[$s, $d] = $member->call('POST', "/api/players/{$memberUser['player_id']}/pool", ['champion_id' => 103, 'lane' => 'mid']);
check('member edits own pool', $s === 200);

section('Restricted group settings (admin turned member editing off)');
setSetting($admin, 'members_can_edit_all_compositions', false);
setSetting($admin, 'members_can_edit_priorities', false);
$restricted = [
    'edit another member\'s composition' => ['member' => false, 'strategist' => true, 'admin' => true],
    'edit another member\'s lineup' => ['member' => false, 'strategist' => true, 'admin' => true],
    'add ban/priority' => ['member' => false, 'strategist' => true, 'admin' => true],
    'delete someone else\'s ban/priority' => ['member' => false, 'strategist' => true, 'admin' => true],
    'create Clash event' => ['member' => false, 'strategist' => true, 'admin' => true],
    'edit Clash event' => ['member' => false, 'strategist' => true, 'admin' => true],
    'add match / opponents' => ['member' => false, 'strategist' => true, 'admin' => true],
];
// prio() and event() need an owner who may still create them: use the strategist as the owner here.
$actions['delete someone else\'s ban/priority'][0] = function (Client $a) use ($strat) {
    $p = prio($strat);
    return $p ? $a->call('DELETE', "/api/draft/{$p['id']}")[0] : 0;
};
$actions['edit Clash event'][0] = function (Client $a) use ($strat) {
    $e = event($strat);
    return $a->call('PATCH', "/api/clash-events/{$e['id']}", ['name' => 'Ev edit ' . random_int(1, 999999), 'version' => $e['version']])[0];
};
$actions['add match / opponents'][0] = function (Client $a) use ($strat) {
    $e = event($strat);
    return $a->call('POST', "/api/clash-events/{$e['id']}/matches", ['label' => 'R1'])[0];
};
foreach ($restricted as $name => $expect) {
    row($name, $actions[$name][0], $expect, $roles);
}
$mine = comp($member);
[$s] = $member->call('PUT', "/api/compositions/{$mine['id']}", ['name' => $mine['name'] . ' z', 'slots' => [], 'version' => $mine['version']]);
check('member still edits own composition when restricted', $s === 200);
[$s, $d] = $member->call('GET', '/api/auth/session');
check('session reports the restriction to the UI', $s === 200 && $d['permissions']['edit_priorities'] === false, $d['permissions'] ?? $d);

setSetting($admin, 'members_can_edit_all_compositions', true);
setSetting($admin, 'members_can_edit_priorities', true);

finish();
