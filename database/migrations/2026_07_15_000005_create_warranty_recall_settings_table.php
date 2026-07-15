<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * warranty_recall_settings — matches docker/postgres/init/01-schema.sql column-for-column
 * (CREATE TABLE 2750–2759; PK 3774–3775; index 5024).
 *
 * Sanctioned divergences: tenant_type native pg enum → string; UUID PK via gen_random_uuid();
 * created_at/updated_at via ->timestamps() (Eloquent-supplied). The plugin resolves settings
 * through core PluginSettings (keyed off the installed slug vb-warranty-recall), so this bespoke
 * table is retained only for schema fidelity / adopt-existing on hosts that ran the in-tree plugin.
 * Fail-closed tenant RLS reproduced verbatim from core's enforce_real_rls.
 */
return new class extends Migration
{
    private const T = 'warranty_recall_settings';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->integer('stalled_claim_days')->default(15);
                $t->boolean('auto_create_outreach_tasks')->default(true);
                $t->text('high_severity_keywords')->default('fire,crash,death,injury,airbag,fuel,brake');
                $t->timestamps(); // created_at/updated_at default now() supplied by Eloquent

                $t->index(['tenant_type', 'tenant_id'], 'warranty_recall_settings_tenant_idx');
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
