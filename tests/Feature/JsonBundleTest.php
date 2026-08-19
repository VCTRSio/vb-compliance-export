<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use App\Models\Membership;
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
use Vctrs\Plugins\VbComplianceExport\Models\ExportRun;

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

    // A reader must meet the caveats before the evidence, and a header already on the
    // wire is what lets a failed stream close into a document that still parses.
    expect(array_keys($d))->toBe([
        'header', 'coverage', 'events', 'accessControlRoster', 'activitySummary', 'complete',
    ]);
    expect($d['complete'])->toBeTrue();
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

it('stamps every event with its control family', function () {
    // The artifact is a FLAT stream -- grouping would force the whole result set into
    // memory before the first byte. The grouping stays legible via this field plus the
    // coverage section, which carries each family's label, citation, state and count.
    [, $d] = bundle(false, [eventRow(), eventRow(['id' => 'evt-2', 'action' => 'delete'])]);

    expect($d['events'])->toHaveCount(2);
    expect(collect($d['events'])->pluck('controlFamily')->all())
        ->toEqualCanonicalizing([M::CHANGE_MANAGEMENT, M::SECURE_DISPOSAL]);
    expect($d['events'][0]['resourceId'])->toBe('veh-1');
});

it('does not append a second closing object when finish fails after a complete write', function () {
    // finish() runs inside the caller's try. A throw from IT would otherwise make
    // abort() append `,"complete":false,...}` after `,"complete":true}` — the exact
    // unparseable body the abort mechanism exists to prevent.
    $buffer = '';
    $emit = function (string $c) use (&$buffer): void { $buffer .= $c; };

    $recorder = new ExportRunRecorder;
    $writer = new JsonBundleWriter(new RedactionPolicy(false), $recorder);
    $filters = bundleFilters();
    $recorder->begin($filters, recorderActor(), 'matter', 'json', false);

    $writer->write($emit, $filters, [], (new CoverageReporter)->report([]), [eventRow()], [], []);
    $writer->abort($emit, 'run-1', 'finish blew up');

    $decoded = json_decode($buffer, true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['complete'])->toBeTrue();
    expect($decoded)->not->toHaveKey('error');
});

it('never leaves a digest on a failed run', function () {
    // If finish()'s UPDATE throws, sha256 is still dirty on the instance and a plain
    // update() would flush it alongside status='failed' — certifying bytes the client
    // never fully received.
    $recorder = new ExportRunRecorder;
    $run = $recorder->begin(bundleFilters(), recorderActor(), 'matter', 'json', false);

    $recorder->hash('some bytes');
    $run->sha256 = 'a-digest-that-must-not-survive';
    $recorder->fail();

    expect($run->refresh()->sha256)->toBeNull();
    expect($run->status)->toBe(ExportRunRecorder::STATUS_FAILED);
});

it('reports an empty roster as an empty source, not as populated', function () {
    // A regression flipping this ternary would publish "count 0 / populated" under
    // 314.4(c)(1) on a tenant with no memberships, and the suite would stay green.
    Membership::query()->delete();

    $report = app(ComplianceExportService::class)->coverage(bundleFilters());
    $ac = collect($report['families'])->firstWhere('key', M::ACCESS_CONTROLS);

    expect($ac['count'])->toBe(0);
    expect($ac['state'])->toBe(CoverageReporter::STATE_EMPTY_SOURCE_PRESENT);
});

it('closes a failed stream into a document that still parses', function () {
    // An unparseable body is indistinguishable from a truncation in transit, and in a
    // discovery dispute that difference matters.
    $buffer = '';
    $emit = function (string $c) use (&$buffer): void { $buffer .= $c; };

    $filters = bundleFilters();
    $recorder = new ExportRunRecorder;
    $recorder->begin($filters, bundleActor(), 'aborted stream', 'json', false);

    $writer = new JsonBundleWriter(new RedactionPolicy(false), $recorder);

    $rows = (function () { yield eventRow(); throw new RuntimeException('connection lost'); })();

    try {
        $writer->write($emit, $filters, [], (new CoverageReporter)->report([]), $rows, [], []);
        throw new LogicException('the generator was expected to throw');
    } catch (RuntimeException) {
        $writer->abort($emit, 'run-1', 'Export failed before completion; this artifact is incomplete.');
    }

    $decoded = json_decode($buffer, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['complete'])->toBeFalse();
    expect($decoded['error']['runId'])->toBe('run-1');
    expect($decoded)->toHaveKey('header');
    expect($decoded)->toHaveKey('coverage');
    // The rows that did make it to the client are still in the document.
    expect($decoded['events'])->toHaveCount(1);
});

it('keeps the aborted bytes out of the digest', function () {
    // abort() writes through $emit and NOT through the hashing $out: those bytes are
    // not evidence, and the ledger keeps a null digest on this path.
    $buffer = '';
    $emit = function (string $c) use (&$buffer): void { $buffer .= $c; };

    $filters = bundleFilters();
    $recorder = new ExportRunRecorder;
    $run = $recorder->begin($filters, bundleActor(), 'digest on abort', 'json', false);

    $writer = new JsonBundleWriter(new RedactionPolicy(false), $recorder);
    $rows = (function () { yield eventRow(); throw new RuntimeException('connection lost'); })();

    try {
        $writer->write($emit, $filters, [], (new CoverageReporter)->report([]), $rows, [], []);
    } catch (RuntimeException) {
        $recorder->fail();
        $writer->abort($emit, $run->id, 'Export failed before completion; this artifact is incomplete.');
    }

    expect($run->refresh()->sha256)->toBeNull();
    expect($run->status)->toBe(ExportRunRecorder::STATUS_FAILED);
});

it('withholds values by default and never emits raw before/after payloads', function () {
    [$raw, $d] = bundle(false, [eventRow()]);

    $event = $d['events'][0];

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

    $event = $d['events'][0];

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

    // A top-level key rather than a nested family section: access controls is a
    // point-in-time roster, never an event list.
    expect($d['accessControlRoster'])->toHaveCount(1);
    expect($d['accessControlRoster'][0]['role_key'])->toBe('rooftop_admin');
});

it('summarises activity per actor instead of listing its events twice', function () {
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

    $summary = json_decode($buffer, true, 512, JSON_THROW_ON_ERROR)['activitySummary'];

    // Busiest actor first -- the row a reviewer reads before any other.
    expect($summary[0]['actorId'])->toBe('a-busy');
    expect($summary[0]['total'])->toBe(8);
    expect($summary[0]['breakdown'])->toHaveCount(2);
    expect($summary[1]['actorId'])->toBe('a-quiet');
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

it('makes the streamed artifact agree with itself about access controls', function () {
    // The regression this exists for: streamJson() used to call the reporter directly
    // instead of the service's coverage assembly, so the SAME document said
    // "count N, populated" in the families listing and "count 0, empty_source_present"
    // in the coverage block -- under 314.4(c)(1), and the coverage block is what a
    // regulator reads first.
    Event::fake([FeedEventRequested::class]);
    pluginTestUser('rooftop_admin');

    $response = (new ComplianceExportService(
        new AuditEventReader,
        new CoverageReporter,
        new MembershipRosterReader,
    ))->streamJson(bundleFilters(), bundleActor(), 'regulator request 2026-08', false);

    ob_start();
    $response->sendContent();
    $raw = (string) ob_get_clean();

    $d = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

    expect(array_keys($d))->toBe([
        'header', 'coverage', 'events', 'accessControlRoster', 'activitySummary', 'complete',
    ]);
    expect($d['complete'])->toBeTrue();
    // The artifact states its own stated purpose, rather than leaving it recoverable
    // only by joining runId back to the ledger.
    expect($d['header']['matter'])->toBe('regulator request 2026-08');

    $ac = collect($d['coverage']['families'])->firstWhere('key', M::ACCESS_CONTROLS);

    expect(count($d['accessControlRoster']))->toBeGreaterThan(0);
    expect($ac['count'])->toBe(count($d['accessControlRoster']));
    expect($ac['state'])->toBe(CoverageReporter::STATE_POPULATED);
});

it('records the run and its digest over exactly the streamed bytes', function () {
    Event::fake([FeedEventRequested::class]);

    $response = (new ComplianceExportService(
        new AuditEventReader,
        new CoverageReporter,
        new MembershipRosterReader,
    ))->streamJson(bundleFilters(), bundleActor(), 'digest check', false);

    $runId = $response->headers->get('X-Compliance-Export-Run');

    ob_start();
    $response->sendContent();
    $raw = (string) ob_get_clean();

    $run = ExportRun::query()->findOrFail($runId);

    expect($run->status)->toBe(ExportRunRecorder::STATUS_COMPLETED);
    expect($run->sha256)->toBe(hash('sha256', $raw));
});

it('does not open a ledger row for a CSV export it cannot construct a writer for', function () {
    // CsvWriter arrives in Task 8. Until then streamCsv() must fail BEFORE begin(),
    // or every call leaves a permanent orphan row at 'running' for an export that
    // never emitted a byte.
    $before = ExportRun::query()->count();

    expect(fn () => (new ComplianceExportService(
        new AuditEventReader,
        new CoverageReporter,
        new MembershipRosterReader,
    ))->streamCsv(bundleFilters(), bundleActor(), 'csv orphan check', false))
        ->toThrow(Error::class);

    expect(ExportRun::query()->count())->toBe($before);
});
