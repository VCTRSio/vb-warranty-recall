<?php

declare(strict_types=1);

use App\Events\TaskRequested;
use App\Plugins\PluginSettings;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallCampaign;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallTimelineEvent;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * Recall-MATCH workflow over the extracted session-api surface (/api/v1/recall/matches/*),
 * returning the canonical ApiResponse envelope. Ports the inventory- AND gamification-INDEPENDENT
 * slice of core updateRecallStatus / listOpenRecalls / getRecallTimeline (+ the QOL
 * autoCreateOutreachTasks divergence).
 *
 * The gamification-ledger point-award assertion and the listOpenRecalls inventory-join assertion
 * stay in the CORE suite — gamification + inventory-hub are absent from the standalone harness
 * (Gotcha #10); the award is a guarded no-op and inventory degrades to null here.
 */

beforeEach(function () {
    wrInstallSignedAndBoot(wrBindTenant(pluginTestUser('rooftop_owner')->id));
});

/** @param array<string, mixed> $attrs */
function seedRecallMatch(array $attrs = []): RecallMatch
{
    return RecallMatch::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'vin' => '1HGCV1F34LA'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
        'campaign_number' => 'NHTSA-'.random_int(10000, 99999),
        'make' => 'Honda', 'model' => 'Civic', 'model_year' => '2021',
        'severity' => 'high', 'status' => 'identified',
    ], $attrs));
}

/** @param array<string, mixed> $attrs */
function seedRecallCampaign(array $attrs = []): RecallCampaign
{
    return RecallCampaign::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'campaign_number' => 'NHTSA-'.random_int(10000, 99999),
        'severity' => 'high', 'affected_vehicle_count' => 1, 'open_match_count' => 1, 'is_active' => true,
    ], $attrs));
}

// ── updateRecallStatus ─────────────────────────────────────────────────────────

it('updateStatus advances status and writes a from/to timeline event', function () {
    $match = seedRecallMatch(['status' => 'appointment_scheduled']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/status", ['status' => 'in_for_repair', 'note' => 'Dropped off'])
        ->assertOk()
        ->assertJsonPath('data.success', true);

    $match->refresh();
    expect($match->status)->toBe('in_for_repair');

    $event = RecallTimelineEvent::withoutTenantScope()
        ->where('recall_match_id', $match->id)->where('event_type', 'status_changed')->latest('occurred_at')->first();
    expect($event)->not->toBeNull()
        ->and($event->from_status)->toBe('appointment_scheduled')
        ->and($event->to_status)->toBe('in_for_repair')
        ->and($event->note)->toBe('Dropped off');
});

it('updateStatus accepts a forward skip core allows (identified → repair_completed) and fires the open-count guard', function () {
    $campaign = seedRecallCampaign(['campaign_number' => 'NHTSA-SKIP1', 'open_match_count' => 2]);
    $match = seedRecallMatch(['campaign_number' => 'NHTSA-SKIP1', 'status' => 'identified']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/status", ['status' => 'repair_completed'])
        ->assertOk();

    $match->refresh();
    expect($match->status)->toBe('repair_completed');
    $campaign->refresh();
    expect($campaign->open_match_count)->toBe(1); // repair_completed terminal → decrement once
});

it('updateStatus rejects an unknown / garbage status with 422 and leaves status unchanged', function () {
    $match = seedRecallMatch(['status' => 'identified']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/status", ['status' => 'not_a_status'])
        ->assertStatus(422);

    $match->refresh();
    expect($match->status)->toBe('identified');
    expect(RecallTimelineEvent::withoutTenantScope()->where('recall_match_id', $match->id)->where('event_type', 'status_changed')->count())->toBe(0);
});

it('updateStatus decrements the campaign open_match_count only when leaving an open status', function () {
    $campaign = seedRecallCampaign(['campaign_number' => 'NHTSA-DECR1', 'open_match_count' => 3]);
    $match = seedRecallMatch(['campaign_number' => 'NHTSA-DECR1', 'status' => 'in_for_repair']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/status", ['status' => 'repair_completed'])->assertOk();
    $campaign->refresh();
    expect($campaign->open_match_count)->toBe(2);

    // repair_completed (terminal) → claim_filed does NOT decrement again.
    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/status", ['status' => 'claim_filed'])->assertOk();
    $campaign->refresh();
    expect($campaign->open_match_count)->toBe(2);
});

it('updateStatus denies a user lacking recall.outreach.create.rooftop', function () {
    $match = seedRecallMatch(['status' => 'identified']);

    $this->actingAs(pluginTestUser('rooftop_owner', ['-recall.outreach.create.rooftop']))
        ->postJson("/api/v1/recall/matches/{$match->id}/status", ['status' => 'outreach_attempted'])
        ->assertForbidden();
});

// ── listOpenRecalls (inventory degrades to null in the standalone harness) ──────

it('listOpenRecalls filters by severity/status and returns a null inventoryVehicle when inventory-hub is absent', function () {
    seedRecallMatch(['vin' => '1HGCV1F34LA700001', 'severity' => 'high', 'status' => 'identified']);
    seedRecallMatch(['vin' => '1HGCV1F34LA700002', 'severity' => 'low', 'status' => 'identified']);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/matches?severity=high&status=identified')->assertOk();

    expect($res->json('data.matches'))->toHaveCount(1)
        ->and($res->json('data.matches.0.vin'))->toBe('1HGCV1F34LA700001')
        ->and($res->json('data.matches.0.inventoryVehicle'))->toBeNull();
});

it('listOpenRecalls denies a user lacking recall.view.rooftop', function () {
    $this->actingAs(pluginTestUser('vendor'))->getJson('/api/v1/recall/matches')->assertForbidden();
});

// ── getRecallTimeline ──────────────────────────────────────────────────────────

it('getRecallTimeline returns events newest-first for a match', function () {
    $match = seedRecallMatch(['status' => 'identified']);

    RecallTimelineEvent::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'recall_match_id' => $match->id, 'event_type' => 'recall_identified', 'to_status' => 'identified', 'occurred_at' => now()->subMinutes(10),
    ]);
    RecallTimelineEvent::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'recall_match_id' => $match->id, 'event_type' => 'status_changed', 'from_status' => 'identified', 'to_status' => 'outreach_attempted', 'occurred_at' => now(),
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson("/api/v1/recall/matches/{$match->id}/timeline")->assertOk();

    expect($res->json('data.events'))->toHaveCount(2)
        ->and($res->json('data.events.0.event_type'))->toBe('status_changed')
        ->and($res->json('data.events.1.event_type'))->toBe('recall_identified');
});

// ── QOL divergence: autoCreateOutreachTasks (core outlines it, never fires) ─────

it('updateStatus fires an outreach TaskRequested when autoCreateOutreachTasks is on (QOL default)', function () {
    Event::fake([TaskRequested::class]);
    $match = seedRecallMatch(['status' => 'identified', 'campaign_number' => 'NHTSA-77001']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/status", ['status' => 'outreach_attempted'])->assertOk();

    Event::assertDispatched(TaskRequested::class, fn (TaskRequested $e) => $e->pluginNamespace === 'vb-warranty-recall'
        && $e->tenantId === PLUGIN_TEST_TENANT
        && str_contains($e->title, (string) $match->vin));
});

it('updateStatus fires no outreach task when autoCreateOutreachTasks is off', function () {
    Event::fake([TaskRequested::class]);
    app(PluginSettings::class)->setOverride('vb-warranty-recall', 'rooftop', PLUGIN_TEST_TENANT, ['autoCreateOutreachTasks' => false]);
    $match = seedRecallMatch(['status' => 'identified']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/status", ['status' => 'outreach_attempted'])->assertOk();

    Event::assertNotDispatched(TaskRequested::class);
});
