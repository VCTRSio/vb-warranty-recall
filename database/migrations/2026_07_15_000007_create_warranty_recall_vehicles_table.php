<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * warranty_recall_vehicles — matches docker/postgres/init/01-schema.sql column-for-column
 * (CREATE TABLE 2787–2806; PK 3790–3791; indexes 5045/5052).
 *
 * Sanctioned divergences: tenant_type native pg enum → string; UUID PK via gen_random_uuid();
 * jsonb raw_decode_json via ->jsonb()->nullable() (RecallVehicle casts it to array);
 * created_at/updated_at via ->timestamps() (Eloquent-supplied). RecallScanner upserts rows here.
 * Fail-closed tenant RLS reproduced verbatim from core's enforce_real_rls.
 */
return new class extends Migration
{
    private const T = 'warranty_recall_vehicles';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->text('vin');
                $t->text('make')->nullable();
                $t->text('model')->nullable();
                $t->text('model_year')->nullable();
                $t->text('vehicle_type')->nullable();
                $t->text('body_class')->nullable();
                $t->jsonb('raw_decode_json')->nullable();
                $t->uuid('customer_id')->nullable();
                $t->text('customer_name')->nullable();
                $t->text('customer_phone')->nullable();
                $t->text('customer_email')->nullable();
                $t->text('vehicle_source')->default('manual');
                $t->timestampTz('last_scanned_at')->nullable();
                $t->timestamps(); // created_at/updated_at default now() supplied by Eloquent

                $t->index(['tenant_type', 'tenant_id'], 'warranty_recall_vehicles_tenant_idx');
                $t->unique(['tenant_type', 'tenant_id', 'vin'], 'warranty_recall_vehicles_vin_tenant_uniq');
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
