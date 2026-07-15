<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * warranty_recall_claims — matches docker/postgres/init/01-schema.sql column-for-column
 * (CREATE TABLE 2658–2687; PK 3750–3751; indexes 4289/4954/4961/4968/4975).
 *
 * Sanctioned divergences: tenant_type native pg enum → string; UUID PK via gen_random_uuid();
 * created_at/updated_at via ->timestamps() (Eloquent-supplied). The two PARTIAL indexes
 * (idx_..._active WHERE deleted_at IS NULL; ..._claim_number_unique WHERE claim_number IS NOT NULL)
 * are created with raw DB::statement — Blueprint cannot express the partial predicate.
 *
 * Fail-closed tenant RLS reproduced verbatim from core's enforce_real_rls (a clean external
 * install is never swept by that core migration; skipping it leaves the table wide open under app_user).
 */
return new class extends Migration
{
    private const T = 'warranty_recall_claims';

    public function up(): void
    {
        if (! Schema::hasTable(self::T)) {
            Schema::create(self::T, function (Blueprint $t) {
                $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
                $t->string('tenant_type');
                $t->uuid('tenant_id');
                $t->uuid('recall_match_id')->nullable();
                $t->text('vin');
                $t->text('claim_number')->nullable();
                $t->text('manufacturer')->nullable();
                $t->text('component')->nullable();
                $t->text('description')->nullable();
                $t->text('status')->default('submitted');
                $t->timestampTz('status_updated_at')->nullable()->default(DB::raw('now()'));
                $t->uuid('status_updated_by')->nullable();
                $t->timestampTz('submitted_at')->nullable();
                $t->timestampTz('approved_at')->nullable();
                $t->timestampTz('denied_at')->nullable();
                $t->timestampTz('paid_at')->nullable();
                $t->boolean('is_stalled')->default(false);
                $t->timestampTz('stalled_flagged_at')->nullable();
                $t->text('amount')->nullable();
                $t->text('notes')->nullable();
                $t->timestamps(); // created_at/updated_at default now() supplied by Eloquent
                $t->timestampTz('deleted_at')->nullable();
                $t->uuid('deleted_by_id')->nullable();
                $t->text('delete_reason')->nullable();
                $t->timestampTz('edited_at')->nullable();
                $t->uuid('edited_by_id')->nullable();
                $t->integer('edit_count')->default(0);

                $t->index('is_stalled', 'warranty_recall_claims_stalled_idx');
                $t->index('status', 'warranty_recall_claims_status_idx');
                $t->index(['tenant_type', 'tenant_id'], 'warranty_recall_claims_tenant_idx');
            });

            // Partial indexes (Blueprint cannot express the WHERE predicate).
            DB::statement('CREATE INDEX idx_warranty_recall_claims_active ON public.warranty_recall_claims USING btree (tenant_type, tenant_id) WHERE (deleted_at IS NULL)');
            DB::statement('CREATE UNIQUE INDEX warranty_recall_claims_claim_number_unique ON public.warranty_recall_claims USING btree (tenant_type, tenant_id, claim_number) WHERE (claim_number IS NOT NULL)');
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
