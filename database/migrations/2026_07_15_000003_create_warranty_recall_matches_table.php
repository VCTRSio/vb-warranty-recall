<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * warranty_recall_matches — matches docker/postgres/init/01-schema.sql column-for-column
 * (CREATE TABLE 2694–2721; PK 3758–3759; indexes 4982/4989/4996/5003/5010).
 *
 * Sanctioned divergences: tenant_type native pg enum → string; UUID PK via gen_random_uuid();
 * created_at/updated_at via ->timestamps() (Eloquent-supplied). RecallScanner materialises rows
 * here via raw DB::table(...)->insertOrIgnore under an active SystemContext GUC — the fail-closed
 * policy admits those writes through its tenant-match branch.
 *
 * Fail-closed tenant RLS reproduced verbatim from core's enforce_real_rls.
 */
return new class extends Migration
{
    private const T = 'warranty_recall_matches';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->uuid('vehicle_id')->nullable();
                $t->text('vin');
                $t->text('make')->nullable();
                $t->text('model')->nullable();
                $t->text('model_year')->nullable();
                $t->text('campaign_number');
                $t->text('manufacturer')->nullable();
                $t->text('component')->nullable();
                $t->text('summary')->nullable();
                $t->text('consequence')->nullable();
                $t->text('remedy')->nullable();
                $t->text('report_received_date')->nullable();
                $t->integer('potential_units_affected')->nullable();
                $t->text('severity')->default('low');
                $t->text('status')->default('identified');
                $t->timestampTz('status_updated_at')->nullable()->default(DB::raw('now()'));
                $t->uuid('status_updated_by')->nullable();
                $t->uuid('customer_id')->nullable();
                $t->text('customer_name')->nullable();
                $t->text('customer_phone')->nullable();
                $t->uuid('outreach_task_id')->nullable();
                $t->timestamps(); // created_at/updated_at default now() supplied by Eloquent

                $t->index('campaign_number', 'warranty_recall_matches_campaign_idx');
                $t->index('status', 'warranty_recall_matches_status_idx');
                $t->index(['tenant_type', 'tenant_id'], 'warranty_recall_matches_tenant_idx');
                $t->index('vin', 'warranty_recall_matches_vin_idx');
                $t->unique(['tenant_type', 'tenant_id', 'vin', 'campaign_number'], 'warranty_recall_matches_vin_campaign_uniq');
            });
        }
        $this->applyRls();
    }

    private function applyRls(): void
    {
        $t = self::T;
        $predicate = <<<'SQL'
            current_setting('app.bypass_rls', true) = '1'
            OR ( (tenant_type)::text = current_setting('app.tenant_type', true)
                 AND (tenant_id)::text = NULLIF(current_setting('app.tenant_id', true), '') )
        SQL;
        DB::unprepared("ALTER TABLE public.{$t} ENABLE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        DB::unprepared("CREATE POLICY {$t}_tenant_isolation ON public.{$t} USING ({$predicate});");
        DB::unprepared("ALTER TABLE public.{$t} FORCE ROW LEVEL SECURITY;");
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'app_user') THEN
                EXECUTE 'GRANT SELECT, INSERT, UPDATE, DELETE ON public.{$t} TO app_user';
                EXECUTE 'GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO app_user';
              END IF;
            END \$\$;
        SQL);
    }

    public function down(): void
    {
        $t = self::T;
        DB::unprepared("ALTER TABLE public.{$t} NO FORCE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        Schema::dropIfExists(self::T);
    }
};
