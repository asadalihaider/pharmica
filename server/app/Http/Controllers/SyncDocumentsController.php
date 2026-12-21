<?php

namespace App\Http\Controllers;

use App\Modules\Posting\Jobs\PostDeviceDocuments;
use App\Modules\Sync\Inbox;
use App\Modules\Sync\JournalStatus;
use App\Modules\Sync\LastSynced;
use App\Modules\Sync\LeaseIssuer;
use App\Modules\Sync\ServerMeta;
use App\Modules\Sync\TransportSchema;
use App\Modules\Tenancy\StoreBilling;
use App\Modules\Tenancy\TenantTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/v1/sync/documents: stage 1 for a batch of signed documents (sync-api.yaml postDocuments),
 * the device's journal status (SYN-2, Q-077), its last sync time (STK-10, Q-106) and a fresh licence
 * lease in the response (SYN-4, Q-078). Every document is accepted while the store is unpaid, and the
 * response says so (PRM-6, Q-219).
 */
final class SyncDocumentsController extends Controller
{
    public function __invoke(Request $request, Inbox $inbox, TenantTransaction $transaction, JournalStatus $journal, LeaseIssuer $leases, LastSynced $lastSynced, StoreBilling $billing): JsonResponse
    {
        // Recorded for every accepted push; a 4xx response rolls it back with the transaction (STK-10, Q-106).
        $lastSynced->record($transaction->current());

        $batch = TransportSchema::batch($request->getContent());

        // Only a batch whose shape is invalid fails the whole request (Q-041, Q-044).
        if ($batch === null) {
            return new JsonResponse(ServerMeta::toArray() + [
                'error' => 'bad_request',
                'message' => 'The request body is not a batch of 1 to '.TransportSchema::MAX_DOCUMENTS.' document objects.',
            ], 400);
        }

        $device = $transaction->current();

        if (isset($batch->journal_status)) {
            $journal->record($device, $batch->journal_status, $batch->journal_status_since ?? null);
        }

        $results = [];
        $epochs = [];

        foreach ($batch->documents as $item) {
            // A malformed item is rejected on its own; the rest of the batch is processed.
            if (! TransportSchema::itemValid($item)) {
                $results[] = ['doc_id' => TransportSchema::echoedDocId($item), 'status' => 'rejected_malformed'];

                continue;
            }

            $result = $inbox->receive(DB::connection(), $device, $item);
            $results[] = $result;

            if ($result['status'] === 'acknowledged') {
                $epochs[(int) $item->install_epoch] = true;
            }
        }

        // Stage 2 is queued to run after this transaction commits (TXN-1, TXN-5).
        foreach (array_keys($epochs) as $epoch) {
            PostDeviceDocuments::dispatch($device->tenantId, $device->deviceId, $epoch);
        }

        return new JsonResponse(ServerMeta::toArray() + ['results' => $results, 'lease' => $leases->issue($device), 'store_unpaid' => $billing->unpaid($device->tenantId)]);
    }
}
