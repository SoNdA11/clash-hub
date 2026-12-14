<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Repositories\ActivityRepository;

final class ActivityController
{
    public function recent(Request $r): array
    {
        return ['activity' => (new ActivityRepository())->recent((int) ($r->query['limit'] ?? 30))];
    }

    /** Catch-up / polling endpoint: GET /api/changes?since=<last log id>. One indexed query. */
    public function changes(Request $r): array
    {
        $repo = new ActivityRepository();
        $since = max(0, (int) ($r->query['since'] ?? 0));
        $changes = $repo->since($since, 200);
        return [
            'changes' => $changes,
            'last_id' => $changes ? (int) end($changes)['id'] : $since,
            'has_more' => count($changes) === 200,
        ];
    }
}
