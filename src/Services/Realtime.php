<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Env;

/**
 * Realtime notifications through Pusher Channels (HTTP API, no SDK).
 * Only small change notifications are sent; clients re-fetch data from our API.
 * Failures never break a request: clients fall back to polling /api/changes.
 */
final class Realtime
{
    public const CHANNEL = 'presence-clashhub';
    public const EVENT = 'change';

    private static ?string $socketId = null;

    public static function enabled(): bool
    {
        return (bool) (Env::get('PUSHER_APP_ID') && Env::get('PUSHER_KEY') && Env::get('PUSHER_SECRET'));
    }

    /** The sender's socket id (from the X-Socket-Id header) is excluded from the broadcast. */
    public static function setSocketId(?string $id): void
    {
        self::$socketId = $id !== null && self::validSocketId($id) ? $id : null;
    }

    public static function validSocketId(string $id): bool
    {
        return (bool) preg_match('/^\d+\.\d+$/', $id);
    }

    public static function publish(array $event): void
    {
        if (!self::enabled()) {
            return;
        }
        $body = ['name' => self::EVENT, 'channels' => [self::CHANNEL], 'data' => json_encode($event, JSON_UNESCAPED_UNICODE)];
        if (self::$socketId) {
            $body['socket_id'] = self::$socketId;
        }
        $json = json_encode($body, JSON_UNESCAPED_UNICODE);
        $path = '/apps/' . Env::get('PUSHER_APP_ID') . '/events';
        $query = self::signedQuery('POST', $path, $json, time());
        $url = 'https://api-' . Env::get('PUSHER_CLUSTER', 'mt1') . '.pusher.com' . $path . '?' . $query;

        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $json,
            'timeout' => 3,
            'ignore_errors' => true,
        ]]);
        $res = @file_get_contents($url, false, $ctx);
        $status = isset($http_response_header[0]) ? (int) (explode(' ', $http_response_header[0])[1] ?? 0) : 0;
        if ($res === false || $status !== 200) {
            error_log(sprintf("[%s] Pusher publish failed (HTTP %d): %s\n", gmdate('c'), $status, substr((string) $res, 0, 200)), 3, BASE_PATH . '/storage/logs/app.log');
        }
    }

    /** Pusher HTTP API request signing (auth_version 1.0). */
    public static function signedQuery(string $method, string $path, string $body, int $timestamp, ?string $key = null, ?string $secret = null): string
    {
        $params = [
            'auth_key' => $key ?? Env::get('PUSHER_KEY'),
            'auth_timestamp' => (string) $timestamp,
            'auth_version' => '1.0',
        ];
        if ($body !== '') {
            $params['body_md5'] = md5($body);
        }
        ksort($params);
        $query = http_build_query($params);
        $params['auth_signature'] = hash_hmac('sha256', "$method\n$path\n$query", $secret ?? (string) Env::get('PUSHER_SECRET'));
        return http_build_query($params);
    }

    /** Checks the credentials with a signed read-only call. Returns null if OK, or an error message. */
    public static function verifyCredentials(): ?string
    {
        if (!self::enabled()) {
            return 'PUSHER_APP_ID / PUSHER_KEY / PUSHER_SECRET not set';
        }
        $path = '/apps/' . Env::get('PUSHER_APP_ID') . '/channels';
        $url = 'https://api-' . Env::get('PUSHER_CLUSTER', 'mt1') . '.pusher.com' . $path . '?' . self::signedQuery('GET', $path, '', time());
        $res = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]));
        $status = isset($http_response_header[0]) ? (int) (explode(' ', $http_response_header[0])[1] ?? 0) : 0;
        return $status === 200 ? null : "HTTP $status: " . substr((string) $res, 0, 150);
    }

    /** Signature for a private/presence channel subscription. */
    public static function channelAuth(string $socketId, string $channel, ?string $channelData = null, ?string $key = null, ?string $secret = null): string
    {
        $toSign = $socketId . ':' . $channel . ($channelData !== null ? ':' . $channelData : '');
        return ($key ?? Env::get('PUSHER_KEY')) . ':' . hash_hmac('sha256', $toSign, $secret ?? (string) Env::get('PUSHER_SECRET'));
    }
}
