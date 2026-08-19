<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Http\Controllers;

use App\Rbac\PermissionResolver;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vctrs\Plugins\VbComplianceExport\Compliance\ComplianceExportService;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportRunRecorder;

/**
 * The export surface: filter facets, the coverage preview, and the two streamed
 * artifacts.
 *
 * This class is the boundary between untrusted request input and a pipeline that
 * assumes it has already been validated. ExportFilters' constructor and
 * ExportRunRecorder::begin() both throw InvalidArgumentException on input a request
 * can carry -- an inverted range, a non-string or empty filter element, a control
 * family that cannot filter rows, a blank or oversized matter. None of those may
 * reach the user as a 500, so each is rejected by a rule here FIRST, and the
 * constructors' own throws are additionally mapped to 422 as a backstop rather than
 * relied on as the primary check.
 *
 * NOT imported here, deliberately: App\Models\*. tools/plugin-lint.php enforces a
 * per-file allowlist for the two sanctioned core-model imports and this file is not
 * on it.
 */
class ExportsController
{
    private const VALUES_PERMISSION = 'vb-compliance-export.values.include.rooftop';

    /**
     * A controller-only floor. ExportRunRecorder::begin() enforces only non-blank and
     * MATTER_MAX_LENGTH, so this minimum is NOT shared with it -- a job or console
     * caller can legitimately file a 1-character matter. The maximum IS shared, via
     * ExportRunRecorder::MATTER_MAX_LENGTH below.
     */
    private const MATTER_MIN_LENGTH = 3;

    /** No C0/C7F control characters in any free-text input that reaches the artifact. */
    private const NO_CONTROL_CHARS = 'regex:/^[^\x00-\x1F\x7F]+$/';

    public function __construct(private readonly ComplianceExportService $service) {}

    public function filters(Request $request): JsonResponse
    {
        $facets = $this->service->facets($this->filtersFrom($request, requireMatter: false));

        return ApiResponse::success([
            'actions' => $facets['actions'],
            'resourceTypes' => $facets['resourceTypes'],
            'actorIds' => $facets['actorIds'],
            // rowFamilies(), NOT families(). access_controls is a memberships snapshot
            // and activity_monitoring is a derived cross-cut, so familyFor() can never
            // return either -- offering them here would let the UI build a scope that
            // is empty by construction, and ExportFilters would then reject it.
            'families' => array_map(static fn (string $k): array => [
                'key' => $k,
                'label' => ControlFamilyMap::label($k),
                'citation' => ControlFamilyMap::citation($k),
            ], ControlFamilyMap::rowFamilies()),
        ]);
    }

    public function coverage(Request $request): JsonResponse
    {
        $report = $this->service->coverage($this->filtersFrom($request, requireMatter: false));

        // Passed through untouched otherwise: the report's fourth state
        // (excluded_by_filter) and each family's crossCut flag are rendered by the UI,
        // and reshaping the report here is how they would silently disappear.
        //
        // Drives whether the UI renders the "include raw values" checkbox at all.
        $report['canIncludeValues'] = $this->canIncludeValues();

        return ApiResponse::success($report);
    }

    public function exportJson(Request $request): StreamedResponse|JsonResponse
    {
        return $this->export($request, 'json');
    }

    public function exportCsv(Request $request): StreamedResponse|JsonResponse
    {
        return $this->export($request, 'csv');
    }

    private function export(Request $request, string $format): StreamedResponse|JsonResponse
    {
        $filters = $this->filtersFrom($request, requireMatter: true);

        // boolean() is the fail-closed reading: only 1/true/on/yes are true, so an
        // absent, empty or malformed parameter means REDACTED rather than an error.
        $wantsValues = $request->boolean('values');

        // Checked here rather than in middleware because it is conditional on a query
        // parameter. Fail closed and return BEFORE a single byte streams -- once the
        // response has begun the status code can no longer be changed, and raw field
        // values already delivered cannot be recalled. Returning before the service is
        // touched is also what keeps a refused export off the ledger: a
        // chain-of-custody row for an export that never happened is a false record.
        if ($wantsValues && ! $this->canIncludeValues()) {
            return ApiResponse::error(
                'Including raw field values requires the '.self::VALUES_PERMISSION.' permission.',
                403,
            );
        }

        // Re-asserted rather than reusing $wantsValues alone. The guard above already
        // makes these equal, and that is the point: if the guard is ever weakened, the
        // artifact still describes itself honestly instead of silently carrying values
        // the caller was not entitled to.
        $includeValues = $wantsValues && $this->canIncludeValues();

        $ctx = app(TenantContext::class);
        $matter = trim((string) $request->input('matter', ''));

        // The service constructs its recorder and calls begin() SYNCHRONOUSLY, before
        // returning the StreamedResponse, so a throw from begin() lands here with
        // nothing on the wire. The response's own callback runs later, outside this
        // try -- its failures are handled inside the writer, which is the only place
        // they can be, since the headers are gone by then.
        try {
            return $format === 'json'
                ? $this->service->streamJson($filters, $ctx->userId(), $matter, $includeValues)
                : $this->service->streamCsv($filters, $ctx->userId(), $matter, $includeValues);
        // Defence in depth, and UNREACHABLE today -- do not describe it otherwise.
        // filtersFrom() catches ExportFilters' own guards (including array_is_list(),
        // which has no validation rule above it), and every begin() guard is
        // pre-blocked by a rule: blank matter by required+trim+min, oversize by max,
        // and a divergent tenant is impossible because the filters are built from the
        // same TenantContext. Kept so a future throw cannot surface as a 500, but it is
        // not currently exercised by any input.
        } catch (InvalidArgumentException $e) {
            // begin() rejects a blank/oversized matter and a scope that is not the
            // active tenant. The rules above already reject the first; the second
            // cannot occur here (filtersFrom() builds the scope FROM the active
            // context). This is a backstop so neither can ever be a 500.
            throw ValidationException::withMessages(['export' => $e->getMessage()]);
        }
    }

    private function canIncludeValues(): bool
    {
        return app(PermissionResolver::class)->grants(
            app(TenantContext::class)->permissions(),
            self::VALUES_PERMISSION,
        );
    }

    private function filtersFrom(Request $request, bool $requireMatter): ExportFilters
    {
        // Normalise BEFORE validating, so `matter=%20%20%20` fails `required` here
        // rather than passing a length rule and then being trimmed to '' by
        // ExportRunRecorder::begin(), which would throw instead of returning a 422.
        //
        // The host's global TrimStrings + ConvertEmptyStringsToNull already do this on
        // a web request, so this is redundant THERE and deliberately kept anyway: the
        // guarantee this controller makes must not depend on the middleware stack it
        // happens to be mounted under.
        $raw = $request->input('matter');
        if (is_string($raw)) {
            $request->merge(['matter' => trim($raw)]);
        }

        // Element rules differ by field: actorId is `uuid` (the column's real type),
        // family is Rule::in(rowFamilies()), and the free-text lists carry min:1 plus
        // the control-character guard. min:1 matters because '' passes `string` and
        // ExportFilters rejects empty elements -- they reach whereIn(), where
        // Grammar::parameter() would inline rather than bind them.
        $rules = [
            'from' => ['required', 'date'],
            'to' => ['required', 'date'],
            'actorId' => ['sometimes', 'array'],
            // uuid, not just string: audit_events.actor_id is a Postgres uuid column,
            // so any other string reaches whereIn() and raises SQLSTATE 22P02 -- a 500
            // AND, because begin() opens the ledger row first, a permanent orphan run
            // at status='running' for an export that emitted nothing.
            'actorId.*' => ['string', 'uuid'],
            'action' => ['sometimes', 'array'],
            'action.*' => ['string', 'min:1', self::NO_CONTROL_CHARS],
            'resourceType' => ['sometimes', 'array'],
            'resourceType.*' => ['string', 'min:1', self::NO_CONTROL_CHARS],
            'family' => ['sometimes', 'array'],
            // Constrained to rowFamilies(): the other two families are not filterable,
            // and ExportFilters throws on them. This turns that throw into a 422 that
            // names the offending value.
            'family.*' => ['string', Rule::in(ControlFamilyMap::rowFamilies())],
        ];

        if ($requireMatter) {
            // Chain of custody requires a stated purpose; an unlabelled extract is
            // not answerable to "who pulled this and why".
            $rules['matter'] = [
                'required', 'string',
                'min:'.self::MATTER_MIN_LENGTH, 'max:'.ExportRunRecorder::MATTER_MAX_LENGTH,
                // A NUL survives trim() (it is stripped only at the ends) and passes
                // string|min|max, then streams bytes, makes finish() throw when the
                // outbox payload is written -- so the delivered artifact says
                // "complete": true with NO digest -- and PDO truncates the bound
                // parameter at the NUL, so the ledger's stated purpose silently differs
                // from the one in the artifact header.
                self::NO_CONTROL_CHARS,
            ];
        }

        $data = $request->validate($rules);

        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->endOfDay();

        // Rejected here rather than left to ExportFilters: an inverted range yields
        // zero rows, and the pipeline would then sign and ledger an empty artifact
        // that READS AS "no activity in this period".
        if ($to->lessThan($from)) {
            throw ValidationException::withMessages([
                'to' => 'The end of the range must not precede its start.',
            ]);
        }

        $ctx = app(TenantContext::class);

        try {
            return new ExportFilters(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                $from,
                $to,
                $data['actorId'] ?? [],
                $data['action'] ?? [],
                $data['resourceType'] ?? [],
                $data['family'] ?? [],
            );
        } catch (InvalidArgumentException $e) {
            // Backstop, not the primary check. Every constructor guard has a rule
            // above; this exists so that adding a guard there can never turn a
            // malformed request into a 500 before a rule catches up with it.
            throw ValidationException::withMessages(['filters' => $e->getMessage()]);
        }
    }
}
