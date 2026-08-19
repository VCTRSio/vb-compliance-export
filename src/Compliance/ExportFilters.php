<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use Carbon\CarbonInterface;

/**
 * Immutable, already-validated export scope. Constructing one of these is the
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
    ) {}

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
