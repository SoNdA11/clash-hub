<?php
declare(strict_types=1);

/*
 * Front controller. /api/* -> JSON API; everything else -> the single-page app shell.
 * Only this directory is web-accessible; config, src and .env live one level up.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Core\Database;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;

/** Short hash of the newest modification time among the static assets. */
function assetVersion(): string
{
    $latest = 0;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/assets', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $latest = max($latest, $file->getMTime());
    }
    return substr(md5((string) $latest), 0, 10);
}

Response::securityHeaders();
$request = Request::fromGlobals();

if (!str_starts_with($request->path, '/api/')) {
    $pusher = 'https://js.pusher.com';
    header("Content-Security-Policy: default-src 'self'; script-src 'self' $pusher; "
        . "style-src 'self' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; "
        . "img-src 'self' data: blob: https://ddragon.leagueoflegends.com; "
        . "connect-src 'self' wss://*.pusher.com https://*.pusher.com https://sockjs.pusher.com https://*.pusherapp.com; "
        . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    // Version the asset URLs so browsers fetch new JS/CSS after every update.
    // All JS imports are relative, so they inherit the versioned prefix.
    echo str_replace('"/assets/', '"/assets/v' . assetVersion() . '/', (string) file_get_contents(__DIR__ . '/app.html'));
    exit;
}

try {
    Session::start();
    App\Services\Realtime::setSocketId($request->header('X-Socket-Id'));
    $router = new Router();
    require BASE_PATH . '/config/routes.php';
    Response::json($router->dispatch($request));
} catch (HttpException $e) {
    Response::json(['error' => $e->getMessage()] + $e->extra, $e->status);
} catch (\Throwable $e) {
    if (Database::isDuplicateKey($e)) {
        // A simultaneous request created the same thing first (e.g. same username): not a server error.
        Response::json(['error' => 'This already exists. Reload and try again.'], 422);
    }
    error_log(sprintf("[%s] %s in %s:%d\n%s\n", gmdate('c'), $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString()), 3, BASE_PATH . '/storage/logs/app.log');
    $msg = Env::bool('APP_DEBUG') ? $e->getMessage() : 'Something went wrong on the server.';
    Response::json(['error' => $msg], 500);
}
