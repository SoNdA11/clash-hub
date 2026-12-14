<?php
declare(strict_types=1);

use App\Core\Router;
use App\Domain\Role;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AvatarController;
use App\Http\Controllers\ChampionController;
use App\Http\Controllers\CompositionController;
use App\Http\Controllers\DraftController;
use App\Http\Controllers\LineupController;
use App\Http\Controllers\PoolController;
use App\Http\Controllers\StrategyController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RealtimeController;

/** @var Router $router */

$public = ['auth' => false];
$admin = ['role' => Role::Admin];

// Auth (public)
$router->get('/api/auth/session', [AuthController::class, 'session'], $public);
$router->post('/api/auth/login', [AuthController::class, 'login'], $public);
$router->post('/api/auth/logout', [AuthController::class, 'logout'], $public);
$router->get('/api/auth/invite', [AuthController::class, 'checkInvite'], $public);
$router->post('/api/auth/register', [AuthController::class, 'register'], $public);
$router->get('/api/auth/reset', [AuthController::class, 'checkReset'], $public);
$router->post('/api/auth/reset', [AuthController::class, 'reset'], $public);

// Profile
$router->patch('/api/me', [ProfileController::class, 'update']);
$router->post('/api/me/password', [ProfileController::class, 'changePassword']);
$router->post('/api/me/avatar', [AvatarController::class, 'upload']);
$router->delete('/api/me/avatar', [AvatarController::class, 'removeOwn']);
$router->get('/api/avatars/{id}', [AvatarController::class, 'show']);

// Players (guests managed by strategists; permission checked in controller via Gate)
$router->get('/api/players', [PlayerController::class, 'index']);
$router->post('/api/players', [PlayerController::class, 'store']);
$router->get('/api/players/{id}', [PlayerController::class, 'show']);
$router->patch('/api/players/{id}', [PlayerController::class, 'update']);
$router->delete('/api/players/{id}', [PlayerController::class, 'destroy']);
$router->post('/api/players/{id}/avatar', [AvatarController::class, 'uploadForGuest']);
$router->delete('/api/players/{id}/avatar', [AvatarController::class, 'removeForGuest']);
$router->get('/api/players/{id}/avatar', [AvatarController::class, 'showGuest']);

// Champions (Riot Data Dragon cache)
$router->get('/api/champions', [ChampionController::class, 'index']);
$router->post('/api/admin/champions/sync', [ChampionController::class, 'sync'], $admin);

// Champion pools
$router->get('/api/pool', [PoolController::class, 'index']);
$router->get('/api/pool/{id}', [PoolController::class, 'show']);
$router->post('/api/players/{id}/pool', [PoolController::class, 'store']);
$router->put('/api/players/{id}/pool/order', [PoolController::class, 'reorder']);
$router->patch('/api/pool/{id}', [PoolController::class, 'update']);
$router->delete('/api/pool/{id}', [PoolController::class, 'destroy']);

// Strategies (open category list)
$router->get('/api/strategies', [StrategyController::class, 'index']);
$router->post('/api/strategies', [StrategyController::class, 'store']);
$router->delete('/api/strategies/{id}', [StrategyController::class, 'destroy']);

// Compositions
$router->get('/api/compositions', [CompositionController::class, 'index']);
$router->post('/api/compositions', [CompositionController::class, 'store']);
$router->get('/api/compositions/{id}', [CompositionController::class, 'show']);
$router->put('/api/compositions/{id}', [CompositionController::class, 'update']);
$router->delete('/api/compositions/{id}', [CompositionController::class, 'destroy']);
$router->post('/api/compositions/{id}/duplicate', [CompositionController::class, 'duplicate']);
$router->post('/api/compositions/{id}/favorite', [CompositionController::class, 'favorite']);
$router->delete('/api/compositions/{id}/favorite', [CompositionController::class, 'favorite']);

// Lineups
$router->get('/api/lineups', [LineupController::class, 'index']);
$router->post('/api/lineups', [LineupController::class, 'store']);
$router->get('/api/lineups/{id}', [LineupController::class, 'show']);
$router->put('/api/lineups/{id}', [LineupController::class, 'update']);
$router->delete('/api/lineups/{id}', [LineupController::class, 'destroy']);
$router->post('/api/lineups/{id}/duplicate', [LineupController::class, 'duplicate']);

// Draft: bans & priorities, Clash events and matches
$router->get('/api/draft', [DraftController::class, 'index']);
$router->post('/api/draft', [DraftController::class, 'store']);
$router->patch('/api/draft/{id}', [DraftController::class, 'update']);
$router->delete('/api/draft/{id}', [DraftController::class, 'destroy']);
$router->get('/api/clash-events', [DraftController::class, 'events']);
$router->post('/api/clash-events', [DraftController::class, 'storeEvent']);
$router->patch('/api/clash-events/{id}', [DraftController::class, 'updateEvent']);
$router->delete('/api/clash-events/{id}', [DraftController::class, 'destroyEvent']);
$router->post('/api/clash-events/{id}/matches', [DraftController::class, 'storeMatch']);
$router->patch('/api/clash-matches/{id}', [DraftController::class, 'updateMatch']);
$router->delete('/api/clash-matches/{id}', [DraftController::class, 'destroyMatch']);

// Activity & sync
$router->get('/api/activity', [ActivityController::class, 'recent']);
$router->get('/api/changes', [ActivityController::class, 'changes']);
$router->post('/api/realtime/auth', [RealtimeController::class, 'auth']);

// Admin
$router->get('/api/admin/users', [AdminController::class, 'users'], $admin);
$router->patch('/api/admin/users/{id}', [AdminController::class, 'updateUser'], $admin);
$router->delete('/api/admin/users/{id}/avatar', [AvatarController::class, 'removeForUser'], $admin);
$router->post('/api/admin/users/{id}/reset-link', [AdminController::class, 'createResetLink'], $admin);
$router->get('/api/admin/invites', [AdminController::class, 'invites'], $admin);
$router->post('/api/admin/invites', [AdminController::class, 'createInvite'], $admin);
$router->delete('/api/admin/invites/{id}', [AdminController::class, 'revokeInvite'], $admin);
$router->get('/api/admin/export', [ExportController::class, 'export'], $admin);
$router->get('/api/admin/settings', [AdminController::class, 'settings'], $admin);
$router->patch('/api/admin/settings', [AdminController::class, 'updateSettings'], $admin);
