<?php

declare(strict_types=1);

use App\Audit\AuditableRegistry;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap as M;
use Vctrs\Plugins\VbComplianceExport\Compliance\CoverageReporter as C;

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
        ['actor_id' => 'a', 'resource_type' => 'inventory_vehicles', 'action' => 'update', 'total' => 3],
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

it('declares the four platform gaps', function () {
    $gaps = implode(' ', (new C)->report([])['platformGaps']);

    expect($gaps)->toContain('authentication');
    expect($gaps)->toContain('IP');
    expect($gaps)->toContain('customer');
    expect($gaps)->toContain('retention');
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
