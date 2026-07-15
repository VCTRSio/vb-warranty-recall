<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Vctrs\Plugins\VbWarrantyRecall\Jobs\BulkScanJob;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallScanJob;
use Vctrs\Plugins\VbWarrantyRecall\Support\InventoryResolver;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallVinFilter;

/**
 * Bulk-scan pipeline (api/v1/recall/scan/*) — ports core router.ts startBulkScan /
 * getScanJobStatus / startInventoryBulkScan.
 *
 * startBulkScan / startInventoryBulkScan create a `queued` warranty_recall_scan_jobs
 * row and dispatch BulkScanJob (which decodes each VIN via NHTSA and materialises
 * recall matches). startInventoryBulkScan sources its VIN list from the cost-safe
 * cross-plugin InventoryResolver seam (wrapping InventoryDirectory) — the dealer cost
 * columns invoice/msrp can never leak, this controller never references the InventoryHub
 * InventoryVehicle model, and an absent/disabled inventory-hub yields an empty candidate
 * VIN list (rejected with 422) rather than fataling.
 *
 * Authorization is enforced by the `can:recall.scan.rooftop` route middleware.
 */
class ScanController extends Controller
{
    public function __construct(private readonly InventoryResolver $inventory) {}

    /**
     * POST /api/v1/recall/scan/bulk
     *
     * Validate a VIN list, create a queued scan job, dispatch BulkScanJob, and
     * return the job id. Mirrors core startBulkScan.
     */
    public function bulk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vins' => 'required|array|min:1|max:1000',
            'vins.*' => 'string|min:11|max:17',
        ]);

        /** @var list<string> $vins */
        $vins = array_values($validated['vins']);

        $ctx = app(TenantContext::class);

        $job = $this->createJob($ctx, count($vins), 'manual');

        BulkScanJob::dispatch($ctx->activeTenantType(), $ctx->activeTenantId(), $job->id, $vins);

        return ApiResponse::success(['jobId' => $job->id]);
    }

    /**
     * GET /api/v1/recall/scan/jobs/{jobId}
     *
     * Return one tenant-scoped scan job (404 when it doesn't belong to the active
     * tenant). Mirrors core getScanJobStatus. The BelongsToTenant global scope
     * restricts the lookup to the active tenant.
     */
    public function status(string $jobId): JsonResponse
    {
        /** @var RecallScanJob|null $job */
        $job = RecallScanJob::query()->find($jobId);

        if ($job === null) {
            abort(404, 'Scan job not found');
        }

        return ApiResponse::success($this->presentJob($job));
    }

    /**
     * POST /api/v1/recall/scan/inventory
     *
     * Build a VIN list from inventory (scope active/all/custom) via the cost-safe
     * InventoryDirectory, reject when zero valid VINs, then create + dispatch a
     * scan job. Mirrors core startInventoryBulkScan.
     */
    public function inventory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scope' => 'required|in:active,all,custom',
            'inventoryVehicleIds' => 'sometimes|array',
            'inventoryVehicleIds.*' => 'uuid',
        ]);

        $scope = (string) $validated['scope'];
        /** @var list<string>|null $vehicleIds */
        $vehicleIds = $validated['inventoryVehicleIds'] ?? null;

        if ($scope === 'custom' && ($vehicleIds === null || $vehicleIds === [])) {
            throw ValidationException::withMessages([
                'inventoryVehicleIds' => 'Select at least one inventory vehicle to scan.',
            ]);
        }

        $ctx = app(TenantContext::class);

        $rawVins = array_map(
            static fn (array $v): string => (string) ($v['vin'] ?? ''),
            $this->inventory->listVinsForScan(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                $scope,
                $scope === 'custom' ? $vehicleIds : null,
            ),
        );

        $vins = RecallVinFilter::build($rawVins);

        if ($vins === []) {
            throw ValidationException::withMessages([
                'scope' => 'No valid VINs were found in the selected inventory vehicles.',
            ]);
        }

        $job = $this->createJob($ctx, count($vins), 'inventory');

        BulkScanJob::dispatch($ctx->activeTenantType(), $ctx->activeTenantId(), $job->id, $vins);

        return ApiResponse::success(['jobId' => $job->id, 'vinsQueued' => count($vins)]);
    }

    /**
     * Create a `queued` scan job stamped with the active tenant + trigger source.
     */
    private function createJob(TenantContext $ctx, int $totalVins, string $triggerSource): RecallScanJob
    {
        return RecallScanJob::query()->create([
            'tenant_type' => $ctx->activeTenantType(),
            'tenant_id' => $ctx->activeTenantId(),
            'status' => 'queued',
            'total_vins' => $totalVins,
            'triggered_by' => $ctx->userId(),
            'trigger_source' => $triggerSource,
        ]);
    }

    /**
     * Present a scan job in core's camelCase shape (getScanJobStatus returns the
     * drizzle row, which is camelCase).
     *
     * @return array<string, mixed>
     */
    private function presentJob(RecallScanJob $job): array
    {
        return [
            'id' => $job->id,
            'tenantType' => $job->tenant_type,
            'tenantId' => $job->tenant_id,
            'status' => $job->status,
            'totalVins' => (int) $job->total_vins,
            'scannedVins' => (int) $job->scanned_vins,
            'matchesFound' => (int) $job->matches_found,
            'startedAt' => optional($job->started_at)->toIso8601String(),
            'completedAt' => optional($job->completed_at)->toIso8601String(),
            'errorMessage' => $job->error_message,
            'triggeredBy' => $job->triggered_by,
            'triggerSource' => $job->trigger_source,
            'createdAt' => optional($job->created_at)->toIso8601String(),
            'updatedAt' => optional($job->updated_at)->toIso8601String(),
        ];
    }
}
