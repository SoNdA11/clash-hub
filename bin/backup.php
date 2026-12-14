<?php
declare(strict_types=1);

/** Daily backup (cron): writes storage/backups/clash-hub-YYYY-MM-DD.json and keeps the last 14.
 *  Usage: php bin/backup.php */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require dirname(__DIR__) . '/src/bootstrap.php';

$dir = BASE_PATH . '/storage/backups';
$file = $dir . '/clash-hub-' . gmdate('Y-m-d') . '.json';
file_put_contents($file, App\Services\ExportService::json(), LOCK_EX);
chmod($file, 0600);
$all = glob($dir . '/clash-hub-*.json');
rsort($all);
foreach (array_slice($all, 14) as $old) {
    unlink($old);
}
printf("Backup written: %s (%d KB)\n", basename($file), (int) (filesize($file) / 1024));
