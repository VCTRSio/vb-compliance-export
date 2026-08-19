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
     * are NOT symmetric: getOriginal() runs every attribute through
     * transformModelValue() (casts + accessors) while getAttributes() returns the raw
     * attribute array. Every cast therefore produces a spurious delta:
     *
     *   'boolean'      true                          vs  1
     *   'datetime'     "2026-08-19T13:32:31.000000Z" vs  "2026-08-19 13:32:31"
     *   'date'         "2026-08-19T00:00:00.000000Z" vs  "2026-08-19"
     *   'array'/'json' ['state' => 'active']         vs  '{"state":"active"}'
     *   'integer'      3                             vs  "3"
     *
     * Under `===` all five read as changes on an update that touched none of them.
     * Because is_active, status and deleted_at are allowlisted, those fabricated
     * deltas would ship WITH VALUES into the deprovisioning and record-removal
     * families -- telling a regulator an employee was deactivated on an edit that
     * only corrected a phone number. Fabricating evidence is worse than withholding it.
     *
     * Rather than special-case each cast, both sides are reduced to a canonical token
     * and compared. A new cast flavour is then handled by construction rather than by
     * remembering to add a branch.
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

        $ca = self::canonical($a);
        $cb = self::canonical($b);

        // An uninspectable value is never equivalent. For a class whose stated job is
        // never to mask a real change, "I cannot compare these" must resolve to
        // "changed" -- the old default made ANY two objects, resources or closures
        // compare equal.
        if ($ca === null || $cb === null) {
            return false;
        }

        return $ca === $cb;
    }

    /**
     * Reduce a payload value to a comparable token. The `n:` / `t:` / `j:` / `s:`
     * prefixes keep the spaces disjoint, so a string "1" and a number 1 collapse
     * together (a boolean cast round-trip) while the string "true" stays distinct.
     */
    private static function canonical(mixed $v): ?string
    {
        // Booleans canonicalise INTO the numeric space so a 'boolean' cast (true)
        // matches its raw column value (1 or "1").
        if (is_bool($v)) {
            return 'n:'.($v ? '1' : '0');
        }

        if (is_int($v) || is_float($v)) {
            return 'n:'.(self::canonicalNumber((string) $v) ?? (string) $v);
        }

        if (is_array($v)) {
            $json = self::canonicalJson($v);

            return $json === null ? null : 'j:'.$json;
        }

        if (is_string($v)) {
            $decoded = self::decodeStructured($v);
            if ($decoded !== null) {
                $json = self::canonicalJson($decoded);

                return $json === null ? null : 'j:'.$json;
            }

            $timestamp = self::canonicalTimestamp($v);
            if ($timestamp !== null) {
                return 't:'.$timestamp;
            }

            $number = self::canonicalNumber($v);
            if ($number !== null) {
                return 'n:'.$number;
            }

            return 's:'.$v;
        }

        return null; // object, resource, closure -- not comparable, so never equal
    }

    /**
     * Decode a JSON object/array string, so an 'array'/'json' cast (decoded) compares
     * equal to its raw column value (the encoded string). Only `{`/`[` payloads are
     * considered -- "123" and "\"abc\"" are valid JSON but are not structures, and
     * treating them as such would collide with the numeric and string spaces.
     *
     * @return array<mixed>|null
     */
    private static function decodeStructured(string $v): ?array
    {
        if (! self::looksStructured($v)) {
            return null;
        }

        $decoded = json_decode($v, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Does this string LOOK like an encoded structure, whether or not it parses?
     *
     * Deliberately shape-based. redactableValue() must withhold a payload that failed
     * to parse just as firmly as one that parsed -- a truncated or malformed blob is
     * still a blob, and is exactly what a parse-success gate lets through. Withholding
     * a legitimate literal "[archived]" is the fail-closed direction.
     */
    private static function looksStructured(string $v): bool
    {
        $trimmed = ltrim($v);

        if ($trimmed === '') {
            return false;
        }

        if ($trimmed[0] === '{' || $trimmed[0] === '[') {
            return true;
        }

        // A php serialize() blob is a structure too, and it does not start with { or [
        // -- 'a:1:{s:3:"ssn";s:11:"111-11-1111";}' would otherwise pass the shape test
        // and leak whole. Matches the a/O/s/i/d/b type-and-length prefix.
        return preg_match('/^[aOsidb]:\d+[:;]/', $trimmed) === 1;
    }

    /**
     * Stable JSON for a structure, recursively key-sorted so that a decoded cast and a
     * raw encoded string compare equal regardless of key order.
     *
     * @param  array<mixed>  $v
     */
    private static function canonicalJson(array $v): ?string
    {
        $sort = static function (array $a) use (&$sort): array {
            foreach ($a as $k => $item) {
                if (is_array($item)) {
                    $a[$k] = $sort($item);
                }
            }
            if (! array_is_list($a)) {
                ksort($a);
            }

            return $a;
        };

        $json = json_encode($sort($v), JSON_INVALID_UTF8_SUBSTITUTE);

        // An encode failure (nesting past the depth limit) previously became '',
        // collapsing every unencodable structure together. Null propagates to
        // "not equivalent" instead.
        return $json === false ? null : $json;
    }

    /**
     * Canonical UTC instant for a date-shaped string, covering BOTH a bare date
     * ('date' cast raw value) and a date with a time part ('datetime'). Microseconds
     * are preserved so a genuine sub-second change is not masked.
     *
     * Parsed with an explicit UTC zone rather than strtotime(), so the result does not
     * depend on the process default timezone -- under a non-UTC default the cast and
     * raw forms of the same instant would otherwise compare unequal and restore the
     * whole defect.
     */
    private static function canonicalTimestamp(string $v): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?/', $v) !== 1) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($v, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.u');
        } catch (\Exception) {
            return null; // date-shaped but not a real date, e.g. 2026-13-45
        }
    }

    /**
     * Exact decimal canonicalisation, done on the STRING rather than through a float.
     * `(string) (0 + $v)` would silently equate '10000000000000000001' with
     * '...002' and '0.1' with '0.10000000000000001' -- masking a real change, which is
     * the one thing this helper must never do.
     *
     * Exponent forms are deliberately not canonicalised: they are not a cast
     * round-trip artefact, so they fall through and are reported as changed.
     */
    private static function canonicalNumber(string $v): ?string
    {
        // No trim, no leading-zero strip, no '+' handling: a cast round-trip never
        // introduces any of those, so normalising them would mask a REAL edit --
        // '0007' to '7' on a zero-padded code, or a whitespace-trim data cleanup. The
        // only difference a decimal round-trip actually produces is trailing zeros in
        // the fraction ('50000' vs '50000.0'), so that is the only thing normalised.
        if (preg_match('/^-?\d+(\.\d+)?$/', $v) !== 1) {
            return null;
        }

        if (! str_contains($v, '.')) {
            return $v;
        }

        [$int, $fraction] = explode('.', $v, 2);
        $fraction = rtrim($fraction, '0');

        return $fraction === '' ? $int : $int.'.'.$fraction;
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
            // A json-cast column's RAW value is an encoded string, not an array, so a
            // length check alone would emit the whole payload verbatim.
            //
            // Gate on the SHAPE, not on json_decode() succeeding. A truncated write
            // ('{"ssn":"111-11-1111"' from a varchar overflow), single-quoted or
            // trailing-comma JSON, or a php-serialize() payload all fail to parse --
            // and under a parse-success gate every one of them leaks whole.
            return self::looksStructured($value)
                ? ['withheld' => 'structured']
                : $value;
        }

        return ['withheld' => is_object($value) ? 'object' : gettype($value)];
    }
}
