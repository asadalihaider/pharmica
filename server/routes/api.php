<?php

use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\DeviceKeyBackupController;
use App\Http\Controllers\DeviceRegistrationController;
use App\Http\Controllers\SyncDocumentsController;
use App\Http\Controllers\SyncStateController;
use App\Http\Controllers\UserProfileController;
use Illuminate\Support\Facades\Route;

// Device sync API (docs/contracts/sync-api.yaml).

// Registration has no device token: tenant and branch come from the enrolment code (TEN-3, Q-024).
Route::post('/devices/register', DeviceRegistrationController::class);

// Tenant, legal entity, branch and device come from the device token (TEN-3).
Route::middleware('tenant.device')->group(function () {
    Route::post('/devices/key-backup', DeviceKeyBackupController::class);
    Route::post('/sync/documents', SyncDocumentsController::class);
    Route::get('/sync/state', SyncStateController::class);
    // A user's own name and photo, checked with their PIN (PRM-1, Q-131).
    Route::post('/users/profile', UserProfileController::class);
    // Approvals by a user with the permission, with their PIN, online only (PRM-2, Q-162).
    Route::post('/approvals', ApprovalController::class);
});
