<?php

namespace App\Http\Controllers;

use App\Modules\Sync\ServerMeta;
use App\Modules\Sync\StateFeed;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/sync/state (sync-api.yaml getState; SYN-5). */
final class SyncStateController extends Controller
{
    public function __invoke(Request $request, StateFeed $feed, TenantTransaction $transaction): JsonResponse
    {
        $cursor = $request->query->all()['cursor'] ?? null;

        if ($request->query->has('cursor') && ! StateFeed::validCursor($cursor)) {
            return new JsonResponse(ServerMeta::toArray() + [
                'error' => 'bad_request',
                'message' => 'The cursor is not one this server returned.',
            ], 400);
        }

        return new JsonResponse(ServerMeta::toArray() + $feed->pull($transaction->current(), $cursor));
    }
}
