<?php

declare(strict_types=1);

use App\Models\AuditEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbComplianceExport\Compliance\AuditEventReader;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters;

require_once __DIR__.'/../bootstrap.php';

/**
 * audit_events.created_at is DB-defaulted and AuditEvent sets $timestamps = false,
 * so every fixture must set created_at explicitly or rows land at now() and the
 * date-range assertions become meaningless.
 */
function auditRow(array $overrides = []): AuditEvent
{
    $attrs = array_merge([
        'id' => (string) Str::uuid(),
        'tenant_type' => 'rooftop',
        'tenant_id' => '11111111-1111-1111-1111-111111111111',
        'actor_id' => '22222222-2222-2222-2222-222222222222',
        'actor_type' => 'user',
        'procedure' => 'update',
        'action' => 'update',
        'resource_type' => 'inventory_vehicles',
        'resource_id' => 'veh-1',
        'before_json' => ['price' => 1],
        'after_json' => ['price' => 2],
        'trace_id' => (string) Str::uuid(),
        'created_at' => '2026-06-15 12:00:00',
    ], $overrides);

    $e = new AuditEvent;
    $e->forceFill($attrs);
    $e->save();

    // Restamp created_at through the query builder rather than trusting the model.
    // Eloquent's date cast round-trips every date attribute through
    // HasAttributes::fromDateTime(), which formats with the grammar's
    // 'Y-m-d H:i:s' -- so a microsecond-precision fixture written via the model
    // silently lands truncated, and the microsecond regression test below would
    // then be indistinguishable from the plain created_at-tie test and would pass
    // against the very cursor bug it exists to catch. In production created_at is
    // filled by Postgres' now() default, which DOES carry microseconds. A plain
    // string binding preserves the fraction.
    DB::table('audit_events')->where('id', $attrs['id'])->update([
        'created_at' => $attrs['created_at'],
    ]);

    return $e;
}

function filters(array $overrides = []): ExportFilters
{
    return new ExportFilters(
        $overrides['tenantType'] ?? 'rooftop',
        $overrides['tenantId'] ?? '11111111-1111-1111-1111-111111111111',
        \Carbon\Carbon::parse($overrides['from'] ?? '2026-01-01 00:00:00'),
        \Carbon\Carbon::parse($overrides['to'] ?? '2026-12-31 23:59:59'),
        $overrides['actorIds'] ?? [],
        $overrides['actions'] ?? [],
        $overrides['resourceTypes'] ?? [],
        $overrides['families'] ?? [],
    );
}

it('returns only rows belonging to the requested tenant', function () {
    auditRow();
    auditRow(['tenant_id' => '99999999-9999-9999-9999-999999999999']);

    $rows = iterator_to_array((new AuditEventReader)->stream(filters()));

    expect($rows)->toHaveCount(1);
    expect($rows[0]->tenant_id)->toBe('11111111-1111-1111-1111-111111111111');
});

it('never returns platform-level null-tenant rows', function () {
    auditRow();
    auditRow(['tenant_type' => null, 'tenant_id' => null]);

    $rows = iterator_to_array((new AuditEventReader)->stream(filters()));

    expect($rows)->toHaveCount(1);
    foreach ($rows as $row) {
        expect($row->tenant_id)->not->toBeNull();
        expect($row->tenant_type)->not->toBeNull();
    }
});

it('honours the date range', function () {
    auditRow(['created_at' => '2026-06-15 12:00:00']);
    auditRow(['created_at' => '2025-01-01 12:00:00']);

    $rows = iterator_to_array((new AuditEventReader)->stream(filters()));

    expect($rows)->toHaveCount(1);
});

it('pages past a created_at tie by breaking on id', function () {
    // A naive created_at-only cursor either loses or repeats tied rows. Three rows
    // share a timestamp and the batch size is 2, forcing the boundary mid-tie.
    foreach (['a', 'b', 'c'] as $suffix) {
        auditRow(['resource_id' => $suffix, 'created_at' => '2026-06-15 12:00:00']);
    }

    $rows = iterator_to_array((new AuditEventReader)->stream(filters(), 2));

    expect($rows)->toHaveCount(3);
    expect(collect($rows)->pluck('resource_id')->unique())->toHaveCount(3);
});

it('filters by actor, action and resource type', function () {
    auditRow();
    auditRow(['action' => 'delete']);
    auditRow(['resource_type' => 'vendor_profiles']);
    auditRow(['actor_id' => '33333333-3333-3333-3333-333333333333']);

    expect(iterator_to_array((new AuditEventReader)->stream(filters(['actions' => ['delete']]))))
        ->toHaveCount(1);
    expect(iterator_to_array((new AuditEventReader)->stream(filters(['resourceTypes' => ['vendor_profiles']]))))
        ->toHaveCount(1);
    expect(iterator_to_array((new AuditEventReader)->stream(filters(['actorIds' => ['33333333-3333-3333-3333-333333333333']]))))
        ->toHaveCount(1);
});

it('aggregates counts by actor, resource type and action', function () {
    auditRow();
    auditRow();
    auditRow(['action' => 'delete']);

    $agg = (new AuditEventReader)->aggregate(filters());

    $updates = collect($agg)->firstWhere('action', 'update');
    expect($updates['total'])->toBe(2);
    expect($updates['resource_type'])->toBe('inventory_vehicles');
    expect(collect($agg)->firstWhere('action', 'delete')['total'])->toBe(1);
});

it('excludes null-tenant rows from the aggregate too', function () {
    auditRow();
    auditRow(['tenant_type' => null, 'tenant_id' => null]);

    expect(collect((new AuditEventReader)->aggregate(filters()))->sum('total'))->toBe(1);
});

it('agrees with the PHP predicate when a stale tag contradicts the payload', function () {
    // The SQL is a MIRROR of ControlFamilyMap::isSoftRemoval(). If it counts a
    // stale-tagged create as a removal while the PHP files it as change management,
    // COVERAGE and the event listing contradict each other inside one document — and a
    // families=[record_removal] filter counts a row it never lists.
    auditRow([
        'resource_id' => 'stale',
        'action' => 'create',
        'procedure' => 'inventory.admin.softDelete',
        'before_json' => null,
        'after_json' => ['id' => 'veh-9', 'deleted_at' => null],
    ]);
    auditRow([ // tagged with no deleted_at key at all — cannot contradict, still a removal
        'resource_id' => 'tagged',
        'procedure' => 'inventory.admin.softDelete',
        'before_json' => null,
        'after_json' => ['id' => 'veh-8'],
    ]);

    $agg = (new AuditEventReader)->aggregate(filters());

    expect(collect($agg)->where('is_soft_removal', true)->sum('total'))->toBe(1);
    expect(collect($agg)->where('is_soft_removal', false)->sum('total'))->toBe(1);

    // And the PHP predicate says the same about each payload.
    expect(ControlFamilyMap::isSoftRemoval(null, ['id' => 'veh-9', 'deleted_at' => null], 'inventory.admin.softDelete'))
        ->toBeFalse();
    expect(ControlFamilyMap::isSoftRemoval(null, ['id' => 'veh-8'], 'inventory.admin.softDelete'))
        ->toBeTrue();
});

it('flags soft removals in the aggregate so coverage counts match the streamed events', function () {
    // The SQL predicate must agree with ControlFamilyMap::isSoftRemoval(). If it does
    // not, the COVERAGE section contradicts the event listing in the same document.
    auditRow(); // ordinary edit
    auditRow([ // untagged soft delete, detected by the deleted_at transition
        'resource_id' => 'doc-1',
        'procedure' => 'update',
        'before_json' => ['deleted_at' => null],
        'after_json' => ['deleted_at' => '2026-08-19 10:00:00'],
    ]);
    auditRow([ // tagged soft delete, no payload at all
        'resource_id' => 'doc-2',
        'procedure' => 'vault.admin.softDelete',
        'before_json' => null,
        'after_json' => null,
    ]);
    auditRow([ // a restore is NOT a removal
        'resource_id' => 'doc-3',
        'procedure' => 'update',
        'before_json' => ['deleted_at' => '2026-08-19 10:00:00'],
        'after_json' => ['deleted_at' => null],
    ]);

    $agg = (new AuditEventReader)->aggregate(filters());

    expect(collect($agg)->where('is_soft_removal', true)->sum('total'))->toBe(2);
    expect(collect($agg)->where('is_soft_removal', false)->sum('total'))->toBe(2);
});

it('does not drop rows when timestamps carry microseconds', function () {
    // audit_events.created_at is filled by now() at microsecond precision, but Laravel
    // binds a Carbon through Grammar::getDateFormat() = 'Y-m-d H:i:s'. A truncated
    // cursor excludes every not-yet-emitted row in the same second, silently, while
    // aggregate() still counts them -- COVERAGE then contradicts the event listing.
    foreach (['a', 'b', 'c', 'd', 'e'] as $i => $suffix) {
        auditRow(['resource_id' => $suffix, 'created_at' => '2026-06-15 12:00:00.'.str_pad((string) ($i + 1), 6, '0')]);
    }

    $rows = iterator_to_array((new AuditEventReader)->stream(filters(), 2));

    expect($rows)->toHaveCount(5);
    expect(collect($rows)->pluck('resource_id')->unique())->toHaveCount(5);
    expect(collect((new AuditEventReader)->aggregate(filters()))->sum('total'))->toBe(5);
});

it('rejects an inverted range rather than exporting nothing', function () {
    // An inverted range returns zero rows, and the pipeline would then sign and ledger
    // an empty artifact reading as "no activity in this period".
    expect(fn () => filters(['from' => '2026-12-31 00:00:00', 'to' => '2026-01-01 00:00:00']))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects a non-string filter element', function () {
    // These reach whereIn(), and Grammar::parameter() inlines an Expression rather
    // than binding it -- a non-string element is an injection path.
    expect(fn () => new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [new Illuminate\Database\Query\Expression('1=1')],
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [], [], [], ['not_a_real_family'],
    ))->toThrow(InvalidArgumentException::class);
});

it('filters both the stream and the aggregate by control family', function () {
    // Applied in the reader so the counts and the events share one definition. Split
    // across reader and consumer, they drift and the artifact contradicts itself.
    auditRow();                                            // update -> change_management
    auditRow(['action' => 'delete', 'resource_id' => 'x']); // delete -> secure_disposal

    $only = filters(['families' => [ControlFamilyMap::SECURE_DISPOSAL]]);

    expect(iterator_to_array((new AuditEventReader)->stream($only)))->toHaveCount(1);
    expect(collect((new AuditEventReader)->aggregate($only))->sum('total'))->toBe(1);
});

it('offers facets from the whole range, not narrowed by the filters they populate', function () {
    // Otherwise picking action=delete and round-tripping makes 'delete' the only
    // action the UI will ever offer again.
    auditRow();
    auditRow(['action' => 'delete', 'resource_id' => 'x']);

    $facets = (new AuditEventReader)->facets(filters(['actions' => ['delete']]));

    expect($facets['actions'])->toEqualCanonicalizing(['update', 'delete']);
});

it('offers distinct facet values for the filter UI', function () {
    auditRow();
    auditRow(['action' => 'delete', 'resource_type' => 'vendor_profiles']);

    $facets = (new AuditEventReader)->facets(filters());

    expect($facets['actions'])->toEqualCanonicalizing(['update', 'delete']);
    expect($facets['resourceTypes'])->toEqualCanonicalizing(['inventory_vehicles', 'vendor_profiles']);
});
