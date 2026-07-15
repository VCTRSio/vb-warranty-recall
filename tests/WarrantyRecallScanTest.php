<?php

declare(strict_types=1);

use App\Plugins\PluginSettings;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbWarrantyRecall\Jobs\BulkScanJob;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallCampaign;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallScanJob;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallVehicle;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * Manual bulk-scan pipeline (POST /api/v1/recall/scan/bulk + GET /scan/jobs/{id}) and the queued
 * BulkScanJob (per-VIN NHTSA decode → materialise vehicles/matches/campaigns via RecallScanner).
 * NHTSA is Http::fake()d. The startInventoryBulkScan variant (InventoryDirectory-sourced VIN list)
 * stays in the CORE suite — inventory-hub is absent from the standalone harness (Gotcha #10).
 */

beforeEach(function () {
    wrInstallSignedAndBoot(wrBindTenant(pluginTestUser('rooftop_owner')->id));
});

/** @param array<string, string|null> $pairs @return array<string, mixed> */
function scanVinDecodeBody(array $pairs): array
{
    $results = [];
    $id = 1;
    foreach ($pairs as $variable => $value) {
        $results[] = ['Variable' => $variable, 'VariableId' => $id++, 'Value' => $value, 'ValueId' => null];
    }

    return ['Count' => count($results), 'Message' => 'ok', 'SearchCriteria' => '', 'Results' => $results];
}

function fakeNhtsaHondaWithRecall(string $campaign = '21V001000'): void
{
    Http::fake([
        'vpic.nhtsa.dot.gov/*' => Http::response(scanVinDecodeBody(['Make' => 'HONDA', 'Model' => 'Civic', 'Model Year' => '2021'])),
        'api.nhtsa.gov/recalls/*' => Http::response([
            'Count' => 1,
            'Results' => [[
                'NHTSACampaignNumber' => $campaign,
                'Manufacturer' => 'Honda (American Honda Motor Co.)',
                'Component' => 'AIR BAGS',
                'Summary' => 'Airbag inflator may rupture.',
                'Consequence' => 'Airbag inflator may rupture causing injury or death.',
                'Remedy' => 'Dealers will replace the inflator.',
            ]],
        ]),
    ]);
}

function scanBindTenant(?string $userId = null): string
{
    $u = $userId ?? pluginTestUser()->id;
    app()->instance(TenantContext::class, new TenantContext($u, 'rooftop', PLUGIN_TEST_TENANT, ''));

    return $u;
}

// ── startBulkScan ──────────────────────────────────────────────────────────────

it('startBulkScan creates a queued scan job and dispatches the scan', function () {
    fakeNhtsaHondaWithRecall();
    config(['queue.default' => 'sync']);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson('/api/v1/recall/scan/bulk', ['vins' => ['1HGCV1F34LA111111']])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $jobId = $res->json('data.jobId');
    expect($jobId)->not->toBeNull();

    $job = RecallScanJob::withoutTenantScope()->find($jobId);
    expect($job)->not->toBeNull()
        ->and($job->tenant_id)->toBe(PLUGIN_TEST_TENANT)
        ->and($job->trigger_source)->toBe('manual')
        ->and($job->total_vins)->toBe(1);
});

it('processing a bulk-scan job creates matches, advances progress, and marks the job completed', function () {
    fakeNhtsaHondaWithRecall();
    $userId = scanBindTenant();

    $job = RecallScanJob::create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'status' => 'queued', 'total_vins' => 2, 'triggered_by' => $userId, 'trigger_source' => 'manual',
    ]);

    (new BulkScanJob('rooftop', PLUGIN_TEST_TENANT, $job->id, ['1HGCV1F34LA111111', '2HGCV1F34LA222222']))->handle();

    $job->refresh();
    expect($job->status)->toBe('completed')
        ->and($job->scanned_vins)->toBe(2)
        ->and($job->matches_found)->toBe(2)
        ->and($job->started_at)->not->toBeNull()
        ->and($job->completed_at)->not->toBeNull();

    $matches = RecallMatch::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->get();
    expect($matches)->toHaveCount(2)
        ->and($matches->pluck('severity')->unique()->all())->toBe(['high'])
        ->and($matches->pluck('campaign_number')->unique()->all())->toBe(['21V001000']);

    expect(RecallVehicle::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->count())->toBe(2);

    $campaign = RecallCampaign::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->first();
    expect($campaign)->not->toBeNull()
        ->and($campaign->campaign_number)->toBe('21V001000')
        ->and($campaign->open_match_count)->toBe(2);
});

it('re-scanning the same VIN does not duplicate matches (dedup by campaign number)', function () {
    fakeNhtsaHondaWithRecall();
    $userId = scanBindTenant();

    foreach ([1, 2] as $_) {
        $job = RecallScanJob::create([
            'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
            'status' => 'queued', 'total_vins' => 1, 'triggered_by' => $userId, 'trigger_source' => 'manual',
        ]);
        (new BulkScanJob('rooftop', PLUGIN_TEST_TENANT, $job->id, ['1HGCV1F34LA111111']))->handle();
    }

    expect(RecallMatch::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->count())->toBe(1)
        ->and(RecallVehicle::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->count())->toBe(1);
});

it('the scan applies the tenant custom highSeverityKeywords setting', function () {
    Http::fake([
        'vpic.nhtsa.dot.gov/*' => Http::response(scanVinDecodeBody(['Make' => 'HONDA', 'Model' => 'Civic', 'Model Year' => '2021'])),
        'api.nhtsa.gov/recalls/*' => Http::response([
            'Count' => 1,
            'Results' => [['NHTSACampaignNumber' => '24V500000', 'Component' => 'WIPER', 'Consequence' => 'Wiper motor may stop unexpectedly during operation.']],
        ]),
    ]);

    $userId = scanBindTenant();
    app(PluginSettings::class)->setOverride('vb-warranty-recall', 'rooftop', PLUGIN_TEST_TENANT, ['highSeverityKeywords' => 'wiper']);

    $job = RecallScanJob::create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'status' => 'queued', 'total_vins' => 1, 'triggered_by' => $userId, 'trigger_source' => 'manual',
    ]);
    (new BulkScanJob('rooftop', PLUGIN_TEST_TENANT, $job->id, ['1HGCV1F34LA333333']))->handle();

    $match = RecallMatch::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)->first();
    expect($match)->not->toBeNull()->and($match->severity)->toBe('high');
});

it('a per-VIN NHTSA failure during the scan still completes the job (swallowed)', function () {
    Http::fake([
        'vpic.nhtsa.dot.gov/*' => Http::response(scanVinDecodeBody(['Make' => 'HONDA', 'Model' => 'Civic', 'Model Year' => '2021'])),
        'api.nhtsa.gov/recalls/*' => Http::response('boom', 500),
    ]);

    $userId = scanBindTenant();
    $job = RecallScanJob::create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'status' => 'queued', 'total_vins' => 1, 'triggered_by' => $userId, 'trigger_source' => 'manual',
    ]);

    (new BulkScanJob('rooftop', PLUGIN_TEST_TENANT, $job->id, ['1HGCV1F34LA444444']))->handle();

    $job->refresh();
    expect($job->status)->toBe('completed')->and($job->matches_found)->toBe(0)->and($job->scanned_vins)->toBe(1);
});

it('a hard queue failure stamps the scan job failed with the error message via failed()', function () {
    $userId = scanBindTenant();
    $job = RecallScanJob::create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'status' => 'running', 'total_vins' => 1, 'triggered_by' => $userId, 'trigger_source' => 'manual',
    ]);

    (new BulkScanJob('rooftop', PLUGIN_TEST_TENANT, $job->id, ['1HGCV1F34LA555555']))->failed(new RuntimeException('boom'));

    $job->refresh();
    expect($job->status)->toBe('failed')->and($job->error_message)->toBe('boom')->and($job->completed_at)->not->toBeNull();
});

it('startBulkScan denies a user lacking recall.scan.rooftop', function () {
    Http::fake();
    $this->actingAs(pluginTestUser('vendor'))
        ->postJson('/api/v1/recall/scan/bulk', ['vins' => ['1HGCV1F34LA111111']])
        ->assertForbidden();
    Http::assertNothingSent();
});

it('startBulkScan rejects an empty VIN list with 422', function () {
    Http::fake();
    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson('/api/v1/recall/scan/bulk', ['vins' => []])
        ->assertStatus(422);
});

// ── getScanJobStatus ───────────────────────────────────────────────────────────

it('getScanJobStatus returns a tenant-scoped scan job row', function () {
    $userId = scanBindTenant();
    $job = RecallScanJob::create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'status' => 'running', 'total_vins' => 5, 'scanned_vins' => 3, 'matches_found' => 1,
        'triggered_by' => $userId, 'trigger_source' => 'manual',
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/scan/jobs/'.$job->id)->assertOk();

    expect($res->json('data.id'))->toBe($job->id)
        ->and($res->json('data.status'))->toBe('running')
        ->and($res->json('data.totalVins'))->toBe(5)
        ->and($res->json('data.scannedVins'))->toBe(3);
});

it('getScanJobStatus returns 404 for a job belonging to another tenant', function () {
    $job = RecallScanJob::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => '22222222-2222-2222-2222-222222222222',
        'status' => 'queued', 'total_vins' => 1, 'trigger_source' => 'manual',
    ]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/scan/jobs/'.$job->id)->assertNotFound();
});

it('getScanJobStatus denies a user lacking recall.scan.rooftop', function () {
    $this->actingAs(pluginTestUser('vendor'))
        ->getJson('/api/v1/recall/scan/jobs/'.Str::uuid())->assertForbidden();
});
