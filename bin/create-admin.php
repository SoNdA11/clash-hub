<?php
declare(strict_types=1);

/**
 * Creates the first admin account (or another admin). Run once after migrating:
 *   php bin/create-admin.php <username> "<Display Name>"
 * The password is asked interactively so it never lands in shell history.
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Auth\Passwords;
use App\Core\Database;
use App\Http\Controllers\AuthController;
use App\Repositories\PlayerRepository;
use App\Repositories\UserRepository;

[$_, $username, $displayName] = $argv + [null, null, null];
if (!$username || !$displayName || !preg_match(AuthController::USERNAME_PATTERN, $username)) {
    exit("Usage: php bin/create-admin.php <username> \"<Display Name>\"\n(username: 3-32 chars, letters, numbers, _ . -)\n");
}
$password = getenv('ADMIN_PASSWORD') ?: null;
if ($password === null) {
    echo 'Password (min ' . Passwords::MIN_LENGTH . ' chars): ';
    system('stty -echo 2>/dev/null');
    $password = trim((string) fgets(STDIN));
    system('stty echo 2>/dev/null');
    echo "\n";
}
if (strlen($password) < Passwords::MIN_LENGTH) {
    exit("Password too short.\n");
}

$users = new UserRepository();
if ($users->usernameExists($username)) {
    exit("Username already exists.\n");
}
Database::transaction(function () use ($users, $username, $displayName, $password) {
    $id = $users->create([
        'username' => $username,
        'display_name' => $displayName,
        'password_hash' => Passwords::hash($password),
        'role' => 'admin',
    ]);
    (new PlayerRepository())->create(['user_id' => $id, 'name' => $displayName, 'created_by' => $id]);
});
echo "Admin '$username' created.\n";
