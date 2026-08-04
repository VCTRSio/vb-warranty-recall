<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/wr_bootstrap.php';

const WR_TABLES = [
    'warranty_recall_campaigns',
    'warranty_recall_claims',
    'warranty_recall_matches',
    'warranty_recall_scan_jobs',
    'warranty_recall_settings',
    'warranty_recall_timeline',
    'warranty_recall_vehicles',
];

it('creates (or adopts) all seven warranty_recall tables with expected columns', function () {
    wrRunMigrations();

    foreach (WR_TABLES as $t) {
        expect(Schema::hasTable($t))->toBeTrue();
    }

    expect(Schema::hasColumns('warranty_recall_claims', [
        'id', 'tenant_type', 'tenant_id', 'recall_match_id', 'vin', 'claim_number', 'status',
        'is_stalled', 'stalled_flagged_at', 'amount', 'notes', 'deleted_at', 'edit_count',
    ]))->toBeTrue();

    expect(Schema::hasColumns('warranty_recall_matches', [
        'id', 'tenant_type', 'tenant_id', 'vehicle_id', 'vin', 'campaign_number', 'severity',
        'status', 'status_updated_at', 'outreach_task_id',
    ]))->toBeTrue();

    expect(Schema::hasColumns('warranty_recall_vehicles', [
        'id', 'tenant_type', 'tenant_id', 'vin', 'raw_decode_json', 'vehicle_source', 'last_scanned_at',
    ]))->toBeTrue();

    // The timeline table has NO updated_at (RecallTimelineEvent::UPDATED_AT = null).
    expect(Schema::hasColumn('warranty_recall_timeline', 'occurred_at'))->toBeTrue()
        ->and(Schema::hasColumn('warranty_recall_timeline', 'updated_at'))->toBeFalse();
});

it('has canonical customer_id but no denormalized customer columns', function () {
    wrRunMigrations();

    expect(Schema::hasColumn('warranty_recall_matches', 'customer_id'))->toBeTrue()
        ->and(Schema::hasColumn('warranty_recall_matches', 'customer_name'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_matches', 'customer_phone'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_vehicles', 'customer_id'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_vehicles', 'customer_name'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_vehicles', 'customer_phone'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_vehicles', 'customer_email'))->toBeFalse();
});

it('applies the fail-closed <t>_tenant_isolation policy + FORCE on every table', function () {
    wrRunMigrations();

    foreach (WR_TABLES as $t) {
        $pol = DB::selectOne('SELECT polname FROM pg_policy WHERE polrelid = ?::regclass', ["public.{$t}"]);
        expect($pol?->polname)->toBe("{$t}_tenant_isolation");

        $forced = DB::selectOne('SELECT relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', ["public.{$t}"]);
        expect($forced?->relforcerowsecurity)->toBeTrue();
    }
});

it('the tenant_isolation policy is fail-closed (references app.bypass_rls, not the old empty-tenant_type bypass)', function () {
    wrRunMigrations();

    // pg_get_expr of the USING qual must reference the bypass_rls GUC (fail-closed), NOT the
    // legacy fail-open predicate (current_setting('app.tenant_type') = '').
    $qual = DB::selectOne(<<<'SQL'
        SELECT pg_get_expr(polqual, polrelid) AS qual
        FROM pg_policy
        WHERE polrelid = 'public.warranty_recall_matches'::regclass
    SQL);

    expect($qual?->qual)->toContain('app.bypass_rls')
        ->and($qual?->qual)->toContain('app.tenant_id');
});
