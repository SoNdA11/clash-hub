<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = BASE_PATH . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

App\Core\Env::load(BASE_PATH . '/.env');
date_default_timezone_set('UTC');

// Never print PHP notices/warnings into responses (they would break the JSON and leak paths);
// they still go to the server's error log. APP_DEBUG=true shows them during local development.
ini_set('display_errors', App\Core\Env::bool('APP_DEBUG') ? '1' : '0');
ini_set('log_errors', '1');
