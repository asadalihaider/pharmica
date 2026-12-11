<?php

use App\Http\Controllers\SyncDocumentsController;
use Illuminate\Support\Facades\Route;

// Device sync API (docs/contracts/sync-api.yaml). Tenant, legal entity, branch and device
// come from the device token (TEN-3).
Route::middleware('tenant.device')->group(function () {
    Route::post('/sync/documents', SyncDocumentsController::class);
});
