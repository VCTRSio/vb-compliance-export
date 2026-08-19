<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Orchestration: reader -> map -> redaction -> formatter -> recorder.
 *
 * This file deliberately does NOT import App\Models\AuditEvent. rowToArray() takes
 * `object` so that AuditEventReader remains the single grep-provable importer of the
 * core model, keeping the future AuditDirectory retrofit a one-file change. Do not add
 * a typehint here for convenience.
 */
final class ComplianceExportService
{
    public function __construct(
        private readonly AuditEventReader $reader,
        private readonly CoverageReporter $coverageReporter,
        private readonly MembershipRosterReader $rosterReader,
    ) {}

    /** @return array<string, mixed> */
    public function coverage(ExportFilters $filters): array
    {
        return $this->coverageFor(
            $filters,
            $this->reader->aggregate($filters),
            $this->rosterReader->roster($filters->tenantType, $filters->tenantId),
        );
    }

    /**
     * Distinct filter options for the UI's selects.
     *
     * Delegated rather than reached for directly by the controller: AuditEventReader
     * is the plugin's only read seam onto audit_events, and keeping the controller on
     * this side of the service is what keeps that true.
     *
     * @return array{actions: array<int, string>, resourceTypes: array<int, string>, actorIds: array<int, string>}
     */
    public function facets(ExportFilters $filters): array
    {
        return $this->reader->facets($filters);
    }

    /**
     * The ONLY place the coverage report is assembled.
     *
     * Both the preview endpoint and the streamed artifact go through here. An earlier
     * revision had streamJson() call the reporter directly, so the access-controls
     * overwrite reached the artifact's families listing but not its coverage block --
     * the same document then said "count 3, populated" in one section and "count 0,
     * the source is installed and nothing happened" in the other, under 314.4(c)(1).
     * The coverage block is the part a regulator reads first.
     *
     * @param  array<int, array<string, mixed>>  $aggregate
     * @param  array<int, array<string, mixed>>  $roster
     * @return array<string, mixed>
     */
    private function coverageFor(ExportFilters $filters, array $aggregate, array $roster): array
    {
        $report = $this->coverageReporter->report(
            $aggregate,
            null,
            // Passed, not omitted: without it a family the scope excluded reports
            // "the source is installed and nothing happened in range" instead of
            // "excluded by filter" -- a false negative in a legal document.
            $filters,
        );

        // Keep the report honest about the one family the aggregate cannot see.
        // BOTH count and state must be overwritten: a count with the untouched
        // empty_source_present state is a self-contradicting row, and leaving both
        // untouched publishes "Access controls - 0" on a host that necessarily has
        // role assignments.
        foreach ($report['families'] as $i => $family) {
            if ($family['key'] === ControlFamilyMap::ACCESS_CONTROLS) {
                $report['families'][$i]['count'] = count($roster);
                $report['families'][$i]['state'] = $roster === []
                    ? CoverageReporter::STATE_EMPTY_SOURCE_PRESENT
                    : CoverageReporter::STATE_POPULATED;
            }
        }

        return $report;
    }

    public function streamJson(
        ExportFilters $filters,
        string $actorId,
        string $matter,
        bool $includeValues,
    ): StreamedResponse {
        // begin() BEFORE the StreamedResponse, never inside its callback: it can throw
        // (blank matter, divergent tenant, already begun), and inside the callback that
        // would surface after the headers are out instead of as a clean 4xx.
        //
        // The writer is constructed BEFORE begin() so that a failure to build it cannot
        // leave a permanent orphan ledger row at 'running' for an export that never
        // emitted a byte.
        $recorder = new ExportRunRecorder;
        $writer = new JsonBundleWriter(new RedactionPolicy($includeValues), $recorder);

        // Every query that can fault runs BEFORE begin() opens the ledger row. A
        // malformed filter reaching Postgres (a non-uuid actor id, say) would otherwise
        // throw with the row already inserted, stranding a permanent chain-of-custody
        // entry at 'running' for an export that emitted nothing -- and no reaper for
        // stale running rows exists.
        $aggregate = $this->reader->aggregate($filters);
        $roster = $this->rosterReader->roster($filters->tenantType, $filters->tenantId);

        // Through coverageFor(), so the artifact's coverage block carries the same
        // access-controls overwrite the preview does. Calling the reporter directly
        // here is what made one document contradict itself.
        $coverage = $this->coverageFor($filters, $aggregate, $roster);

        // begin() LAST of everything that can fault. Nothing between here and the
        // StreamedResponse touches the database or throws, so "a ledger row implies an
        // export was actually attempted" is total rather than contingent on
        // CoverageReporter staying free of queries.
        $run = $recorder->begin($filters, $actorId, $matter, 'json', $includeValues);

        $response = new StreamedResponse(function () use (
            $writer, $filters, $coverage, $roster, $aggregate, $recorder, $run, $matter
        ): void {
            $emit = static function (string $chunk): void {
                echo $chunk;
                flush();
            };

            try {
                $writer->write(
                    $emit,
                    $filters,
                    [
                        'runId' => $run->id,
                        // The document of record states its own stated purpose. Without
                        // this it was recoverable only by joining runId to the ledger.
                        'matter' => $matter,
                        'generatedAt' => now()->toIso8601String(),
                    ],
                    $coverage,
                    $this->rows($filters),
                    $roster,
                    $aggregate,
                );
                $recorder->finish();
            } catch (Throwable $e) {
                // Headers are long gone, so the status code cannot change. Close the
                // document so it still PARSES and says so about itself: a consumer must
                // be able to tell "the platform reported a failed extract" from "the
                // file was corrupted in transit".
                $recorder->fail();
                $writer->abort(
                    $emit,
                    $run->id,
                    'Export failed before completion; this artifact is incomplete.',
                );

                report($e);
            } finally {
                // Best effort for a client disconnect, and safe because the recorder is
                // terminal-guarded: a no-op after a successful finish() and after
                // fail(). It exists so a run can never be stranded at 'running' -- the
                // chain of custody must record that a bulk extract was attempted even
                // when it did not complete.
                //
                // HONEST LIMIT: with ignore_user_abort at its default, PHP terminates
                // the request at the next write on a real socket abort, so this finally
                // may not run at all. A reaper for stale 'running' rows is the real
                // fix and belongs in a later round.
                $recorder->fail(ExportRunRecorder::STATUS_ABORTED);
            }
        });

        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set(
            'Content-Disposition',
            'attachment; filename="'.$this->filename($filters, 'json').'"',
        );
        $response->headers->set('X-Compliance-Export-Run', $run->id);

        return $response;
    }

    public function streamCsv(
        ExportFilters $filters,
        string $actorId,
        string $matter,
        bool $includeValues,
    ): StreamedResponse {
        // Construct the writer BEFORE begin(). Otherwise a failure here (a missing
        // class, a bad policy) inserts the ledger row and then fatals, leaving a
        // permanent orphan row at 'running' for an export that never emitted a byte.
        $recorder = new ExportRunRecorder;
        $writer = new CsvWriter(new RedactionPolicy($includeValues), $recorder);

        $run = $recorder->begin($filters, $actorId, $matter, 'csv', $includeValues);

        $response = new StreamedResponse(function () use ($writer, $filters, $recorder): void {
            $emit = static function (string $chunk): void {
                echo $chunk;
                flush();
            };

            try {
                $writer->write($emit, $this->rows($filters));
                $recorder->finish();
            } catch (Throwable $e) {
                $recorder->fail();
                $emit("#ERROR,export failed before completion; this file is incomplete\n");
                report($e);
            } finally {
                // Same best-effort disconnect record, and the same honest limit, as
                // streamJson() -- see the note there.
                $recorder->fail(ExportRunRecorder::STATUS_ABORTED);
            }
        });

        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set(
            'Content-Disposition',
            'attachment; filename="'.$this->filename($filters, 'csv').'"',
        );
        $response->headers->set('X-Compliance-Export-Run', $run->id);

        return $response;
    }

    /**
     * Normalise the reader's models into plain arrays so the formatters never touch an
     * Eloquent model -- that is what keeps the core-model surface inside
     * AuditEventReader.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function rows(ExportFilters $filters): \Generator
    {
        foreach ($this->reader->stream($filters) as $event) {
            yield $this->rowToArray($event);
        }
    }

    /**
     * @param  object  $e  an App\Models\AuditEvent, typed loosely on purpose -- see the
     *                     class docblock's note on the sole-import contract.
     * @return array<string, mixed>
     */
    private function rowToArray(object $e): array
    {
        return [
            'id' => $e->id,
            // Microseconds preserved. toIso8601String() truncates to the second, so two
            // events 800ms apart exported identically and a reviewer sorting by
            // occurred_at could not order them -- after the keyset cursor fought to keep
            // that precision internally.
            'created_at' => $e->created_at?->format('Y-m-d\TH:i:s.uP'),
            'actor_id' => $e->actor_id,
            'actor_type' => $e->actor_type,
            'action' => $e->action,
            'procedure' => $e->procedure,
            'resource_type' => $e->resource_type,
            'resource_id' => $e->resource_id,
            'trace_id' => $e->trace_id,
            'before_json' => $e->before_json,
            'after_json' => $e->after_json,
        ];
    }

    private function filename(ExportFilters $filters, string $ext): string
    {
        return sprintf(
            'compliance-export-%s-to-%s.%s',
            $filters->from->format('Ymd'),
            $filters->to->format('Ymd'),
            $ext,
        );
    }
}
