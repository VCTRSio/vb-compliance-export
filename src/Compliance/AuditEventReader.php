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
        // limit(0) is honoured by Postgres, so an unguarded 0 yields a silent empty
        // export rather than an error.
        $batchSize = max(1, $batchSize);

        $lastCreatedAt = null;
        $lastId = null;

        while (true) {
            $query = $this->scoped($f)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($batchSize);

            if ($lastCreatedAt !== null) {
                // Leading sargable conjunct (PERFORMANCE, load-bearing): lets Postgres push
                // created_at into the (tenant_type, tenant_id, created_at DESC) index Index Cond
                // instead of restarting the scan every page -- quadratic on deep, multi-year
                // regulator exports. Logically redundant with the keyset OR-group below (which
                // already implies created_at <= cursor), but the planner cannot derive a range
                // bound from an OR, so the bare OR form re-scans from the top each page. Mirrors
                // the core fix in AuditController::index / AuditDirectory. Correctness is
                // unchanged: the OR-group remains the exact (created_at, id) keyset tiebreak.
                $query->where('created_at', '<=', $lastCreatedAt)
                    ->where(function (Builder $q) use ($lastCreatedAt, $lastId): void {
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
                if ($this->matchesFamily($f, $row->resource_type, (string) $row->action,
                    ControlFamilyMap::isSoftRemoval($row->before_json, $row->after_json, $row->procedure))) {
                    yield $row;
                }
            }

            $last = $batch->last();
            // Bind the cursor as a MICROSECOND string, never as a Carbon.
            //
            // Laravel runs every DateTimeInterface binding through
            // Grammar::getDateFormat() = 'Y-m-d H:i:s', which truncates the fraction.
            // audit_events.created_at is `timestamp` filled by now(), so it carries
            // microseconds -- and a truncated cursor excludes every not-yet-emitted row
            // in that same second: they are all GREATER than the truncated value, so
            // `created_at <` skips them, and `created_at =` never matches because their
            // fractions are non-zero. The rows are dropped silently and the stream
            // terminates looking healthy, while aggregate() (which has no cursor) still
            // counts them -- COVERAGE then contradicts the event listing.
            $lastCreatedAt = $last->created_at->format('Y-m-d H:i:s.u');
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
          (
            procedure LIKE '%.admin.softDelete'
            -- The tag is a HINT the payload state can OVERRULE, mirroring
            -- ControlFamilyMap::isSoftRemoval(). A stale process-static tag consumed by
            -- the next audited write would otherwise be counted here as a removal while
            -- the event listing files it as change management -- the same document
            -- contradicting itself, which is exactly what this mirrored predicate
            -- exists to prevent.
            --
            -- jsonb_exists(), not the `?` operator: `?` collides with PDO placeholders.
            -- It is what distinguishes an absent deleted_at key (cannot contradict the
            -- tag) from one explicitly set to null (does).
            AND NOT (
              after_json IS NOT NULL
              AND jsonb_exists(after_json, 'deleted_at')
              AND after_json->>'deleted_at' IS NULL
            )
          )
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
            // The family filter is applied HERE as well as in stream(), through the
            // same ControlFamilyMap call. Applying it in a consumer instead would let
            // the counts (unfiltered) drift from the event listing (filtered) -- the
            // artifact would then contradict itself, which is the whole failure mode
            // this plugin exists to avoid.
            ->filter(fn (array $r): bool => $this->matchesFamily(
                $f, $r['resource_type'], $r['action'], $r['is_soft_removal'],
            ))
            ->values()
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
        // Offer options from the tenant + range only. Narrowing the facets by the very
        // filters they populate is a one-way ratchet: pick action=delete, round-trip,
        // and 'delete' becomes the only action the UI will ever offer again.
        $rows = $this->aggregate($f->withoutListFilters());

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
     * Is this row inside the requested control families? An empty families list means
     * "no family filter", not "no families".
     */
    private function matchesFamily(
        ExportFilters $f,
        ?string $resourceType,
        string $action,
        bool $isSoftRemoval,
    ): bool {
        if ($f->families === []) {
            return true;
        }

        return in_array(
            ControlFamilyMap::familyFor($resourceType, $action, $isSoftRemoval),
            $f->families,
            true,
        );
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
            // Same microsecond-truncation trap as the cursor: a controller passing
            // ->endOfDay() (23:59:59.999999) would otherwise lose that final second.
            ->where('created_at', '>=', $f->from->format('Y-m-d H:i:s.u'))
            ->where('created_at', '<=', $f->to->format('Y-m-d H:i:s.u'));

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
