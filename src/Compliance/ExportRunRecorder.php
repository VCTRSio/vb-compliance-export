<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use App\Events\FeedEventRequested;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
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
    /**
     * The domain invariant for a chain-of-custody purpose label. The HTTP controller
     * references THIS constant rather than repeating the literal, so the two cannot
     * drift; it applies its own, stricter minimum on top.
     */
    public const MATTER_MAX_LENGTH = 255;

    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_ABORTED = 'aborted';
    public const STATUS_FAILED = 'failed';

    private ?ExportRun $run = null;

    /** @var \HashContext|null */
    private $hashContext = null;

    private int $rowCount = 0;

    /**
     * Set by finish() or fail(). Both are no-ops afterwards.
     *
     * This exists because the natural way for a streaming caller to guarantee a
     * disconnect is recorded is `try { ...; finish(); } finally { fail(ABORTED); }` --
     * and without a terminal guard that overwrites the status of EVERY SUCCESSFUL
     * export to 'aborted' while leaving the correct digest attached. The ledger would
     * then claim every extract was abandoned. Chain of custody inverted.
     */
    private bool $terminal = false;

    /**
     * Open the ledger row. Call this before the first byte reaches the client.
     */
    public function begin(
        ExportFilters $filters,
        string $actorId,
        string $matter,
        string $format,
        bool $valuesIncluded,
    ): ExportRun {
        if ($this->run !== null) {
            throw new LogicException('This recorder has already begun a run.');
        }

        // The stated purpose is the point of the record. `matter` is a NOT NULL
        // varchar(255), which '' and '   ' both satisfy, so without this a
        // chain-of-custody row could be filed with no stated purpose at all -- and the
        // feed summary would read: run for "   ". Rejected BEFORE any byte streams,
        // and before the row exists, so a rejected export leaves no ledger entry to
        // explain away.
        $matter = trim($matter);
        if ($matter === '') {
            throw new InvalidArgumentException('A matter or purpose label is required.');
        }
        if (mb_strlen($matter) > self::MATTER_MAX_LENGTH) {
            throw new InvalidArgumentException('The matter label must be '.self::MATTER_MAX_LENGTH.' characters or fewer.');
        }

        // The ledger row's tenant columns are stamped by BelongsToTenant from the
        // AMBIENT context, and ExportRun::$fillable lists neither -- deliberately,
        // because a forgeable tenant column on an audit record is worse than an
        // inconvenient one. Widening $fillable would also be useless: the table's RLS
        // policy is `USING (...)` with no `WITH CHECK`, and Postgres reuses USING as
        // the INSERT check, so a mismatched tenant is rejected outright on the runtime
        // connection anyway.
        //
        // So the scope being exported must match the context we are running in. And
        // ExportFilters::toArray() omits tenant identity by design, so on a divergent
        // path the tenant actually exported would be UNRECOVERABLE from the record --
        // which is why this is an assertion here rather than a note for the caller.
        // Callers exporting for another tenant (a console command, a queued job) must
        // enter that tenant's context before calling begin().
        $ctx = app(TenantContext::class);
        if ($filters->tenantType !== $ctx->activeTenantType()
            || $filters->tenantId !== $ctx->activeTenantId()) {
            throw new InvalidArgumentException(
                'Refusing to record an export whose scope is not the active tenant.',
            );
        }

        $this->hashContext = hash_init('sha256');
        $this->rowCount = 0;

        // tenant_type / tenant_id are NOT passed: they are not fillable, so they would
        // be silently discarded by mass assignment while reading as load-bearing to
        // the next person. BelongsToTenant stamps them on `creating`, and the check
        // above is what makes that stamp equal to $filters' scope.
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
        // Loudly, not silently: bytes hashed outside an open run would never enter the
        // digest, and a stored digest that does not cover what the client received is
        // the one failure this record cannot survive.
        if ($this->run === null || $this->hashContext === null) {
            throw new LogicException('Cannot hash bytes outside an open run.');
        }

        hash_update($this->hashContext, $chunk);
    }

    public function countRow(): void
    {
        if ($this->run === null || $this->hashContext === null) {
            throw new LogicException('Cannot count a row outside an open run.');
        }

        $this->rowCount++;
    }

    public function finish(): void
    {
        // Terminal-guarded first: fail() then finish() must not re-certify a run
        // already marked failed by stamping `completed` and a digest over it.
        if ($this->terminal || $this->run === null || $this->hashContext === null) {
            return;
        }

        $digest = hash_final($this->hashContext);
        // Finalised contexts cannot be reused; nulling it turns a second finish() into
        // a no-op instead of a TypeError thrown after the headers have gone out,
        // inside the streamed response.
        $this->hashContext = null;

        // One transaction so the row and its outbox entry commit together. The
        // OutboxDispatcher writes the feed event into event_outbox INSIDE the caller's
        // transaction by contract; without one, a crash between the two leaves a
        // certified extract with no visibility entry. This runs after the last byte,
        // so it holds no transaction open across the stream.
        DB::transaction(function () use ($digest): void {
            $this->run->update([
                'row_count' => $this->rowCount,
                'sha256' => $digest,
                'status' => self::STATUS_COMPLETED,
            ]);

            $this->announce();
        });

        // Set AFTER the transaction, not before. If the outbox insert rolls back, the
        // row reverts to 'running' -- and an early flag would have silenced the
        // streaming caller's `finally { fail(ABORTED); }`, stranding a run that really
        // did deliver bytes at 'running' forever.
        $this->terminal = true;
    }

    /**
     * Mark a run that did not complete. Called from the streaming callback's failure
     * path; the row keeps a null digest, which is itself the signal that the artifact
     * on the far end is incomplete and must not be relied on.
     */
    public function fail(string $status = self::STATUS_FAILED): void
    {
        // No-op once terminal. A streaming caller records a disconnect with
        // `try { ...; finish(); } finally { fail(ABORTED); }`, and without this guard
        // that marks every SUCCESSFUL export aborted -- with the correct digest still
        // attached, so nothing about the row looks wrong.
        if ($this->terminal || $this->run === null) {
            return;
        }

        $this->terminal = true;
        $this->hashContext = null;

        $this->run->update([
            'row_count' => $this->rowCount,
            // Explicitly null, never left to the model's dirty state. If finish()'s
            // UPDATE threw, sha256 and status are still dirty on the instance and this
            // update() would flush that digest through alongside status='failed' --
            // certifying bytes the client never fully received, and contradicting this
            // class's own invariant that a failed row keeps a null digest.
            'sha256' => null,
            'status' => $status,
        ]);
    }

    /** Has this run already reached a terminal state? */
    public function isFinished(): bool
    {
        return $this->terminal;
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
