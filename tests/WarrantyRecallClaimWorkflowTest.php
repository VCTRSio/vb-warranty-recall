<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallClaim;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallTimelineEvent;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * Warranty-recall CLAIM workflow over the extracted session-api surface (/api/v1/recall/claims/*),
 * returning the canonical ApiResponse envelope. Ports the inventory-INDEPENDENT slice of core
 * router.ts createClaim / updateClaimStatus / runFlagStalledClaims / listClaims / getClaimTimeline.
 *
 * The InventoryDirectory-joined assertions (inventory make-fallback on create, and listClaims
 * projecting a real inventoryVehicle) stay in the CORE suite — inventory-hub is absent from the
 * standalone harness, so here the InventoryResolver degrades to a null inventoryVehicle (Gotcha #10).
 */

// Install + boot the signed plugin so /api/v1/recall/* is live for every test.
beforeEach(function () {
    wrInstallSignedAndBoot(wrBindTenant(pluginTestUser('rooftop_owner')->id));
});

/** @param array<string, mixed> $attrs */
function seedRecallClaim(array $attrs = []): RecallClaim
{
    return RecallClaim::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'vin' => '1HGCV1F34LA'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
        'claim_number' => 'WC-'.random_int(10000, 99999),
        'manufacturer' => 'Honda',
        'component' => 'Airbag',
        'status' => 'submitted',
        'submitted_at' => now(),
        'status_updated_at' => now(),
    ], $attrs));
}

// ── apiStore (create; explicit manufacturer + cross-tenant recallMatchId guard) ─

it('apiStore creates a warranty claim with a timeline event and emits a feed event', function () {
    Event::fake([FeedEventRequested::class]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson('/api/v1/recall/claims', [
            'vin' => '1hgcv1f34la999888',
            'claim_number' => 'WC-42',
            'manufacturer' => 'Honda',
            'component' => 'Airbag',
            'description' => 'Airbag inflator replacement',
            'amount' => '999.99',
        ])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $claim = RecallClaim::withoutTenantScope()->where('claim_number', 'WC-42')->first();
    expect($claim)->not->toBeNull()
        ->and($claim->vin)->toBe('1HGCV1F34LA999888')
        ->and($claim->manufacturer)->toBe('Honda')
        ->and($claim->status)->toBe('submitted')
        ->and(RecallTimelineEvent::withoutTenantScope()
            ->where('claim_id', $claim->id)
            ->where('event_type', 'claim_created')
            ->count())->toBe(1);

    Event::assertDispatched(FeedEventRequested::class, fn (FeedEventRequested $e) => $e->pluginNamespace === 'vb-warranty-recall'
        && $e->sourceType === 'vb-warranty-recall');
});

it('apiStore accepts a recallMatchId that belongs to the tenant', function () {
    $match = RecallMatch::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'vin' => '1HGCV1F34LA800003', 'campaign_number' => 'NHTSA-OK', 'severity' => 'high', 'status' => 'identified',
    ]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson('/api/v1/recall/claims', [
            'vin' => '1HGCV1F34LA800003',
            'claim_number' => 'WC-MATCH-OK',
            'manufacturer' => 'Honda',
            'recall_match_id' => $match->id,
        ])
        ->assertOk();

    $claim = RecallClaim::withoutTenantScope()->where('claim_number', 'WC-MATCH-OK')->first();
    expect($claim)->not->toBeNull()->and($claim->recall_match_id)->toBe($match->id);
});

it('apiStore rejects a cross-tenant recallMatchId with 422 and does not create the claim', function () {
    $foreign = RecallMatch::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => '22222222-2222-2222-2222-222222222222',
        'vin' => '1HGCV1F34LA800004', 'campaign_number' => 'NHTSA-FOREIGN', 'severity' => 'high', 'status' => 'identified',
    ]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson('/api/v1/recall/claims', [
            'vin' => '1HGCV1F34LA800004',
            'claim_number' => 'WC-MATCH-XT',
            'manufacturer' => 'Honda',
            'recall_match_id' => $foreign->id,
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.recall_match_id.0', 'Recall match not found');

    expect(RecallClaim::withoutTenantScope()->where('claim_number', 'WC-MATCH-XT')->exists())->toBeFalse();
});

it('apiStore denies a user lacking recall.claims.write.rooftop', function () {
    $this->actingAs(pluginTestUser('vendor'))
        ->postJson('/api/v1/recall/claims', ['vin' => '1HGCV1F34LA999888'])
        ->assertForbidden();
});

// ── updateClaimStatus (advanceClaimStatus through the ClaimStateMachine) ────────

it('updateStatus advances a legal transition, sets the one-time timestamp and writes a timeline event', function () {
    $claim = seedRecallClaim(['status' => 'submitted']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/claims/{$claim->id}/status", ['status' => 'approved', 'note' => 'Looks good'])
        ->assertOk()
        ->assertJsonPath('data.success', true);

    $claim->refresh();
    expect($claim->status)->toBe('approved')->and($claim->approved_at)->not->toBeNull();

    $event = RecallTimelineEvent::withoutTenantScope()
        ->where('claim_id', $claim->id)->where('event_type', 'claim_status_changed')->latest('occurred_at')->first();
    expect($event)->not->toBeNull()
        ->and($event->from_status)->toBe('submitted')
        ->and($event->to_status)->toBe('approved')
        ->and($event->note)->toBe('Looks good');
});

it('updateStatus preserves the original approvedAt across a reopen→re-approve cycle', function () {
    $original = now()->subDays(3)->startOfSecond();
    $claim = seedRecallClaim(['status' => 'approved', 'approved_at' => $original]);
    $user = pluginTestUser('rooftop_owner');

    $this->actingAs($user)->postJson("/api/v1/recall/claims/{$claim->id}/status", ['status' => 'reopened'])->assertOk();
    $this->actingAs($user)->postJson("/api/v1/recall/claims/{$claim->id}/status", ['status' => 'approved'])->assertOk();

    $claim->refresh();
    expect($claim->status)->toBe('approved')->and($claim->approved_at->timestamp)->toBe($original->timestamp);
});

it('updateStatus rejects an illegal transition (denied→paid) with 422 and leaves the claim unchanged', function () {
    $claim = seedRecallClaim(['status' => 'denied', 'denied_at' => now()]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/claims/{$claim->id}/status", ['status' => 'paid'])
        ->assertStatus(422)
        ->assertJsonPath('status', 'error');

    $claim->refresh();
    expect($claim->status)->toBe('denied')->and($claim->paid_at)->toBeNull();
    expect(RecallTimelineEvent::withoutTenantScope()->where('claim_id', $claim->id)->where('event_type', 'claim_status_changed')->count())->toBe(0);
});

it('updateStatus clears the stalled flag on a legal advance', function () {
    $claim = seedRecallClaim(['status' => 'pending', 'is_stalled' => true, 'stalled_flagged_at' => now()->subDay()]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/claims/{$claim->id}/status", ['status' => 'approved'])->assertOk();

    $claim->refresh();
    expect($claim->status)->toBe('approved')->and($claim->is_stalled)->toBeFalse();
});

it('updateStatus denies a user lacking recall.claims.write.rooftop', function () {
    $claim = seedRecallClaim(['status' => 'submitted']);

    $this->actingAs(pluginTestUser('rooftop_owner', ['-recall.claims.write.rooftop']))
        ->postJson("/api/v1/recall/claims/{$claim->id}/status", ['status' => 'approved'])
        ->assertForbidden();
});

// ── runFlagStalledClaims ───────────────────────────────────────────────────────

it('flagStalled flags submitted/pending claims older than stalledClaimDays and leaves fresh ones alone', function () {
    $days = 15; // manifest default

    $stale = seedRecallClaim(['status' => 'submitted', 'status_updated_at' => now()->subDays($days + 5), 'is_stalled' => false]);
    $stalePending = seedRecallClaim(['status' => 'pending', 'status_updated_at' => now()->subDays($days + 1), 'is_stalled' => false]);
    $fresh = seedRecallClaim(['status' => 'submitted', 'status_updated_at' => now()->subDays(1), 'is_stalled' => false]);
    $approvedOld = seedRecallClaim(['status' => 'approved', 'status_updated_at' => now()->subDays($days + 10), 'is_stalled' => false]);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson('/api/v1/recall/claims/flag-stalled', [])
        ->assertOk()
        ->assertJsonPath('data.success', true);

    expect($stale->fresh()->is_stalled)->toBeTrue()
        ->and($stalePending->fresh()->is_stalled)->toBeTrue()
        ->and($fresh->fresh()->is_stalled)->toBeFalse()
        ->and($approvedOld->fresh()->is_stalled)->toBeFalse();
});

it('flagStalled denies a user lacking recall.settings.write.rooftop', function () {
    $this->actingAs(pluginTestUser('rooftop_owner', ['-recall.settings.write.rooftop']))
        ->postJson('/api/v1/recall/claims/flag-stalled', [])
        ->assertForbidden();
});

// ── listClaims (inventory degrades to null in the standalone harness) ───────────

it('listClaims returns a null inventoryVehicle when inventory-hub is absent', function () {
    seedRecallClaim(['vin' => '1HGCV1F34LA810099', 'status' => 'submitted', 'claim_number' => 'WC-NOINV']);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/claims?status=submitted')
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $match = collect($res->json('data.claims'))->firstWhere('claim_number', 'WC-NOINV');
    expect($match)->not->toBeNull()->and($match['inventoryVehicle'])->toBeNull();
});

it('listClaims filters stalledOnly', function () {
    seedRecallClaim(['status' => 'submitted', 'is_stalled' => true, 'claim_number' => 'WC-STALLED']);
    seedRecallClaim(['status' => 'submitted', 'is_stalled' => false, 'claim_number' => 'WC-FRESH']);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/claims?stalledOnly=1')->assertOk();

    $numbers = collect($res->json('data.claims'))->pluck('claim_number')->all();
    expect($numbers)->toContain('WC-STALLED')->and($numbers)->not->toContain('WC-FRESH');
});

it('listClaims denies a user lacking recall.view.rooftop', function () {
    $this->actingAs(pluginTestUser('vendor'))->getJson('/api/v1/recall/claims')->assertForbidden();
});

// ── getClaimTimeline ───────────────────────────────────────────────────────────

it('getClaimTimeline returns events newest-first for a claim', function () {
    $claim = seedRecallClaim(['status' => 'submitted']);

    RecallTimelineEvent::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'claim_id' => $claim->id, 'event_type' => 'claim_created', 'to_status' => 'submitted', 'occurred_at' => now()->subMinutes(10),
    ]);
    RecallTimelineEvent::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'claim_id' => $claim->id, 'event_type' => 'claim_status_changed', 'from_status' => 'submitted', 'to_status' => 'approved', 'occurred_at' => now(),
    ]);

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson("/api/v1/recall/claims/{$claim->id}/timeline")->assertOk();

    expect($res->json('data.events'))->toHaveCount(2)
        ->and($res->json('data.events.0.event_type'))->toBe('claim_status_changed')
        ->and($res->json('data.events.1.event_type'))->toBe('claim_created');
});
