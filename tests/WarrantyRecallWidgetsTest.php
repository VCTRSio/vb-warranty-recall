<?php

declare(strict_types=1);

/**
 * Dashboard widgets for the warranty-recall plugin — ports core widgets.ts: openCases (non-terminal
 * match count), repairsThisMonth (current-month REPAIR count + 30-day sparkline), byStatus (open
 * matches grouped by status), recentScans (5 newest scan jobs). All gated recall.view.rooftop.
 * Self-contained (plugin models + provider); no cross-plugin coupling.
 */

use App\Plugins\PluginManifest;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallScanJob;
use Vctrs\Plugins\VbWarrantyRecall\WarrantyRecallServiceProvider;

require_once __DIR__.'/wr_bootstrap.php';

const WRW_TENANT = PLUGIN_TEST_TENANT;

beforeEach(function () {
    wrRunMigrations();
    app()->instance(TenantContext::class, new TenantContext(
        '00000000-0000-0000-0000-000000000001', 'rooftop', WRW_TENANT, 'trace'
    ));
});

/** @param array<string, mixed> $attrs */
function wrwMatch(array $attrs = []): RecallMatch
{
    return RecallMatch::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop', 'tenant_id' => WRW_TENANT,
        'vin' => '1HGCV1F34LA'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
        'campaign_number' => 'CAMP-'.random_int(1000, 9999),
        'severity' => 'high', 'status' => 'identified', 'status_updated_at' => now(),
    ], $attrs));
}

/** @param array<string, mixed> $attrs */
function wrwScanJob(array $attrs = []): RecallScanJob
{
    return RecallScanJob::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop', 'tenant_id' => WRW_TENANT,
        'status' => 'completed', 'total_vins' => 0, 'scanned_vins' => 0, 'matches_found' => 0, 'trigger_source' => 'manual',
    ], $attrs));
}

function wrwProvider(): WarrantyRecallServiceProvider
{
    $manifest = PluginManifest::fromArray(
        json_decode((string) file_get_contents(wrSrc().'/manifest.json'), true),
    );

    return new WarrantyRecallServiceProvider($manifest, wrSrc());
}

it('recall.openCases counts non-terminal matches, gated on recall.view.rooftop', function () {
    wrwMatch(['status' => 'identified']);
    wrwMatch(['status' => 'outreach_attempted']);
    wrwMatch(['status' => 'in_for_repair']);
    wrwMatch(['status' => 'repair_completed']); // terminal — excluded
    wrwMatch(['status' => 'claim_paid']);       // terminal — excluded
    wrwMatch(['tenant_id' => '22222222-2222-2222-2222-222222222222', 'status' => 'identified']); // other tenant

    [$permission, $resolver] = wrwProvider()->widgets()['recall.openCases'];
    expect($permission)->toBe('recall.view.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('metric')->and($result['payload']['value'])->toBe(3);
});

it('recall.repairsThisMonth counts current-month repair-bucket matches', function () {
    $monthStart = Carbon::now('UTC')->startOfMonth();

    wrwMatch(['status' => 'in_for_repair', 'status_updated_at' => $monthStart->copy()->addDay()]);
    wrwMatch(['status' => 'repair_completed', 'status_updated_at' => $monthStart->copy()->addDays(2)]);
    wrwMatch(['status' => 'identified', 'status_updated_at' => $monthStart->copy()->addDay()]);   // not repair
    wrwMatch(['status' => 'in_for_repair', 'status_updated_at' => $monthStart->copy()->subDays(5)]); // last month

    [$permission, $resolver] = wrwProvider()->widgets()['recall.repairsThisMonth'];
    expect($permission)->toBe('recall.view.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('metric')
        ->and($result['payload']['value'])->toBe(2)
        ->and($result['payload']['deltaLabel'])->toBe('this month');
});

it('recall.repairsThisMonth returns a 30-day sparkline bucketed by status_updated_at', function () {
    $today = Carbon::now('UTC')->startOfDay();
    $windowStart = $today->copy()->subDays(29);

    wrwMatch(['status' => 'in_for_repair', 'status_updated_at' => $today->copy()->addHours(3)]);
    wrwMatch(['status' => 'repair_completed', 'status_updated_at' => $today->copy()->addHours(9)]);
    wrwMatch(['status' => 'in_for_repair', 'status_updated_at' => $windowStart->copy()->addHours(2)]);
    wrwMatch(['status' => 'identified', 'status_updated_at' => $today->copy()->addHours(1)]);          // not repair
    wrwMatch(['status' => 'in_for_repair', 'status_updated_at' => $windowStart->copy()->subDays(3)]);  // before window

    [, $resolver] = wrwProvider()->widgets()['recall.repairsThisMonth'];
    $sparkline = $resolver()['payload']['sparkline'];

    expect($sparkline)->toBeArray()->toHaveCount(30)
        ->and($sparkline[0])->toBe(1)
        ->and($sparkline[29])->toBe(2)
        ->and(array_sum(array_slice($sparkline, 1, 28)))->toBe(0);
});

it('recall.byStatus builds a donut of open matches grouped by status', function () {
    wrwMatch(['status' => 'identified']);
    wrwMatch(['status' => 'identified']);
    wrwMatch(['status' => 'outreach_attempted']);
    wrwMatch(['status' => 'repair_completed']); // terminal — excluded
    wrwMatch(['status' => 'claim_paid']);       // terminal — excluded

    [$permission, $resolver] = wrwProvider()->widgets()['recall.byStatus'];
    expect($permission)->toBe('recall.view.rooftop');

    $data = collect($resolver()['payload']['data']);
    $identified = $data->firstWhere('label', 'Identified');
    $outreach = $data->firstWhere('label', 'Outreach Attempted');

    expect($identified['value'])->toBe(2)
        ->and($identified['color'])->toBe('#ef4444')
        ->and($outreach['value'])->toBe(1)
        ->and($outreach['color'])->toBe('#f97316')
        ->and($data->firstWhere('label', 'Repair Completed'))->toBeNull();
});

it('recall.recentScans lists the 5 newest scan jobs with core sublabel formatting', function () {
    $base = Carbon::now('UTC')->subHour();
    for ($i = 0; $i < 6; $i++) {
        wrwScanJob(['created_at' => $base->copy()->addMinutes($i)]);
    }
    $newest = wrwScanJob([
        'total_vins' => 1, 'matches_found' => 1, 'status' => 'running', 'trigger_source' => 'scheduled',
        'created_at' => $base->copy()->addMinutes(10),
    ]);

    [$permission, $resolver] = wrwProvider()->widgets()['recall.recentScans'];
    expect($permission)->toBe('recall.view.rooftop');

    $result = $resolver();
    expect($result['type'])->toBe('list')->and($result['payload']['items'])->toHaveCount(5);

    $first = $result['payload']['items'][0];
    expect($first['label'])->toBe('Scan #'.substr($newest->id, 0, 8))
        ->and($first['value'])->toBe('running')
        ->and($first['sublabel'])->toBe('1 VIN scanned · 1 match');
});

it('recall.recentScans falls back to a trigger-source sublabel when no VINs scanned', function () {
    wrwScanJob(['total_vins' => 0, 'matches_found' => 0, 'trigger_source' => 'inventory_sync', 'status' => 'queued']);

    [, $resolver] = wrwProvider()->widgets()['recall.recentScans'];
    expect($resolver()['payload']['items'][0]['sublabel'])->toBe('inventory_sync scan');
});
