<?php
declare(strict_types=1);

namespace App\Services;

use App\Auth\Auth;
use App\Core\Database;
use App\Repositories\ActivityRepository;

/**
 * Records who changed what. Every collaborative mutation goes through here,
 * which is also the single place where realtime notifications are emitted (after commit).
 */
final class ActivityLogger
{
    public static function record(string $entityType, ?int $entityId, string $action, string $summary, array $payload = []): int
    {
        $id = (new ActivityRepository())->create(Auth::user() ? Auth::id() : null, $entityType, $entityId, $action, $summary);
        $event = [
            'log_id' => $id,
            'type' => $entityType,
            'id' => $entityId,
            'action' => $action,
            'summary' => $summary,
            'actor_id' => Auth::user() ? Auth::id() : null,
            'actor_name' => Auth::user()['display_name'] ?? null,
        ] + $payload;
        Database::afterCommit(static fn () => Realtime::publish($event));
        return $id;
    }
}
