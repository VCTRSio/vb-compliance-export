<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Plugin migrations run on a privileged owner connection and may be re-run
// across installs, so every one MUST be idempotent.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vb_compliance_export_runs')) {
            Schema::create('vb_compliance_export_runs', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('tenant_type');
                $table->uuid('tenant_id')->index();
                $table->uuid('actor_id')->index();
                $table->string('matter');
                $table->text('filters_json');
                $table->string('format');
                $table->boolean('values_included');
                $table->integer('row_count')->nullable();
                $table->string('sha256')->nullable();
                $table->string('status');
                $table->timestamps();
            });
        }

        $this->applyRls();
    }

    /**
     * Reproduce the platform's fail-closed tenant RLS. The predicate is copied
     * byte-for-byte from core's enforce_real_rls sweep.
     *
     * This is NOT optional boilerplate. VCTRbase runs Postgres RLS fail-closed:
     * the host grants app_user full DML on every table it finds, so a tenant
     * table carrying tenant_type/tenant_id but no ENABLE + policy + FORCE lets
     * one tenant read another tenant's rows. Core's enforce_real_rls sweep never
     * travels with an extracted plugin, so a clean external install is never
     * swept — the migration has to carry the policy itself.
     *
     * Applied UNCONDITIONALLY (not behind the hasTable guard) so it lands on
     * every substrate — a host that already owns the table still gets FORCE RLS
     * reasserted.
     */
    private function applyRls(): void
    {
        $t = 'vb_compliance_export_runs';
        $predicate = <<<'SQL'
            current_setting('app.bypass_rls', true) = '1'
            OR ( (tenant_type)::text = current_setting('app.tenant_type', true)
                 AND (tenant_id)::text = NULLIF(current_setting('app.tenant_id', true), '') )
        SQL;
        // ── RLS FIRST. Ownership hardening LAST. ────────────────────────────────
        //
        // Ordering rationale (this was inverted, and the inversion was a bug):
        //
        // An earlier revision reassigned ownership BEFORE enabling RLS, arguing
        // that a table owned by the runtime role (app_user) could have its own
        // policies dropped or its FORCE flag cleared by that role. That argument
        // is real but it does NOT justify the ordering — it only justifies the
        // statement existing at all. Ownership is reasserted within the same
        // migration either way, so the end state is identical when both steps
        // succeed. The ordering only matters when one step FAILS, and there the
        // two orders are not equivalent:
        //
        //   owner-then-RLS: a failed owner step aborts the DO block, aborts the
        //                   migration, and leaves the table created with NO row
        //                   level security at all. Fail-OPEN. Unacceptable.
        //   RLS-then-owner: a failed owner step leaves ENABLE + policy + FORCE
        //                   already applied. Fail-CLOSED. Worst case is a table
        //                   that is fully isolated but owned by the migrating
        //                   role instead of `postgres`.
        //
        // Nor does the earlier order buy any privilege: reassigning ownership
        // never grants the migrating role a capability it did not already have
        // (Postgres requires you to already be the owner, or a superuser, to
        // ALTER TABLE at all). So RLS goes first, unconditionally.
        DB::unprepared("ALTER TABLE public.{$t} ENABLE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        DB::unprepared("CREATE POLICY {$t}_tenant_isolation ON public.{$t} USING ({$predicate}) WITH CHECK ({$predicate});");
        DB::unprepared("ALTER TABLE public.{$t} FORCE ROW LEVEL SECURITY;");

        // Reassert `OWNER TO postgres`. Core's baseline schema gives every tenant
        // table this line so the runtime role (app_user) can never drop the policy
        // or clear the FORCE flag on a table it owns. On the standard substrate
        // migrations already run as `postgres`, so this is a no-op reassertion —
        // it exists so the guarantee travels with the migration rather than being
        // assumed from the host.
        //
        // Two guards, and BOTH are about the same failure. Postgres requires the
        // current role to be a MEMBER of the target role to reassign ownership;
        // merely having the role exist is not enough. On a managed host (RDS,
        // Cloud SQL) the `postgres` role usually EXISTS but the master user
        // (`vctrs_admin`, `cloudsqlsuperuser`, …) is not a member of it, so a
        // bare existence check passes and the ALTER then raises
        // `must be able to SET ROLE "postgres"` (SQLSTATE 42501).
        //
        //   1. `pg_has_role(current_user, 'postgres', 'MEMBER')` — the actual
        //      precondition. The enclosing `EXISTS (… pg_roles …)` is only there
        //      because pg_has_role() itself throws `undefined_object` when the
        //      role is absent; the two IFs are nested rather than ANDed so the
        //      existence test is guaranteed to be evaluated first.
        //   2. `EXCEPTION WHEN insufficient_privilege OR undefined_object` —
        //      belt and braces for hosts that revoke SET ROLE by other means, or
        //      that drop the role between the check and the ALTER. Swallowing is
        //      correct here: by this point RLS has already landed, so degrading
        //      to "isolated but not postgres-owned" is strictly better than
        //      aborting the install.
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'postgres') THEN
                IF pg_has_role(current_user, 'postgres', 'MEMBER') THEN
                  EXECUTE 'ALTER TABLE public.{$t} OWNER TO postgres';
                END IF;
              END IF;
            EXCEPTION WHEN insufficient_privilege OR undefined_object THEN
              NULL;
            END \$\$;
        SQL);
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
        $t = 'vb_compliance_export_runs';
        DB::unprepared("ALTER TABLE public.{$t} NO FORCE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        Schema::dropIfExists('vb_compliance_export_runs');
    }
};
