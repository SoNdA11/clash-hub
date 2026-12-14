<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Validator;
use App\Services\Realtime;

/** Authorizes the signed-in user to join the group's presence channel. */
final class RealtimeController
{
    public function auth(Request $r): array
    {
        if (!Realtime::enabled()) {
            throw new HttpException(404, 'Realtime is not configured.');
        }
        $v = new Validator($r->body());
        $socketId = $v->string('socket_id', 3, 50);
        $channel = $v->string('channel_name', 3, 100);
        $v->validate();
        if (!Realtime::validSocketId($socketId) || $channel !== Realtime::CHANNEL) {
            throw HttpException::forbidden('Invalid channel.');
        }
        $user = Auth::user();
        $channelData = json_encode([
            'user_id' => (string) $user['id'],
            'user_info' => [
                'name' => $user['display_name'],
                'avatar_champion_id' => $user['avatar_champion_id'],
                'avatar_url' => $user['avatar_url'] ?? null,
                'player_id' => $user['player_id'],
            ],
        ], JSON_UNESCAPED_UNICODE);
        return ['auth' => Realtime::channelAuth($socketId, $channel, $channelData), 'channel_data' => $channelData];
    }
}
