<?php

namespace App\Http\Controllers;

use App\Modules\Sync\LastSynced;
use App\Modules\Sync\ServerMeta;
use App\Modules\Sync\ShellReports;
use App\Modules\Sync\StateFeed;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/sync/state (sync-api.yaml getState; SYN-5); records the device's last sync (STK-10, Q-106). */
final class SyncStateController extends Controller
{
    public function __invoke(Request $request, StateFeed $feed, TenantTransaction $transaction, LastSynced $lastSynced, ShellReports $shells): JsonResponse
    {
        // Recorded for every accepted state call; a 4xx response rolls it back with the transaction (STK-10, Q-106).
        $lastSynced->record($transaction->current());

        $cursor = $request->query->all()['cursor'] ?? null;

        if ($request->query->has('cursor') && ! StateFeed::validCursor($cursor)) {
            return new JsonResponse(ServerMeta::toArray() + [
                'error' => 'bad_request',
                'message' => 'The cursor is not one this server returned.',
            ], 400);
        }

        // The shell's version and whether it has the price fix decide what it gets (Q-176).
        $shells->record($transaction->current(), $request->header('X-Shell-Version'), $request->header('X-Shell-Capabilities'));

        return new JsonResponse(ServerMeta::toArray() + $feed->pull($transaction->current(), $cursor));
    }
}
