<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../bootstrap.php';

/**
 * Guardrail 2, proved against the LIVE Postgres catalog rather than by reading
 * the migration file.
 *
 * The migration ships six things and every one of them is load-bearing:
 *
 *   1. ENABLE ROW LEVEL SECURITY   — turns the policy machinery on at all.
 *   2. a <table>_tenant_isolation policy whose predicate carries
 *   3.   the app.bypass_rls escape and
 *   4.   the app.tenant_type / app.tenant_id match.
 *   5. FORCE ROW LEVEL SECURITY    — without it the table OWNER bypasses the
 *      policy entirely, so an extracted install that happens to run its runtime
 *      queries as the owner silently reads across tenants.
 *   6. OWNER TO postgres + a pg_roles-guarded app_user grant — app_user must be
 *      able to use the table but must never own it (an owner can DROP POLICY
 *      and clear FORCE on its own table).
 *
 * These assertions run on the DEFAULT (owner) connection: they read catalogs,
 * not rows, so they need no RLS connection. tests/RlsIsolationTest.php is the
 * companion proof that the policy actually bites on `pgsql_app`.
 *
 * The plugin tables are pre-migrated COMMITTED by scripts/test-in-app.sh before
 * Pest starts. Deliberately NO beforeEach(pluginRunMigrations()) here: creating
 * plugin tables inside the owner-connection test transaction deadlocks anything
 * running on the app_user RLS connection.
 */
it('protects the ledger table with fail-closed FORCE row level security', function () {
    $table = 'vb_compliance_export_runs';

    $flags = DB::selectOne(
        'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ? AND relnamespace = \'public\'::regnamespace',
        [$table],
    );

    expect($flags)->not->toBeNull();
    expect($flags->relrowsecurity)->toBeTrue();
    // Without FORCE, the table owner bypasses the policy entirely and an extracted
    // install silently grants app_user access across tenants.
    expect($flags->relforcerowsecurity)->toBeTrue();

    $policy = DB::selectOne(
        'SELECT polname, pg_get_expr(polqual, polrelid) AS predicate
           FROM pg_policy
           JOIN pg_class ON pg_class.oid = pg_policy.polrelid
          WHERE relname = ? AND relnamespace = \'public\'::regnamespace',
        [$table],
    );

    expect($policy)->not->toBeNull();
    expect($policy->polname)->toBe($table.'_tenant_isolation');
    expect($policy->predicate)->toContain('app.bypass_rls');
    expect($policy->predicate)->toContain('app.tenant_type');
    expect($policy->predicate)->toContain('app.tenant_id');
});

/**
 * The migration's ownership step is deliberately guarded — `pg_has_role(
 * current_user, 'postgres', 'MEMBER')` nested inside a pg_roles existence check,
 * wrapped in an `EXCEPTION WHEN insufficient_privilege OR undefined_object`
 * handler — and it runs LAST, after ENABLE/POLICY/FORCE. On a managed host
 * (RDS, Cloud SQL) the master user is typically not a member of `postgres`, so
 * the ALTER is legitimately skipped and the table ends up isolated but owned by
 * the migrating role. That is the intended degradation, not a defect.
 *
 * So this test asserts the outcome that the CURRENT substrate can actually
 * deliver, and asserts something real in both branches:
 *
 *   - In this harness the container connects as DB_USERNAME=postgres, so the
 *     guard passes and the table MUST come out owned by `postgres`. That is the
 *     branch this suite exercises.
 *   - On a host where the guard legitimately fails, ownership is whatever the
 *     migrating role is — but FORCE RLS must still be on, because RLS is applied
 *     before the ownership step precisely so a failed ALTER fails CLOSED.
 *
 * The CASE (rather than `EXISTS(...) AND pg_has_role(...)`) mirrors the
 * migration's nested IFs: pg_has_role() itself raises undefined_object when the
 * role is absent, and SQL does not guarantee AND short-circuits.
 */
it('leaves the ledger table owned by postgres wherever the role can be reassigned', function () {
    $table = 'vb_compliance_export_runs';

    $canReassign = (bool) DB::selectOne(
        "SELECT CASE
                  WHEN EXISTS (SELECT FROM pg_roles WHERE rolname = 'postgres')
                  THEN pg_has_role(current_user, 'postgres', 'MEMBER')
                  ELSE false
                END AS able",
    )->able;

    $owner = DB::selectOne(
        "SELECT pg_get_userbyid(relowner) AS owner FROM pg_class WHERE relname = 'vb_compliance_export_runs' AND relnamespace = 'public'::regnamespace",
    )->owner;

    if ($canReassign) {
        expect($owner)->toBe('postgres');
    } else {
        // Ownership hardening was skipped by design. The fail-closed guarantee
        // that actually protects tenants must still hold.
        $flags = DB::selectOne(
            'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ? AND relnamespace = \'public\'::regnamespace',
            [$table],
        );

        expect($owner)->not->toBeEmpty();
        expect($flags->relrowsecurity)->toBeTrue();
        expect($flags->relforcerowsecurity)->toBeTrue();
    }
});

/**
 * The pg_roles-guarded runtime grant. FORCE RLS is only half the story: if
 * app_user has no DML grant at all the plugin's runtime queries fail outright,
 * and if the grant were handed out without the policy the table would be wide
 * open. Both halves have to be present together.
 *
 * Guarded the same way the migration guards it, so this does not fail on a
 * substrate that has no `app_user` role (a plain local Postgres, say) — there
 * the grant is legitimately not issued.
 */
it('grants the app_user runtime role DML on the ledger table', function () {
    $table = 'public.vb_compliance_export_runs';

    $roleExists = (bool) DB::selectOne(
        "SELECT EXISTS (SELECT FROM pg_roles WHERE rolname = 'app_user') AS present",
    )->present;

    if (! $roleExists) {
        // Skipped, not passed. A tautological assertion here would report GREEN on a
        // guardrail element that was never actually checked.
        test()->markTestSkipped('No app_user role on this substrate; nothing to grant to.');
    }

    $privs = DB::selectOne(
        'SELECT has_table_privilege(?, ?, ?) AS can_select,
                has_table_privilege(?, ?, ?) AS can_insert,
                has_table_privilege(?, ?, ?) AS can_update,
                has_table_privilege(?, ?, ?) AS can_delete',
        [
            'app_user', $table, 'SELECT',
            'app_user', $table, 'INSERT',
            'app_user', $table, 'UPDATE',
            'app_user', $table, 'DELETE',
        ],
    );

    expect($privs->can_select)->toBeTrue();
    expect($privs->can_insert)->toBeTrue();
    expect($privs->can_update)->toBeTrue();
    expect($privs->can_delete)->toBeTrue();

    // app_user may USE the table but must never OWN it: an owner can DROP POLICY
    // and ALTER TABLE … NO FORCE on its own table, which would undo everything
    // the first test just asserted.
    $owner = DB::selectOne(
        "SELECT pg_get_userbyid(relowner) AS owner FROM pg_class WHERE relname = 'vb_compliance_export_runs' AND relnamespace = 'public'::regnamespace",
    )->owner;

    expect($owner)->not->toBe('app_user');
});

it('carries its own guarded app_user grant in the migration source', function () {
    // The live-catalog grant assertion above proves the END STATE, but it passes even
    // with this migration's whole RLS/grant block deleted — core's baseline runs
    // ALTER DEFAULT PRIVILEGES ... TO app_user, so the grant exists here regardless.
    // On a foreign host installing this plugin as an extracted artifact there is no
    // such baseline, and the migration's own GRANT is the only thing standing between
    // app_user and a table it cannot query. Asserted on the source, because that is
    // the only place the difference is visible from this harness.
    // pluginSrc() is the harness's own accessor for the mounted plugin root; hard-coding
    // /plugin-src would couple this test to one harness layout.
    $matches = glob(pluginSrc().'/database/migrations/*_create_vb_compliance_export_runs_table.php');
    expect($matches)->not->toBeEmpty();

    $sql = file_get_contents($matches[0]);

    // One regex over the whole block, not three independent substrings: a migration
    // with the pg_roles guard around one statement and the GRANT somewhere else
    // entirely would satisfy separate toContain() checks while granting nothing under
    // the guard. This assertion is the ONLY cover for the migration's own grant, so it
    // has to pin the guard, the target table and the grantee together.
    expect($sql)->toMatch(
        '/rolname\s*=\s*\x27app_user\x27.*?GRANT\s+SELECT,\s*INSERT,\s*UPDATE,\s*DELETE'
        .'\s+ON\s+public\.\{\$t\}\s+TO\s+app_user/s',
    );
});
