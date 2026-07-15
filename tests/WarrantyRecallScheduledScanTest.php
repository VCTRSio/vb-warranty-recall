<?php

declare(strict_types=1);

use App\Plugins\PluginManifest;
use Illuminate\Support\Facades\Http;
use Vctrs\Plugins\VbWarrantyRecall\Jobs\ScheduledScanJob;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallVehicle;
use Vctrs\Plugins\VbWarrantyRecall\WarrantyRecallServiceProvider;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * Daily scheduled re-scan cron (0 3 * * * perTenant → ScheduledScanJob), driving the shared
 * RecallScanner over stale vehicles. Self-contained (NHTSA Http::fake()d; no inventory/gamification).
 */

const SS_SECOND_TENANT = '22222222-2222-2222-2222-222222222222';

beforeEach(fn () => wrRunMigrations());

/** @param array<string, string|null> $pairs @return array<string, mixed> */
function ssDecodeBody(array $pairs): array
{
    $results = [];
    $id = 1;
    foreach ($pairs as $variable => $value) {
        $results[] = ['Variable' => $variable, 'VariableId' => $id++, 'Value' => $value, 'ValueId' => null];
    }

    return ['Count' => count($results), 'Message' => 'ok', 'SearchCriteria' => '', 'Results' => $results];
}

function ssFakeNhtsa(): void
{
    Http::fake([
        'vpic.nhtsa.dot.gov/*' => Http::response(ssDecodeBody(['Make' => 'HONDA', 'Model' => 'Civic', 'Model Year' => '2021'])),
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

function ssVehicle(string $vin, ?string $lastScannedAt, string $tenantId = PLUGIN_TEST_TENANT): RecallVehicle
{
    return RecallVehicle::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => $tenantId, 'vin' => $vin,
        'vehicle_source' => 'manual', 'last_scanned_at' => $lastScannedAt,
    ]);
}

it('re-scans only stale vehicles (>24h or null), refreshes last_scanned_at, and materialises matches', function () {
    ssFakeNhtsa();

    $staleOld = ssVehicle('1HGCV1F34LA111111', now()->subDays(3)->toDateTimeString());
    $staleNull = ssVehicle('2HGCV1F34LA222222', null);
    $fresh = ssVehicle('3HGCV1F34LA333333', now()->subHour()->toDateTimeString());
    $freshBefore = $fresh->last_scanned_at;

    (new ScheduledScanJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $cutoff = now()->subDay();
    expect($staleOld->fresh()->last_scanned_at->gt($cutoff))->toBeTrue()
        ->and($staleNull->fresh()->last_scanned_at)->not->toBeNull()
        ->and($staleNull->fresh()->last_scanned_at->gt($cutoff))->toBeTrue()
        ->and($fresh->fresh()->last_scanned_at->eq($freshBefore))->toBeTrue();

    $matched = RecallMatch::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->pluck('vin')->sort()->values()->all();
    expect($matched)->toBe(['1HGCV1F34LA111111', '2HGCV1F34LA222222']);
});

it('is tenant-scoped: a second tenant\'s stale vehicles are untouched when run for tenant A', function () {
    ssFakeNhtsa();

    $mine = ssVehicle('1HGCV1F34LA111111', null, PLUGIN_TEST_TENANT);
    $theirs = ssVehicle('9HGCV1F34LA999999', null, SS_SECOND_TENANT);

    (new ScheduledScanJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    expect($mine->fresh()->last_scanned_at)->not->toBeNull()
        ->and($theirs->fresh()->last_scanned_at)->toBeNull()
        ->and(RecallMatch::withoutTenantScope()->where('tenant_id', SS_SECOND_TENANT)->count())->toBe(0)
        ->and(RecallMatch::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->count())->toBe(1);
});

it('caps the re-scan at 500 vehicles per run', function () {
    ssFakeNhtsa();

    for ($i = 0; $i < 501; $i++) {
        ssVehicle(sprintf('1HGCV1F34LA%06d', $i), null);
    }

    (new ScheduledScanJob('rooftop', PLUGIN_TEST_TENANT))->handle();

    $scanned = RecallVehicle::withoutTenantScope()
        ->where('tenant_id', PLUGIN_TEST_TENANT)->whereNotNull('last_scanned_at')->count();
    expect($scanned)->toBe(500);
});

it('a per-VIN NHTSA failure does not abort the run', function () {
    Http::fake([
        'vpic.nhtsa.dot.gov/*' => Http::response(ssDecodeBody(['Make' => 'HONDA', 'Model' => 'Civic', 'Model Year' => '2021'])),
        'api.nhtsa.gov/recalls/*' => Http::response('boom', 500),
    ]);

    $v = ssVehicle('1HGCV1F34LA111111', null);

    (new ScheduledScanJob('rooftop', PLUGIN_TEST_TENANT))->handle(); // must not throw

    expect($v->fresh()->last_scanned_at)->not->toBeNull()
        ->and(RecallMatch::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->count())->toBe(0);
});

it('registers the scheduled-scan cron in scheduledTasks()', function () {
    $manifest = PluginManifest::fromArray(['slug' => 'vb-warranty-recall', 'name' => 'Recall & Warranty', 'version' => '1.0.0']);
    $provider = new WarrantyRecallServiceProvider($manifest, wrSrc());

    $tasks = collect($provider->scheduledTasks())->keyBy('key');

    expect($tasks['scheduled-scan'])->toMatchArray([
        'key' => 'scheduled-scan',
        'cron' => '0 3 * * *',
        'perTenant' => true,
        'job' => ScheduledScanJob::class,
    ]);
});
