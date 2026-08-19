<?php

declare(strict_types=1);

use App\Audit\AuditableRegistry;
use Carbon\Carbon;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap as M;
use Vctrs\Plugins\VbComplianceExport\Compliance\CoverageReporter as C;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters;

require_once __DIR__.'/../bootstrap.php';

afterEach(function () {
    AuditableRegistry::flush();
});

function familyState(array $report, string $key): array
{
    return collect($report['families'])->firstWhere('key', $key);
}

it('reports a family with rows as populated', function () {
    $report = (new C)->report([
        ['actor_id' => 'a', 'resource_type' => 'inventory_vehicles', 'action' => 'update',
            'is_soft_removal' => false, 'total' => 3],
    ]);

    $f = familyState($report, M::CHANGE_MANAGEMENT);
    expect($f['state'])->toBe(C::STATE_POPULATED);
    expect($f['count'])->toBe(3);
});

it('distinguishes an installed-but-quiet source from an absent one', function () {
    // This distinction is the whole point. "Nothing happened" and "not instrumented"
    // are different statements to a regulator and must never be conflated.
    AuditableRegistry::flush();

    $absent = (new C)->report([]);
    expect(familyState($absent, M::SERVICE_PROVIDER_OVERSIGHT)['state'])
        ->toBe(C::STATE_SOURCE_NOT_INSTALLED);

    AuditableRegistry::flush();
    $present = (new C)->report([], ['vendor_profiles']);
    expect(familyState($present, M::SERVICE_PROVIDER_OVERSIGHT)['state'])
        ->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('treats change management as always instrumented', function () {
    // Change management has no override tables -- it is the action-derived default,
    // so as long as auditing exists at all its source is present.
    expect(familyState((new C)->report([], ['inventory_vehicles']), M::CHANGE_MANAGEMENT)['state'])
        ->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('carries the exact activity-monitoring caveat', function () {
    $f = familyState((new C)->report([]), M::ACTIVITY_MONITORING);

    expect($f['caveat'])->toContain('does not cover authentication');
    expect($f['caveat'])->toContain('customer records');
});

it('declares every not-evidenceable control family', function () {
    $report = (new C)->report([]);
    $citations = collect($report['notEvidenceable'])->pluck('citation')->all();

    foreach (['§314.4(a)', '§314.4(b)', '§314.4(c)(2)', '§314.4(c)(3)', '§314.4(c)(4)',
        '§314.4(c)(5)', '§314.4(d)', '§314.4(g)', '§314.4(h)', '§314.4(i)'] as $c) {
        expect($citations)->toContain($c);
    }

    foreach ($report['notEvidenceable'] as $entry) {
        expect($entry['reason'])->not->toBe('');
    }
});

it('declares the five platform gaps', function () {
    $gaps = implode(' ', (new C)->report([])['platformGaps']);

    expect($gaps)->toContain('authentication');
    expect($gaps)->toContain('IP');
    expect($gaps)->toContain('customer');
    expect($gaps)->toContain('retention');
    expect($gaps)->toContain('impersonat');
});

it('reports a family the scope excluded as excluded_by_filter, not as empty', function () {
    // Exclusion is not absence. Under actions=[create,update] the disposal family has
    // no rows -- but saying "the source is installed and nothing happened" about
    // deletions that were deliberately filtered out is a false statement under
    // 314.4(c)(6), and it gets signed and ledgered.
    $filters = new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [], ['create', 'update'],
    );

    $report = (new C)->report([], null, $filters);

    expect(familyState($report, M::SECURE_DISPOSAL)['state'])->toBe(C::STATE_EXCLUDED_BY_FILTER);
    // Change management IS reachable under that scope, so it stays a genuine gap.
    expect(familyState($report, M::CHANGE_MANAGEMENT)['state'])->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('never marks the access-controls snapshot excluded by an action filter', function () {
    // It is a memberships snapshot, not an event stream, and Task 7 overwrites its
    // count with the roster size -- an "excluded" state there would contradict a
    // non-zero count in the same row.
    $filters = new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [], ['create'],
    );

    expect(familyState((new C)->report([], null, $filters), M::ACCESS_CONTROLS)['state'])
        ->not->toBe(C::STATE_EXCLUDED_BY_FILTER);
});

it('does not mark a family excluded when no filter narrows it', function () {
    $report = (new C)->report([]);

    foreach ($report['families'] as $family) {
        expect($family['state'])->not->toBe(C::STATE_EXCLUDED_BY_FILTER);
    }
});

it('probes the real source of sensitive-data access, not its routing overrides', function () {
    // Its only writer platform-wide is staff-hub's viewEmployeePII, and it has no
    // override tables -- so the old short-circuit claimed "source installed" on a host
    // without staff-hub, for the highest-stakes family in the report.
    AuditableRegistry::flush();

    expect(familyState((new C)->report([]), M::SENSITIVE_DATA_ACCESS)['state'])
        ->toBe(C::STATE_SOURCE_NOT_INSTALLED);

    expect(familyState((new C)->report([], ['staff_hub_employees']), M::SENSITIVE_DATA_ACCESS)['state'])
        ->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('does not call personnel training uninstrumented when staff-hub is present', function () {
    // staff_hub_training_records is NEVER in AuditableRegistry -- its rows come from a
    // hand-written AuditEvent::create, not AuditObserver. Probing it returned a false
    // "not instrumented", the direction that excuses a dealer with no training records.
    expect(familyState((new C)->report([], ['staff_hub_employees']), M::PERSONNEL_TRAINING)['state'])
        ->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('marks activity monitoring as a cross-cut so its count is not summed', function () {
    // Its total is the sum of every other family, so a regulator adding the count
    // column would otherwise get twice the true event total.
    $report = (new C)->report([]);

    expect(familyState($report, M::ACTIVITY_MONITORING)['crossCut'])->toBeTrue();
    expect(familyState($report, M::CHANGE_MANAGEMENT)['crossCut'])->toBeFalse();
});

it('discloses that training records are audited on creation only', function () {
    expect(familyState((new C)->report([]), M::PERSONNEL_TRAINING)['caveat'])
        ->toContain('ON CREATION ONLY');
});

it('distinguishes secure disposal from record removal in its caveats', function () {
    $report = (new C)->report([]);

    expect(familyState($report, M::SECURE_DISPOSAL)['caveat'])->toContain('Destructions only');
    expect(familyState($report, M::RECORD_REMOVAL)['caveat'])->toContain('restorable');
    expect(familyState($report, M::PERSONNEL_TRAINING)['caveat'])
        ->toContain('not specifically');
});

it('covers every declared family exactly once', function () {
    $report = (new C)->report([]);

    expect(collect($report['families'])->pluck('key')->all())
        ->toEqualCanonicalizing(M::families());
});
