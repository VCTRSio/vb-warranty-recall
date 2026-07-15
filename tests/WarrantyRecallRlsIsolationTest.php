<?php

declare(strict_types=1);

/**
 * Cross-tenant isolation proof on the plugin's OWN table (warranty_recall_matches), enforced by
 * Postgres FORCE ROW LEVEL SECURITY as the non-superuser app_user (pgsql_app) — NOT by the Eloquent
 * tenant scope. Mirrors tests/Feature/Rls/RlsEnforcementTest and the vb-hrizn extraction template.
 *
 * WHY THE DDL/SEED RUN ON A COMMITTED CLONE CONNECTION
 * ---------------------------------------------------
 * The suite runs under DatabaseTransactions, which wraps only the DEFAULT (pgsql, superuser)
 * connection. If the seed ran there it would be invisible to the SEPARATE app_user session
 * (uncommitted) — a meaningless test. So the migration re-apply + seed run on `pgsql_ddl` (an
 * unwrapped clone of pgsql that autocommits); the rows are then visible to app_user, and no DDL
 * lock is held. The superuser bypasses RLS, so it seeds both tenants directly. Cleanup DELETEs the
 * two committed seed rows in finally (leaving the shared table intact for other tests).
 */

use App\Support\Rls\TenantGuc;
use App\Support\Scopes\TenantScope;
use App\Support\SystemContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;

require_once __DIR__.'/wr_bootstrap.php';

afterEach(fn () => TenantGuc::clear());

it('enforces cross-tenant isolation on warranty_recall_matches under app_user FORCE RLS', function () {
    // A committed, unwrapped owner (superuser) connection for the plugin DDL + seed.
    config(['database.connections.pgsql_ddl' => config('database.connections.pgsql')]);
    DB::purge('pgsql_ddl');

    $a = (string) Str::uuid();
    $b = (string) Str::uuid();

    $seedRow = fn (string $tid): array => [
        'id' => (string) Str::uuid(),
        'tenant_type' => 'rooftop',
        'tenant_id' => $tid,
        'vin' => '1HGCV1F34LA'.substr(str_replace('-', '', $tid), 0, 6),
        'campaign_number' => 'RLS-'.substr($tid, 0, 8),
        'severity' => 'high',
        'status' => 'identified',
        'created_at' => now(),
        'updated_at' => now(),
    ];

    $priorDefault = config('database.default');

    try {
        // Run the plugin migrations on the committed clone: (idempotently) adopts the table and
        // (re-)applies the fail-closed policy, FORCE RLS, and the app_user grant.
        config(['database.default' => 'pgsql_ddl']);
        DB::purge('pgsql_ddl');
        wrRunMigrations();

        // Seed one row per tenant (superuser bypasses RLS) — committed, so the separate app_user
        // session can see them.
        DB::connection('pgsql_ddl')->table('warranty_recall_matches')->insert([$seedRow($a), $seedRow($b)]);

        // Sanity / anti-false-pass: both rows are really there and visible absent RLS.
        $committed = DB::connection('pgsql_ddl')->table('warranty_recall_matches')
            ->whereIn('tenant_id', [$a, $b])->pluck('tenant_id')->all();
        expect($committed)->toHaveCount(2);

        // Read as tenant A on the app_user connection. TenantScope is removed, so the ONLY surviving
        // filter is Postgres FORCE RLS keyed off the app.tenant_id GUC.
        config(['database.default' => 'pgsql_app']);
        DB::purge('pgsql_app');

        $seen = SystemContext::runAsTenant('rooftop', $a, fn () => RecallMatch::on('pgsql_app')
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('tenant_id', [$a, $b])
            ->pluck('tenant_id')->all());

        expect($seen)->toHaveCount(1)    // exactly one row visible…
            ->and($seen)->each->toBe($a); // …and it is tenant A — B invisible under app_user RLS
    } finally {
        TenantGuc::clear();
        // Remove the two committed seed rows (leave the shared table for the rest of the suite).
        DB::connection('pgsql_ddl')->table('warranty_recall_matches')->whereIn('tenant_id', [$a, $b])->delete();
        config(['database.default' => $priorDefault]);
        DB::purge('pgsql_app');
        DB::purge('pgsql_ddl');
    }
});
