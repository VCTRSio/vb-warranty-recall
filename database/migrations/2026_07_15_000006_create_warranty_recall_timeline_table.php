<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * warranty_recall_timeline — matches docker/postgres/init/01-schema.sql column-for-column
 * (CREATE TABLE 2766–2780; PK 3782–3783; indexes 5031/5038).
 *
 * Sanctioned divergences: tenant_type native pg enum → string; UUID PK via gen_random_uuid().
 * This table has NO updated_at (RecallTimelineEvent sets const UPDATED_AT = null) — created_at and
 * occurred_at are declared explicitly with the schema's NOT NULL DEFAULT now(); RecallScanner
 * writes rows here via raw DB::table(...) under an active SystemContext GUC.
 * Fail-closed tenant RLS reproduced verbatim from core's enforce_real_rls.
 */
return new class extends Migration
{
    private const T = 'warranty_recall_timeline';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->uuid('recall_match_id')->nullable();
                $t->uuid('claim_id')->nullable();
                $t->text('event_type');
                $t->text('from_status')->nullable();
                $t->text('to_status')->nullable();
                $t->text('note')->nullable();
                $t->uuid('actor_id')->nullable();
                $t->text('actor_name')->nullable();
                $t->timestampTz('occurred_at')->default(DB::raw('now()'));
                $t->timestampTz('created_at')->default(DB::raw('now()')); // no updated_at (UPDATED_AT = null)

                $t->index('claim_id', 'warranty_recall_timeline_claim_idx');
                $t->index('recall_match_id', 'warranty_recall_timeline_match_idx');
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
