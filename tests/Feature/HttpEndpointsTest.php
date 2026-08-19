<?php

declare(strict_types=1);

/**
 * The HTTP surface: five session-authed /api/v1/vb-compliance-export routes.
 *
 * These are full host-integrated feature tests — the plugin is signed, installed,
 * booted (so its routes are live) and enabled for the tenant, and the acting user's
 * permissions come from the REAL resolver (role bundle + manifest permissionGrants
 * + membership overrides). Each test then drives a real request through the
 * `session-api` middleware, so what is asserted here is what a browser gets.
 *
 * TWO THINGS THIS FILE EXISTS TO PIN DOWN:
 *
 *   1. `values=1` is checked in the CONTROLLER, not in middleware, because it is
 *      conditional on a query parameter. It must fail closed and return BEFORE a
 *      single byte streams — once a StreamedResponse has begun, the status code can
 *      no longer change, and a 200 carrying raw field values to a caller without the
 *      grant is not recoverable afterwards. A refused export must also leave NO
 *      ledger row: a chain-of-custody entry for an export that never happened is
 *      itself a false record.
 *
 *   2. Nothing that a request can contain may reach the user as a 500. ExportFilters
 *      and ExportRunRecorder::begin() both throw InvalidArgumentException on input
 *      the controller is responsible for rejecting first — an inverted range, a
 *      non-string or empty filter element, a non-row control family, a blank matter.
 *      Each is asserted here as a clean 4xx.
 */

use App\Models\AuditEvent;
use App\Plugins\PluginLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportRunRecorder;
use Vctrs\Plugins\VbComplianceExport\Models\ExportRun;

require_once __DIR__.'/../bootstrap.php';

// The install extracts the plugin to storage/app/plugins/<slug> — a non-transactional
// on-disk write that survives the DB rollback, so it has to be swept per test.
afterEach(function () {
    File::deleteDirectory(storage_path('app/plugins/vb-compliance-export'));
});

/**
 * Install + boot the plugin (routes live), enable it for the tenant, and return a
 * user holding $role. Permissions are NOT stubbed: the manifest's permissionGrants
 * are what hand $role its permissions, through the real PermissionResolver, so a
 * grant this plugin does not declare is a grant the test cannot accidentally invent.
 *
 * @param  list<string>  $overrides  membership overrides, `+perm` / `-perm`. A `-`
 *                                   beats both the role bundle and permissionGrants,
 *                                   which is the only way to write a true negative.
 */
function httpBootAs(string $role = 'rooftop_owner', array $overrides = []): App\Models\User
{
    expect(getenv('PLUGIN_PRIV'))->not->toBeFalse();

    $user = pluginTestUser($role, $overrides);
    $ctx = pluginBindTenant($user->id);

    pluginInstallSignedAndBoot($ctx);
    app(PluginLifecycle::class)->enable('vb-compliance-export');

    return $user;
}

/** The well-formed scope every happy-path request uses. */
function httpBaseQuery(): string
{
    return '?from=2026-01-01&to=2026-12-31&matter=FTC+annual+review';
}

function httpUrl(string $path, string $query = ''): string
{
    return '/api/v1/vb-compliance-export/'.$path.$query;
}

/**
 * One in-range audit event for the acting tenant. created_at is restamped through the
 * query builder for the same reason AuditEventReaderTest does it: AuditEvent sets
 * $timestamps = false and the date cast truncates.
 */
function httpAuditRow(array $overrides = []): AuditEvent
{
    $attrs = array_merge([
        'id' => (string) Str::uuid(),
        'tenant_type' => 'rooftop',
        'tenant_id' => PLUGIN_TEST_TENANT,
        'actor_id' => '22222222-2222-2222-2222-222222222222',
        'actor_type' => 'user',
        'procedure' => 'inventory.admin.update',
        'action' => 'update',
        'resource_type' => 'inventory_vehicles',
        'resource_id' => 'veh-1',
        'before_json' => ['price' => 1, 'vin' => 'AAA'],
        'after_json' => ['price' => 2, 'vin' => 'BBB'],
        'trace_id' => (string) Str::uuid(),
        'created_at' => '2026-06-15 12:00:00',
    ], $overrides);

    $e = new AuditEvent;
    $e->forceFill($attrs);
    $e->save();

    DB::table('audit_events')->where('id', $attrs['id'])->update([
        'created_at' => $attrs['created_at'],
    ]);

    return $e;
}

it('rejects an unauthenticated request', function () {
    httpBootAs();

    $this->getJson(httpUrl('coverage', httpBaseQuery()))->assertStatus(401);
});

it('gates every route on its declared permission', function () {
    // `employee` appears in no permissionGrants entry, so it holds none of the three.
    $user = httpBootAs('employee');

    $this->actingAs($user)->getJson(httpUrl('coverage', httpBaseQuery()))->assertStatus(403);
    $this->actingAs($user)->getJson(httpUrl('filters', httpBaseQuery()))->assertStatus(403);
    $this->actingAs($user)->get(httpUrl('export.json', httpBaseQuery()))->assertStatus(403);
    $this->actingAs($user)->get(httpUrl('export.csv', httpBaseQuery()))->assertStatus(403);
    $this->actingAs($user)->getJson(httpUrl('runs'))->assertStatus(403);
});

it('returns the coverage report in the canonical envelope', function () {
    $user = httpBootAs();
    httpAuditRow();

    $this->actingAs($user)
        ->getJson(httpUrl('coverage', httpBaseQuery()))
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonStructure([
            'traceId',
            'data' => ['families', 'notEvidenceable', 'platformGaps', 'canIncludeValues'],
        ]);
});

it('passes the coverage report through untouched, including excluded_by_filter and crossCut', function () {
    // The UI renders both. A controller that reshaped the reporter's output would
    // silently drop the fourth state and the double-counting marker.
    $user = httpBootAs();
    httpAuditRow();

    $response = $this->actingAs($user)->getJson(
        httpUrl('coverage', httpBaseQuery().'&family[]='.ControlFamilyMap::SECURE_DISPOSAL),
    )->assertOk();

    $families = collect($response->json('data.families'));

    expect($families)->toHaveCount(count(ControlFamilyMap::families()));
    expect($families->firstWhere('key', ControlFamilyMap::ACTIVITY_MONITORING)['crossCut'])->toBeTrue();
    expect($families->firstWhere('key', ControlFamilyMap::CHANGE_MANAGEMENT)['state'])
        ->toBe('excluded_by_filter');
});

it('reports that the caller cannot include values without the grant', function () {
    // read_only_auditor is granted exports.run + runs.read by the manifest, and
    // deliberately NOT values.include.
    $auditor = httpBootAs('read_only_auditor');

    $this->actingAs($auditor)
        ->getJson(httpUrl('coverage', httpBaseQuery()))
        ->assertJsonPath('data.canIncludeValues', false);

    $owner = pluginTestUser('rooftop_owner');

    $this->actingAs($owner)
        ->getJson(httpUrl('coverage', httpBaseQuery()))
        ->assertJsonPath('data.canIncludeValues', true);
});

it('refuses values=1 without the values grant, before streaming a byte', function () {
    $auditor = httpBootAs('read_only_auditor');
    httpAuditRow();

    $response = $this->actingAs($auditor)
        ->getJson(httpUrl('export.json', httpBaseQuery().'&values=1'));

    $response->assertStatus(403)->assertJsonPath('status', 'error');

    // Not a stream at all: the refusal happened before the response could begin.
    expect($response->baseResponse)->not->toBeInstanceOf(StreamedResponse::class);
    // And no chain-of-custody row for an export that never happened.
    expect(ExportRun::query()->count())->toBe(0);
});

it('lets an auditor run a redacted export but never a full-value one', function () {
    $auditor = httpBootAs('read_only_auditor');
    httpAuditRow();

    $ok = $this->actingAs($auditor)->get(httpUrl('export.json', httpBaseQuery()));
    $ok->assertOk();

    $bundle = json_decode($ok->streamedContent(), true);
    expect($bundle['header']['valuesIncluded'])->toBeFalse();

    $this->actingAs($auditor)
        ->get(httpUrl('export.csv', httpBaseQuery().'&values=1'))
        ->assertStatus(403);
});

it('treats an absent or malformed values parameter as redacted', function () {
    $user = httpBootAs();
    httpAuditRow();

    $response = $this->actingAs($user)->get(httpUrl('export.json', httpBaseQuery().'&values=maybe'));

    $response->assertOk();
    expect(json_decode($response->streamedContent(), true)['header']['valuesIncluded'])->toBeFalse();
});

it('includes values when the caller holds the grant and asks for them', function () {
    $user = httpBootAs();
    httpAuditRow();

    $response = $this->actingAs($user)->get(httpUrl('export.json', httpBaseQuery().'&values=1'));

    $response->assertOk();
    expect(json_decode($response->streamedContent(), true)['header']['valuesIncluded'])->toBeTrue();
    expect(ExportRun::query()->firstOrFail()->values_included)->toBeTrue();
});

it('rejects a range whose end precedes its start', function () {
    // ExportFilters throws on this; it must never surface as a 500.
    $user = httpBootAs();

    $this->actingAs($user)
        ->getJson(httpUrl('export.json', '?from=2026-12-31&to=2026-01-01&matter=FTC+annual+review'))
        ->assertStatus(422);

    expect(ExportRun::query()->count())->toBe(0);
});

it('rejects a non-uuid actor id before opening a ledger row', function () {
    // audit_events.actor_id is a Postgres uuid column, so any other string reaches
    // whereIn() and raises SQLSTATE 22P02 -- a 500, and with begin() ahead of the query
    // a permanent orphan run at 'running' for an export that emitted nothing.
    $user = httpBootAs();

    $this->actingAs($user)
        ->getJson(httpUrl('export.json', httpBaseQuery().'&actorId[]=not-a-uuid'))
        ->assertStatus(422);

    expect(ExportRun::query()->count())->toBe(0);
});

it('rejects a control character in the matter label', function () {
    // A NUL survives trim() (stripped only at the ends) and passes string|min|max, then
    // streams bytes, makes finish() throw on the outbox payload -- so the delivered
    // artifact says "complete": true with NO digest -- and PDO truncates the bound
    // parameter at the NUL, so the ledger's stated purpose silently differs from the
    // one in the artifact header.
    $user = httpBootAs();

    $this->actingAs($user)
        ->getJson(httpUrl('export.json', '?from=2026-01-01&to=2026-12-31&matter=abc%00def'))
        ->assertStatus(422);

    expect(ExportRun::query()->count())->toBe(0);
});

it('rejects an associative filter array', function () {
    // Caught only by the InvalidArgumentException handler: ExportFilters'
    // array_is_list() guard has no validation rule above it.
    $user = httpBootAs();

    $this->actingAs($user)
        ->getJson(httpUrl('coverage', httpBaseQuery().'&family[k]=change_management'))
        ->assertStatus(422);
});

it('requires a matter label so every extract has a stated purpose', function () {
    $user = httpBootAs();

    $this->actingAs($user)
        ->getJson(httpUrl('export.json', '?from=2026-01-01&to=2026-12-31'))
        ->assertStatus(422);

    expect(ExportRun::query()->count())->toBe(0);
});

it('rejects a whitespace-only matter rather than filing a blank purpose', function () {
    // ExportRunRecorder::begin() trims and rejects this too, but as an
    // InvalidArgumentException — the controller has to get there first.
    $user = httpBootAs();

    $this->actingAs($user)
        ->getJson(httpUrl('export.json', '?from=2026-01-01&to=2026-12-31&matter=%20%20%20%20%20'))
        ->assertStatus(422);

    expect(ExportRun::query()->count())->toBe(0);
});

it('rejects a control family that cannot filter rows', function () {
    // access_controls is a memberships snapshot; filtering on it makes the aggregate
    // empty BY CONSTRUCTION. ExportFilters throws — this must be a clean 422.
    $user = httpBootAs();

    $this->actingAs($user)
        ->getJson(httpUrl('export.json', httpBaseQuery().'&family[]='.ControlFamilyMap::ACCESS_CONTROLS))
        ->assertStatus(422);

    $this->actingAs($user)
        ->getJson(httpUrl('coverage', httpBaseQuery().'&family[]='.ControlFamilyMap::ACTIVITY_MONITORING))
        ->assertStatus(422);

    expect(ExportRun::query()->count())->toBe(0);
});

it('rejects a non-string or empty filter element', function () {
    // These reach whereIn(); a non-string element is an injection path, not merely a
    // type error, and an empty string trips ExportFilters' own guard.
    $user = httpBootAs();

    $this->actingAs($user)
        ->getJson(httpUrl('export.json', httpBaseQuery().'&actorId[0][]=nested'))
        ->assertStatus(422);

    $this->actingAs($user)
        ->getJson(httpUrl('export.json', httpBaseQuery().'&action[]='))
        ->assertStatus(422);

    expect(ExportRun::query()->count())->toBe(0);
});

it('streams the JSON bundle as a named attachment and records the run', function () {
    $user = httpBootAs();
    httpAuditRow();

    $response = $this->actingAs($user)->get(httpUrl('export.json', httpBaseQuery()));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('application/json');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment');
    expect($response->headers->get('Content-Disposition'))->toContain('.json');

    $body = $response->streamedContent();
    expect(json_decode($body, true))->toBeArray();

    $run = ExportRun::query()->firstOrFail();
    expect($run->status)->toBe(ExportRunRecorder::STATUS_COMPLETED);
    expect($run->matter)->toBe('FTC annual review');
    expect($run->format)->toBe('json');
    expect($run->sha256)->toBe(hash('sha256', $body));
});

it('streams the CSV companion as a text/csv attachment', function () {
    $user = httpBootAs();
    httpAuditRow();

    $response = $this->actingAs($user)->get(httpUrl('export.csv', httpBaseQuery()));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/csv');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment');
    expect($response->headers->get('Content-Disposition'))->toContain('.csv');
    expect($response->streamedContent())->toContain('control_family');
});

it('lists run history for the chain of custody', function () {
    $user = httpBootAs();
    httpAuditRow();

    $this->actingAs($user)->get(httpUrl('export.json', httpBaseQuery()))
        ->assertOk()
        ->streamedContent();

    $this->actingAs($user)
        ->getJson(httpUrl('runs'))
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.runs.0.matter', 'FTC annual review')
        ->assertJsonPath('data.runs.0.status', ExportRunRecorder::STATUS_COMPLETED)
        ->assertJsonStructure(['data' => ['runs' => [['id', 'matter', 'actorId', 'format',
            'valuesIncluded', 'rowCount', 'sha256', 'status', 'createdAt']]]]);
});

it('offers filter facets, and only families that can actually filter rows', function () {
    $user = httpBootAs();
    httpAuditRow();

    $response = $this->actingAs($user)
        ->getJson(httpUrl('filters', httpBaseQuery()))
        ->assertOk()
        ->assertJsonStructure(['data' => ['actions', 'resourceTypes', 'actorIds', 'families']]);

    $keys = collect($response->json('data.families'))->pluck('key')->all();

    expect($keys)->toEqualCanonicalizing(ControlFamilyMap::rowFamilies());
    expect($keys)->not->toContain(ControlFamilyMap::ACCESS_CONTROLS);
    expect($keys)->not->toContain(ControlFamilyMap::ACTIVITY_MONITORING);

    // The facets are the range's real options, not the filters already applied.
    expect($response->json('data.actions'))->toContain('update');
    expect($response->json('data.resourceTypes'))->toContain('inventory_vehicles');
});
