<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbWarrantyRecall\Services\NhtsaClient;
use Vctrs\Plugins\VbWarrantyRecall\Support\InventoryResolver;

/**
 * Session-authed /api/v1/recall/lookup/* NHTSA lookup endpoints. Ports core
 * router.ts lookupVin / lookupByVehicle / listRecallModelYears /
 * listRecallMakes / listRecallModels.
 *
 * Every endpoint delegates to NhtsaClient (all NHTSA calls are free/unauth'd and
 * SSRF-guarded inside the client) and returns the canonical ApiResponse envelope.
 * lookupVin additionally matches the decoded VIN against local inventory through
 * the cost-safe InventoryResolver seam — the dealer cost columns invoice/msrp can
 * never leak through that projection, and an absent/disabled inventory-hub degrades
 * to a null inventoryVehicle rather than fataling.
 *
 * These are session-authed proxies (NOT public routes): NHTSA is called server-side
 * behind the `can:recall.lookup.rooftop` route middleware.
 */
class RecallLookupController extends Controller
{
    public function __construct(private readonly NhtsaClient $nhtsa) {}

    /**
     * GET /api/v1/recall/lookup/vin?vin=...
     *
     * Decode a VIN, list its recalls (severity-classified), and attach the local
     * inventory match. Mirrors core getRecallsByVin: decode, then only query
     * recalls when the decoded make/model/year are present and the year is sane.
     */
    public function vin(Request $request): JsonResponse
    {
        $request->validate(['vin' => 'required|string|min:11|max:17']);

        $ctx = app(TenantContext::class);
        $vin = (string) $request->query('vin');

        $vehicle = $this->nhtsa->decodeVin($vin);

        $year = (int) $vehicle['modelYear'];
        $validYear = $year >= 1900 && $year <= ((int) date('Y')) + 2;

        $recalls = [];
        if ($vehicle['make'] !== '' && $vehicle['model'] !== '' && $vehicle['modelYear'] !== '' && $validYear) {
            $recalls = $this->nhtsa->getRecallsByVehicle($vehicle['make'], $vehicle['model'], $year);
        }

        $inventoryVehicle = app(InventoryResolver::class)->lookupByVin(
            $ctx->activeTenantType(),
            $ctx->activeTenantId(),
            $vehicle['vin'],
        );

        return ApiResponse::success([
            'vehicle' => $vehicle,
            'inventoryVehicle' => $inventoryVehicle,
            'recalls' => $this->withSeverity($recalls),
        ]);
    }

    /**
     * GET /api/v1/recall/lookup/vehicle?make=&model=&modelYear=
     *
     * List recalls for a make/model/year (severity-classified).
     */
    public function vehicle(Request $request): JsonResponse
    {
        $request->validate([
            'make' => 'required|string|min:1',
            'model' => 'required|string|min:1',
            'modelYear' => 'required|string|size:4',
        ]);

        $recalls = $this->nhtsa->getRecallsByVehicle(
            (string) $request->query('make'),
            (string) $request->query('model'),
            (int) $request->query('modelYear'),
        );

        return ApiResponse::success(['recalls' => $this->withSeverity($recalls)]);
    }

    /**
     * GET /api/v1/recall/lookup/model-years
     */
    public function modelYears(): JsonResponse
    {
        return ApiResponse::success(['years' => $this->nhtsa->listModelYears()]);
    }

    /**
     * GET /api/v1/recall/lookup/makes?modelYear=
     */
    public function makes(Request $request): JsonResponse
    {
        $request->validate(['modelYear' => 'required|string|size:4']);

        return ApiResponse::success(['makes' => $this->nhtsa->listMakes((int) $request->query('modelYear'))]);
    }

    /**
     * GET /api/v1/recall/lookup/models?modelYear=&make=
     */
    public function models(Request $request): JsonResponse
    {
        $request->validate([
            'modelYear' => 'required|string|size:4',
            'make' => 'required|string|min:1',
        ]);

        return ApiResponse::success([
            'models' => $this->nhtsa->listModels(
                (string) $request->query('make'),
                (int) $request->query('modelYear'),
            ),
        ]);
    }

    /**
     * Attach a keyword-classified `severity` to each recall row, mirroring core's
     * lookup path `recalls.map(r => ({ ...r, severity: classifyRecallSeverity(r.Consequence ?? '') }))`.
     * Like core's lookupVin / lookupByVehicle, this classifies with the built-in
     * keyword set only (no per-tenant custom keywords) — custom keywords apply on
     * the scan path only.
     *
     * @param  list<array<string, mixed>>  $recalls
     * @return list<array<string, mixed>>
     */
    private function withSeverity(array $recalls): array
    {
        return array_map(function (array $recall): array {
            $recall['severity'] = $this->nhtsa->classifySeverity(
                (string) ($recall['Consequence'] ?? ''),
                [],
            );

            return $recall;
        }, $recalls);
    }
}
