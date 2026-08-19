<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbComplianceExport\Models\ExportRun;

/**
 * Chain-of-custody history for the run ledger.
 *
 * Gated on vb-compliance-export.runs.read.rooftop rather than exports.run: reading
 * who extracted what, and when, is a distinct capability from performing an
 * extract, and an auditor holds both while a caller may hold either alone.
 */
class RunsController
{
    private const LIMIT = 50;

    /**
     * Columns are projected EXPLICITLY rather than returning the model, so adding a
     * column to the table never silently widens this response.
     */
    public function index(Request $request): JsonResponse
    {
        // BelongsToTenant + FORCE RLS scope this to the active tenant; there is
        // deliberately no hand-written tenant filter here.
        $runs = ExportRun::query()
            ->orderByDesc('created_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(static fn (ExportRun $r): array => [
                'id' => $r->id,
                'matter' => $r->matter,
                'actorId' => $r->actor_id,
                'format' => $r->format,
                'valuesIncluded' => (bool) $r->values_included,
                'rowCount' => $r->row_count,
                // Null on anything but a completed run -- that is the signal the
                // artifact on the far end is incomplete and must not be relied on.
                'sha256' => $r->sha256,
                'status' => $r->status,
                'filters' => $r->filters_json,
                'createdAt' => $r->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        // total + hasMore, because this table is labelled "the chain-of-custody ledger"
        // and silently returning the newest 50 of 57 gives an auditor no signal the
        // chain they are reading is partial.
        $total = ExportRun::query()->count();

        return ApiResponse::success([
            'runs' => $runs,
            'total' => $total,
            'hasMore' => $total > count($runs),
        ]);
    }
}
