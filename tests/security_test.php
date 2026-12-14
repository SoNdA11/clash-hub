<?php
declare(strict_types=1);

/**
 * Security tests: authentication, sessions, CSRF, headers, file exposure, injection, mass assignment.
 *   php tests/security_test.php [base-url] [admin-username] [admin-password]
 */

require __DIR__ . '/lib.php';

$admin = adminClient();
[$member, $memberUser] = newUser($admin, 'member', 'sec');

section('Authentication required');
$anon = new Client($base);
$protected = [
    ['GET', '/api/players'], ['GET', '/api/pool'], ['GET', '/api/compositions'], ['GET', '/api/lineups'],
    ['GET', '/api/draft'], ['GET', '/api/clash-events'], ['GET', '/api/champions'], ['GET', '/api/strategies'],
    ['GET', '/api/changes?since=0'], ['GET', '/api/activity'], ['GET', '/api/admin/users'], ['GET', '/api/admin/export'],
    ['POST', '/api/compositions'], ['PATCH', '/api/me'], ['POST', '/api/realtime/auth'],
];
$leaks = [];
foreach ($protected as [$m, $p]) {
    [$s] = $anon->call($m, $p, $m === 'GET' ? null : []);
    if ($s !== 401) {
        $leaks[] = "$m $p → $s";
    }
}
check('every protected endpoint answers 401 without a session (' . count($protected) . ' checked)', !$leaks, $leaks);
[$s, $d] = $anon->call('GET', '/api/auth/session');
check('anonymous session endpoint reveals no user', $s === 200 && empty($d['user']), $d);

section('Session handling');
$c = new Client($base);
$before = $c->cookie('clashhub_sid');
[$s, , $h] = $c->login($adminUser, $adminPass);
$after = $c->cookie('clashhub_sid');
check('session id changes on login (no session fixation)', $s === 200 && $before !== null && $after !== null && $before !== $after);
$setCookie = strtolower($h['set-cookie'] ?? '');
check('session cookie is HttpOnly', str_contains($setCookie, 'httponly'), $setCookie);
check('session cookie is SameSite=Lax', str_contains($setCookie, 'samesite=lax'), $setCookie);
$oldCsrf = $anon->csrf;
check('CSRF token is rotated on login', $c->csrf !== '' && $c->csrf !== $oldCsrf);
[$s] = $c->call('POST', '/api/auth/logout');
[$s2] = $c->call('GET', '/api/players');
check('logout ends the session', $s === 200 && $s2 === 401, [$s, $s2]);

[$s1, $d1] = $anon->login("nobody_$suffix", 'whatever-pass');
[$s2, $d2] = $anon->login($adminUser, 'definitely-wrong');
check('unknown user and wrong password give the same answer (no user enumeration)', $s1 === 401 && $s2 === 401 && $d1['error'] === $d2['error'], [$d1, $d2]);

section('CSRF');
[$s, $d] = $member->call('POST', '/api/compositions', ['name' => 'csrf'], false);
check('state-changing request without token is rejected (403 csrf)', $s === 403 && ($d['code'] ?? '') === 'csrf', $d);
[$s, $d] = $member->call('POST', '/api/compositions', ['name' => 'csrf'], false, ['X-CSRF-Token: ' . str_repeat('a', 64)]);
check('wrong token is rejected (403 csrf)', $s === 403 && ($d['code'] ?? '') === 'csrf', $d);
[$s, $d] = $member->call('POST', '/api/compositions', ['name' => 'csrf'], false, ['X-CSRF-Token: ' . $admin->csrf]);
check('another session\'s token is rejected (403 csrf)', $s === 403 && ($d['code'] ?? '') === 'csrf', $d);
[$s] = $member->call('POST', '/api/compositions', ['name' => 'csrf'], true, ['Origin: https://evil.example']);
check('valid token from a foreign Origin is rejected (403)', $s === 403);
[$s, $d] = $member->call('POST', '/api/compositions', ['name' => "Same origin $suffix", 'slots' => []], true, ["Origin: $base"]);
check('same-origin request with token is accepted', $s === 200, $d);
if ($s === 200) {
    $member->call('DELETE', "/api/compositions/{$d['composition']['id']}");
}

section('HTTP headers');
[$s, , $h] = $member->call('GET', '/api/players');
check('API sends X-Content-Type-Options: nosniff', ($h['x-content-type-options'] ?? '') === 'nosniff', $h);
check('API sends X-Frame-Options: DENY', ($h['x-frame-options'] ?? '') === 'DENY', $h);
check('API responses are JSON', str_starts_with($h['content-type'] ?? '', 'application/json'), $h['content-type'] ?? null);
[$s, $d, $h] = $anon->call('GET', '/');
$csp = $h['content-security-policy'] ?? '';
check('app shell sends a Content-Security-Policy', $csp !== '');
check('CSP blocks inline scripts and framing', !str_contains($csp, "'unsafe-inline'") && str_contains($csp, "frame-ancestors 'none'") && str_contains($csp, "script-src 'self'"), $csp);
check('app shell is not cached (so updates arrive)', ($h['cache-control'] ?? '') === 'no-cache', $h['cache-control'] ?? null);

section('File exposure');
$exposed = [];
foreach (['/.env', '/../.env', '/src/bootstrap.php', '/config/routes.php', '/bin/migrate.php', '/database/migrations/001_initial_schema.sql', '/composer.json', '/.git/config'] as $p) {
    [$s, $d] = $anon->call('GET', $p);
    $raw = $d['_raw'] ?? json_encode($d);
    if ($s === 200 && (str_contains($raw, 'DB_PASS') || str_contains($raw, '<?php') || str_contains($raw, 'CREATE TABLE') || str_contains($raw, '[core]'))) {
        $exposed[] = $p;
    }
}
check('source, config, migrations and .env are not downloadable', !$exposed, $exposed);
[$s] = $anon->call('GET', '/app.html');
check('raw app.html is blocked (served only through index.php with CSP)', $s === 403);
[$s, $d] = $anon->call('GET', '/assets/js/');
check('directory listing is disabled', $s === 403 || !str_contains($d['_raw'] ?? '', 'Index of'), $s);

section('Injection & input handling');
[$s] = $anon->login("' OR '1'='1' -- ", "' OR '1'='1");
check('SQL injection in login does not authenticate', $s === 401 || $s === 429, $s);
$evil = "Robert'); DROP TABLE compositions;-- <img src=x onerror=alert(1)>";
[$s, $d] = $member->call('POST', '/api/compositions', ['name' => mb_substr($evil, 0, 80), 'game_plan' => $evil, 'slots' => []]);
$id = $d['composition']['id'] ?? 0;
[$s2, $d2] = $member->call('GET', "/api/compositions/$id");
check('SQL/HTML payloads are stored verbatim as data', $s === 200 && $d2['composition']['game_plan'] === $evil, $d2);
[$s3] = $member->call('GET', '/api/compositions');
check('tables are intact after the payload', $s3 === 200);
$member->call('DELETE', "/api/compositions/$id");
[$s, $d] = $member->call('GET', '/api/pool?player_id=1%20OR%201=1');
check('non-numeric ids in query strings do not break queries', $s === 200 || $s === 422, $s);
[$s, $d] = $member->call('GET', '/api/changes?since=0;DROP%20TABLE%20users');
check('injected change-feed cursor is handled safely', $s === 200 || $s === 422, [$s, $d]);
[$s, $d] = $member->call('POST', '/api/compositions', '{"name": "broken json"');
check('malformed JSON body → 400, not a crash', $s === 400, [$s, $d]);
[$s, $d] = $member->call('POST', '/api/compositions', ['name' => ['an', 'array'], 'slots' => 'not-an-object']);
check('wrong field types → 422, not a crash', $s === 422, [$s, $d]);
[$s, $d] = $member->call('POST', '/api/compositions', ['name' => str_repeat('x', 5000), 'slots' => []]);
check('over-long values are rejected (422)', $s === 422, $s);
[$s, $d] = $member->call('GET', '/api/does-not-exist');
check('unknown API route → JSON 404', $s === 404 && isset($d['error']), [$s, $d]);
[$s, $d] = $member->call('DELETE', '/api/champions');
check('wrong method → 405', $s === 405, [$s, $d]);
$leak = false;
foreach ([$d, $member->call('POST', '/api/compositions', '{')[1]] as $resp) {
    $leak = $leak || preg_match('/Stack trace|PDOException|\/var\/www|\.php:\d+/', json_encode($resp));
}
check('error responses do not leak stack traces or paths', !$leak);

section('Mass assignment & privilege escalation');
[, $sess] = $member->call('GET', '/api/auth/session');
[$s, $d] = $member->call('PATCH', '/api/me', ['display_name' => 'Sec', 'role' => 'admin', 'is_active' => 1, 'username' => 'hijack', 'version' => $sess['user']['version']]);
[, $sess2] = $member->call('GET', '/api/auth/session');
check('member cannot make themselves admin via /api/me', $sess2['user']['role'] === 'member' && $sess2['user']['username'] === $memberUser['username'], $sess2['user']);
[, $inv] = $admin->call('POST', '/api/admin/invites', ['role' => 'member']);
$x = new Client($base);
[$s, $d] = $x->call('POST', '/api/auth/register', ['token' => explode('token=', $inv['url'])[1], 'username' => "esc_$suffix", 'display_name' => 'Esc', 'password' => 'escalate123', 'role' => 'admin']);
check('registration ignores a role sent by the client (invite decides)', $s === 200 && $d['user']['role'] === 'member', $d);
[$s] = $member->call('PATCH', "/api/admin/users/{$memberUser['id']}", ['role' => 'admin', 'is_active' => true, 'version' => 1]);
check('member cannot change roles through the admin API (403)', $s === 403);
[$s] = $member->call('POST', "/api/admin/users/{$memberUser['id']}/reset-link");
check('member cannot mint password reset links (403)', $s === 403);
[$s] = $member->call('POST', '/api/admin/invites', ['role' => 'admin']);
check('member cannot create invites (403)', $s === 403);
[$s] = $member->call('PATCH', '/api/admin/settings', ['members_can_edit_priorities' => true]);
check('member cannot change group settings (403)', $s === 403);

section('Passwords & tokens');
[$s, $d] = $member->call('POST', '/api/me/password', ['current_password' => 'wrong-one', 'new_password' => 'newsecpass123']);
check('password change requires the correct current password', $s === 422 && isset($d['errors']['current_password']), $d);
[$s, $d] = $member->call('POST', '/api/me/password', ['current_password' => 'secpass123', 'new_password' => 'short']);
check('weak new password rejected (422)', $s === 422 && isset($d['errors']['new_password']), $d);
[$s] = $anon->call('GET', '/api/auth/invite?token=' . bin2hex(random_bytes(32)));
check('guessed invite token is rejected (410)', $s === 410, $s);
[$s] = $anon->call('POST', '/api/auth/reset', ['token' => bin2hex(random_bytes(32)), 'password' => 'whatever123']);
check('guessed reset token is rejected (410)', $s === 410, $s);

section('Brute-force protection');
$brute = new Client($base);
$codes = [];
for ($i = 0; $i < 6; $i++) {
    $codes[] = $brute->call('POST', '/api/auth/login', ['username' => "victim_$suffix", 'password' => "guess$i"], true, ["X-Forwarded-For: 10.0.0.$i"])[0];
}
check('spoofed X-Forwarded-For does not bypass the login throttle', end($codes) === 429, $codes);

finish();
