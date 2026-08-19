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

    public function includesValues(): bool
    {
        return $this->includeValues;
    }

    /**
     * @param  array<string, mixed>|null  $before  null on a create
     * @param  array<string, mixed>|null  $after   null on a delete
     * @return array{changed_fields: array<int, string>, values: array<string, array{before: mixed, after: mixed}>}
     */
    public function apply(?array $before, ?array $after): array
    {
        $before ??= [];
        $after ??= [];

        $changed = [];
        foreach (array_keys($before + $after) as $field) {
            $wasSet = array_key_exists($field, $before);
            $isSet = array_key_exists($field, $after);

            if ($wasSet && $isSet && $before[$field] === $after[$field]) {
                continue;
            }

            $changed[] = (string) $field;
        }

        $values = [];
        foreach ($changed as $field) {
            if (! $this->includeValues && ! in_array($field, self::VALUE_ALLOWLIST, true)) {
                continue;
            }

            $values[$field] = [
                'before' => $before[$field] ?? null,
                'after' => $after[$field] ?? null,
            ];
        }

        return ['changed_fields' => $changed, 'values' => $values];
    }
}
