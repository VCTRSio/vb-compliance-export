<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

/**
 * Decides what leaves the building from an audit event's before/after payloads.
 *
 * FAIL-CLOSED BY CONSTRUCTION. AuditObserver stores raw $model->getAttributes(), so
 * before_json/after_json can hold identifiers, credentials and contact details. The
 * default artifact therefore reports WHICH FIELDS CHANGED and withholds their values.
 *
 * The one exception is an ALLOWLIST -- never a denylist -- of non-PII status fields.
 * Direction matters: a denylist leaks every column a future plugin adds until someone
 * remembers to list it, whereas an unlisted column here is simply redacted. Without
 * the allowlist, deprovisioning and disposal evidence is unreadable: termination is an
 * observer update setting is_active=false / status='terminated', and "fields
 * [is_active, status] changed" does not evidence anything.
 */
final class RedactionPolicy
{
    /**
     * Reviewed domain content. Non-PII status fields whose VALUES are the evidence.
     * Matched by exact field name only -- `status_notes` must not match `status`.
     *
     * @var array<int, string>
     */
    public const VALUE_ALLOWLIST = ['is_active', 'status', 'role_key', 'deleted_at'];

    public function __construct(private readonly bool $includeValues) {}

    /**
     * Is this a FULL-value extract?
     *
     * Named precisely because it is stamped on the ledger row and the artifact header.
     * `false` does NOT mean "no values present" -- the reviewed non-PII allowlist still
     * emits four fields. An auditor reading a bare `values_included: false` would
     * conclude no field values were disclosed at all, which is untrue, so callers must
     * render the disclosure level rather than the raw boolean. See disclosureLevel().
     */
    public function includesAllValues(): bool
    {
        return $this->includeValues;
    }

    /**
     * Machine-readable disclosure level for the artifact header and the ledger row.
     * Exists so the stamp cannot understate what actually left the building.
     */
    public function disclosureLevel(): string
    {
        return $this->includeValues
            ? 'all_field_values'
            : 'changed_field_names_plus_reviewed_non_pii_allowlist';
    }

    /**
     * Longest allowlisted value emitted verbatim. Beyond this the value is withheld
     * even though its field name is allowlisted -- see redactableValue().
     */
    private const MAX_VALUE_LENGTH = 256;

    /**
     * @param  array<string, mixed>|null  $before  null on a create
     * @param  array<string, mixed>|null  $after   null on a delete
     * @return array{changed_fields: array<int, string>, values: array<string, array{before: mixed, after: mixed, before_absent: bool, after_absent: bool}>}
     */
    public function apply(?array $before, ?array $after): array
    {
        $before ??= [];
        $after ??= [];

        $changed = [];
        foreach (array_keys($before + $after) as $field) {
            $wasSet = array_key_exists($field, $before);
            $isSet = array_key_exists($field, $after);

            if ($wasSet && $isSet && self::equivalent($before[$field], $after[$field])) {
                continue;
            }

            $changed[] = (string) $field;
        }

        $values = [];
        foreach ($changed as $field) {
            if (! $this->includeValues && ! in_array($field, self::VALUE_ALLOWLIST, true)) {
                continue;
            }

            // String key cast: a numeric field name would otherwise become an int key
            // and break the declared array<string, ...> shape.
            $values[(string) $field] = [
                'before' => $this->redactableValue($before[$field] ?? null),
                'after' => $this->redactableValue($after[$field] ?? null),
                'before_absent' => ! array_key_exists($field, $before),
                'after_absent' => ! array_key_exists($field, $after),
            ];
        }

        return ['changed_fields' => $changed, 'values' => $values];
    }

    /**
     * Are these two payload values the same fact?
     *
     * NOT `===`, and that is load-bearing. AuditObserver::updated() passes
     * $model->getOriginal() as before and $model->getAttributes() as after, and those
     * are NOT symmetric: getOriginal() runs every attribute through transformModelValue()
     * (casts + accessors) while getAttributes() returns the raw attribute array. So a
     * model with `'is_active' => 'boolean'` yields before `true` and after `1` on an
     * update that never touched the column, and datetimes render as
     * "2026-08-19T13:32:31.000000Z" versus "2026-08-19 13:32:31".
     *
     * Under `===` those read as changes. Because `is_active`, `status` and `deleted_at`
     * are allowlisted, the fabricated deltas would ship WITH VALUES straight into the
     * deprovisioning and record-removal families -- telling a regulator an employee was
     * deactivated on an update that only corrected a phone number. Fabricating evidence
     * is worse than withholding it.
     *
     * null is deliberately never equivalent to a non-null value: "unknown" and "false"
     * are different facts, and collapsing them would mask a real change.
     */
    private static function equivalent(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }

        if ($a === null || $b === null) {
            return false;
        }

        if (is_array($a) || is_array($b)) {
            // Loose compare: key order differs between a cast round-trip and the raw
            // attribute, but keys and values must still match.
            return is_array($a) && is_array($b) && $a == $b;
        }

        if (is_bool($a) || is_bool($b)) {
            $ba = self::boolish($a);

            return $ba !== null && $ba === self::boolish($b);
        }

        if (is_numeric($a) && is_numeric($b)) {
            return (string) (0 + $a) === (string) (0 + $b);
        }

        if (is_string($a) && is_string($b)) {
            $ta = self::asTimestamp($a);
            $tb = self::asTimestamp($b);

            if ($ta !== null && $tb !== null) {
                return $ta === $tb;
            }
        }

        return false;
    }

    /** Canonical 0/1 for the handful of forms a boolean column round-trips as. */
    private static function boolish(mixed $v): ?int
    {
        return match (true) {
            $v === true, $v === 1, $v === '1' => 1,
            $v === false, $v === 0, $v === '0' => 0,
            default => null,
        };
    }

    /**
     * Parse only strings that actually look like a date, so "1" is never read as a
     * timestamp. Returns a Unix instant, or null when the string is not date-shaped.
     */
    private static function asTimestamp(string $v): ?int
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]/', $v) !== 1) {
            return null;
        }

        $ts = strtotime($v);

        return $ts === false ? null : $ts;
    }

    /**
     * Second gate on the allowlist: it constrains the field NAME, not the shape or size
     * of what that name holds.
     *
     * The four names were reviewed against today's tables, but the match is
     * table-agnostic -- a future plugin table with a free-text `status` column of
     * operator notes, or a JSON `status`, would inherit unreviewed disclosure the day it
     * installs. That is the fail-closed design being re-entered through its own
     * sanctioned door. So an allowlisted value is emitted only when it is a short scalar;
     * anything else is withheld and reported as its type.
     */
    private function redactableValue(mixed $value): mixed
    {
        if ($this->includeValues) {
            return $value; // caller holds the full-extract permission
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && mb_strlen($value) <= self::MAX_VALUE_LENGTH) {
            return $value;
        }

        return ['withheld' => is_object($value) ? 'object' : gettype($value)];
    }
}
