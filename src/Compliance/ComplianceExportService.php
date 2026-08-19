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
        $report = $this->coverageReporter->report(
            $this->reader->aggregate($filters),
            null,
            // Passed, not omitted: without it a family the scope excluded reports
            // "the source is installed and nothing happened in range" instead of
            // "excluded by filter" -- a false negative in a legal document.
            $filters,
        );

        $roster = $this->rosterReader->roster($filters->tenantType, $filters->tenantId);

        // Keep the preview honest about the one family the aggregate cannot see.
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
        $recorder = new ExportRunRecorder;
        $run = $recorder->begin($filters, $actorId, $matter, 'json', $includeValues);

        $aggregate = $this->reader->aggregate($filters);
        $coverage = $this->coverageReporter->report($aggregate, null, $filters);
        $roster = $this->rosterReader->roster($filters->tenantType, $filters->tenantId);

        $writer = new JsonBundleWriter(new RedactionPolicy($includeValues), $recorder);

        $response = new StreamedResponse(function () use (
            $writer, $filters, $coverage, $roster, $aggregate, $recorder, $run
        ): void {
            $emit = static function (string $chunk): void {
                echo $chunk;
                flush();
            };

            try {
                $writer->write(
                    $emit,
                    $filters,
                    ['runId' => $run->id, 'generatedAt' => now()->toIso8601String()],
                    $coverage,
                    $this->rows($filters),
                    $roster,
                    $aggregate,
                );
                $recorder->finish();
            } catch (Throwable $e) {
                // Headers are long gone, so the status code cannot change. Terminate
                // the document with an explicit error key and mark the ledger row
                // failed -- a truncated artifact must announce itself.
                $recorder->fail();
                $emit(',"error":'.json_encode([
                    'message' => 'Export failed before completion; this artifact is incomplete.',
                    'runId' => $run->id,
                ], JSON_THROW_ON_ERROR).'}');

                report($e);
            } finally {
                // Safe because the recorder is terminal-guarded: a no-op after a
                // successful finish() and after fail(). It exists so a run can never be
                // stranded at 'running' -- the chain of custody must record that a bulk
                // extract was attempted even when it did not complete.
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
        $recorder = new ExportRunRecorder;
        $run = $recorder->begin($filters, $actorId, $matter, 'csv', $includeValues);

        $writer = new CsvWriter(new RedactionPolicy($includeValues), $recorder);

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
            'created_at' => $e->created_at?->toIso8601String(),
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
