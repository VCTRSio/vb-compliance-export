<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbComplianceExport\Compliance\AuditEventReader;
use Vctrs\Plugins\VbComplianceExport\Compliance\ComplianceExportService;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap as M;
use Vctrs\Plugins\VbComplianceExport\Compliance\CoverageReporter;
use Vctrs\Plugins\VbComplianceExport\Compliance\CsvWriter;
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
function csvActor(): string
{
    return '44444444-4444-4444-4444-444444444444';
}

/**
 * ExportRun extends PluginModel: BelongsToTenant stamps tenant_type/tenant_id from the
 * bound TenantContext on create, and ExportRunRecorder::begin() refuses a scope that is
 * not the active tenant.
 */
beforeEach(function () {
    pluginBindTenant(csvActor());
});

function csvFilters(): ExportFilters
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
 */
function csv(bool $includeValues, array $rows): string
{
    $buffer = '';

    // begin() is NOT optional: hash() and countRow() throw outside an open run,
    // deliberately, so bytes can never reach a client without entering the digest.
    $recorder = new ExportRunRecorder;
    $recorder->begin(csvFilters(), csvActor(), 'csv fixture', 'csv', $includeValues);

    (new CsvWriter(new RedactionPolicy($includeValues), $recorder))->write(
        function (string $c) use (&$buffer): void { $buffer .= $c; },
        $rows,
    );

    return $buffer;
}

/**
 * Parse the emitted file back the way a conforming reader would.
 *
 * fgetcsv on a stream rather than str_getcsv per line, because a legitimate value may
 * contain a newline and a line-splitting parser would report a corrupt grid that is not
 * there. The escape argument is '' -- PHP's proprietary backslash escaping is not part
 * of RFC 4180 and the writer does not emit it.
 *
 * @return array<int, array<int, string|null>>
 */
function csvParse(string $raw): array
{
    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $raw);
    rewind($fh);

    $rows = [];
    while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $rows[] = $row;
    }
    fclose($fh);

    return $rows;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function csvRow(array $overrides = []): array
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

it('constructs the CSV writer before opening a ledger row', function () {
    // A promoted-property constructor cannot throw, so nothing behavioural asserts this
    // ordering — yet a refactor hoisting begin() above the writer construction would
    // orphan a permanent 'running' ledger row the moment a throwing constructor lands.
    // Asserted on source order, which is the only thing that can fail here today.
    $src = file_get_contents(
        (new ReflectionClass(ComplianceExportService::class))->getFileName(),
    );
    $body = substr($src, strpos($src, 'function streamCsv'));
    $body = substr($body, 0, strpos($body, 'return $response;'));

    expect(strpos($body, 'new CsvWriter'))->toBeLessThan(strpos($body, '->begin('));
});

it('starts with the header row and no leading comment', function () {
    $out = csv(false, []);

    // A leading # note would offset the columns in a spreadsheet, which is the CSV's
    // only reason to exist. Caveats live in the UI and README instead.
    expect($out)->not->toStartWith('#');
    // The BOM leads the file: every citation cell carries a literal section sign, and
    // without it Excel on Windows renders mojibake on every row.
    expect($out)->toStartWith("\xEF\xBB\xBF");
    expect(strtok(substr($out, 3), "\n"))->toBe(implode(',', CsvWriter::HEADERS));
});

it('emits one row per event tagged with its control family', function () {
    $out = csv(false, [csvRow(), csvRow(['id' => 'evt-2', 'action' => 'delete'])]);
    $parsed = csvParse($out);

    expect($parsed)->toHaveCount(3);
    expect($parsed[1][array_search('control_family', CsvWriter::HEADERS, true)])
        ->toBe(M::CHANGE_MANAGEMENT);
    expect($parsed[2][array_search('control_family', CsvWriter::HEADERS, true)])
        ->toBe(M::SECURE_DISPOSAL);
});

it('lists changed field names and withholds values by default', function () {
    $out = csv(false, [csvRow()]);

    expect($out)->toContain('price ssn');
    expect($out)->not->toContain('"y"');
    // Neither the raw payload key nor the withheld value has any representation.
    expect($out)->not->toContain('before_json');
    expect($out)->not->toContain('after_json');
});

it('includes values when the values permission is held', function () {
    $out = csv(true, [csvRow()]);

    expect($out)->toContain('ssn');
    expect($out)->toContain('y');
    expect($out)->toContain('ssn: x -> y');
});

it('quotes and escapes a value containing a comma or quote', function () {
    $out = csv(true, [csvRow([
        'before_json' => ['status' => 'a,b'],
        'after_json' => ['status' => 'say "hi"'],
    ])]);

    expect($out)->toContain('""hi""');
    expect(str_contains($out, '"'))->toBeTrue();

    $parsed = csvParse($out);
    expect($parsed)->toHaveCount(2);
    expect($parsed[1][array_search('values', CsvWriter::HEADERS, true)])
        ->toBe('status: a,b -> say "hi"');
});

it('keeps every row on the grid under values that attack the format', function () {
    // A compliance export must survive a value containing a delimiter, a quote, a
    // newline, a trailing backslash or a control character without corrupting the grid.
    // The trailing backslash is the one that matters most: under PHP's default
    // proprietary escape, fputcsv emits `"ends\"` -- the closing quote is escaped away
    // and the row swallows the rest of the line.
    $hostile = [
        'comma' => 'a,b',
        'quote' => 'say "hi"',
        'both' => 'a,"b",c',
        'newline' => "line1\nline2",
        'crlf' => "line1\r\nline2",
        'trailing-backslash' => 'ends\\',
        'backslash-quote' => 'a\\"b',
        'formula' => '=1+1',
        'nul' => "a\0b",
        'tab' => "a\tb",
        'bad-utf8' => "caf\xE9",
    ];

    $rows = [];
    foreach ($hostile as $label => $value) {
        $rows[] = csvRow([
            'id' => 'evt-'.$label,
            'resource_id' => $value,
            'before_json' => ['status' => 'before'],
            'after_json' => ['status' => $value],
        ]);
    }

    $out = csv(true, $rows);
    $parsed = csvParse($out);

    expect($parsed)->toHaveCount(count($hostile) + 1);

    $width = count(CsvWriter::HEADERS);
    $resourceIdAt = array_search('resource_id', CsvWriter::HEADERS, true);
    $valuesAt = array_search('values', CsvWriter::HEADERS, true);

    foreach (array_values($hostile) as $i => $value) {
        $row = $parsed[$i + 1];

        // Identical column count on every row: nothing escaped its cell.
        expect($row)->toHaveCount($width);
        expect($row[$resourceIdAt])->toBe($value);
        expect($row[$valuesAt])->toBe('status: before -> '.$value);
    }
});

it('derives the control family exactly as the JSON bundle does', function () {
    // If the CSV and the JSON classify the same event differently, the two files handed
    // to a regulator disagree about what a row evidences.
    $rows = [
        csvRow(['id' => 'a', 'action' => 'create', 'before_json' => null]),
        csvRow(['id' => 'b', 'action' => 'update']),
        csvRow(['id' => 'c', 'action' => 'delete', 'after_json' => null]),
        csvRow(['id' => 'd', 'action' => 'read']),
        csvRow(['id' => 'e', 'action' => 'not-a-verb']),
        csvRow(['id' => 'f', 'resource_type' => 'training_modules']),
        csvRow(['id' => 'g', 'resource_type' => 'vendor_credentials']),
        // Soft removal by state transition -- the platform's PRIMARY removal path
        // audits as action='update'.
        csvRow([
            'id' => 'h',
            'before_json' => ['deleted_at' => null],
            'after_json' => ['deleted_at' => '2026-06-15 12:00:00'],
        ]),
        // Soft removal by procedure tag only.
        csvRow(['id' => 'i', 'procedure' => 'vendor.admin.softDelete']),
    ];

    $fromCsv = [];
    $familyAt = array_search('control_family', CsvWriter::HEADERS, true);
    foreach (array_slice(csvParse(csv(false, $rows)), 1) as $row) {
        $fromCsv[] = $row[$familyAt];
    }

    $buffer = '';
    $filters = csvFilters();
    $recorder = new ExportRunRecorder;
    $recorder->begin($filters, csvActor(), 'family agreement', 'json', false);
    (new JsonBundleWriter(new RedactionPolicy(false), $recorder))->write(
        function (string $c) use (&$buffer): void { $buffer .= $c; },
        $filters,
        [],
        (new CoverageReporter)->report([]),
        $rows,
        [],
        [],
    );
    $fromJson = array_column(
        json_decode($buffer, true, 512, JSON_THROW_ON_ERROR)['events'],
        'controlFamily',
    );

    expect($fromCsv)->toBe($fromJson);
    // …and that agreement is on real classification, not on everything collapsing to
    // one family.
    // Every family familyFor() can return: change management, secure disposal,
    // sensitive-data access, unclassified, personnel training, service-provider
    // oversight, record removal.
    expect(array_values(array_unique($fromCsv)))->toEqualCanonicalizing(M::rowFamilies());
});

it('counts each row on the recorder', function () {
    Event::fake([FeedEventRequested::class]);

    $recorder = new ExportRunRecorder;
    $run = $recorder->begin(csvFilters(), csvActor(), 'row count', 'csv', false);

    $buffer = '';
    (new CsvWriter(new RedactionPolicy(false), $recorder))->write(
        function (string $c) use (&$buffer): void { $buffer .= $c; },
        [csvRow(), csvRow(['id' => 'evt-2'])],
    );
    $recorder->finish();

    expect(substr_count(trim($buffer), "\n"))->toBe(2); // header + 2 rows => 2 newlines
    // The header is bytes, not evidence: the ledger counts EVENTS.
    expect($run->refresh()->row_count)->toBe(2);
    expect($run->sha256)->toBe(hash('sha256', $buffer));
});

it('records a streamed CSV run and digests exactly the bytes sent', function () {
    // Replaces the Task 7 placeholder that asserted streamCsv() blew up because
    // CsvWriter did not exist yet. The invariant it guarded -- the writer is
    // constructed BEFORE begin(), so a construction failure cannot orphan a 'running'
    // ledger row -- is now exercised on the live path instead.
    Event::fake([FeedEventRequested::class]);

    $response = (new ComplianceExportService(
        new AuditEventReader,
        new CoverageReporter,
        new MembershipRosterReader,
    ))->streamCsv(csvFilters(), csvActor(), 'regulator request 2026-08', false);

    $runId = $response->headers->get('X-Compliance-Export-Run');

    ob_start();
    $response->sendContent();
    $raw = (string) ob_get_clean();

    $run = ExportRun::query()->findOrFail($runId);

    expect($response->headers->get('Content-Type'))->toBe('text/csv');
    expect($run->format)->toBe('csv');
    expect($run->status)->toBe(ExportRunRecorder::STATUS_COMPLETED);
    expect($run->sha256)->toBe(hash('sha256', $raw));
    expect($raw)->toStartWith("\xEF\xBB\xBF");
    expect(strtok(substr($raw, 3), "\n"))->toBe(implode(',', CsvWriter::HEADERS));
    // No stray output -- a deprecation notice or warning rendered into the stream would
    // corrupt the grid AND be certified by the digest.
    expect(csvParse($raw)[0])->toHaveCount(count(CsvWriter::HEADERS));
});
