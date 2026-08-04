<?php

declare(strict_types=1);

use App\Support\CustomerDirectory;
use App\Support\EntityReferenceService;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallRelation;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * Assign-customer endpoint + PII-gated customer resolution in the match list
 * (/api/v1/recall/matches/{id}/customer + enriched /matches).
 *
 * Setup mirrors WarrantyRecallMatchWorkflowTest: signed install + boot + tenant bind, then each
 * test seeds a RecallMatch and drives the session-authed routes via actingAs(pluginTestUser(...)).
 * The acting user's permission SET is controlled with pluginTestUser role + per-membership
 * overrides (same mechanism the workflow test uses for the recall.* deny case): rooftop_owner
 * already holds recall.view/outreach.create + customer.pii.view.rooftop, so the PII-omitted case
 * revokes it with a '-customer.pii.view.rooftop' override. The PII gate reads
 * TenantContext::permissions() — populated per HTTP request by ResolveTenantContext from the
 * acting user's membership — so the override toggles exactly what the gate sees.
 */
beforeEach(function () {
    wrInstallSignedAndBoot(wrBindTenant(pluginTestUser('rooftop_owner')->id));
});

/** @param array<string, mixed> $attrs */
function seedRecallMatchForAssign(array $attrs = []): RecallMatch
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

it('assigns a customer: upserts, sets customer_id, writes the outreach_to edge + timeline', function () {
    $match = seedRecallMatchForAssign();
    $tt = 'rooftop';
    $tid = PLUGIN_TEST_TENANT;

    $res = $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/customer", [
            'display_name' => 'Jane Roe', 'email' => 'jane@example.com', 'phone' => '555-123-4567',
        ]);
    $res->assertOk();

    $match->refresh();
    expect($match->customer_id)->not->toBeNull();

    $cust = app(CustomerDirectory::class)->lookup($tt, $tid, $match->customer_id);
    expect($cust['display_name'])->toBe('Jane Roe');

    $refs = app(EntityReferenceService::class)->forSource($tt, $tid, RecallRelation::MATCH_SOURCE_TYPE, $match->id);
    $hasOutreachEdge = collect($refs)->contains(fn ($r) => $r['relation'] === RecallRelation::OUTREACH_TO
        && $r['target_type'] === RecallRelation::CUSTOMER_TARGET_TYPE
        && $r['target_id'] === $match->customer_id);
    expect($hasOutreachEdge)->toBeTrue();

    $this->assertDatabaseHas('warranty_recall_timeline', [
        'recall_match_id' => $match->id, 'event_type' => 'customer_assigned',
    ]);
});

it('dedupes on repeat assign with the same email (same customer id)', function () {
    $match = seedRecallMatchForAssign();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/customer",
            ['display_name' => 'Jane Roe', 'email' => 'jane@example.com'])->assertOk();
    $match->refresh();
    $firstId = $match->customer_id;

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/customer",
            ['display_name' => 'Jane R', 'email' => 'jane@example.com'])->assertOk();
    $match->refresh();
    expect($match->customer_id)->toBe($firstId);
});

it('omits PII in the match list when the caller lacks customer.pii.view.rooftop', function () {
    $match = seedRecallMatchForAssign();

    // Assign a customer with email+phone (acting user holds the outreach perm).
    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/customer",
            ['display_name' => 'Jane Roe', 'email' => 'jane@example.com', 'phone' => '555-123-4567'])->assertOk();

    // List WITHOUT customer.pii.view.rooftop (but WITH recall.view.rooftop via the role bundle).
    $row = collect($this->actingAs(pluginTestUser('rooftop_owner', ['-customer.pii.view.rooftop']))
        ->getJson('/api/v1/recall/matches')->json('data.matches'))
        ->firstWhere('id', $match->id);

    expect($row['customer'])->toHaveKey('display_name')
        ->and($row['customer'])->not->toHaveKey('email')
        ->and($row['customer'])->not->toHaveKey('phone');
});

it('includes PII in the match list when the caller holds customer.pii.view.rooftop', function () {
    $match = seedRecallMatchForAssign();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/matches/{$match->id}/customer",
            ['display_name' => 'Jane Roe', 'email' => 'jane@example.com', 'phone' => '555-123-4567'])->assertOk();

    // rooftop_owner holds customer.pii.view.rooftop by default → email + phone present.
    $row = collect($this->actingAs(pluginTestUser('rooftop_owner'))
        ->getJson('/api/v1/recall/matches')->json('data.matches'))
        ->firstWhere('id', $match->id);

    expect($row['customer'])->toHaveKey('email')->toHaveKey('phone');
});
