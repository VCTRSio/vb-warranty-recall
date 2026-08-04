<?php

declare(strict_types=1);

use App\Support\EntityReferenceService;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbWarrantyRecall\Jobs\BulkScanJob;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallScanJob;
use Vctrs\Plugins\VbWarrantyRecall\Support\InventoryResolver;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallRelation;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * Expand pass T2: on each NEW recall match, the scanner records a durable
 * match→inventory.vehicle 'affects' edge in the host App\Support\EntityReferenceService
 * graph — replacing the fragile VIN-string cross-plugin join.
 *
 * Scan-driving + fake-NHTSA mirror WarrantyRecallScanTest.php exactly (RecallScanJob →
 * BulkScanJob::handle, Http::fake()d vPIC decode + recalls API). inventory-hub is absent
 * from the standalone harness (Gotcha #10 — InventoryResolver->available() is false), so the
 * "present" case binds a stub InventoryResolver at the single seam (the sanctioned way to make
 * a vehicle resolvable here); the "absent" case is the harness default (no stub → null id).
 */

const WR_LINK_VIN = '1HGCV1F34LA111111';
const WR_LINK_INV_ID = '99999999-9999-9999-9999-999999999999';

beforeEach(function () {
    wrInstallSignedAndBoot(wrBindTenant(pluginTestUser('rooftop_owner')->id));
});

if (! function_exists('wrLinkFakeNhtsa')) {
    /** Fake vPIC decode (Honda Civic 2021) + one NHTSA recall — mirrors the scan suite's fixture. */
    function wrLinkFakeNhtsa(): void
    {
        Http::fake([
            'vpic.nhtsa.dot.gov/*' => Http::response([
                'Count' => 3,
                'Message' => 'ok',
                'SearchCriteria' => '',
                'Results' => [
                    ['Variable' => 'Make', 'VariableId' => 1, 'Value' => 'HONDA', 'ValueId' => null],
                    ['Variable' => 'Model', 'VariableId' => 2, 'Value' => 'Civic', 'ValueId' => null],
                    ['Variable' => 'Model Year', 'VariableId' => 3, 'Value' => '2021', 'ValueId' => null],
                ],
            ]),
            'api.nhtsa.gov/recalls/*' => Http::response([
                'Count' => 1,
                'Results' => [[
                    'NHTSACampaignNumber' => '21V001000',
                    'Manufacturer' => 'Honda (American Honda Motor Co.)',
                    'Component' => 'AIR BAGS',
                    'Summary' => 'Airbag inflator may rupture.',
                    'Consequence' => 'Airbag inflator may rupture causing injury or death.',
                    'Remedy' => 'Dealers will replace the inflator.',
                ]],
            ]),
        ]);
    }
}

if (! function_exists('wrLinkRunScan')) {
    /** Drive one synchronous scan of $vin (RecallScanJob + BulkScanJob::handle — the scan suite's path). */
    function wrLinkRunScan(string $vin): void
    {
        $job = RecallScanJob::create([
            'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
            'status' => 'queued', 'total_vins' => 1,
            'triggered_by' => pluginTestUser('rooftop_owner')->id, 'trigger_source' => 'manual',
        ]);

        (new BulkScanJob('rooftop', PLUGIN_TEST_TENANT, $job->id, [$vin]))->handle();
    }
}

if (! function_exists('wrLinkMatchId')) {
    /** The created match's id (mirrors how the scan suite retrieves it). */
    function wrLinkMatchId(): string
    {
        $match = RecallMatch::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->first();
        expect($match)->not->toBeNull();

        return (string) $match->getKey();
    }
}

it('writes an affects edge from a new match to the resolved inventory vehicle', function () {
    wrLinkFakeNhtsa();
    wrBindTenant(pluginTestUser('rooftop_owner')->id);

    // inventory-hub "present" with a vehicle at the scanned VIN: stub the single seam so the
    // scanned VIN resolves to a known inventory vehicle id (the harness has no real inventory-hub).
    app()->instance(InventoryResolver::class, new class extends InventoryResolver
    {
        public function lookupIdByVin(string $tenantType, string $tenantId, string $vin): ?string
        {
            return strtoupper(trim($vin)) === WR_LINK_VIN ? WR_LINK_INV_ID : null;
        }
    });

    wrLinkRunScan(WR_LINK_VIN);
    $matchId = wrLinkMatchId();

    $refs = app(EntityReferenceService::class)->forSource(
        'rooftop', PLUGIN_TEST_TENANT, RecallRelation::MATCH_SOURCE_TYPE, $matchId,
    );

    expect($refs)->toHaveCount(1)
        ->and($refs[0]['target_type'])->toBe(RecallRelation::INVENTORY_VEHICLE_TARGET_TYPE)
        ->and($refs[0]['target_id'])->toBe(WR_LINK_INV_ID)
        ->and($refs[0]['relation'])->toBe(RecallRelation::AFFECTS);
});

it('writes no edge and does not fatal when inventory-hub is absent', function () {
    wrLinkFakeNhtsa();
    wrBindTenant(pluginTestUser('rooftop_owner')->id);

    // No InventoryResolver stub → harness default (available() === false → null id → no edge).
    wrLinkRunScan(WR_LINK_VIN);
    $matchId = wrLinkMatchId();

    $refs = app(EntityReferenceService::class)->forSource(
        'rooftop', PLUGIN_TEST_TENANT, RecallRelation::MATCH_SOURCE_TYPE, $matchId,
    );

    expect($refs)->toBe([]);
});
