<?php
declare(strict_types=1);

/** Updates the champion list from Riot Data Dragon. Safe to run from cron (no-op if unchanged).
 *  Usage: php bin/sync-champions.php [--force] */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $res = (new App\Services\ChampionSync())->sync(null, in_array('--force', $argv, true));
    printf("Data Dragon %s: %d champions (%s)\n", $res['version'], $res['count'], $res['changed'] ? 'updated' : 'already up to date');
} catch (Throwable $e) {
    fwrite(STDERR, 'Sync failed: ' . $e->getMessage() . "\n");
    exit(1);
}
