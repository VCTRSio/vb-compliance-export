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
 * Section order is header, coverage, events, accessControlRoster, activitySummary,
 * complete. Two properties of that order are load-bearing:
 *
 *  - Coverage sits near the top, so a reader meets the caveats BEFORE the evidence.
 *    That is the entire point of the declared-gaps framing, and it is affordable
 *    because per-family counts come from a cheap aggregate query, not from the scan.
 *  - Nothing before `events` depends on the scan, so a throw from the row generator --
 *    a dropped connection during a multi-year keyset scan is the realistic case --
 *    happens with a header already on the wire and abort() can close a document that
 *    still PARSES and self-declares incomplete.
 *
 * `events` is a FLAT stream, each event carrying its own controlFamily, rather than
 * nested under per-family sections. Grouping would force the whole result set into
 * memory before the first byte -- O(total rows), and in a full-value export each entry
 * carries raw before/after payloads. The regulator-legible grouping still lives in the
 * coverage section, which carries every family's label, citation, state, count and
 * caveat; a consumer groups on the field.
 */
final class JsonBundleWriter
{
    /** Tracks what is open, so abort() can close the document rather than truncate it. */
    private bool $started = false;

    private bool $eventsOpen = false;

    /**
     * Set once write() has emitted a complete document. abort() must then do nothing:
     * finish() runs inside the caller's try, and a throw from IT (a deadlock, a lost
     * connection, a failed outbox insert) would otherwise append a second closing
     * object after `,"complete":true}` -- producing exactly the unparseable body this
     * whole abort mechanism exists to prevent. The bytes really are complete and the
     * digest really does cover them; the failed ledger row is the honest signal.
     */
    private bool $closed = false;

    public function __construct(
        private readonly RedactionPolicy $redaction,
        private readonly ExportRunRecorder $recorder,
    ) {}

    /**
     * @param  callable(string): void  $emit
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $coverage
     * @param  iterable<array<string, mixed>>  $rows  normalised event arrays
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

        // Header and coverage FIRST, before a single row is touched -- see the class
        // docblock for why both properties of that order matter.
        //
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

        // Set AFTER the first successful emit, not before: if the header failed to
        // encode, nothing is on the wire and abort() must not prepend a comma to an
        // empty buffer.
        $this->started = true;

        $out(',"coverage":'.$this->json($coverage));

        $out(',"events":[');
        $this->eventsOpen = true;

        $first = true;
        foreach ($rows as $row) {
            $out(($first ? '' : ',').$this->json($this->normalise($row)));
            $first = false;
            $this->recorder->countRow();
        }

        $out(']');
        $this->eventsOpen = false;

        // The two families familyFor() can never populate, carried as their own keys:
        // access controls is a point-in-time roster snapshot rather than an event list,
        // and activity monitoring is a derived per-actor summary whose underlying rows
        // are already in `events` -- repeating them would double the artifact and imply
        // a second set of events.
        $out(',"accessControlRoster":'.$this->json($roster));
        $out(',"activitySummary":'.$this->json($this->actorSummary($aggregate)));

        $out(',"complete":true}');
        $this->closed = true;
    }

    /**
     * Close a document whose stream failed, so it still parses.
     *
     * An unparseable body is indistinguishable from a truncation in transit, and in a
     * discovery dispute that is exactly the distinction that matters.
     *
     * Deliberately writes through $emit and NOT through $out: these bytes are not part
     * of the evidence, and the ledger row keeps a null digest on this path.
     *
     * @param  callable(string): void  $emit
     */
    public function abort(callable $emit, string $runId, string $message): void
    {
        if ($this->closed) {
            return; // a complete document; nothing to close
        }

        if (! $this->started) {
            // Nothing has been emitted, so there is no open structure to close and the
            // whole document is the failure notice.
            $emit($this->json([
                'complete' => false,
                'error' => ['message' => $message, 'runId' => $runId],
            ]));

            return;
        }

        if ($this->eventsOpen) {
            $emit(']');
            $this->eventsOpen = false;
        }

        $emit(',"complete":false,"error":'.$this->json([
            'message' => $message,
            'runId' => $runId,
        ]).'}');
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
            // The grouping key, carried on every event now that the artifact is a flat
            // stream. Derived through the SAME ControlFamilyMap call the coverage
            // aggregate uses, so the counts and the listing cannot disagree.
            'controlFamily' => ControlFamilyMap::familyFor(
                $row['resource_type'] ?? null,
                (string) ($row['action'] ?? ''),
                ControlFamilyMap::isSoftRemoval(
                    $row['before_json'] ?? null,
                    $row['after_json'] ?? null,
                    $row['procedure'] ?? null,
                ),
            ),
            'occurredAt' => $row['created_at'] ?? null,
            'actorId' => $row['actor_id'] ?? null,
            'actorType' => $row['actor_type'] ?? null,
            'action' => (string) ($row['action'] ?? ''),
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
