<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * warranty_recall_campaigns — matches docker/postgres/init/01-schema.sql column-for-column
 * (CREATE TABLE 2636–2651; PK 3742–3743; indexes 4933/4940/4947).
 *
 * Sanctioned divergences (identical rationale to the vb-hrizn / vb-gbp extraction templates):
 *   - tenant_type native pg enum → string (the RLS predicate casts (tenant_type)::text, so it
 *     is enum/string agnostic).
 *   - UUID PK via ->default(gen_random_uuid()) (schema: id uuid DEFAULT gen_random_uuid()).
 *   - created_at/updated_at via ->timestamps() (nullable, Eloquent-supplied) vs the schema's
 *     NOT NULL DEFAULT now() — Eloquent always stamps both on write.
 *
 * Fail-closed tenant RLS is reproduced verbatim from core's enforce_real_rls: a clean external
 * install is never swept by that core migration, so skipping RLS would leave the table with no
 * isolation (silent cross-tenant leak on any post-#6 host running as app_user).
 */
return new class extends Migration
{
    private const T = 'warranty_recall_campaigns';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->text('campaign_number');
                $t->text('manufacturer')->nullable();
                $t->text('component')->nullable();
                $t->text('summary')->nullable();
                $t->text('severity')->default('low');
                $t->integer('affected_vehicle_count')->default(0);
                $t->integer('open_match_count')->default(0);
                $t->boolean('is_active')->default(true);
                $t->timestampTz('first_detected_at')->nullable()->default(DB::raw('now()'));
                $t->timestamps(); // created_at/updated_at default now() supplied by Eloquent

                $t->index('campaign_number', 'warranty_recall_campaigns_number_idx');
                $t->index(['tenant_type', 'tenant_id'], 'warranty_recall_campaigns_tenant_idx');
                $t->unique(['tenant_type', 'tenant_id', 'campaign_number'], 'warranty_recall_campaigns_tenant_number_unique');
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
