<?php

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\CampaignController;
use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\ClaimController;
use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\InventoryController;
use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\LookupController;
use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\OverviewController;
use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\RecallClaimAdminController;
use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\RecallLookupController;
use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\RecallMatchController;
use Vctrs\Plugins\VbWarrantyRecall\Http\Controllers\ScanController;

// ── Session-authed /api/v1/recall/* (extracted-plugin browser surface) ─────────
//
// The whole plugin surface is served through the host `session-api` group (Sanctum
// SPA cookie + tenant context + the RLS tenant GUC on app_user) and every response
// is the canonical App\Support\ApiResponse envelope so the ESM UI's client-fetch kit
// can unwrap it. There are NO public routes — the NHTSA endpoints are session-authed
// server-side proxies (never `guest`). Per-route `can:` gates mirror core's tRPC
// procedure permissions.
Route::middleware(['web', 'session-api'])->prefix('api/v1/recall')->name('recall.api.')->group(function () {
    // Overview + campaign list (dashboard aggregates; core viewProcedure).
    Route::get('/overview', [OverviewController::class, 'overview'])
        ->middleware('can:recall.view.rooftop')->name('overview');
    Route::get('/campaigns', [CampaignController::class, 'apiIndex'])
        ->middleware('can:recall.view.rooftop')->name('campaigns');

    // NHTSA lookup proxies (lookupVin / lookupByVehicle / dropdown data). lookupProcedure.
    Route::middleware('can:recall.lookup.rooftop')->prefix('lookup')->name('lookup.')->group(function () {
        Route::get('/vin', [RecallLookupController::class, 'vin'])->name('vin');
        Route::get('/vehicle', [RecallLookupController::class, 'vehicle'])->name('vehicle');
        Route::get('/model-years', [RecallLookupController::class, 'modelYears'])->name('modelYears');
        Route::get('/makes', [RecallLookupController::class, 'makes'])->name('makes');
        Route::get('/models', [RecallLookupController::class, 'models'])->name('models');
    });

    // Bulk-scan pipeline (startBulkScan / getScanJobStatus / startInventoryBulkScan). scanProcedure.
    Route::middleware('can:recall.scan.rooftop')->prefix('scan')->name('scan.')->group(function () {
        Route::post('/bulk', [ScanController::class, 'bulk'])->name('bulk');
        Route::post('/inventory', [ScanController::class, 'inventory'])->name('inventory');
        Route::get('/jobs/{jobId}', [ScanController::class, 'status'])
            ->where('jobId', '[0-9a-f-]{36}')->name('status');
    });

    // Inventory-integration reads (all via the cost-safe InventoryResolver). viewProcedure.
    Route::middleware('can:recall.view.rooftop')->prefix('inventory')->name('inventory.')->group(function () {
        Route::get('/vehicles', [InventoryController::class, 'vehicles'])->name('vehicles');
        Route::get('/scan-candidates', [InventoryController::class, 'scanCandidates'])->name('scanCandidates');
        Route::get('/vehicle', [InventoryController::class, 'vehicle'])->name('vehicle');
    });

    // Raw by-campaign recall-match list (no inventory join). viewProcedure.
    Route::get('/campaign-matches', [LookupController::class, 'matches'])
        ->middleware('can:recall.view.rooftop')->name('campaignMatches');

    // Claims workflow (list / create / flag-stalled / status / timeline / admin).
    Route::prefix('claims')->name('claims.')->group(function () {
        Route::get('/', [ClaimController::class, 'apiIndex'])
            ->middleware('can:recall.view.rooftop')->name('index');
        Route::post('/', [ClaimController::class, 'apiStore'])
            ->middleware('can:recall.claims.write.rooftop')->name('store');
        Route::post('/flag-stalled', [ClaimController::class, 'flagStalled'])
            ->middleware('can:recall.settings.write.rooftop')->name('flagStalled');
        Route::post('/{claimId}/status', [ClaimController::class, 'updateStatus'])
            ->middleware('can:recall.claims.write.rooftop')
            ->where('claimId', '[0-9a-f-]{36}')->name('updateStatus');
        Route::get('/{claimId}/timeline', [ClaimController::class, 'timeline'])
            ->middleware('can:recall.view.rooftop')
            ->where('claimId', '[0-9a-f-]{36}')->name('timeline');

        // Audited claim admin (JSON-envelope base; core AdminManageable trait methods).
        Route::put('/{id}/admin', [RecallClaimAdminController::class, 'update'])
            ->middleware('can:recall.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('admin.update');
        Route::delete('/{id}/admin', [RecallClaimAdminController::class, 'softDelete'])
            ->middleware('can:recall.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('admin.softDelete');
        Route::post('/{id}/admin/restore', [RecallClaimAdminController::class, 'restore'])
            ->middleware('can:recall.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('admin.restore');
    });

    // Recall-MATCH workflow (listOpenRecalls / updateRecallStatus / getRecallTimeline).
    Route::prefix('matches')->name('matches.')->group(function () {
        Route::get('/', [RecallMatchController::class, 'index'])
            ->middleware('can:recall.view.rooftop')->name('index');
        Route::post('/{matchId}/status', [RecallMatchController::class, 'updateStatus'])
            ->middleware('can:recall.outreach.create.rooftop')
            ->where('matchId', '[0-9a-f-]{36}')->name('updateStatus');
        Route::post('/{matchId}/customer', [RecallMatchController::class, 'assignCustomer'])
            ->middleware('can:recall.outreach.create.rooftop')
            ->where('matchId', '[0-9a-f-]{36}')->name('assignCustomer');
        Route::get('/{matchId}/timeline', [RecallMatchController::class, 'timeline'])
            ->middleware('can:recall.view.rooftop')
            ->where('matchId', '[0-9a-f-]{36}')->name('timeline');
    });
});
