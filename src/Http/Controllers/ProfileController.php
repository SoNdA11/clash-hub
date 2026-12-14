<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Auth\Passwords;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Validator;
use App\Domain\Lane;
use App\Repositories\PlayerRepository;
use App\Repositories\UserRepository;
use App\Services\ActivityLogger;
use App\Services\ChampionCatalog;

final class ProfileController
{
    public function update(Request $r): array
    {
        $v = new Validator($r->body());
        $version = $v->int('version', 1);
        $displayName = $v->string('display_name', 2, 40);
        $primary = $v->enum('primary_lane', Lane::values(), false);
        $secondary = $v->enum('secondary_lane', Lane::values(), false);
        $avatar = $v->int('avatar_champion_id', 1, PHP_INT_MAX, false);
        if ($avatar !== null && !ChampionCatalog::exists($avatar)) {
            $v->addError('avatar_champion_id', 'Unknown champion.');
        }
        $v->validate();

        $users = new UserRepository();
        Database::transaction(function () use ($users, $version, $displayName, $primary, $secondary, $avatar) {
            $users->update(Auth::id(), $version, [
                'display_name' => $displayName,
                'primary_lane' => $primary,
                'secondary_lane' => $secondary,
                'avatar_champion_id' => $avatar,
            ]);
            (new PlayerRepository())->syncFromUser(Auth::id(), [
                'name' => $displayName,
                'primary_lane' => $primary,
                'secondary_lane' => $secondary,
            ]);
            $player = (new PlayerRepository())->findByUser(Auth::id());
            ActivityLogger::record('player', $player['id'] ?? null, 'updated', "$displayName updated their profile");
        });
        return ['user' => $users->find(Auth::id())];
    }

    public function changePassword(Request $r): array
    {
        $v = new Validator($r->body());
        $current = $v->string('current_password', 1, 200);
        $new = Passwords::validate($v, 'new_password');
        $v->validate();

        $users = new UserRepository();
        if (!password_verify($current, (string) $users->passwordHash(Auth::id()))) {
            throw new HttpException(422, 'Current password is wrong.', ['errors' => ['current_password' => 'Current password is wrong.']]);
        }
        $users->setPassword(Auth::id(), Passwords::hash($new));
        Auth::login(Auth::id()); // new session id + stamp; other sessions are signed out
        return ['ok' => true];
    }
}
