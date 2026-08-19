<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

/**
 * Writes the artifact of record as ONE valid JSON document, incrementally.
 *
 * Hand-assembled rather than json_encode()d in one shot because a multi-year range
 * must never be buffered in memory. Every fragment goes through emit(), which also
 * feeds the digest, so the hash covers exactly the bytes the client received -- not a
 * re-serialisation of them.
 *
 * Section order is header, coverage, families -- coverage sits near the top where a
 * reader meets the caveats BEFORE the evidence, which is the entire point of the
 * declared-gaps framing. That is affordable because per-family counts come from a
 * cheap aggregate query rather than from the scan.
 */
final class JsonBundleWriter
{
    public function __construct(
        private readonly RedactionPolicy $redaction,
        private readonly ExportRunRecorder $recorder,
    ) {}

    /**
     * @param  callable(string): void  $emit
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $coverage
     * @param  iterable<array<string, mixed>>  $rows      normalised event arrays
     * @param  array<int, array<string, mixed>>  $roster
     * @param  array<int, array{actor_id: string|null, resource_type: string|null, action: string, total: int}>  $aggregate
     */
    public function write(
        callable $emit,
        ExportFilters $filters,
        array $header,
        array $coverage,
        iterable $rows,
        array $roster,
        array $aggregate,
    ): void {
        $out = function (string $chunk) use ($emit): void {
            $this->recorder->hash($chunk);
            $emit($chunk);
        };

        // Buffer rows by family. Bounded by families, not by result-set size: each
        // family's events are flushed as soon as that family is written.
        $byFamily = [];
        foreach ($rows as $row) {
            $family = ControlFamilyMap::familyFor(
                $row['resource_type'] ?? null,
                (string) $row['action'],
                ControlFamilyMap::isSoftRemoval(
                    $row['before_json'] ?? null,
                    $row['after_json'] ?? null,
                    $row['procedure'] ?? null,
                ),
            );
            $byFamily[$family][] = $this->normalise($row);
            $this->recorder->countRow();
        }

        // array_merge, not `+`: the scope and the disclosure stamp are computed from the
        // objects actually in force and MUST win over anything the caller passed. Under
        // a left-biased `+` a caller could hand in valuesIncluded:false and have a
        // full-value extract describe itself as redacted -- a forged disclosure stamp on
        // a legal artifact.
        $out('{"header":'.$this->json(array_merge($header, [
            'tenantType' => $filters->tenantType,
            'tenantId' => $filters->tenantId,
            'filters' => $filters->toArray(),
            'valuesIncluded' => $this->redaction->includesAllValues(),
            // A bare valuesIncluded:false understates an export that still emits the
            // reviewed non-PII allowlist, so the machine-readable level is stamped
            // alongside the boolean rather than left to be inferred from it.
            'valueDisclosure' => $this->redaction->disclosureLevel(),
        ])));

        $out(',"coverage":'.$this->json($coverage));

        $out(',"families":[');

        $first = true;
        foreach ($coverage['families'] as $family) {
            $key = $family['key'];
            $events = $byFamily[$key] ?? [];

            $section = [
                'key' => $key,
                'label' => $family['label'],
                'citation' => $family['citation'],
                'state' => $family['state'],
                'caveat' => $family['caveat'],
                'count' => $family['count'],
                'events' => $events,
            ];

            // The access-controls family is a roster snapshot, never an event list, so
            // it carries `roster` and its count is the roster size.
            //
            // BOTH count AND state are overwritten. CoverageReporter always emits this
            // family as empty_source_present/0 because familyFor() can never return it,
            // and overwriting only the count publishes "the source is installed;
            // nothing happened in range" beside N people holding roles.
            if ($key === ControlFamilyMap::ACCESS_CONTROLS) {
                $section['roster'] = $roster;
                $section['count'] = count($roster);
                $section['state'] = $roster === []
                    ? CoverageReporter::STATE_EMPTY_SOURCE_PRESENT
                    : CoverageReporter::STATE_POPULATED;
            }

            // Activity monitoring is a derived per-actor summary, not a bucket: its
            // rows are already listed under the families they belong to, so repeating
            // them here would double the artifact and imply a second set of events.
            if ($key === ControlFamilyMap::ACTIVITY_MONITORING) {
                $section['events'] = [];
                $section['actorSummary'] = $this->actorSummary($aggregate);
            }

            $out(($first ? '' : ',').$this->json($section));
            $first = false;
        }

        $out(']}');
    }

    /**
     * Project one audit row into the exported shape, with redaction applied. Note there
     * is no beforeJson/afterJson key at all -- the raw payloads have no representation
     * in the output, redacted or otherwise.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalise(array $row): array
    {
        $redacted = $this->redaction->apply(
            $row['before_json'] ?? null,
            $row['after_json'] ?? null,
        );

        return [
            'id' => (string) ($row['id'] ?? ''),
            'occurredAt' => $row['created_at'] ?? null,
            'actorId' => $row['actor_id'] ?? null,
            'actorType' => $row['actor_type'] ?? null,
            'action' => (string) $row['action'],
            'procedure' => $row['procedure'] ?? null,
            'resourceType' => $row['resource_type'] ?? null,
            'resourceId' => $row['resource_id'] ?? null,
            'traceId' => $row['trace_id'] ?? null,
            'changedFields' => $redacted['changed_fields'],
            // Each entry carries before/after PLUS before_absent/after_absent: an
            // absent field and a null field are different facts, and collapsing them
            // would misstate a create or a dropped column as a null value.
            //
            // A values map whose only key is a numeric field name json_encodes as a
            // JSON ARRAY, not an object (PHP canonicalises integer-like array keys to
            // int). Consumers must not assume this key is always an object.
            'values' => $redacted['values'],
        ];
    }

    /**
     * @param  array<int, array{actor_id: string|null, resource_type: string|null, action: string, total: int}>  $aggregate
     * @return array<int, array<string, mixed>>
     */
    private function actorSummary(array $aggregate): array
    {
        $byActor = [];
        foreach ($aggregate as $row) {
            $actor = $row['actor_id'] ?? 'unknown';
            $byActor[$actor]['actorId'] = $actor;
            $byActor[$actor]['total'] = ($byActor[$actor]['total'] ?? 0) + $row['total'];
            $byActor[$actor]['breakdown'][] = [
                'resourceType' => $row['resource_type'],
                'action' => $row['action'],
                'count' => $row['total'],
            ];
        }

        // Busiest actor first: the row a reviewer reads before any other.
        usort($byActor, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return array_values($byActor);
    }

    /** @param array<string, mixed>|array<int, mixed> $value */
    private function json(array $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }
}
