<?php
declare(strict_types=1);

namespace App\Auth;

use App\Core\HttpException;
use App\Domain\Role;
use App\Repositories\SettingsRepository;

/** Central permission rules. Controllers call Gate::authorize() before every mutation. */
final class Gate
{
    public static function allows(string $ability, ?array $resource = null): bool
    {
        $user = Auth::user();
        if ($user === null) {
            return false;
        }
        $role = Role::from($user['role']);
        $uid = (int) $user['id'];
        $settings = new SettingsRepository();

        return match ($ability) {
            'manage-users', 'manage-settings' => $role === Role::Admin,
            'manage-guests'                   => $role->atLeast(Role::Strategist),
            // Pool: your own (account) player; strategists and admins can edit anyone's. Guests have no pool.
            'edit-pool' => $resource !== null && $resource['user_id'] !== null && (
                (int) $resource['user_id'] === $uid || $role->atLeast(Role::Strategist)
            ),
            // Compositions/lineups: creator, strategists/admins, or everyone if the group setting allows.
            'edit-composition', 'edit-lineup' => $resource !== null && (
                (int) ($resource['created_by'] ?? 0) === $uid
                || $role->atLeast(Role::Strategist)
                || $settings->flag('members_can_edit_all_compositions')
            ),
            'delete-composition', 'delete-lineup' => $resource !== null && (
                (int) ($resource['created_by'] ?? 0) === $uid || $role->atLeast(Role::Strategist)
            ),
            'edit-priorities' => $role->atLeast(Role::Strategist) || $settings->flag('members_can_edit_priorities'),
            default => false,
        };
    }

    public static function authorize(string $ability, ?array $resource = null): void
    {
        if (!self::allows($ability, $resource)) {
            throw HttpException::forbidden();
        }
    }
}
