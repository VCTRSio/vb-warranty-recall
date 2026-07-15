<?php

declare(strict_types=1);

use App\Audit\AuditableRegistry;
use App\Plugins\Contracts\AdminManageableModel;
use App\Plugins\PluginModel;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallClaim;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * RecallClaim model contract: it is a PluginModel + AdminManageableModel, the provider registers its
 * table for auditing, and the core AdminManageable trait methods (applyAdminEdit /
 * softDeleteWithReason / restoreSoftDeleted) behave. install+boot so the provider's register()
 * runs (AuditableRegistry) and the tables exist + a TenantContext is bound for the AuditObserver.
 */

beforeEach(function () {
    wrInstallSignedAndBoot(wrBindTenant(pluginTestUser('rooftop_owner')->id));
});

/** @param array<string, mixed> $overrides */
function makeModelClaim(array $overrides = []): RecallClaim
{
    return RecallClaim::withoutTenantScope()->create(array_merge([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'vin' => '1HGCV1F34LA999888', 'claim_number' => 'WC-100',
        'manufacturer' => 'Honda', 'component' => 'Airbag', 'status' => 'submitted',
    ], $overrides));
}

it('is a PluginModel and an AdminManageableModel', function () {
    expect(new RecallClaim)->toBeInstanceOf(PluginModel::class)
        ->and(new RecallClaim)->toBeInstanceOf(AdminManageableModel::class);
});

it('registers the warranty_recall_claims table for auditing', function () {
    expect(AuditableRegistry::hasTable('warranty_recall_claims'))->toBeTrue();
});

it('applyAdminEdit updates fields, stamps editor, increments edit_count', function () {
    $actorId = (string) Str::uuid();
    $claim = makeModelClaim();
    $claim->applyAdminEdit(['status' => 'approved'], $actorId);
    $claim->refresh();
    expect($claim->status)->toBe('approved')
        ->and($claim->edited_by_id)->toBe($actorId)
        ->and($claim->edit_count)->toBe(1)
        ->and($claim->edited_at)->not->toBeNull();
});

it('softDeleteWithReason then scopeActive hides it, restore brings it back', function () {
    $actorId = (string) Str::uuid();
    $claim = makeModelClaim();
    $claim->softDeleteWithReason('duplicate', $actorId);
    expect(RecallClaim::withoutTenantScope()->active()->whereKey($claim->id)->exists())->toBeFalse();
    $claim->refresh();
    expect($claim->deleted_by_id)->toBe($actorId)->and($claim->delete_reason)->toBe('duplicate');
    $claim->restoreSoftDeleted();
    expect(RecallClaim::withoutTenantScope()->active()->whereKey($claim->id)->exists())->toBeTrue();
});
