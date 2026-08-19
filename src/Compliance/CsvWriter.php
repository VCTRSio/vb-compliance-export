<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

/**
 * Supplementary flat listing -- explicitly NOT the artifact of record.
 *
 * One row per audit event with a control_family column, for a reviewer who wants a
 * spreadsheet. The memberships roster and the coverage section are absent: they are
 * different shapes and would corrupt the grid. That omission is surfaced in the UI
 * beside the download and in the README -- deliberately not as a comment line in the
 * file, since a leading `#` row offsets every column in a spreadsheet.
 *
 * Written through fputcsv on a memory stream so quoting and escaping are RFC-correct
 * rather than hand-rolled.
 *
 * Streamed, never buffered: each line goes out as it is produced, on the same reasoning
 * as JsonBundleWriter -- a multi-year range must not be assembled in memory first.
 */
final class CsvWriter
{
    /** @var array<int, string> */
    public const HEADERS = [
        'occurred_at',
        'control_family',
        'citation',
        'action',
        'procedure',
        'actor_id',
        'actor_type',
        'resource_type',
        'resource_id',
        'changed_fields',
        'values',
        'trace_id',
        'event_id',
    ];

    public function __construct(
        private readonly RedactionPolicy $redaction,
        private readonly ExportRunRecorder $recorder,
    ) {}

    /**
     * @param  callable(string): void  $emit
     * @param  iterable<array<string, mixed>>  $rows
     */
    public function write(callable $emit, iterable $rows): void
    {
        $out = function (string $chunk) use ($emit): void {
            $this->recorder->hash($chunk);
            $emit($chunk);
        };

        $out($this->line(self::HEADERS));

        foreach ($rows as $row) {
            $redacted = $this->redaction->apply(
                $row['before_json'] ?? null,
                $row['after_json'] ?? null,
            );

            // Derived through the SAME ControlFamilyMap call JsonBundleWriter uses. If
            // the two files classified an event differently, the two artifacts handed
            // to a regulator would disagree about what the same row evidences.
            $family = ControlFamilyMap::familyFor(
                $row['resource_type'] ?? null,
                (string) $row['action'],
                ControlFamilyMap::isSoftRemoval(
                    $row['before_json'] ?? null,
                    $row['after_json'] ?? null,
                    $row['procedure'] ?? null,
                ),
            );

            $out($this->line([
                (string) ($row['created_at'] ?? ''),
                $family,
                ControlFamilyMap::citation($family),
                (string) $row['action'],
                (string) ($row['procedure'] ?? ''),
                (string) ($row['actor_id'] ?? ''),
                (string) ($row['actor_type'] ?? ''),
                (string) ($row['resource_type'] ?? ''),
                (string) ($row['resource_id'] ?? ''),
                implode(' ', $redacted['changed_fields']),
                $this->formatValues($redacted['values']),
                (string) ($row['trace_id'] ?? ''),
                (string) ($row['id'] ?? ''),
            ]));

            $this->recorder->countRow();
        }
    }

    /**
     * Render the kept values as `field: before -> after` pairs. Flattened rather than
     * JSON-embedded so the cell stays readable in a spreadsheet.
     *
     * before_absent / after_absent are deliberately NOT rendered here. The JSON bundle
     * carries all four keys because it is the artifact of record; this listing keeps one
     * cell readable, and a reviewer who needs to tell "absent" from "null" must read the
     * bundle. `(null)` in this column therefore means "null or not present".
     *
     * @param  array<string, array{before: mixed, after: mixed, before_absent: bool, after_absent: bool}>  $values
     */
    private function formatValues(array $values): string
    {
        $parts = [];
        foreach ($values as $field => $pair) {
            $parts[] = sprintf(
                '%s: %s -> %s',
                $field,
                $this->scalar($pair['before']),
                $this->scalar($pair['after']),
            );
        }

        return implode('; ', $parts);
    }

    private function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => '(null)',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '(unencodable)',
        };
    }

    /**
     * One RFC 4180 record.
     *
     * The `escape` argument is EXPLICITLY EMPTY, and that is load-bearing rather than
     * boilerplate for the PHP 8.4 deprecation. PHP's default escape is a proprietary
     * backslash mechanism that is not part of RFC 4180, and it corrupts the grid on real
     * data: a value ending in a backslash -- a Windows path in a `status` note, say --
     * emits as
     *
     *     x,"ends\",z
     *
     * where the backslash escapes the CLOSING QUOTE. Every conforming reader then treats
     * the rest of the line as part of that one field, the row loses columns, and a
     * regulator's spreadsheet silently misreports the event. Measured, not assumed: with
     * the default escape that row parses as 2 fields; with '' it emits `x,ends\,z` and
     * parses as 3. `a\"b` likewise emits an unescaped inner quote under the default and
     * a correctly doubled `""` with ''.
     *
     * The second reason is the stream itself: on PHP 8.4 the omitted argument raises a
     * deprecation on EVERY line, and under a StreamedResponse with display_errors that
     * notice is echoed into the artifact -- corrupting the grid and being certified by
     * the digest, since the bytes really were what the client received.
     *
     * @param  array<int, string>  $fields
     */
    private function line(array $fields): string
    {
        $fh = fopen('php://memory', 'r+');
        fputcsv($fh, $fields, ',', '"', '');
        rewind($fh);
        $line = (string) stream_get_contents($fh);
        fclose($fh);

        return $line;
    }
}
