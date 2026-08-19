<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbComplianceExport\Compliance\AuditEventReader;
use Vctrs\Plugins\VbComplianceExport\Compliance\ComplianceExportService;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap as M;
use Vctrs\Plugins\VbComplianceExport\Compliance\CoverageReporter;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportRunRecorder;
use Vctrs\Plugins\VbComplianceExport\Compliance\JsonBundleWriter;
use Vctrs\Plugins\VbComplianceExport\Compliance\MembershipRosterReader;
use Vctrs\Plugins\VbComplianceExport\Compliance\RedactionPolicy;

require_once __DIR__.'/../bootstrap.php';

/**
 * The ledger row's actor_id is `uuid` in the migration, so the fixture actor has to be
 * a real UUID -- a readable slug fails the INSERT with a Postgres cast error rather
 * than an assertion.
 */
function bundleActor(): string
{
    return '33333333-3333-3333-3333-333333333333';
}

/**
 * ExportRun extends PluginModel: BelongsToTenant stamps tenant_type/tenant_id from the
 * bound TenantContext on create and both are NOT NULL, and ExportRunRecorder::begin()
 * refuses a scope that is not the active tenant. Without a bound context every test
 * here would fail at the INSERT rather than at the behaviour it describes.
 */
beforeEach(function () {
    pluginBindTenant(bundleActor());
});

function bundleFilters(): ExportFilters
{
    return new ExportFilters(
        'rooftop',
        PLUGIN_TEST_TENANT,
        \Carbon\Carbon::parse('2026-01-01 00:00:00'),
        \Carbon\Carbon::parse('2026-12-31 23:59:59'),
    );
}

/**
 * @param  array<int, array<string, mixed>>  $rows
 * @return array{0: string, 1: array<string, mixed>}
 */
function bundle(bool $includeValues = false, array $rows = []): array
{
    $buffer = '';
    $emit = function (string $chunk) use (&$buffer): void {
        $buffer .= $chunk;
    };

    $filters = bundleFilters();

    // begin() is NOT optional here: hash() and countRow() throw outside an open run,
    // deliberately, so that bytes can never reach a client without entering the digest.
    $recorder = new ExportRunRecorder;
    $recorder->begin($filters, bundleActor(), 'bundle fixture', 'json', $includeValues);

    $writer = new JsonBundleWriter(new RedactionPolicy($includeValues), $recorder);

    $writer->write(
        $emit,
        $filters,
        ['runId' => 'run-1', 'generatedAt' => '2026-08-17T00:00:00+00:00', 'valuesIncluded' => $includeValues],
        (new CoverageReporter)->report([]),
        $rows,
        [['user_id' => 'u1', 'role_key' => 'rooftop_admin', 'status' => 'active',
            'invited_by' => null, 'granted_at' => '2026-01-02T00:00:00+00:00',
            'has_permission_overrides' => false]],
        [],
    );

    $decoded = json_decode($buffer, true, 512, JSON_THROW_ON_ERROR);

    return [$buffer, $decoded];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function eventRow(array $overrides = []): array
{
    return array_merge([
        'id' => 'evt-1',
        'created_at' => '2026-06-15T12:00:00+00:00',
        'actor_id' => 'actor-1',
        'actor_type' => 'user',
        'action' => 'update',
        'procedure' => 'update',
        'resource_type' => 'inventory_vehicles',
        'resource_id' => 'veh-1',
        'trace_id' => 'trace-1',
        'before_json' => ['price' => 1, 'ssn' => 'x'],
        'after_json' => ['price' => 2, 'ssn' => 'y'],
    ], $overrides);
}

it('emits a single valid JSON document', function () {
    [$raw, $decoded] = bundle();

    expect($decoded)->toBeArray();
    expect($raw)->toStartWith('{');
    expect(trim($raw))->toEndWith('}');
});

it('leads with the header and the coverage section', function () {
    [, $d] = bundle();

    expect(array_slice(array_keys($d), 0, 2))->toBe(['header', 'coverage']);
    expect($d['header']['runId'])->toBe('run-1');
    // Five declared platform gaps as of Task 4 (auth trail, network origin, customers,
    // retention enforcement, impersonation). Asserted by count so that dropping one
    // silently from the artifact fails here.
    expect($d['coverage']['platformGaps'])->toHaveCount(5);
    expect($d['coverage']['notEvidenceable'])->not->toBeEmpty();
});

it('stamps the disclosure level, not just the boolean', function () {
    [, $d] = bundle();

    expect($d['header']['valueDisclosure'])
        ->toBe('changed_field_names_plus_reviewed_non_pii_allowlist');
    expect($d['header']['tenantId'])->toBe(PLUGIN_TEST_TENANT);
});

it('groups events under their control family', function () {
    [, $d] = bundle(false, [eventRow(), eventRow(['id' => 'evt-2', 'action' => 'delete'])]);

    $cm = collect($d['families'])->firstWhere('key', M::CHANGE_MANAGEMENT);
    $dr = collect($d['families'])->firstWhere('key', M::SECURE_DISPOSAL);

    expect($cm['events'])->toHaveCount(1);
    expect($dr['events'])->toHaveCount(1);
    expect($cm['events'][0]['resourceId'])->toBe('veh-1');
});

it('withholds values by default and never emits raw before/after payloads', function () {
    [$raw, $d] = bundle(false, [eventRow()]);

    $event = collect($d['families'])->firstWhere('key', M::CHANGE_MANAGEMENT)['events'][0];

    expect($event['changedFields'])->toEqualCanonicalizing(['price', 'ssn']);
    expect($event['values'])->toBe([]);
    expect($raw)->not->toContain('beforeJson');
    expect($raw)->not->toContain('before_json');
    expect($raw)->not->toContain('afterJson');
    expect($raw)->not->toContain('after_json');
    // The redacted artifact must not carry the sensitive value anywhere at all.
    expect($raw)->not->toContain('"y"');
});

it('stamps a full-value extract in the header and emits the values', function () {
    [, $d] = bundle(true, [eventRow()]);

    expect($d['header']['valuesIncluded'])->toBeTrue();
    expect($d['header']['valueDisclosure'])->toBe('all_field_values');

    $event = collect($d['families'])->firstWhere('key', M::CHANGE_MANAGEMENT)['events'][0];

    // Four keys, not two: RedactionPolicy::apply() reports absence separately from a
    // null value, because "the field was not present" and "the field was null" are
    // different facts in an evidence artifact.
    expect($event['values']['ssn'])->toBe([
        'before' => 'x',
        'after' => 'y',
        'before_absent' => false,
        'after_absent' => false,
    ]);
});

it('carries the memberships roster as the access-controls snapshot', function () {
    [, $d] = bundle();

    $ac = collect($d['families'])->firstWhere('key', M::ACCESS_CONTROLS);

    expect($ac['roster'])->toHaveCount(1);
    expect($ac['roster'][0]['role_key'])->toBe('rooftop_admin');
    expect($ac['count'])->toBe(1);
    // BOTH count and state. CoverageReporter always emits this family as
    // empty_source_present/0 because familyFor() can never populate it, and a count
    // beside that untouched state publishes "nothing happened" next to N role holders.
    expect($ac['state'])->toBe(CoverageReporter::STATE_POPULATED);
    expect($ac['events'])->toBe([]);
});

it('reports an empty roster as an empty source rather than as populated', function () {
    $buffer = '';
    $filters = bundleFilters();
    $recorder = new ExportRunRecorder;
    $recorder->begin($filters, bundleActor(), 'empty roster', 'json', false);

    (new JsonBundleWriter(new RedactionPolicy(false), $recorder))->write(
        function (string $c) use (&$buffer): void { $buffer .= $c; },
        $filters,
        [],
        (new CoverageReporter)->report([]),
        [],
        [],
        [],
    );

    $ac = collect(json_decode($buffer, true, 512, JSON_THROW_ON_ERROR)['families'])
        ->firstWhere('key', M::ACCESS_CONTROLS);

    expect($ac['count'])->toBe(0);
    expect($ac['state'])->toBe(CoverageReporter::STATE_EMPTY_SOURCE_PRESENT);
});

it('summarises activity monitoring per actor instead of listing events', function () {
    $buffer = '';
    $filters = bundleFilters();
    $recorder = new ExportRunRecorder;
    $recorder->begin($filters, bundleActor(), 'actor summary', 'json', false);

    (new JsonBundleWriter(new RedactionPolicy(false), $recorder))->write(
        function (string $c) use (&$buffer): void { $buffer .= $c; },
        $filters,
        [],
        (new CoverageReporter)->report([]),
        [],
        [],
        [
            ['actor_id' => 'a-quiet', 'resource_type' => 'inventory_vehicles', 'action' => 'update', 'total' => 2],
            ['actor_id' => 'a-busy', 'resource_type' => 'inventory_vehicles', 'action' => 'update', 'total' => 7],
            ['actor_id' => 'a-busy', 'resource_type' => 'inventory_vehicles', 'action' => 'delete', 'total' => 1],
        ],
    );

    $am = collect(json_decode($buffer, true, 512, JSON_THROW_ON_ERROR)['families'])
        ->firstWhere('key', M::ACTIVITY_MONITORING);

    expect($am['events'])->toBe([]);
    // Busiest actor first -- the row a reviewer reads before any other.
    expect($am['actorSummary'][0]['actorId'])->toBe('a-busy');
    expect($am['actorSummary'][0]['total'])->toBe(8);
    expect($am['actorSummary'][0]['breakdown'])->toHaveCount(2);
    expect($am['actorSummary'][1]['actorId'])->toBe('a-quiet');
});

it('counts every emitted row on the recorder', function () {
    // Exercises the writer/recorder seam end to end: begin() persists the row,
    // write() must call countRow() per event, and finish() must land that count
    // and a digest over exactly the bytes emitted.
    Event::fake([FeedEventRequested::class]);

    $recorder = new ExportRunRecorder;
    $filters = bundleFilters();

    $run = $recorder->begin($filters, bundleActor(), 'seam check', 'json', false);

    $buffer = '';
    (new JsonBundleWriter(new RedactionPolicy(false), $recorder))->write(
        function (string $c) use (&$buffer): void { $buffer .= $c; },
        $filters,
        [],
        (new CoverageReporter)->report([]),
        [eventRow(), eventRow(['id' => 'evt-2'])],
        [],
        [],
    );

    $recorder->finish();

    expect($run->refresh()->row_count)->toBe(2);
    expect($run->sha256)->toBe(hash('sha256', $buffer));
});

it('reads the live memberships roster and reports overrides as presence, not content', function () {
    $plain = pluginTestUser('rooftop_admin');
    $granted = pluginTestUser('department_manager', ['inventory.vehicle.delete' => true]);

    $roster = (new MembershipRosterReader)->roster('rooftop', PLUGIN_TEST_TENANT);

    $byUser = collect($roster)->keyBy('user_id');

    expect($byUser)->toHaveKey($plain->id);
    expect($byUser[$plain->id]['has_permission_overrides'])->toBeFalse();
    expect($byUser[$granted->id]['has_permission_overrides'])->toBeTrue();
    expect($byUser[$granted->id]['status'])->toBe('active');
    expect($byUser[$granted->id]['granted_at'])->not->toBeNull();

    // Presence only. The grant list is configuration detail and must not leave.
    expect(json_encode($roster, JSON_THROW_ON_ERROR))
        ->not->toContain('inventory.vehicle.delete');
    expect(array_keys($byUser[$granted->id]))->not->toContain('permission_overrides_json');
});

it('overwrites both the count and the state of access controls in the coverage preview', function () {
    // CoverageReporter cannot populate this family -- familyFor() never returns it --
    // so the service must overwrite BOTH fields or the preview publishes
    // "empty_source_present / 0" on a host that necessarily has role assignments.
    pluginTestUser('rooftop_admin');

    $report = (new ComplianceExportService(
        new AuditEventReader,
        new CoverageReporter,
        new MembershipRosterReader,
    ))->coverage(bundleFilters());

    $ac = collect($report['families'])->firstWhere('key', M::ACCESS_CONTROLS);

    expect($ac['count'])->toBeGreaterThan(0);
    expect($ac['state'])->toBe(CoverageReporter::STATE_POPULATED);
});
