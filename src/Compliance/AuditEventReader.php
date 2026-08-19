<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use App\Models\AuditEvent;
use Generator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The plugin's ONLY read seam onto public.audit_events.
 *
 * ARCHITECTURAL CONTRACT: this is the only file in vb-compliance-export permitted to
 * import App\Models\AuditEvent. Core exposes no AuditDirectory read seam, and the
 * owner resolved that this plugin imports the model directly rather than growing one
 * (that would be a separate owner-gated core round). Precedent:
 * vb-hrizn/src/Support/HriznNamespace.php imports App\Models\PluginNamespace.
 * Concentrating the import here makes a later retrofit onto a real seam a one-file
 * change. Do not import AuditEvent anywhere else.
 *
 * TENANT SAFETY: every query filters tenant_type/tenant_id by equality. audit_events
 * allows NULL in both (platform-level rows exist), and because `NULL = 'rooftop'` is
 * never true in SQL, equality structurally excludes those rows from a tenant export.
 * That is asserted by test rather than assumed.
 */
final class AuditEventReader
{
    /**
     * Keyset-paginated scan, newest first, ordered to match core's
     * (tenant_type, tenant_id, created_at DESC) index.
     *
     * Keyset rather than OFFSET because a regulator range can span years, and the
     * cursor is (created_at, id) rather than created_at alone -- audit rows routinely
     * share a timestamp, and a timestamp-only cursor silently drops or repeats ties.
     *
     * @return Generator<int, AuditEvent>
     */
    public function stream(ExportFilters $f, int $batchSize = 500): Generator
    {
        $lastCreatedAt = null;
        $lastId = null;

        while (true) {
            $query = $this->scoped($f)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($batchSize);

            if ($lastCreatedAt !== null) {
                $query->where(function (Builder $q) use ($lastCreatedAt, $lastId): void {
                    $q->where('created_at', '<', $lastCreatedAt)
                        ->orWhere(function (Builder $q2) use ($lastCreatedAt, $lastId): void {
                            $q2->where('created_at', '=', $lastCreatedAt)
                                ->where('id', '<', $lastId);
                        });
                });
            }

            $batch = $query->get();

            if ($batch->isEmpty()) {
                return;
            }

            foreach ($batch as $row) {
                yield $row;
            }

            $last = $batch->last();
            $lastCreatedAt = $last->created_at;
            $lastId = $last->id;

            if ($batch->count() < $batchSize) {
                return;
            }
        }
    }

    /**
     * SQL mirror of ControlFamilyMap::isSoftRemoval(). Kept as a constant next to the
     * aggregate so the two definitions of "soft removal" cannot silently diverge.
     *
     * This MUST agree with the PHP predicate. If COVERAGE counts a soft removal as
     * change management while the streamed events file it as a record removal, the
     * artifact contradicts itself -- and it is a legal document.
     */
    private const SOFT_REMOVAL_SQL = <<<'SQL'
        (
          procedure LIKE '%.admin.softDelete'
          OR (
            before_json->>'deleted_at' IS NULL
            AND after_json->>'deleted_at' IS NOT NULL
          )
        )
    SQL;

    /**
     * One aggregate query that serves both the COVERAGE section's per-family counts
     * and the per-actor activity summary. Cardinality is actors x resource types x
     * actions x the removal flag, which stays small; folding it two different ways in
     * PHP is cheaper than two scans and keeps COVERAGE at the top of the artifact.
     *
     * @return array<int, array{actor_id: string|null, resource_type: string|null, action: string, is_soft_removal: bool, total: int}>
     */
    public function aggregate(ExportFilters $f): array
    {
        return $this->scoped($f)
            ->getQuery()
            ->select('actor_id', 'resource_type', 'action')
            ->selectRaw(self::SOFT_REMOVAL_SQL.' AS is_soft_removal')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('actor_id', 'resource_type', 'action')
            ->groupByRaw(self::SOFT_REMOVAL_SQL)
            ->get()
            ->map(static fn ($r): array => [
                'actor_id' => $r->actor_id,
                'resource_type' => $r->resource_type,
                'action' => (string) $r->action,
                'is_soft_removal' => (bool) $r->is_soft_removal,
                'total' => (int) $r->total,
            ])
            ->all();
    }

    /**
     * Distinct values for the filter UI's selects, scoped to the same range so the
     * options offered are options that would actually return rows.
     *
     * @return array{actions: array<int, string>, resourceTypes: array<int, string>, actorIds: array<int, string>}
     */
    public function facets(ExportFilters $f): array
    {
        $rows = $this->aggregate($f);

        $pluck = static fn (string $key): array => array_values(array_unique(array_filter(
            array_map(static fn (array $r) => $r[$key], $rows),
            static fn ($v): bool => $v !== null && $v !== '',
        )));

        return [
            'actions' => $pluck('action'),
            'resourceTypes' => $pluck('resource_type'),
            'actorIds' => $pluck('actor_id'),
        ];
    }

    /**
     * The single scoping choke-point. Every read above goes through it, so the tenant
     * predicate and the range cannot drift apart between methods.
     */
    private function scoped(ExportFilters $f): Builder
    {
        $query = AuditEvent::query()
            ->where('tenant_type', $f->tenantType)
            ->where('tenant_id', $f->tenantId)
            ->where('created_at', '>=', $f->from)
            ->where('created_at', '<=', $f->to);

        if ($f->actorIds !== []) {
            $query->whereIn('actor_id', $f->actorIds);
        }
        if ($f->actions !== []) {
            $query->whereIn('action', $f->actions);
        }
        if ($f->resourceTypes !== []) {
            $query->whereIn('resource_type', $f->resourceTypes);
        }

        return $query;
    }
}
