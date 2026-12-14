<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Auth\Tokens;
use App\Core\Database;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Validator;
use App\Domain\Role;
use App\Repositories\InviteRepository;
use App\Repositories\PasswordResetRepository;
use App\Repositories\PlayerRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Services\ActivityLogger;

/** Admin-only endpoints (enforced by the router with role => Admin). */
final class AdminController
{
    private const INVITE_TTL_HOURS = 72;
    private const RESET_TTL_MINUTES = 60;
    private const EDITABLE_SETTINGS = ['group_name', 'members_can_edit_all_compositions', 'members_can_edit_priorities', 'scout_region'];
    public const REGIONS = ['br', 'na', 'euw', 'eune', 'lan', 'las', 'oce', 'kr', 'jp', 'tr', 'me'];

    public function users(Request $r): array
    {
        return ['users' => (new UserRepository())->list()];
    }

    public function updateUser(Request $r): array
    {
        $id = $r->param('id');
        $v = new Validator($r->body());
        $version = $v->int('version', 1);
        $role = $v->enum('role', Role::values());
        $active = $v->bool('is_active', true);
        $v->validate();

        $users = new UserRepository();
        $target = $users->find($id) ?? throw HttpException::notFound('User');
        $losingAdmin = $target['role'] === 'admin' && (int) $target['is_active'] === 1 && ($role !== 'admin' || !$active);
        if ($losingAdmin && $users->countActiveAdmins() <= 1) {
            throw new HttpException(422, 'The group needs at least one active admin.');
        }
        if ($id === Auth::id() && !$active) {
            throw new HttpException(422, 'You cannot deactivate yourself.');
        }

        Database::transaction(function () use ($users, $id, $version, $role, $active, $target) {
            $users->update($id, $version, ['role' => $role, 'is_active' => (int) $active]);
            (new PlayerRepository())->syncFromUser($id, ['is_active' => (int) $active]);
            $what = $active ? "role set to $role" : 'removed from the group';
            ActivityLogger::record('user', $id, 'updated', "{$target['display_name']}: $what");
        });
        return ['user' => $users->find($id)];
    }

    public function invites(Request $r): array
    {
        return ['invites' => (new InviteRepository())->list()];
    }

    public function createInvite(Request $r): array
    {
        $v = new Validator($r->body());
        $role = $v->enum('role', Role::values());
        $note = $v->string('note', 0, 80, false);
        $v->validate();

        [$raw, $hash] = Tokens::generate();
        $id = (new InviteRepository())->create($hash, $role, $note, Auth::id(), self::INVITE_TTL_HOURS);
        return [
            'id' => $id,
            'url' => $this->appUrl($r) . '/#/register?token=' . $raw,  // shown once, never stored in clear text
            'expires_in_hours' => self::INVITE_TTL_HOURS,
        ];
    }

    public function revokeInvite(Request $r): array
    {
        if ((new InviteRepository())->revoke($r->param('id')) === 0) {
            throw new HttpException(422, 'Invite is already used, revoked or does not exist.');
        }
        return ['ok' => true];
    }

    public function createResetLink(Request $r): array
    {
        $user = (new UserRepository())->find($r->param('id')) ?? throw HttpException::notFound('User');
        if ((int) $user['is_active'] !== 1) {
            throw new HttpException(422, 'User is not active.');
        }
        [$raw, $hash] = Tokens::generate();
        Database::transaction(fn () => (new PasswordResetRepository())->create((int) $user['id'], $hash, Auth::id(), self::RESET_TTL_MINUTES));
        return [
            'url' => $this->appUrl($r) . '/#/reset?token=' . $raw,
            'expires_in_minutes' => self::RESET_TTL_MINUTES,
        ];
    }

    public function settings(Request $r): array
    {
        return ['settings' => array_intersect_key((new SettingsRepository())->allSettings(), array_flip(self::EDITABLE_SETTINGS))];
    }

    public function updateSettings(Request $r): array
    {
        $v = new Validator($r->body());
        $values = [];
        if ($v->has('group_name')) {
            $values['group_name'] = $v->string('group_name', 2, 40);
        }
        if ($v->has('scout_region')) {
            $values['scout_region'] = (string) $v->enum('scout_region', self::REGIONS);
        }
        foreach (['members_can_edit_all_compositions', 'members_can_edit_priorities'] as $flag) {
            if ($v->has($flag)) {
                $values[$flag] = $v->bool($flag) ? '1' : '0';
            }
        }
        $v->validate();

        $settings = new SettingsRepository();
        Database::transaction(function () use ($settings, $values) {
            foreach ($values as $k => $val) {
                $settings->set($k, $val, Auth::id());
            }
            ActivityLogger::record('settings', null, 'updated', 'Group settings updated');
        });
        return $this->settings($r);
    }

    private function appUrl(Request $r): string
    {
        return rtrim((string) Env::get('APP_URL', ''), '/');
    }
}
