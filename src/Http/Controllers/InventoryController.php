<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbWarrantyRecall\Support\InventoryResolver;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallVinFilter;

/**
 * Session-authed /api/v1/recall/inventory/* inventory-integration read endpoints.
 * Ports core router.ts listInventoryVehicles / listInventoryScanCandidates /
 * lookupInventoryVehicle.
 *
 * Every read goes through the cost-safe cross-plugin InventoryResolver seam
 * (search / listVinsForScan / lookupByVin wrapping InventoryDirectory) — the dealer
 * cost columns invoice/msrp can never leak through that picker projection, and an
 * absent/disabled inventory-hub degrades to empty results rather than fataling. This
 * controller deliberately never references the InventoryHub InventoryVehicle model;
 * the resolver is the only inventory surface it touches.
 *
 * Authorization is enforced by the `can:recall.view.rooftop` route middleware.
 */
class InventoryController extends Controller
{
    public function __construct(private readonly InventoryResolver $inventory) {}

    /**
     * GET /api/v1/recall/inventory/vehicles?search=&limit=
     *
     * List active inventory vehicles (cost-safe projection) for the active tenant,
     * optionally filtered by a search term. Mirrors core listInventoryVehicles.
     */
    public function vehicles(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'sometimes|string|max:100',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);

        $ctx = app(TenantContext::class);

        $vehicles = $this->inventory->search(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            $validated['search'] ?? null,
            'active',
            (int) ($validated['limit'] ?? 20),
        );

        return ApiResponse::success(['vehicles' => $vehicles]);
    }

    /**
     * GET /api/v1/recall/inventory/scan-candidates?scope=&search=&limit=
     *
     * List inventory vehicles (cost-safe projection) that are candidates for a bulk
     * recall scan, plus the count of VINs that would actually be scanned
     * (`validVinCount`) and the total candidate count. Mirrors core
     * listInventoryScanCandidates: scope 'active' (default) restricts to active
     * status, 'all' includes every status; `validVinCount` applies core's
     * buildInventoryScanVinList (11..17-char VINs, upper-cased and de-duplicated).
     */
    public function scanCandidates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scope' => 'sometimes|in:active,all',
            'search' => 'sometimes|string|max:100',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);

        $ctx = app(TenantContext::class);

        $scope = $validated['scope'] ?? 'active';
        $search = $validated['search'] ?? null;

        // Paginated display list (capped at the directory page size).
        $vehicles = $this->inventory->search(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            $search,
            $scope === 'active' ? 'active' : null,
            (int) ($validated['limit'] ?? 50),
        );

        // Counts come from an UNBOUNDED enumeration over the same scope+search — matching
        // core's separate allVehicleVins query so validVinCount/totalCount reflect the full
        // candidate set, not just the display page.
        $allVins = array_map(
            static fn (array $v): string => (string) ($v['vin'] ?? ''),
            $this->inventory->listVinsForScan(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                $scope,
                null,
                $search,
            ),
        );

        return ApiResponse::success([
            'vehicles' => $vehicles,
            'validVinCount' => count(RecallVinFilter::build($allVins)),
            'totalCount' => count($allVins),
        ]);
    }

    /**
     * GET /api/v1/recall/inventory/vehicle?vin=...
     *
     * Look up a single inventory vehicle by VIN (cost-safe projection), or null
     * when none matches. Mirrors core lookupInventoryVehicle (VIN upper-cased in
     * the directory).
     */
    public function vehicle(Request $request): JsonResponse
    {
        $request->validate(['vin' => 'required|string|min:11|max:17']);

        $ctx = app(TenantContext::class);

        $vehicle = $this->inventory->lookupByVin(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            (string) $request->query('vin'),
        );

        return ApiResponse::success(['vehicle' => $vehicle]);
    }
}
