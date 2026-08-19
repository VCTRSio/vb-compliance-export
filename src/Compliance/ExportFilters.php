<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Immutable, validated export scope. Constructing one of these is the
 * boundary between untrusted request input and the query layer -- controllers
 * validate, then build this, and nothing downstream re-checks.
 */
final class ExportFilters
{
    /**
     * @param  array<int, string>  $actorIds
     * @param  array<int, string>  $actions
     * @param  array<int, string>  $resourceTypes
     * @param  array<int, string>  $families
     */
    public function __construct(
        public readonly string $tenantType,
        public readonly string $tenantId,
        public readonly CarbonInterface $from,
        public readonly CarbonInterface $to,
        public readonly array $actorIds = [],
        public readonly array $actions = [],
        public readonly array $resourceTypes = [],
        public readonly array $families = [],
    ) {
        // The docblock above promises callers this object is already validated, so it
        // has to be true HERE rather than only in the controller. Jobs, console
        // commands and tests construct this directly without passing through a
        // FormRequest.
        //
        // An inverted range is the dangerous one: it yields zero rows, and the pipeline
        // then signs and ledgers an empty artifact that READS AS "no activity in this
        // period". A false negative in a legal document, with nothing visibly wrong.
        if ($from->greaterThan($to)) {
            throw new InvalidArgumentException(
                'Export range is inverted: from must not be later than to.',
            );
        }

        // Every list must be a list of non-empty strings. These reach whereIn(), and
        // Grammar::parameter() INLINES an Expression instead of binding it -- so a
        // non-string element is an injection path, not merely a type error. actor_id
        // is uuid and tenant_type is an enum, so a stray value also surfaces as a raw
        // Postgres cast error rather than a clean rejection.
        foreach ([
            'actorIds' => $actorIds,
            'actions' => $actions,
            'resourceTypes' => $resourceTypes,
            'families' => $families,
        ] as $name => $list) {
            if (! array_is_list($list)) {
                throw new InvalidArgumentException("{$name} must be a list.");
            }

            foreach ($list as $value) {
                if (! is_string($value) || $value === '') {
                    throw new InvalidArgumentException("{$name} must contain only non-empty strings.");
                }
            }
        }

        // Validated against rowFamilies(), NOT families(). access_controls is a
        // memberships snapshot and activity_monitoring is a derived cross-cut, so
        // familyFor() can never return either -- filtering on one made the aggregate
        // empty BY CONSTRUCTION, and COVERAGE then reported "the source is installed
        // and nothing happened" under 314.4(c)(8) for a scope that could not have
        // returned a row.
        $unfilterable = array_diff($families, ControlFamilyMap::rowFamilies());
        if ($unfilterable !== []) {
            throw new InvalidArgumentException(
                'These control families cannot be used as a filter: '
                .implode(', ', $unfilterable),
            );
        }
    }

    /**
     * The same scope with the list filters cleared, keeping tenant and range.
     * Used to build filter facets, which must offer the whole range's options rather
     * than only those matching the filters already applied.
     */
    public function withoutListFilters(): self
    {
        return new self($this->tenantType, $this->tenantId, $this->from, $this->to);
    }

    /**
     * Recorded verbatim on the ledger row, so a disputed artifact can be
     * reproduced from its chain-of-custody entry. Tenant identity is omitted --
     * the ledger row already carries it in its own columns.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toIso8601String(),
            'to' => $this->to->toIso8601String(),
            'actorIds' => array_values($this->actorIds),
            'actions' => array_values($this->actions),
            'resourceTypes' => array_values($this->resourceTypes),
            'families' => array_values($this->families),
        ];
    }
}
