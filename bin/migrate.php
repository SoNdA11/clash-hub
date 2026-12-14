<?php
declare(strict_types=1);

/**
 * Applies pending SQL migrations from database/migrations in filename order.
 * Usage: php bin/migrate.php            (apply pending)
 *        php bin/migrate.php --status   (list)
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Database;

$pdo = Database::pdo();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
    filename VARCHAR(190) NOT NULL PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

$applied = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$files = glob(BASE_PATH . '/database/migrations/*.sql');
sort($files);

$pending = array_filter($files, fn ($f) => !in_array(basename($f), $applied, true));
if (in_array('--status', $argv, true)) {
    foreach ($files as $f) {
        printf("%s  %s\n", in_array(basename($f), $applied, true) ? '[x]' : '[ ]', basename($f));
    }
    exit(0);
}
if (!$pending) {
    echo "Nothing to migrate.\n";
    exit(0);
}

foreach ($pending as $file) {
    $name = basename($file);
    echo "Applying $name ... ";
    $sql = file_get_contents($file);
    // Split on semicolons at end of line (migrations contain no procedures).
    $statements = array_filter(array_map('trim', preg_split('/;\s*$/m', $sql)), fn ($s) => $s !== '' && !preg_match('/^(--[^\n]*\n?)+$/', $s));
    try {
        foreach ($statements as $stmt) {
            $pdo->exec($stmt);
        }
        $pdo->prepare('INSERT INTO schema_migrations (filename) VALUES (?)')->execute([$name]);
        echo "done\n";
    } catch (Throwable $e) {
        // DDL auto-commits in MySQL, so a failed migration must be fixed manually.
        fwrite(STDERR, "FAILED: {$e->getMessage()}\n");
        exit(1);
    }
}
