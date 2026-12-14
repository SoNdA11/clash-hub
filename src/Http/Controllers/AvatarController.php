<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Auth\Gate;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\PlayerRepository;
use App\Repositories\UserRepository;
use App\Services\ActivityLogger;
use App\Services\AvatarImage;

/**
 * Uploaded photos of members (own profile) and guest players (set by strategists/admins).
 * Files live in storage/avatars (outside the web root) under random names and are served only to
 * signed-in members through show() / showGuest().
 */
final class AvatarController
{
    private const NAME_PATTERN = '/^[a-f0-9]{32}\.webp$/';

    /**
     * Validates and re-encodes the uploaded "photo", writes it under a random name and hands the name
     * to $save (run in a transaction, returns the previous file name). Old file deleted after commit.
     */
    private function store(Request $r, callable $save): void
    {
        $file = $r->file('photo');
        if ($file === null) {
            throw new HttpException(422, 'Choose an image.', ['errors' => ['photo' => 'Choose an image.']]);
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new HttpException(422, 'The photo is too large (max 8 MB).', ['errors' => ['photo' => 'The photo is too large (max 8 MB).']]);
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new HttpException(422, 'The upload failed. Try again.', ['errors' => ['photo' => 'The upload failed. Try again.']]);
        }

        $bytes = AvatarImage::fromFile($file['tmp_name']);
        $name = bin2hex(random_bytes(16)) . '.webp';
        $path = self::dir() . '/' . $name;
        if (file_put_contents($path, $bytes, LOCK_EX) === false) {
            throw new \RuntimeException('Could not write ' . $path);
        }
        @chmod($path, 0640);

        try {
            $old = Database::transaction(fn () => $save($name));
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        self::deleteFile($old);
    }

    public function upload(Request $r): array
    {
        $users = new UserRepository();
        $this->store($r, function (string $name) use ($users) {
            $old = $users->setAvatarFile(Auth::id(), $name);
            $this->log(Auth::id(), Auth::user()['display_name'] . ' changed their photo');
            return $old;
        });
        return ['user' => $users->find(Auth::id())];
    }

    public function removeOwn(Request $r): array
    {
        $this->clear(Auth::id(), Auth::user()['display_name'] . ' removed their photo');
        return ['user' => (new UserRepository())->find(Auth::id())];
    }

    /** Admins can take down someone else's photo. */
    public function removeForUser(Request $r): array
    {
        $users = new UserRepository();
        $user = $users->find($r->param('id')) ?? throw HttpException::notFound('User');
        $this->clear($user['id'], "Photo of {$user['display_name']} removed by an admin");
        return ['user' => $users->find($user['id'])];
    }

    /** Guest players: strategists and admins (same rule as editing guests). */
    public function uploadForGuest(Request $r): array
    {
        $players = new PlayerRepository();
        $guest = $this->guest($players, $r);
        $this->store($r, function (string $name) use ($players, $guest) {
            $old = $players->setAvatarFile($guest['id'], $name, Auth::id());
            ActivityLogger::record('player', $guest['id'], 'updated', "Photo of guest player {$guest['name']} changed");
            return $old;
        });
        return ['player' => $players->find($guest['id'])];
    }

    public function removeForGuest(Request $r): array
    {
        $players = new PlayerRepository();
        $guest = $this->guest($players, $r);
        if ($players->avatarFile($guest['id']) !== null) {
            $old = Database::transaction(function () use ($players, $guest) {
                $old = $players->setAvatarFile($guest['id'], null, Auth::id());
                ActivityLogger::record('player', $guest['id'], 'updated', "Photo of guest player {$guest['name']} removed");
                return $old;
            });
            self::deleteFile($old);
        }
        return ['player' => $players->find($guest['id'])];
    }

    /** Streams a member's photo. Requires a session (the router enforces it). */
    public function show(Request $r): never
    {
        $this->stream((new UserRepository())->avatarFile($r->param('id')));
    }

    public function showGuest(Request $r): never
    {
        $this->stream((new PlayerRepository())->avatarFile($r->param('id')));
    }

    private function guest(PlayerRepository $players, Request $r): array
    {
        Gate::authorize('manage-guests');
        $player = $players->find($r->param('id')) ?? throw HttpException::notFound('Player');
        if (!$player['is_guest']) {
            throw new HttpException(422, 'Account players set their photo from their own profile.');
        }
        return $player;
    }

    private function stream(?string $file): never
    {
        $path = $file !== null && preg_match(self::NAME_PATTERN, $file) ? self::dir() . '/' . $file : null;
        if ($path === null || !is_file($path)) {
            Response::json(['error' => 'No photo.'], 404);
        }
        header('Content-Type: image/webp');
        header('Content-Length: ' . filesize($path));
        // The URL carries a version (?v=…) that changes with every upload, so it can be cached for good.
        header('Cache-Control: private, max-age=31536000, immutable');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Content-Disposition: inline; filename="avatar.webp"');
        readfile($path);
        exit;
    }

    private function clear(int $userId, string $summary): void
    {
        $users = new UserRepository();
        if ($users->avatarFile($userId) === null) {
            return;
        }
        $old = Database::transaction(function () use ($users, $userId, $summary) {
            $old = $users->setAvatarFile($userId, null);
            $this->log($userId, $summary);
            return $old;
        });
        self::deleteFile($old);
    }

    private function log(int $userId, string $summary): void
    {
        $player = (new PlayerRepository())->findByUser($userId);
        ActivityLogger::record('player', $player['id'] ?? null, 'updated', $summary, ['user_id' => $userId]);
    }

    public static function deleteFile(?string $name): void
    {
        if ($name !== null && preg_match(self::NAME_PATTERN, $name)) {
            @unlink(self::dir() . '/' . $name);
        }
    }

    private static function dir(): string
    {
        $dir = BASE_PATH . '/storage/avatars';
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        return $dir;
    }
}
