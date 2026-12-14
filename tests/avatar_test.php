<?php
declare(strict_types=1);

/**
 * Profile photo uploads: accepted formats, rejected and hostile files, privacy (metadata stripped,
 * members-only access), permissions and cleanup of replaced files.
 *   ADMIN_USER=... ADMIN_PASS=... php tests/avatar_test.php [base-url]
 */

require __DIR__ . '/lib.php';

/** Builds a PNG in pure PHP (no GD needed on the machine running the tests). */
function png(int $w, int $h, array $extraChunks = [], ?string $idat = null): string
{
    $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    if ($idat === null) {
        $rows = '';
        for ($y = 0; $y < $h; $y++) {
            $rows .= "\0";
            for ($x = 0; $x < $w; $x++) {
                $rows .= chr(($x * 7) % 256) . chr(($y * 5) % 256) . chr(160) . chr(255);
            }
        }
        $idat = gzcompress($rows);
    }
    $out = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0));
    foreach ($extraChunks as $type => $data) {
        $out .= $chunk($type, $data);
    }
    return $out . $chunk('IDAT', $idat) . $chunk('IEND', '');
}

$admin = adminClient();
[$alice, $aliceUser] = newUser($admin, 'member', 'photoa');
[$bob, $bobUser] = newUser($admin, 'member', 'photob');
$localDir = str_starts_with($base, 'http://localhost') ? dirname(__DIR__) . '/storage/avatars' : null;
$countFiles = fn () => $localDir ? count(glob("$localDir/*.webp")) : null;

section('Accepted uploads');
$before = $countFiles();
[$s, $d] = $alice->upload('/api/me/avatar', 'photo', png(300, 200), 'me.png', 'image/png');
$url = $d['user']['avatar_url'] ?? '';
check('PNG upload returns the user with an avatar_url', $s === 200 && preg_match('#^/api/avatars/\d+\?v=[a-f0-9]{12}$#', $url) === 1, $d);
[$s, $img, $h] = $bob->call('GET', $url);
$bytes = $img['_raw'] ?? '';
check('another member can see the photo', $s === 200 && ($h['content-type'] ?? '') === 'image/webp', [$s, $h['content-type'] ?? null]);
check('it is a re-encoded WebP', str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP');
check('served with nosniff, a sandbox CSP and long private caching', ($h['x-content-type-options'] ?? '') === 'nosniff'
    && str_contains($h['content-security-policy'] ?? '', 'sandbox') && str_contains($h['cache-control'] ?? '', 'private'), $h);
[, $players] = $bob->call('GET', '/api/players');
$p = array_values(array_filter($players['players'], fn ($x) => $x['user_id'] === $aliceUser['id']))[0] ?? [];
check('the photo URL reaches the rest of the group (players list)', ($p['avatar_url'] ?? null) === $url, $p);

$jpeg = file_get_contents(__DIR__ . '/fixtures/gps-photo.jpg');
[$s, $d] = $alice->upload('/api/me/avatar', 'photo', $jpeg, 'IMG_0001.jpg', 'image/jpeg');
[, $img] = $bob->call('GET', $d['user']['avatar_url'] ?? '/none');
$bytes = $img['_raw'] ?? '';
check('phone JPEG accepted', $s === 200, $d);
check('location and camera metadata are stripped', $bytes !== '' && !str_contains($bytes, 'Exif') && !str_contains($bytes, 'GPS') && !str_contains($bytes, 'TestPhone'));
check('a new upload gets a new URL (no stale cache)', ($d['user']['avatar_url'] ?? '') !== $url);
if ($localDir) {
    check('the replaced file is deleted from disk', $countFiles() === $before + 1, [$before, $countFiles()]);
}

section('Rejected files');
$reject = function (string $name, string $bytes, string $filename, string $mime) use ($alice) {
    [$s, $d] = $alice->upload('/api/me/avatar', 'photo', $bytes, $filename, $mime);
    check($name, $s === 422 && isset($d['errors']['photo']), [$s, $d]);
};
$reject('text file renamed to .png', "just some text\n", 'fake.png', 'image/png');
$reject('SVG (can carry scripts)', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="64" height="64"/></svg>', 'x.svg', 'image/svg+xml');
$reject('GIF (not an accepted format)', "GIF89a\x40\x00\x40\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;", 'x.gif', 'image/gif');
$reject('empty file', '', 'empty.png', 'image/png');
$reject('tiny image (under 32×32)', png(10, 10), 'tiny.png', 'image/png');
$reject('"decompression bomb" (20000×20000 header, tiny file)', png(20000, 20000, [], gzcompress(str_repeat("\0", 1000))), 'bomb.png', 'image/png');
$reject('file over 8 MB', png(64, 64) . str_repeat("\0", 8 * 1024 * 1024 + 10), 'big.png', 'image/png');
$reject('corrupt image data', png(64, 64, [], 'not zlib data'), 'broken.png', 'image/png');
[$s, $d] = $alice->call('POST', '/api/me/avatar', []);
check('request without a file → 422', $s === 422, [$s, $d]);

section('Hostile content');
$payload = '<?php system($_GET["c"]); ?><script>alert(1)</script>';
[$s, $d] = $alice->upload('/api/me/avatar', 'photo', png(64, 64, ['tEXt' => "Comment\0" . $payload]), 'polyglot.png', 'image/png');
[, $img] = $bob->call('GET', $d['user']['avatar_url'] ?? '/none');
check('PNG with embedded PHP/script code: accepted as pixels only, code removed', $s === 200 && !str_contains($img['_raw'] ?? '', '<?php') && !str_contains($img['_raw'] ?? '', '<script'), $s);
[$s, $d] = $alice->upload('/api/me/avatar', 'photo', png(64, 64), '../../public/evil.php', 'image/png');
check('client file name is ignored (no path tricks)', $s === 200 && !is_file(dirname(__DIR__) . '/public/evil.php') && str_contains($d['user']['avatar_url'] ?? '', '/api/avatars/'));

section('Access & permissions');
$anon = new Client($base);
[$s] = $anon->call('GET', $d['user']['avatar_url']);
check('photos are not public: anonymous request → 401', $s === 401);
[$s] = $alice->upload('/api/me/avatar', 'photo', png(64, 64), 'a.png', 'image/png', false);
check('upload without CSRF token → 403', $s === 403);
[$s] = $bob->call('GET', "/api/avatars/{$bobUser['id']}");
check('member without a photo → 404', $s === 404);
[$s] = $bob->call('DELETE', "/api/admin/users/{$aliceUser['id']}/avatar");
check('a member cannot remove someone else\'s photo (403)', $s === 403);
$before = $countFiles();
[$s, $d] = $admin->call('DELETE', "/api/admin/users/{$aliceUser['id']}/avatar");
[$s2] = $bob->call('GET', "/api/avatars/{$aliceUser['id']}");
check('an admin can remove a member\'s photo', $s === 200 && $d['user']['avatar_url'] === null && $s2 === 404, [$s, $s2]);
if ($localDir) {
    check('… and the file is deleted', $countFiles() === $before - 1, [$before, $countFiles()]);
}
$bob->upload('/api/me/avatar', 'photo', png(64, 64), 'b.png', 'image/png');
[$s, $d] = $bob->call('DELETE', '/api/me/avatar');
check('members can remove their own photo', $s === 200 && $d['user']['avatar_url'] === null, $d);
[, $act] = $admin->call('GET', '/api/activity');
check('photo changes appear in the activity feed (live update for others)', (bool) array_filter($act['activity'], fn ($a) => str_contains($a['summary'], 'Photob removed their photo')));


section('Guest players');
[$strat] = newUser($admin, 'strategist', 'photostrat');
[$s, $d] = $strat->call('POST', '/api/players', ['name' => 'Guest Pic', 'primary_lane' => 'mid', 'avatar_champion_id' => 103]);
$guest = $d['player'] ?? [];
check('a strategist creates a guest with a champion avatar', $s === 200 && ($guest['avatar_champion_id'] ?? null) === 103 && $guest['avatar_url'] === null, $d);
[$s, $d] = $strat->call('PATCH', "/api/players/{$guest['id']}", ['name' => 'Guest Pic', 'avatar_champion_id' => 999999, 'version' => $guest['version']]);
check('unknown champion avatar → 422', $s === 422 && isset($d['errors']['avatar_champion_id']), $d);
$before = $countFiles();
[$s, $d] = $strat->upload("/api/players/{$guest['id']}/avatar", 'photo', $jpeg, 'guest.jpg', 'image/jpeg');
$gurl = $d['player']['avatar_url'] ?? '';
check('a strategist uploads a guest photo', $s === 200 && preg_match('#^/api/players/\d+/avatar\?v=[a-f0-9]{12}$#', $gurl) === 1, $d);
[$s, $img, $h] = $bob->call('GET', $gurl);
check('members see it as a clean WebP (no GPS/camera data)', $s === 200 && ($h['content-type'] ?? '') === 'image/webp'
    && !str_contains($img['_raw'] ?? '', 'GPS') && !str_contains($img['_raw'] ?? '', 'TestPhone'), [$s, $h['content-type'] ?? null]);
[$s] = (new Client($base))->call('GET', $gurl);
check('guest photos are not public either (401)', $s === 401);
[, $players] = $bob->call('GET', '/api/players');
$gp = array_values(array_filter($players['players'], fn ($x) => $x['id'] === $guest['id']))[0] ?? [];
check('players list carries the guest photo and champion avatar', ($gp['avatar_url'] ?? null) === $gurl && ($gp['avatar_champion_id'] ?? null) === 103, $gp);
[$s] = $bob->upload("/api/players/{$guest['id']}/avatar", 'photo', png(64, 64), 'g.png', 'image/png');
check('a member cannot change a guest photo (403)', $s === 403);
[$s] = $bob->call('DELETE', "/api/players/{$guest['id']}/avatar");
check('a member cannot remove a guest photo (403)', $s === 403);
[$s, $d] = $strat->upload("/api/players/{$guest['id']}/avatar", 'photo', 'not an image', 'g.png', 'image/png');
check('fake image on a guest → 422', $s === 422 && isset($d['errors']['photo']), [$s, $d]);
[$s] = $strat->upload("/api/players/{$aliceUser['player_id']}/avatar", 'photo', png(64, 64), 'a.png', 'image/png');
check('the guest route cannot change an account player\'s photo (422)', $s === 422);
[$s, $d] = $strat->upload("/api/players/{$guest['id']}/avatar", 'photo', png(64, 64), 'g2.png', 'image/png');
check('replacing a guest photo gives a new URL', $s === 200 && ($d['player']['avatar_url'] ?? '') !== $gurl, $d);
if ($localDir) {
    check('… and deletes the old file', $countFiles() === $before + 1, [$before, $countFiles()]);
}
[$s, $d] = $strat->call('PATCH', "/api/players/{$guest['id']}", ['name' => 'Guest Pic 2', 'avatar_champion_id' => null, 'version' => $d['player']['version']]);
check('editing the guest keeps the photo, clears the champion', $s === 200 && $d['player']['avatar_url'] !== null && $d['player']['avatar_champion_id'] === null, $d);
[$s, $d] = $strat->call('DELETE', "/api/players/{$guest['id']}/avatar");
[$s2] = $bob->call('GET', "/api/players/{$guest['id']}/avatar");
check('a strategist removes the guest photo', $s === 200 && $d['player']['avatar_url'] === null && $s2 === 404, [$s, $s2]);
if ($localDir) {
    check('… and the file is deleted', $countFiles() === $before, [$before, $countFiles()]);
}
$strat->upload("/api/players/{$guest['id']}/avatar", 'photo', png(64, 64), 'g3.png', 'image/png');
[$s] = $strat->call('DELETE', "/api/players/{$guest['id']}");
check('deleting a guest works', $s === 200);
if ($localDir) {
    check('… and deletes their photo from disk', $countFiles() === $before, [$before, $countFiles()]);
}
[$s] = $bob->call('GET', "/api/players/{$guest['id']}/avatar");
check('… and its photo URL is gone (404)', $s === 404);

finish();
