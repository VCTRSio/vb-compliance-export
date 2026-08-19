<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/bootstrap.php';

/**
 * THE proof that vb_compliance_export_runs is fail-closed tenant-isolated at the
 * DATABASE level — on a real `app_user` connection, not through Eloquent.
 *
 * Why this file exists at all. The reference plugin's RlsIsolationTest proves
 * isolation only through App\Support\Concerns\BelongsToTenant's TenantScope, which
 * is an application-layer WHERE clause. That proves the model is well-behaved; it
 * proves nothing about the table. Guardrail 2 is about the substrate: core's
 * enforce_real_rls sweep never travels with an extracted plugin, the host grants
 * app_user full DML on every table it finds, and a raw query, a future job, or a
 * hand-written report that bypasses the scope would then read across tenants.
 * Only a live `pgsql_app` connection can catch that, so this file uses one.
 *
 * ── Local helper copies, deliberately ──────────────────────────────────────────
 * appdb()/setGuc()/clearGucs() are declared at FILE SCOPE inside core's own
 * tests/Feature/Rls/RlsEnforcementTest.php, not in tests/Pest.php. This suite runs
 * with Pest pointed at tests/Feature/Plugins/VbComplianceExport, so that file is
 * never even loaded — and even when it is, load order relative to a synced plugin
 * path is not guaranteed. So we declare our own copies. The function_exists guards
 * are load-bearing: Pest's global scope can load a declaring file more than once
 * per process and a bare declaration fatals on redeclare.
 *
 * ── No migrate hook, on purpose ────────────────────────────────────────────────
 * There is deliberately NO beforeEach(pluginRunMigrations()). scripts/test-in-app.sh
 * pre-migrates this plugin's tables COMMITTED before Pest starts. Creating them
 * inside the owner-connection test transaction instead would leave that transaction
 * holding locks the app_user connection then waits on — a deadlock, not a failure.
 * (The reference plugin's RlsIsolationTest *does* use beforeEach(pluginRunMigrations);
 * it never touches pgsql_app, which is why it gets away with it. Do not copy it.)
 *
 * ── Manual cleanup, on purpose ─────────────────────────────────────────────────
 * DatabaseTransactions runs on the default `pgsql` (owner) connection and is
 * INVISIBLE across connections: rows written there are uncommitted and cannot be
 * seen from `pgsql_app` at all. So every row here is both seeded and deleted on
 * `pgsql_app` under `app.bypass_rls = '1'`, in afterEach — which Pest runs even
 * when an assertion fails, so a failure cannot leak fixture rows into later runs.
 */
if (! function_exists('appdb')) {
    function appdb()
    {
        return DB::connection('pgsql_app');
    }
}
if (! function_exists('setGuc')) {
    function setGuc(string $k, ?string $v): void
    {
        appdb()->select('select set_config(?, ?, false)', ["app.$k", $v ?? '']);
    }
}
if (! function_exists('clearGucs')) {
    function clearGucs(): void
    {
        foreach (['tenant_type', 'tenant_id', 'current_user_id', 'bypass_rls'] as $k) {
            setGuc($k, '');
        }
    }
}

// define() rather than `const`, guarded like everything else in this file: a
// top-level `const` re-executed by a second load of the same file raises a
// warning, and the guards are the file's whole convention.
if (! defined('RLS_TENANT_MINE')) {
    /** Tenant A — the tenant the connection is scoped to in these tests. */
    define('RLS_TENANT_MINE', '11111111-1111-1111-1111-111111111111');

    /** Tenant B — the sibling tenant whose ledger row must be unreachable. */
    define('RLS_TENANT_THEIRS', '99999999-9999-9999-9999-999999999999');

    /** Marker on every fixture row, so cleanup can never touch anything else. */
    define('RLS_MARKER', 'rls-probe');
}

if (! function_exists('rlsLedgerRow')) {
    /**
     * One ledger row for the given tenant. Columns match the migration exactly:
     * id/tenant_id/actor_id are `uuid` (a readable slug fails the INSERT with a
     * Postgres cast error, not an assertion), filters_json is `text`, and
     * row_count/sha256 are the only nullable columns.
     *
     * @return array<string, mixed>
     */
    function rlsLedgerRow(string $tenantId, string $matter = RLS_MARKER): array
    {
        return [
            'id' => (string) Str::uuid(),
            'tenant_type' => 'rooftop',
            'tenant_id' => $tenantId,
            'actor_id' => (string) Str::uuid(),
            'matter' => $matter,
            'filters_json' => json_encode([]),
            'format' => 'json',
            'values_included' => false,
            'row_count' => null,
            'sha256' => null,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}

if (! function_exists('rlsSeedBothTenants')) {
    /**
     * Seed one ledger row per tenant on the app_user connection under bypass, and
     * leave the GUCs cleared. Seeding on `pgsql` instead would be invisible here:
     * it is uncommitted inside the test transaction on the other connection.
     */
    function rlsSeedBothTenants(): void
    {
        setGuc('bypass_rls', '1');

        foreach ([RLS_TENANT_MINE, RLS_TENANT_THEIRS] as $tenantId) {
            appdb()->table('vb_compliance_export_runs')->insert(rlsLedgerRow($tenantId));
        }

        clearGucs();
    }
}

if (! function_exists('rlsActAsMine')) {
    /** Scope the live connection to tenant A, exactly as the runtime does. */
    function rlsActAsMine(): void
    {
        setGuc('tenant_type', 'rooftop');
        setGuc('tenant_id', RLS_TENANT_MINE);
    }
}

beforeEach(function () {
    config(['database.default' => 'pgsql_app']);
    DB::purge('pgsql_app');
    clearGucs();
});

afterEach(function () {
    // Cleanup runs under bypass — a scoped connection could not delete tenant B's
    // row, which is the whole point of the file.
    setGuc('bypass_rls', '1');
    appdb()->table('vb_compliance_export_runs')->where('matter', 'like', RLS_MARKER.'%')->delete();
    clearGucs();
    // Restore the default BEFORE tearDown: DatabaseTransactions resolves "the
    // default connection" again when it rolls back, and there is no transaction
    // open on pgsql_app.
    config(['database.default' => 'pgsql']);
    DB::purge('pgsql_app');
});

it('hides another tenant ledger row on the app_user connection', function () {
    rlsSeedBothTenants();
    rlsActAsMine();

    $visible = appdb()->table('vb_compliance_export_runs')
        ->where('matter', 'like', RLS_MARKER.'%')
        ->pluck('tenant_id')
        ->all();

    expect($visible)->toBe([RLS_TENANT_MINE]);

    // Stated the other way round, so a policy that hid EVERYTHING would not pass:
    // my row is there, theirs is not reachable by id either.
    expect(
        appdb()->table('vb_compliance_export_runs')->where('tenant_id', RLS_TENANT_MINE)->count()
    )->toBe(1);
    expect(
        appdb()->table('vb_compliance_export_runs')->where('tenant_id', RLS_TENANT_THEIRS)->count()
    )->toBe(0);
});

it('reads zero ledger rows on the app_user connection with no GUCs set', function () {
    rlsSeedBothTenants(); // leaves GUCs cleared

    // Fail-CLOSED: no tenant context is not "see everything", it is "see nothing".
    // current_setting('app.tenant_id', true) is NULL/'' here, so the predicate is
    // never true for any row.
    expect(
        appdb()->table('vb_compliance_export_runs')->where('matter', 'like', RLS_MARKER.'%')->count()
    )->toBe(0);
});

it('lets the bypass_rls escape read every tenant ledger row', function () {
    rlsSeedBothTenants();

    setGuc('bypass_rls', '1');

    $all = appdb()->table('vb_compliance_export_runs')
        ->where('matter', 'like', RLS_MARKER.'%')
        ->pluck('tenant_id')
        ->all();

    sort($all);

    expect($all)->toBe([RLS_TENANT_MINE, RLS_TENANT_THEIRS]);
});

it('cannot update or delete another tenant ledger row on the app_user connection', function () {
    rlsSeedBothTenants();
    rlsActAsMine();

    // The row is not merely filtered out of reads: it is unreachable for writes.
    // Postgres applies the USING predicate to the rows a statement may touch, so
    // both of these match nothing at all.
    $updated = appdb()->table('vb_compliance_export_runs')
        ->where('tenant_id', RLS_TENANT_THEIRS)
        ->update(['status' => 'tampered']);

    $deleted = appdb()->table('vb_compliance_export_runs')
        ->where('tenant_id', RLS_TENANT_THEIRS)
        ->delete();

    expect($updated)->toBe(0);
    expect($deleted)->toBe(0);

    // Confirm from outside the policy that the sibling row is genuinely untouched
    // — a 0-row UPDATE would also be reported if the row had simply vanished.
    setGuc('bypass_rls', '1');

    $theirs = appdb()->table('vb_compliance_export_runs')
        ->where('tenant_id', RLS_TENANT_THEIRS)
        ->where('matter', 'like', RLS_MARKER.'%')
        ->first();

    expect($theirs)->not->toBeNull();
    expect($theirs->status)->toBe('completed');
});

it('rejects an insert forged as another tenant on the app_user connection', function () {
    rlsActAsMine();

    // The policy ships USING with no WITH CHECK, so Postgres applies USING to
    // INSERT as well: a row the connection could not have read is a row it cannot
    // write. Without that, a scoped connection could still forge ledger entries
    // into a sibling tenant's chain of custody — write-side isolation matters as
    // much as read-side for an evidence ledger.
    $error = null;

    try {
        appdb()->table('vb_compliance_export_runs')->insert(
            rlsLedgerRow(RLS_TENANT_THEIRS, RLS_MARKER.'-forged'),
        );
    } catch (Throwable $e) {
        $error = $e;
    }

    expect($error)->not->toBeNull();
    expect($error->getMessage())->toContain('row-level security policy');

    // And nothing landed.
    setGuc('bypass_rls', '1');

    expect(
        appdb()->table('vb_compliance_export_runs')->where('matter', RLS_MARKER.'-forged')->count()
    )->toBe(0);
});

it('accepts an insert for the connection own tenant', function () {
    rlsActAsMine();

    // Guards against a vacuous pass on the test above: the INSERT path is not
    // simply broken for everyone — a correctly-scoped row goes in fine.
    appdb()->table('vb_compliance_export_runs')->insert(
        rlsLedgerRow(RLS_TENANT_MINE, RLS_MARKER.'-own'),
    );

    expect(
        appdb()->table('vb_compliance_export_runs')->where('matter', RLS_MARKER.'-own')->count()
    )->toBe(1);
});
