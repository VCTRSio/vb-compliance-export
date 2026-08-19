<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportRunRecorder;
use Vctrs\Plugins\VbComplianceExport\Models\ExportRun;

require_once __DIR__.'/../bootstrap.php';

/**
 * The ledger row's actor_id is `uuid` in the migration, not a string, so the
 * fixture actor has to be a real UUID -- a readable slug like 'actor-1' does not
 * fail an assertion, it fails the INSERT with a Postgres cast error.
 */
function recorderActor(): string
{
    return '22222222-2222-2222-2222-222222222222';
}

/**
 * ExportRun extends PluginModel, so BelongsToTenant stamps tenant_type/tenant_id
 * from the bound TenantContext on create, TenantScope filters every read by it,
 * and the recorder's feed event reads traceId() off it. Both columns are NOT NULL,
 * so without a bound context every test here would fail at the INSERT rather than
 * at the behaviour it is meant to describe.
 */
beforeEach(function () {
    pluginBindTenant(recorderActor());
});

function recorderFilters(): ExportFilters
{
    return new ExportFilters(
        'rooftop',
        PLUGIN_TEST_TENANT,
        \Carbon\Carbon::parse('2026-01-01 00:00:00'),
        \Carbon\Carbon::parse('2026-12-31 23:59:59'),
    );
}

it('writes a running ledger row before any byte is streamed', function () {
    $r = new ExportRunRecorder;

    $run = $r->begin(recorderFilters(), recorderActor(), 'FTC annual review', 'json', false);

    expect($run->status)->toBe(ExportRunRecorder::STATUS_RUNNING);
    expect($run->sha256)->toBeNull();
    expect($run->row_count)->toBeNull();
    expect(ExportRun::query()->find($run->id))->not->toBeNull();
});

it('records the matter, format and values flag for the regulator', function () {
    $run = (new ExportRunRecorder)
        ->begin(recorderFilters(), recorderActor(), 'State AG request 2026-114', 'csv', true);

    expect($run->matter)->toBe('State AG request 2026-114');
    expect($run->format)->toBe('csv');
    expect($run->values_included)->toBeTrue();
    expect($run->filters_json['from'])->toContain('2026-01-01');
});

it('writes the digest and row count on finish', function () {
    Event::fake([FeedEventRequested::class]);
    $r = new ExportRunRecorder;
    $run = $r->begin(recorderFilters(), recorderActor(), 'matter', 'json', false);

    $r->hash('hello ');
    $r->hash('world');
    $r->countRow();
    $r->countRow();
    $r->finish();

    $run->refresh();
    expect($run->status)->toBe(ExportRunRecorder::STATUS_COMPLETED);
    expect($run->row_count)->toBe(2);
    expect($run->sha256)->toBe(hash('sha256', 'hello world'));
});

it('dispatches a feed event so a bulk extract is not invisible to other admins', function () {
    Event::fake([FeedEventRequested::class]);
    $r = new ExportRunRecorder;
    $r->begin(recorderFilters(), recorderActor(), 'matter', 'json', true);
    $r->finish();

    Event::assertDispatched(FeedEventRequested::class, function (FeedEventRequested $e): bool {
        return $e->pluginNamespace === 'vb-compliance-export'
            && $e->sourceType === 'vb_compliance_export_run'
            && str_contains($e->summary, 'matter');
    });
});

it('ignores fail() after a successful finish, so a finally block cannot invert it', function () {
    // The natural disconnect handler is try { ...; finish(); } finally { fail(ABORTED); }.
    // Without a terminal guard that marks EVERY successful export aborted, with the
    // correct digest still attached -- chain of custody inverted.
    Event::fake([FeedEventRequested::class]);
    $r = new ExportRunRecorder;
    $run = $r->begin(recorderFilters(), recorderActor(), 'matter', 'json', false);

    $r->hash('bytes');
    $r->countRow();
    $r->finish();
    $r->fail(ExportRunRecorder::STATUS_ABORTED);

    $run->refresh();
    expect($run->status)->toBe(ExportRunRecorder::STATUS_COMPLETED);
    expect($run->sha256)->toBe(hash('sha256', 'bytes'));
    expect($run->row_count)->toBe(1);
    expect($r->isFinished())->toBeTrue();
});

it('does not resurrect a failed run as certified', function () {
    $r = new ExportRunRecorder;
    $run = $r->begin(recorderFilters(), recorderActor(), 'matter', 'json', false);

    $r->fail();
    $r->finish();

    expect($run->refresh()->status)->toBe(ExportRunRecorder::STATUS_FAILED);
    expect($run->sha256)->toBeNull();
});

it('does not throw when finish is called twice', function () {
    // A second hash_final() on a finalised context is a TypeError -- thrown after the
    // headers have gone out, inside the streamed response.
    Event::fake([FeedEventRequested::class]);
    $r = new ExportRunRecorder;
    $r->begin(recorderFilters(), recorderActor(), 'matter', 'json', false);
    $r->finish();

    expect(fn () => $r->finish())->not->toThrow(Throwable::class);
    Event::assertDispatchedTimes(FeedEventRequested::class, 1);
});

it('requires a stated purpose before any byte streams', function () {
    $r = new ExportRunRecorder;

    foreach (['', '   ', str_repeat('x', 256)] as $bad) {
        expect(fn () => $r->begin(recorderFilters(), recorderActor(), $bad, 'json', false))
            ->toThrow(InvalidArgumentException::class);
    }

    // Rejected before the INSERT, so a refused export leaves no half-formed
    // chain-of-custody row behind to be explained away later.
    expect(ExportRun::query()->count())->toBe(0);
});

it('trims the stated purpose it files', function () {
    $run = (new ExportRunRecorder)
        ->begin(recorderFilters(), recorderActor(), "  FTC annual review \n", 'json', false);

    expect($run->matter)->toBe('FTC annual review');
});

it('refuses to record an export scoped to a tenant other than the active one', function () {
    // The tenant columns are stamped from the ambient context and are deliberately
    // not fillable, and ExportFilters::toArray() omits tenant identity -- so a
    // divergent scope would file the evidence under the wrong tenant with the real
    // one unrecoverable from the record.
    $other = new ExportFilters(
        'rooftop',
        '99999999-9999-9999-9999-999999999999',
        \Carbon\Carbon::parse('2026-01-01 00:00:00'),
        \Carbon\Carbon::parse('2026-12-31 23:59:59'),
    );

    expect(fn () => (new ExportRunRecorder)->begin($other, recorderActor(), 'm', 'json', false))
        ->toThrow(InvalidArgumentException::class);

    expect(ExportRun::query()->count())->toBe(0);
});

it('refuses to hash bytes outside an open run', function () {
    $r = new ExportRunRecorder;

    expect(fn () => $r->hash('bytes'))->toThrow(LogicException::class);
    expect(fn () => $r->countRow())->toThrow(LogicException::class);
});

it('leaves an aborted run recorded rather than vanishing', function () {
    $r = new ExportRunRecorder;
    $run = $r->begin(recorderFilters(), recorderActor(), 'matter', 'json', false);

    // No finish() -- the client disconnected mid-stream.
    $r->fail();

    expect($run->refresh()->status)->toBe(ExportRunRecorder::STATUS_FAILED);
});

it('is a no-op when finished without ever having begun', function () {
    $r = new ExportRunRecorder;

    $r->finish();

    expect($r->run())->toBeNull();
    expect(ExportRun::query()->count())->toBe(0);
});
