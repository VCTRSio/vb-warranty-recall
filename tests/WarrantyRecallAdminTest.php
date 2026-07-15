<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallClaim;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * Claim admin over the extracted session-api surface. Per Gotcha #17 the admin routes move from the
 * Inertia /dashboard/recall/claims/{id}/admin (which returned back()) to /api/v1/recall/claims/{id}/admin
 * on the plugin's OWN JSON admin base (ApiResponse envelope). assertRedirect → assertOk; the DB-state
 * + audit assertions are unchanged from the in-tree original.
 */

beforeEach(function () {
    wrInstallSignedAndBoot(wrBindTenant(pluginTestUser('rooftop_owner')->id));
});

/** @param array<string, mixed> $overrides */
function makeAdminClaim(array $overrides = []): RecallClaim
{
    return RecallClaim::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'vin' => '1HGCV1F34LA999777', 'claim_number' => 'WC-200',
        'manufacturer' => 'Honda', 'component' => 'Airbag', 'status' => 'submitted',
    ], $overrides));
}

it('rooftop_owner updates a claim via the JSON admin route and it is audited', function () {
    $claim = makeAdminClaim(['claim_number' => 'WC-200']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/recall/claims/{$claim->id}/admin", ['claim_number' => 'WC-999'])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $claim->refresh();
    expect($claim->claim_number)->toBe('WC-999')->and($claim->edit_count)->toBe(1);

    expect(DB::table('audit_events')
        ->where('resource_type', 'warranty_recall_claims')
        ->where('resource_id', $claim->id)
        ->count())->toBeGreaterThan(0);
});

it('rooftop_owner can soft-delete and restore a claim (enveloped)', function () {
    $claim = makeAdminClaim();

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->deleteJson("/api/v1/recall/claims/{$claim->id}/admin", ['reason' => 'dupe'])
        ->assertOk()
        ->assertJsonPath('status', 'success');

    $claim->refresh();
    expect($claim->deleted_at)->not->toBeNull()->and($claim->delete_reason)->toBe('dupe');

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->postJson("/api/v1/recall/claims/{$claim->id}/admin/restore")
        ->assertOk();

    $claim->refresh();
    expect($claim->deleted_at)->toBeNull();
});

it('admin update accepts core patch fields (claimNumber / status / description)', function () {
    $claim = makeAdminClaim(['claim_number' => 'WC-OLD', 'status' => 'submitted']);

    $this->actingAs(pluginTestUser('rooftop_owner'))
        ->putJson("/api/v1/recall/claims/{$claim->id}/admin", [
            'claim_number' => 'WC-NEW', 'status' => 'approved', 'description' => 'Adjusted by admin',
        ])
        ->assertOk();

    $claim->refresh();
    expect($claim->claim_number)->toBe('WC-NEW')
        ->and($claim->status)->toBe('approved')
        ->and($claim->description)->toBe('Adjusted by admin');
});

it('billing_manager (no recall.admin.manage.rooftop) is forbidden from claim admin actions', function () {
    $claim = makeAdminClaim();

    $this->actingAs(pluginTestUser('billing_manager'))
        ->putJson("/api/v1/recall/claims/{$claim->id}/admin", ['claim_number' => 'Hacked'])
        ->assertForbidden();
});
