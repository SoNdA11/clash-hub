<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Auth\Passwords;
use App\Auth\RateLimiter;
use App\Auth\Tokens;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Validator;
use App\Domain\Lane;
use App\Repositories\ActivityRepository;
use App\Repositories\InviteRepository;
use App\Repositories\PasswordResetRepository;
use App\Repositories\PlayerRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Services\ActivityLogger;

final class AuthController
{
    public const USERNAME_PATTERN = '/^[a-zA-Z0-9_.-]{3,32}$/';

    /** Bootstrap call made by the SPA on load. */
    public function session(Request $r): array
    {
        $user = Auth::user();
        $settings = new SettingsRepository();
        return [
            'user' => $user,
            'csrf' => Csrf::token(),
            'group_name' => $settings->get('group_name', 'Clash Hub'),
            'scout_region' => $settings->get('scout_region', 'br'),
            'last_activity_id' => $user ? (new ActivityRepository())->lastId() : 0,
            'realtime' => $user && \App\Services\Realtime::enabled() ? [
                'key' => Env::get('PUSHER_KEY'),
                'cluster' => Env::get('PUSHER_CLUSTER', 'mt1'),
                'channel' => \App\Services\Realtime::CHANNEL,
            ] : null,
            'poll_seconds' => max(10, (int) Env::get('SYNC_POLL_SECONDS', '30')),
            'permissions' => $user ? [
                'members_can_edit_all' => $settings->flag('members_can_edit_all_compositions'),
                'edit_priorities' => \App\Auth\Gate::allows('edit-priorities'),
            ] : null,
        ];
    }

    public function login(Request $r): array
    {
        $v = new Validator($r->body());
        $username = $v->string('username', 1, 64);
        $password = $v->string('password', 1, 200);
        $v->validate();

        $limiter = new RateLimiter();
        if ($limiter->tooManyAttempts($username, $r->ip())) {
            throw new HttpException(429, 'Too many failed attempts. Try again in ' . RateLimiter::windowMinutes() . ' minutes.');
        }

        $users = new UserRepository();
        $row = $users->findWithHash($username);
        // Always run password_verify to keep timing similar for unknown usernames.
        $hash = $row['password_hash'] ?? '$2y$12$DACuLiyppElB0JtBDl1vx.OQyClMXxWPWcNU8uutpkv2h079MElPK';
        $ok = password_verify($password, $hash) && $row !== null && (int) $row['is_active'] === 1;
        $limiter->hit($username, $r->ip(), $ok);
        if (!$ok) {
            throw new HttpException(401, 'Invalid username or password.');
        }

        if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
            $users->setPassword((int) $row['id'], Passwords::hash($password));
        }
        $users->touchLogin((int) $row['id']);
        Auth::login((int) $row['id']);
        return $this->session($r);
    }

    public function logout(Request $r): array
    {
        Auth::logout();
        return ['ok' => true];
    }

    public function checkInvite(Request $r): array
    {
        $token = (string) ($r->query['token'] ?? '');
        $invite = $token !== '' ? (new InviteRepository())->findUsable(Tokens::hash($token)) : null;
        if ($invite === null) {
            throw new HttpException(410, 'This invite link is invalid, used or expired.');
        }
        return ['role' => $invite['role'], 'expires_at' => $invite['expires_at']];
    }

    public function register(Request $r): array
    {
        $v = new Validator($r->body());
        $token = $v->string('token', 10, 100);
        $username = $v->string('username', 3, 32, true, self::USERNAME_PATTERN);
        $displayName = $v->string('display_name', 2, 40);
        $password = Passwords::validate($v);
        $primary = $v->enum('primary_lane', Lane::values(), false);
        $secondary = $v->enum('secondary_lane', Lane::values(), false);
        $v->validate();

        $users = new UserRepository();
        $userId = Database::transaction(function () use ($token, $username, $displayName, $password, $primary, $secondary, $users, $v) {
            $invites = new InviteRepository();
            $invite = $invites->findUsable(Tokens::hash($token), true);
            if ($invite === null) {
                throw new HttpException(410, 'This invite link is invalid, used or expired.');
            }
            if ($users->usernameExists($username)) {
                $v->addError('username', 'This username is taken.');
                $v->validate();
            }
            $userId = $users->create([
                'username' => $username,
                'display_name' => $displayName,
                'password_hash' => Passwords::hash($password),
                'role' => $invite['role'],
                'primary_lane' => $primary,
                'secondary_lane' => $secondary,
            ]);
            (new PlayerRepository())->create([
                'user_id' => $userId,
                'name' => $displayName,
                'primary_lane' => $primary,
                'secondary_lane' => $secondary,
                'created_by' => $userId,
            ]);
            $invites->markUsed((int) $invite['id'], $userId);
            return $userId;
        });

        Auth::login($userId);
        Database::transaction(fn () => ActivityLogger::record('user', $userId, 'created', "$displayName joined the group"));
        return $this->session($r);
    }

    public function checkReset(Request $r): array
    {
        $token = (string) ($r->query['token'] ?? '');
        $reset = $token !== '' ? (new PasswordResetRepository())->findUsable(Tokens::hash($token)) : null;
        if ($reset === null) {
            throw new HttpException(410, 'This reset link is invalid, used or expired.');
        }
        return ['username' => $reset['username'], 'display_name' => $reset['display_name']];
    }

    public function reset(Request $r): array
    {
        $v = new Validator($r->body());
        $token = $v->string('token', 10, 100);
        $password = Passwords::validate($v);
        $v->validate();

        $userId = Database::transaction(function () use ($token, $password) {
            $resets = new PasswordResetRepository();
            $reset = $resets->findUsable(Tokens::hash($token), true);
            if ($reset === null) {
                throw new HttpException(410, 'This reset link is invalid, used or expired.');
            }
            (new UserRepository())->setPassword((int) $reset['user_id'], Passwords::hash($password));
            $resets->markUsed((int) $reset['id']);
            return (int) $reset['user_id'];
        });
        Auth::login($userId);
        return $this->session($r);
    }
}
