<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use App\Events\FeedEventRequested;
use App\Support\TenantContext;
use Vctrs\Plugins\VbComplianceExport\Models\ExportRun;

/**
 * Chain of custody for one export.
 *
 * Brackets the stream: begin() BEFORE the first byte, finish() after the last. That
 * order is deliberate -- writing the row first means a client that disconnects
 * mid-download still leaves evidence that a bulk extract was attempted, which is
 * exactly the case a regulator would ask about. Writing it afterwards would make the
 * most interesting runs the ones that leave no trace.
 *
 * The digest is computed incrementally over the bytes actually emitted, so it cannot
 * appear in the artifact's own header. It lands on the ledger row and surfaces in the
 * run-history UI -- a documented consequence of streaming rather than buffering.
 */
final class ExportRunRecorder
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_ABORTED = 'aborted';
    public const STATUS_FAILED = 'failed';

    private ?ExportRun $run = null;

    /** @var \HashContext|null */
    private $hashContext = null;

    private int $rowCount = 0;

    /**
     * Open the ledger row. Call this before the first byte reaches the client.
     *
     * tenant_type / tenant_id are deliberately NOT passed here. ExportRun extends
     * PluginModel, so BelongsToTenant stamps both from the bound TenantContext on
     * `creating`, and ExportRun::$fillable lists neither -- passing them would be
     * stripped by mass-assignment and read as load-bearing by the next person.
     * The consequence to know: the ledger row is filed under the AMBIENT tenant,
     * not $filters->tenantId. Those agree on every real call path (the controller
     * builds the filters from the same resolved context), so callers that export
     * for a tenant other than the active one -- a console command, a queued job --
     * must enter that tenant's context (SystemContext) before calling begin(),
     * or the evidence lands under the wrong tenant's RLS policy.
     */
    public function begin(
        ExportFilters $filters,
        string $actorId,
        string $matter,
        string $format,
        bool $valuesIncluded,
    ): ExportRun {
        $this->hashContext = hash_init('sha256');
        $this->rowCount = 0;

        $this->run = ExportRun::query()->create([
            'actor_id' => $actorId,
            'matter' => $matter,
            'filters_json' => $filters->toArray(),
            'format' => $format,
            'values_included' => $valuesIncluded,
            'row_count' => null,
            'sha256' => null,
            'status' => self::STATUS_RUNNING,
        ]);

        return $this->run;
    }

    public function hash(string $chunk): void
    {
        if ($this->hashContext !== null) {
            hash_update($this->hashContext, $chunk);
        }
    }

    public function countRow(): void
    {
        $this->rowCount++;
    }

    public function finish(): void
    {
        if ($this->run === null || $this->hashContext === null) {
            return;
        }

        $this->run->update([
            'row_count' => $this->rowCount,
            'sha256' => hash_final($this->hashContext),
            'status' => self::STATUS_COMPLETED,
        ]);

        $this->announce();
    }

    /**
     * Mark a run that did not complete. Called from the streaming callback's failure
     * path; the row keeps a null digest, which is itself the signal that the artifact
     * on the far end is incomplete and must not be relied on.
     */
    public function fail(string $status = self::STATUS_FAILED): void
    {
        $this->run?->update([
            'row_count' => $this->rowCount,
            'status' => $status,
        ]);
    }

    public function run(): ?ExportRun
    {
        return $this->run;
    }

    private function announce(): void
    {
        $run = $this->run;
        if ($run === null) {
            return;
        }

        $ctx = app(TenantContext::class);

        $summary = sprintf(
            'Compliance export (%s) run for "%s" — %d events%s.',
            $run->format,
            $run->matter,
            (int) $run->row_count,
            $run->values_included ? ', including raw field values' : '',
        );

        event(new FeedEventRequested(
            tenantType: $run->tenant_type,
            tenantId: $run->tenant_id,
            actorType: 'user',
            actorId: $run->actor_id,
            sourceType: 'vb_compliance_export_run',
            sourceId: $run->id,
            pluginNamespace: 'vb-compliance-export',
            eventType: 'compliance.export.completed',
            summary: $summary,
            priority: $run->values_included ? 'high' : 'normal',
            tags: ['compliance', 'export'],
            detailPayload: [
                'runId' => $run->id,
                'matter' => $run->matter,
                'rowCount' => (int) $run->row_count,
                'valuesIncluded' => (bool) $run->values_included,
                'sha256' => $run->sha256,
            ],
            traceId: $ctx->traceId(),
        ));
    }
}
