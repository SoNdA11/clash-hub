<?php
declare(strict_types=1);

/**
 * Hosting compatibility check. Run on the server after deploying:
 *   php bin/check-host.php
 * Verifies everything Clash Hub needs: PHP version/extensions, DB access, writable storage,
 * outbound HTTPS (Riot Data Dragon, Pusher) and valid Pusher credentials.
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Database;
use App\Core\Env;
use App\Services\Realtime;

$fail = 0;
function line(bool $ok, string $label, string $detail = '', bool $warnOnly = false): void
{
    global $fail;
    if (!$ok && !$warnOnly) {
        $fail++;
    }
    printf("%s %s%s\n", $ok ? '[ OK ]' : ($warnOnly ? '[WARN]' : '[FAIL]'), $label, $detail !== '' ? " — $detail" : '');
}

line(PHP_VERSION_ID >= 80200, 'PHP >= 8.2', PHP_VERSION);
foreach (['pdo_mysql', 'json', 'mbstring', 'openssl'] as $ext) {
    line(extension_loaded($ext), "extension $ext");
}
line((bool) ini_get('allow_url_fopen'), 'allow_url_fopen (outbound HTTPS)');
line(App\Services\AvatarImage::supported(), 'GD with JPEG + WebP (profile photos)', '', true);
line(is_file(BASE_PATH . '/.env'), '.env present outside public/');
line(Env::get('APP_ENV') === 'production', 'APP_ENV=production', (string) Env::get('APP_ENV'), true);
line(!Env::bool('APP_DEBUG'), 'APP_DEBUG=false', '', true);
line(str_starts_with((string) Env::get('APP_URL'), 'https://'), 'APP_URL uses https', (string) Env::get('APP_URL'), true);

try {
    $v = Database::pdo()->query('SELECT VERSION()')->fetchColumn();
    line(true, 'database connection', (string) $v);
    $n = Database::pdo()->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'schema_migrations'")->fetchColumn();
    line((int) $n === 1, 'migrations table present', $n ? '' : 'run php bin/migrate.php');
} catch (Throwable $e) {
    line(false, 'database connection', $e->getMessage());
}

foreach (['storage/logs', 'storage/backups', 'storage/avatars'] as $d) {
    line(is_writable(BASE_PATH . "/$d"), "$d writable");
}
line(is_writable(session_save_path() ?: sys_get_temp_dir()), 'PHP session directory writable', session_save_path() ?: sys_get_temp_dir());

$dd = @file_get_contents('https://ddragon.leagueoflegends.com/api/versions.json', false, stream_context_create(['http' => ['timeout' => 8]]));
line($dd !== false, 'outbound HTTPS to Riot Data Dragon', $dd !== false ? 'latest ' . (json_decode($dd, true)[0] ?? '?') : '');

if (Realtime::enabled()) {
    $err = Realtime::verifyCredentials();
    line($err === null, 'Pusher credentials (signed API call)', $err ?? 'cluster ' . Env::get('PUSHER_CLUSTER'));
} else {
    line(false, 'Pusher configured', 'not set — the app will use polling every ' . Env::get('SYNC_POLL_SECONDS', '30') . 's', true);
}

echo $fail ? "\n$fail check(s) failed.\n" : "\nAll required checks passed.\n";
exit($fail ? 1 : 0);
