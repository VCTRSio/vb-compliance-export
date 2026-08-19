# Compliance Export Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship `vb-compliance-export`, an external VCTRbase marketplace plugin that streams a scoped, attested, FTC-Safeguards-shaped evidence package out of `public.audit_events`.

**Architecture:** A layered pipeline. `AuditEventReader` is the sole importer of `App\Models\AuditEvent` and exposes two reads — a cheap `GROUP BY` aggregate (drives the COVERAGE section and the per-actor activity summary) and a keyset-paginated `Generator` (drives the streamed rows). Rows flow through `ControlFamilyMap` then `RedactionPolicy` into one of two streaming formatters. `ExportRunRecorder` brackets the stream with a fail-closed chain-of-custody ledger row.

**Tech Stack:** PHP 8.3 / Laravel (host-provided), Pest, Postgres 16 with FORCE row-level security, React 19 via host injection, Vite 6 ESM lib build, Vitest.

**Read before starting:** `docs/superpowers/specs/2026-08-17-compliance-export-design.md` in this repo. It is the contract. Where this plan and the spec disagree, the spec wins — stop and report the discrepancy.

## Global Constraints

- **CORE FIREWALL — ZERO `vctrbase-php` edits.** After every task, `git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain` must be empty. Reading and importing core classes is fine; editing core is not. If you believe a core change is required, **HALT and report** — it is a separate owner-gated round, never bundled here.
- Core is pinned at **`f7ad1f7`**. Core `master` moves during this build from concurrent workstreams, so never resolve core as `HEAD`.
- **Any new tenant table carries fail-closed FORCE-RLS:** `ENABLE ROW LEVEL SECURITY` + `<table>_tenant_isolation` policy (with the `app.bypass_rls` escape and `app.tenant_type`/`app.tenant_id` match) + `FORCE ROW LEVEL SECURITY` + `OWNER TO postgres` + the `pg_roles`-guarded `app_user` grant. Applied unconditionally, outside any `Schema::hasTable` guard.
- PHP namespace: `Vctrs\Plugins\VbComplianceExport`. Provider: `VbComplianceExportServiceProvider`.
- Permission keys are slug-prefixed: `vb-compliance-export.<resource>.<action>.<scope>`.
- Signing key id `angusfox-ed25519-2026`, pubkey `Jf8T1JxrKQMZDJhVa5IsbY8GHFPUEHkEdUxaOE6ildw=`.
- UI is a **client-fetch ESM dist bundle, never Inertia**. `react`, `react-dom`, `react-dom/client` are the only Vite externals and come from `host` at mount.
- Full gate, green, run as the **whole suite and never per-file**: `bash scripts/test-in-app.sh` (Pest, including `SignedInstallBootTest` and `SigningByteCompatTest`) + `npm run test` (Vitest) + `npm run build` + **`php tools/plugin-lint.php`**. The linter is a CI step, so a task that skips it can leave the build red for tasks without noticing — that is exactly what happened between Tasks 4 and 8.
- `tools/plugin-lint.php` carries a per-file `SANCTIONED_CORE_MODEL_IMPORTS` allowlist. It is the mechanical enforcement of the sole-importer contract: `App\Models\AuditEvent` is permitted **only** in `src/Compliance/AuditEventReader.php` and `App\Models\Membership` **only** in `src/Compliance/MembershipRosterReader.php`. Adding either anywhere else fails the build. Do not widen it.
- **Do NOT** add a `beforeEach` migration hook for plugin tables — creating them inside the owner-connection test transaction deadlocks any job on the `app_user` RLS connection. Pre-migrate COMMITTED in `scripts/test-in-app.sh`.
- **Do NOT** copy test mocks from `vb-loaner-fleet`, `vb-looker-studio`, `vb-google-business-profile`, `vb-hrizn` or `vb-vendor-manager` — their stale 3-arg `StaffDirectory::lookup` mocks fatal against current core.
- `audit_events.created_at` is DB-defaulted and `AuditEvent` sets `$timestamps = false`. Fixtures must set `created_at` explicitly.
- **HALT AT READY-TO-RELEASE.** No merge to `main`, no push, no tag, no `gh repo create`, no publish, no marketplace submission. Committing to the local `feat/compliance-export` branch is expected and fine.
- Work on branch `feat/compliance-export`. It already exists and already holds the design spec.

## File Structure

| Path | Responsibility |
|---|---|
| `plugin.spec.json` | Generator input. Retained as the source of truth for manifest regeneration. |
| `manifest.json` | Generated. Permissions, grants, nav, UI entry, `distribution: extracted`. |
| `src/VbComplianceExportServiceProvider.php` | `PluginModule` contract. Registers routes. No widgets. |
| `src/routes.php` | Five session-authed routes, each `can:`-gated. |
| `src/Models/ExportRun.php` | Chain-of-custody ledger row. |
| `src/Compliance/ControlFamilyMap.php` | `(resource_type, action)` → control family. Reviewed domain content. |
| `src/Compliance/RedactionPolicy.php` | Fail-closed value redaction + the non-PII value allowlist. |
| `src/Compliance/AuditEventReader.php` | **Sole** importer of `App\Models\AuditEvent`. `aggregate()` + `stream()`. |
| `src/Compliance/CoverageReporter.php` | Three-state per-family coverage + the not-evidenceable list. |
| `src/Compliance/MembershipRosterReader.php` | **Sole** importer of `App\Models\Membership`. Access-control snapshot. |
| `src/Compliance/ExportRunRecorder.php` | Ledger lifecycle, running SHA-256, `FeedEventRequested`. |
| `src/Compliance/ExportFilters.php` | Validated, immutable filter value object. |
| `src/Compliance/JsonBundleWriter.php` | Canonical streamed artifact. |
| `src/Compliance/CsvWriter.php` | Supplementary streamed flat listing. |
| `src/Compliance/ComplianceExportService.php` | Orchestration. |
| `src/Http/Controllers/ExportsController.php` | `/filters`, `/coverage`, `/export.json`, `/export.csv`. |
| `src/Http/Controllers/RunsController.php` | `/runs`. |
| `database/migrations/*_create_vb_compliance_export_runs_table.php` | Ledger table + FORCE-RLS. |
| `ui/entry.tsx` | Single-page UI: filters, coverage panel, downloads, run history. |
| `scripts/test-in-app.sh` | Harness, pinned to core `f7ad1f7`, with a committed plugin pre-migrate. |
| `tests/**` | Pest suite (see each task). |

---

### Task 1: Scaffold the repo, harden the harness, land the ledger table

Produces a gate-green skeleton with the FORCE-RLS ledger table and nothing domain-specific.

**Files:**
- Create: `plugin.spec.json`
- Create (generated): the whole module skeleton — `manifest.json`, `src/VbComplianceExportServiceProvider.php`, `src/routes.php`, `src/Models/ExportRun.php`, `src/Http/Controllers/{ExportsController,RunsController}.php`, `database/migrations/*_create_vb_compliance_export_runs_table.php`, `ui/entry.tsx`, `ui/plugin-ui/client.ts`, `ui/__tests__/entry.test.tsx`, `tests/{SignedInstallBootTest,SigningByteCompatTest,bootstrap}.php`, `scripts/{test-in-app.sh,build-zip.sh}`, `tools/{sign,verify,plugin-lint}.php`, `.github/workflows/{release,ci}.yml`, `package.json`, `vite.plugin.config.ts`, `LICENSE`, `CHANGELOG.md`
- Modify: `scripts/test-in-app.sh` (pin core ref; add the committed plugin pre-migrate)
- Modify: `src/Models/ExportRun.php` (casts, `$hidden`)
- Create: `docs/test-harness-notes.md` (real helper signatures for Tasks 9–11)

**Interfaces:**
- Consumes: nothing.
- Produces: `Vctrs\Plugins\VbComplianceExport\Models\ExportRun` with columns `id, tenant_type, tenant_id, actor_id, matter, filters_json, format, values_included, row_count, sha256, status, created_at, updated_at`; a working `bash scripts/test-in-app.sh`.

- [ ] **Step 1: Preflight the generator's environment**

Run:
```bash
php -v | head -1; php -r "var_dump(extension_loaded('sodium'));"; command -v node; node -v
```
Expected: PHP >= 8.3, `bool(true)` for sodium, a node path and version. **HALT and report** if any fails. Do **not** run `gh auth status` and do **not** create a GitHub repo — the generator skill's Steps 5–6 are forbidden here by the release guardrail.

- [ ] **Step 2: Write `plugin.spec.json`**

`filters_json` is declared `text`, not a JSON column, because the generator's field-type map has no `jsonb` case (`Generator.php:253`). The model casts it to `array`, which round-trips through `text` correctly, and nothing ever queries inside it. No `widgets` key — v1 ships no dashboard cards, and the manifest `widgets[]` / `widgets()` contract requires both or neither.

```json
{
  "specVersion": 1,
  "tier": "module",
  "slug": "vb-compliance-export",
  "name": "Compliance Export",
  "navLabel": "Compliance Export",
  "navIcon": "fileCheck",
  "description": "Export a scoped, attested change-control evidence package from the platform audit log, organised into FTC Safeguards Rule 314.4 control families, with a declared-coverage section stating what the platform does not log.",
  "author": "Carmelo Santana",
  "category": "compliance",
  "visibility": "marketplace",
  "publisher": { "org": "VCTRSio", "keyId": "angusfox-ed25519-2026" },
  "permissions": [
    { "resource": "exports", "actions": ["run"], "scope": "rooftop" },
    { "resource": "values", "actions": ["include"], "scope": "rooftop" },
    { "resource": "runs", "actions": ["read"], "scope": "rooftop" }
  ],
  "permissionGrants": {
    "vb-compliance-export.exports.run.rooftop": [
      "agency_owner", "agency_admin", "group_owner", "group_admin",
      "rooftop_owner", "rooftop_admin", "read_only_auditor"
    ],
    "vb-compliance-export.values.include.rooftop": [
      "agency_owner", "agency_admin", "group_owner", "group_admin",
      "rooftop_owner", "rooftop_admin"
    ],
    "vb-compliance-export.runs.read.rooftop": [
      "agency_owner", "agency_admin", "group_owner", "group_admin",
      "rooftop_owner", "rooftop_admin", "read_only_auditor"
    ]
  },
  "models": [
    {
      "name": "ExportRun",
      "table": "runs",
      "fields": [
        { "name": "actor_id", "type": "uuid", "index": true },
        { "name": "matter", "type": "string" },
        { "name": "filters_json", "type": "text" },
        { "name": "format", "type": "string" },
        { "name": "values_included", "type": "boolean" },
        { "name": "row_count", "type": "integer", "nullable": true },
        { "name": "sha256", "type": "string", "nullable": true },
        { "name": "status", "type": "string" }
      ]
    }
  ],
  "api": { "resources": ["exports", "runs"] }
}
```

- [ ] **Step 3: Generate into a temp directory, then merge**

The generator refuses a non-empty target it did not write, and this repo already holds the committed spec. So generate elsewhere and copy in — this preserves the existing git history. Do **not** pass `--force`.

```bash
GEN=$(mktemp -d)
php "/home/carmelo/Work/VCTRS/vctrbase-toolbox/plugins/vb-plugin-generator/bin/generate-plugin" \
  plugin.spec.json --out "$GEN"
echo "exit=$?"
ls "$GEN/vb-compliance-export"
```
Expected: `exit=0` and a populated tree. Any non-zero exit is a **hard stop** — read stderr, fix `plugin.spec.json`, re-run. Surface any stderr warnings even on exit 0.

```bash
cp -R "$GEN/vb-compliance-export/." .
rm -rf "$GEN"
git status --short
```

- [ ] **Step 4: Verify the generated migration carries fail-closed FORCE-RLS**

Run:
```bash
grep -c "FORCE ROW LEVEL SECURITY" database/migrations/*_create_vb_compliance_export_runs_table.php
grep -n "tenant_isolation\|bypass_rls\|app.tenant_id\|app_user" database/migrations/*_create_vb_compliance_export_runs_table.php
```
Expected: the `FORCE` count is >= 1, and the policy, the `app.bypass_rls` escape, the `app.tenant_id` match, and the `pg_roles`-guarded `app_user` grant are all present. The generator does emit these (`Generator.php:245-265`), so a **failure here is a real finding — report it, do not silently hand-patch and move on.** Also confirm `applyRls()` is called outside the `Schema::hasTable` guard.

- [ ] **Step 5: Add casts and `$hidden` to the ledger model**

The generator writes `protected $hidden = [ // ];` empty by design. Nothing on this table is PII, and the controllers project explicitly rather than returning models, so leave `$hidden` empty but replace the placeholder comment with that reasoning. Add the casts:

In `src/Models/ExportRun.php`, inside the class body:
```php
    protected $casts = [
        // filters_json is a text column (the generator has no jsonb field type);
        // the array cast round-trips cleanly and nothing queries inside it.
        'filters_json' => 'array',
        'values_included' => 'boolean',
        'row_count' => 'integer',
    ];

    // Intentionally empty: this table holds no PII, and both controllers project
    // columns explicitly instead of returning the model, so nothing leaks by default.
    protected $hidden = [];
```

- [ ] **Step 6: Pin the harness to core `f7ad1f7` and pre-migrate plugin tables**

The template pins `HEAD` and never migrates the plugin's own tables. Both are wrong here: core `master` moves mid-build from concurrent workstreams, and a `beforeEach` migration hook is forbidden, so the pre-migrate must happen COMMITTED in this script.

In `scripts/test-in-app.sh`, add near the other env defaults:
```bash
CORE_REF="${CORE_REF:-f7ad1f7}"
```

Replace the worktree creation line:
```bash
  git -C "$MAIN" worktree add -f --detach "$WT" HEAD >/dev/null 2>&1
```
with:
```bash
  # Pin an explicit core SHA, never HEAD: core master advances during this build
  # from concurrent workstreams, and a moving target makes gate results irreproducible.
  git -C "$MAIN" worktree add -f --detach "$WT" "$CORE_REF" >/dev/null 2>&1
```

Then add the committed plugin pre-migrate immediately after the app's own migrate line inside the `docker compose run` command:
```bash
             php artisan migrate --force --no-interaction >/dev/null 2>&1 || true; \
             php artisan migrate --force --no-interaction --realpath --path=/plugin-src/database/migrations; \
```

- [ ] **Step 7: Run the full gate to establish a green baseline**

Run:
```bash
npm install
bash scripts/test-in-app.sh
npm run test
npm run build
```
Expected: Pest green including `SignedInstallBootTest` and `SigningByteCompatTest`; Vitest green; `dist/entry.js` written. If `SignedInstallBootTest` fails on an un-substituted assertion marker, report it — the generator injects those from the spec (`injectBootTestAssertions`) and a marker left behind is a real generator finding.

- [ ] **Step 8: Capture the real test-harness helper signatures**

Tasks 9–11 need three things this plan cannot state from outside the worktree: how a test authenticates a user into a tenant with a given permission set, how it reaches the `app_user` RLS connection, and how the generated Vitest spec fakes host injection. Resolve them **once, here**, so three later implementers do not each derive them differently.

The worktree exists after Step 7. Read, in it:
- `tests/Feature/Plugins/VbGratitude/Feature/HttpEndpointsTest.php` and whatever `TestCase` / `Pest.php` helper it uses to act as a tenant user with permissions
- the worktree's own RLS tests (`grep -rl "pgsql_app" tests/`) for how the RLS connection is obtained and how `app.tenant_type` / `app.tenant_id` get set
- this repo's generated `ui/__tests__/entry.test.tsx` for its host-injection mount harness

Write `docs/test-harness-notes.md` recording, for each: the exact helper name, its real signature, and a minimal copy-paste usage snippet. Where no helper exists, say so and record the concrete setup lines needed instead. Do **not** invent a helper that isn't there.

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```
Expected: empty — this step only reads the worktree.

- [ ] **Step 9: Prove the core firewall, then commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```
Expected: **empty output.**

```bash
git add -A
git commit -m "feat(scaffold): generate vb-compliance-export module skeleton

Ledger table vb_compliance_export_runs with fail-closed FORCE-RLS.
Harness pinned to core f7ad1f7 (never HEAD - core master moves mid-build)
with a committed plugin pre-migrate instead of a beforeEach hook.
Records the real test-harness helper signatures for later tasks."
```

---

### Task 2: `ControlFamilyMap` — the reviewed domain content

**Files:**
- Create: `src/Compliance/ControlFamilyMap.php`
- Test: `tests/Feature/ControlFamilyMapTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces:
  - `ControlFamilyMap::familyFor(?string $resourceType, string $action, bool $isSoftRemoval = false): string`
  - `ControlFamilyMap::isSoftRemoval(?array $before, ?array $after, ?string $procedure): bool`
  - `ControlFamilyMap::families(): array` — ordered family keys, including `access_controls` and `activity_monitoring`
  - `ControlFamilyMap::rowFamilies(): array` — only the families `familyFor()` can return
  - `ControlFamilyMap::label(string $family): string`
  - `ControlFamilyMap::citation(string $family): string`
  - `ControlFamilyMap::overrideTables(string $family): array` — **declaration order, not sorted**
  - Constants `CHANGE_MANAGEMENT`, `SECURE_DISPOSAL`, `RECORD_REMOVAL`, `SENSITIVE_DATA_ACCESS`, `PERSONNEL_TRAINING`, `SERVICE_PROVIDER_OVERSIGHT`, `ACCESS_CONTROLS`, `ACTIVITY_MONITORING`, `UNCLASSIFIED`

**Callers (Tasks 7 and 8) must compute `isSoftRemoval` before calling `familyFor`:**
```php
$isSoftRemoval = ControlFamilyMap::isSoftRemoval(
    $row['before_json'] ?? null,
    $row['after_json'] ?? null,
    $row['procedure'] ?? null,
);
$family = ControlFamilyMap::familyFor($row['resource_type'] ?? null, (string) ($row['action'] ?? ''), $isSoftRemoval);
```

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/ControlFamilyMapTest.php`:
```php
<?php

declare(strict_types=1);

use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap as M;

require_once __DIR__.'/../bootstrap.php';

it('routes record mutations to change management', function () {
    expect(M::familyFor('inventory_vehicles', 'create'))->toBe(M::CHANGE_MANAGEMENT);
    expect(M::familyFor('context_records', 'update'))->toBe(M::CHANGE_MANAGEMENT);
});

it('routes hard deletes to secure disposal', function () {
    expect(M::familyFor('inventory_vehicles', 'delete'))->toBe(M::SECURE_DISPOSAL);
});

it('routes a soft removal to record removal, not change management', function () {
    // AdminManageable::softDeleteWithReason() is an update() that sets deleted_at, so
    // the platform's PRIMARY removal mechanism audits as action='update'. Filing those
    // as change management understates record removal to a regulator.
    expect(M::familyFor('vault_documents', 'update', true))->toBe(M::RECORD_REMOVAL);
    expect(M::familyFor('inventory_vehicles', 'update', false))->toBe(M::CHANGE_MANAGEMENT);
});

it('detects a soft removal from a deleted_at transition even when untagged', function () {
    // VaultApiController:542 tags 'vault.delete' (does not match the admin pattern)
    // and vb-oem-cert CertificationController:298 tags nothing, so its procedure
    // falls back to 'update'. A procedure-only rule would miss BOTH.
    expect(M::isSoftRemoval(['deleted_at' => null], ['deleted_at' => '2026-08-19 10:00:00'], null))
        ->toBeTrue();
    // Tagged with no payload at all: the tag is all there is, so it stands.
    expect(M::isSoftRemoval(null, null, 'vault.admin.softDelete'))->toBeTrue();
});

it('refuses a soft-delete tag the payload contradicts', function () {
    // AuditContext::$procedure is a process-static that AuditObserver abandons on its
    // early returns, so a stale `.admin.softDelete` tag can be consumed by the NEXT
    // audited write. Trusting it filed a `create` as a 314.4(c)(6) record removal whose
    // own value cell read `deleted_at: (null) -> (null)` — a wrong row in front of a
    // regulator. The state overrules the tag.
    expect(M::isSoftRemoval(null, ['id' => 'x', 'deleted_at' => null], 'inventory.admin.softDelete'))
        ->toBeFalse();
    expect(M::familyFor('inventory_vehicles', 'create', false))->toBe(M::CHANGE_MANAGEMENT);

    // A payload with no deleted_at key at all cannot contradict the tag, so it stands.
    expect(M::isSoftRemoval(null, ['id' => 'x'], 'inventory.admin.softDelete'))->toBeTrue();
});

it('does not treat a restore as a removal', function () {
    // restoreSoftDeleted() clears deleted_at. Direction matters.
    expect(M::isSoftRemoval(['deleted_at' => '2026-08-19 10:00:00'], ['deleted_at' => null], null))
        ->toBeFalse();
});

it('does not treat an ordinary edit as a removal', function () {
    expect(M::isSoftRemoval(['price' => 1], ['price' => 2], 'update'))->toBeFalse();
    expect(M::isSoftRemoval(null, ['price' => 1], null))->toBeFalse();
});

it('files training completions under personnel and training, never unclassified', function () {
    // TrainingRecordController:63-72 writes action='training.record'. It is the ONLY
    // audit row a training record produces: StaffHubTrainingRecord is not in
    // AuditableRegistry and not allowlisted, so no observer row exists either.
    expect(M::familyFor('staff_hub_training_records', 'training.record'))
        ->toBe(M::PERSONNEL_TRAINING);
    expect(M::familyFor('staff_hub_training_records', 'training.record'))
        ->not->toBe(M::UNCLASSIFIED);
});

it('routes reads to sensitive-data access, not change management', function () {
    // staff-hub's viewEmployeePII rows carry resource_type staff_hub_employees but
    // nothing changed, so filing them as change management would be factually wrong.
    expect(M::familyFor('staff_hub_employees', 'read'))->toBe(M::SENSITIVE_DATA_ACCESS);
    expect(M::familyFor('staff_hub_employees', 'update'))->toBe(M::CHANGE_MANAGEMENT);
});

it('maps the verified personnel and vendor override tables', function () {
    foreach (['staff_hub_training_records', 'training_modules',
              'oem_cert_staff_certifications', 'oem_cert_requirements'] as $t) {
        expect(M::familyFor($t, 'create'))->toBe(M::PERSONNEL_TRAINING);
    }
    foreach (['vendor_profiles', 'vendor_documents',
              'vendor_credentials', 'vendor_onboarding'] as $t) {
        expect(M::familyFor($t, 'update'))->toBe(M::SERVICE_PROVIDER_OVERSIGHT);
    }
});

it('still routes a delete on an override table to secure disposal', function () {
    expect(M::familyFor('vendor_credentials', 'delete'))->toBe(M::SECURE_DISPOSAL);
});

it('still routes a soft removal on an override table to record removal', function () {
    expect(M::familyFor('vendor_credentials', 'update', true))->toBe(M::RECORD_REMOVAL);
});

it('pins the exact citation for every family', function () {
    // These strings are legal citations in a regulator-facing document. Asserting only
    // that they are non-empty would let a mis-citation ship green.
    expect(M::citation(M::CHANGE_MANAGEMENT))->toBe('§314.4(c)(7)');
    expect(M::citation(M::SECURE_DISPOSAL))->toBe('§314.4(c)(6)');
    expect(M::citation(M::RECORD_REMOVAL))->toBe('§314.4(c)(6)');
    expect(M::citation(M::ACTIVITY_MONITORING))->toBe('§314.4(c)(8)');
    expect(M::citation(M::SENSITIVE_DATA_ACCESS))->toBe('§314.4(c)(8)');
    expect(M::citation(M::ACCESS_CONTROLS))->toBe('§314.4(c)(1)');
    expect(M::citation(M::PERSONNEL_TRAINING))->toBe('§314.4(e)');
    expect(M::citation(M::SERVICE_PROVIDER_OVERSIGHT))->toBe('§314.4(f)');
    expect(M::citation(M::UNCLASSIFIED))->toBe('unmapped');
});

it('does not label the personnel family as security-awareness training', function () {
    // The training_type enum is onboarding/oem_cert/compliance/product/safety/custom --
    // mostly not infosec training, so claiming security awareness would overclaim.
    expect(M::label(M::PERSONNEL_TRAINING))->toBe('Personnel and training');
});

it('exposes the override tables Task 5 needs for coverage state', function () {
    expect(M::overrideTables(M::PERSONNEL_TRAINING))->toEqualCanonicalizing([
        'staff_hub_training_records', 'training_modules',
        'oem_cert_staff_certifications', 'oem_cert_requirements',
    ]);
    expect(M::overrideTables(M::SERVICE_PROVIDER_OVERSIGHT))->toEqualCanonicalizing([
        'vendor_profiles', 'vendor_documents', 'vendor_credentials', 'vendor_onboarding',
        // partner-hub is in-tree and enabled by default; its rooms carry vendor_id.
        'partner_hub_rooms', 'partner_hub_action_items', 'partner_hub_releases',
    ]);
    // Action-derived families have no override tables; Task 5 relies on this to decide
    // that their source is always installed.
    expect(M::overrideTables(M::CHANGE_MANAGEMENT))->toBe([]);
    expect(M::overrideTables(M::SECURE_DISPOSAL))->toBe([]);
});

it('sends an unrecognised action verb to unclassified, never dropping it', function () {
    expect(M::familyFor('inventory_vehicles', 'frobnicate'))->toBe(M::UNCLASSIFIED);
    expect(M::familyFor(null, 'wat'))->toBe(M::UNCLASSIFIED);
});

it('files an unknown future plugin table under change management, not unclassified', function () {
    // A newly installed plugin's record changes ARE change management. This is the
    // reason the map is action-derived rather than an exhaustive table list.
    expect(M::familyFor('some_future_plugin_widgets', 'create'))->toBe(M::CHANGE_MANAGEMENT);
});

it('exposes a citation and label for every declared family', function () {
    foreach (M::families() as $family) {
        expect(M::label($family))->not->toBe('');
        expect(M::citation($family))->not->toBe('');
    }
});

it('does not claim familyFor can return the derived-only families', function () {
    expect(M::rowFamilies())->not->toContain(M::ACCESS_CONTROLS);
    expect(M::rowFamilies())->not->toContain(M::ACTIVITY_MONITORING);
});
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `bash scripts/test-in-app.sh`
Expected: FAIL — `Class "Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap" not found`.

- [ ] **Step 3: Write the implementation**

Create `src/Compliance/ControlFamilyMap.php`:
```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

/**
 * Maps a platform audit event onto an FTC Safeguards Rule §314.4 control family.
 *
 * THIS FILE IS REVIEWED DOMAIN CONTENT, NOT PLUMBING. Changing it changes what the
 * exported artifact claims to a regulator. See §4 of the design spec.
 *
 * Resolution order is: table override, then action-derived default. It is deliberately
 * NOT an exhaustive resource_type => family list. An exhaustive list would silently
 * misfile every future plugin's records the day it is installed, and one wrong table
 * name misfiles evidence invisibly. With an action-derived default, a new plugin's
 * record changes land in change management -- which is correct, a record change IS
 * change management -- and `unclassified` keeps its true meaning: an action verb this
 * map does not recognise. Overrides carry only the two families that are about WHAT
 * the record is rather than WHAT HAPPENED to it.
 */
final class ControlFamilyMap
{
    public const CHANGE_MANAGEMENT = 'change_management';
    public const SECURE_DISPOSAL = 'secure_disposal';
    public const RECORD_REMOVAL = 'record_removal';
    public const SENSITIVE_DATA_ACCESS = 'sensitive_data_access';
    public const PERSONNEL_TRAINING = 'personnel_training';
    public const SERVICE_PROVIDER_OVERSIGHT = 'service_provider_oversight';
    public const ACCESS_CONTROLS = 'access_controls';
    public const ACTIVITY_MONITORING = 'activity_monitoring';
    public const UNCLASSIFIED = 'unclassified';

    /**
     * Table names verified by reading the registered models at core f7ad1f7.
     * vendor_onboarding is mapped for future-proofing but is NOT currently in
     * AuditableRegistry, so it emits no rows today.
     *
     * @var array<string, string>
     */
    private const TABLE_OVERRIDES = [
        'staff_hub_training_records' => self::PERSONNEL_TRAINING,
        'training_modules' => self::PERSONNEL_TRAINING,
        'oem_cert_staff_certifications' => self::PERSONNEL_TRAINING,
        'oem_cert_requirements' => self::PERSONNEL_TRAINING,
        'vendor_profiles' => self::SERVICE_PROVIDER_OVERSIGHT,
        'vendor_documents' => self::SERVICE_PROVIDER_OVERSIGHT,
        'vendor_credentials' => self::SERVICE_PROVIDER_OVERSIGHT,
        'vendor_onboarding' => self::SERVICE_PROVIDER_OVERSIGHT,
    ];

    /** @var array<string, array{label: string, citation: string}> */
    private const META = [
        self::CHANGE_MANAGEMENT => [
            'label' => 'Change management',
            'citation' => '§314.4(c)(7)',
        ],
        self::SECURE_DISPOSAL => [
            'label' => 'Secure disposal',
            'citation' => '§314.4(c)(6)',
        ],
        self::RECORD_REMOVAL => [
            'label' => 'Record removal (retained)',
            'citation' => '§314.4(c)(6)',
        ],
        self::ACTIVITY_MONITORING => [
            'label' => 'Authorised user activity monitoring',
            'citation' => '§314.4(c)(8)',
        ],
        self::SENSITIVE_DATA_ACCESS => [
            'label' => 'Sensitive-data access monitoring',
            'citation' => '§314.4(c)(8)',
        ],
        self::ACCESS_CONTROLS => [
            'label' => 'Access controls',
            'citation' => '§314.4(c)(1)',
        ],
        self::PERSONNEL_TRAINING => [
            // Deliberately NOT "security awareness training": StaffHubTrainingRecord's
            // training_type values the staff-hub form allows are onboarding/oem_cert/compliance/product/safety/custom (a controller validation rule, not a column constraint -- StaffDirectory writes 'platform_training'),
            // mostly not infosec training, and this map has no field-level granularity
            // to filter. Claiming security awareness would overclaim to a regulator.
            'label' => 'Personnel and training',
            'citation' => '§314.4(e)',
        ],
        self::SERVICE_PROVIDER_OVERSIGHT => [
            'label' => 'Service provider oversight',
            'citation' => '§314.4(f)',
        ],
        self::UNCLASSIFIED => [
            'label' => 'Unclassified activity',
            'citation' => 'unmapped',
        ],
    ];

    /**
     * The complete set of action values the platform actually emits, established by
     * enumerating every audit writer in core and all external plugins at f7ad1f7.
     * Anything outside this set is a genuinely unrecognised verb.
     *
     * @var array<int, string>
     */
    private const KNOWN_ACTIONS = ['create', 'update', 'delete', 'read', 'training.record'];

    /**
     * Resolve the control family for one audit event.
     *
     * A removal always beats the table override, on the same logic for both kinds: the
     * question a regulator asks is "what was removed and by whom", regardless of which
     * domain owned the record.
     *
     * $isSoftRemoval must be computed by the caller via isSoftRemoval() -- it needs the
     * before/after payloads, which this function deliberately does not take.
     */
    public static function familyFor(
        ?string $resourceType,
        string $action,
        bool $isSoftRemoval = false,
    ): string {
        if ($action === 'delete') {
            return self::SECURE_DISPOSAL;
        }

        if ($action === 'read') {
            return self::SENSITIVE_DATA_ACCESS;
        }

        if (! in_array($action, self::KNOWN_ACTIONS, true)) {
            return self::UNCLASSIFIED;
        }

        // Checked before the override so a withdrawn vendor credential reads as a
        // removal rather than as routine service-provider oversight.
        if ($isSoftRemoval) {
            return self::RECORD_REMOVAL;
        }

        if ($resourceType !== null && isset(self::TABLE_OVERRIDES[$resourceType])) {
            return self::TABLE_OVERRIDES[$resourceType];
        }

        return self::CHANGE_MANAGEMENT;
    }

    /**
     * Did this event withdraw a record from service without destroying it?
     *
     * AdminManageable::softDeleteWithReason() is `update(['deleted_at' => now(), ...])`,
     * so the platform's PRIMARY removal mechanism audits as action='update' and is
     * otherwise indistinguishable from an ordinary edit.
     *
     * Detection reads the PROCEDURE TAG first, but the payload STATE OVERRULES it:
     * a tagged event whose `after` explicitly carries deleted_at => null is refused,
     * because a stale process-static tag would otherwise file a create as a removal.
     * A payload with no deleted_at key cannot contradict the tag, so that still
     * stands. Both orders are NOT equivalent -- for a tagged event whose before and
     * after both carry deleted_at: null this returns false, and a state-first reading
     * would return true. AuditEventReader::SOFT_REMOVAL_SQL mirrors this exactly and
     * the two must stay in lockstep. The admin
     * controllers do tag `<prefix>.admin.softDelete`, the two exceptions fail differently:
     * VaultApiController:542 tags 'vault.delete' (a real tag that does not match the
     * admin pattern) and vb-oem-cert CertificationController:298 tags nothing at all,
     * so its procedure falls back to 'update'. A procedure-only rule misses BOTH --
     * exactly the kind of quiet undercount this plugin exists to avoid.
     *
     * Direction matters: restoreSoftDeleted() clears deleted_at, and a restore is not
     * a removal.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function isSoftRemoval(?array $before, ?array $after, ?string $procedure): bool
    {
        if ($procedure !== null && str_ends_with($procedure, '.admin.softDelete')) {
            return true;
        }

        if ($after === null) {
            return false; // a hard delete, handled as secure disposal
        }

        $wasRemoved = ($before['deleted_at'] ?? null) !== null;
        $isRemoved = ($after['deleted_at'] ?? null) !== null;

        return ! $wasRemoved && $isRemoved;
    }

    /**
     * Every family the artifact reports on, in the order it is presented.
     *
     * @return array<int, string>
     */
    public static function families(): array
    {
        return array_keys(self::META);
    }

    /**
     * The families familyFor() can actually return. ACCESS_CONTROLS is a memberships
     * state snapshot and ACTIVITY_MONITORING is a derived summary, so neither is ever
     * the family of an individual row.
     *
     * @return array<int, string>
     */
    public static function rowFamilies(): array
    {
        return array_values(array_diff(
            self::families(),
            [self::ACCESS_CONTROLS, self::ACTIVITY_MONITORING],
        ));
    }

    public static function label(string $family): string
    {
        return self::META[$family]['label'] ?? $family;
    }

    public static function citation(string $family): string
    {
        return self::META[$family]['citation'] ?? 'unmapped';
    }

    /** @return array<int, string> */
    public static function overrideTables(string $family): array
    {
        return array_keys(array_filter(
            self::TABLE_OVERRIDES,
            static fn (string $f): bool => $f === $family,
        ));
    }
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh`
Expected: PASS, whole suite green.

- [ ] **Step 5: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add src/Compliance/ControlFamilyMap.php tests/Feature/ControlFamilyMapTest.php
git commit -m "feat(compliance): ControlFamilyMap - action-derived families with table overrides"
```

---

### Task 3: `RedactionPolicy` — the fail-closed security core

**Files:**
- Create: `src/Compliance/RedactionPolicy.php`
- Test: `tests/Feature/RedactionPolicyTest.php`

**Interfaces:**
- Consumes: nothing.
- Produces:
  - `new RedactionPolicy(bool $includeValues)`
  - `RedactionPolicy::apply(?array $before, ?array $after): array` returning
    `['changed_fields' => array<int,string>, 'values' => array<string, array{before: mixed, after: mixed, before_absent: bool, after_absent: bool}>]`
  - `RedactionPolicy::VALUE_ALLOWLIST` — `['is_active', 'status', 'role_key', 'deleted_at']`
  - `RedactionPolicy::includesAllValues(): bool` and `RedactionPolicy::disclosureLevel(): string`

`changed_fields` is always populated. `values` is populated only for allowlisted fields, or for every changed field when `$includeValues` is true.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/RedactionPolicyTest.php`:
```php
<?php

declare(strict_types=1);

use Vctrs\Plugins\VbComplianceExport\Compliance\RedactionPolicy;

it('reports changed field names but withholds their values by default', function () {
    $p = new RedactionPolicy(false);

    $out = $p->apply(
        ['id' => 'e1', 'salary' => '50000', 'ssn' => '111-11-1111'],
        ['id' => 'e1', 'salary' => '60000', 'ssn' => '222-22-2222'],
    );

    expect($out['changed_fields'])->toEqualCanonicalizing(['salary', 'ssn']);
    expect($out['values'])->toBe([]);
});

it('never leaks a value from an unknown or future column', function () {
    $p = new RedactionPolicy(false);

    $out = $p->apply(['secret_new_column' => 'a'], ['secret_new_column' => 'b']);

    expect($out['changed_fields'])->toBe(['secret_new_column']);
    expect($out['values'])->toBe([]);
});

it('keeps values for each allowlisted non-PII status field', function () {
    $p = new RedactionPolicy(false);

    foreach (RedactionPolicy::VALUE_ALLOWLIST as $field) {
        $out = $p->apply([$field => 'before'], [$field => 'after']);

        expect($out['changed_fields'])->toBe([$field]);
        expect($out['values'][$field])->toBe([
            'before' => 'before',
            'after' => 'after',
            'before_absent' => false,
            'after_absent' => false,
        ]);
    }
});

it('makes a termination legible through the allowlist', function () {
    // Termination is an observer update, not an explicit audit row. Field names alone
    // ("is_active, status changed") do not evidence deprovisioning; the values do.
    $out = (new RedactionPolicy(false))->apply(
        ['is_active' => true, 'status' => 'active', 'ssn' => '111-11-1111'],
        ['is_active' => false, 'status' => 'terminated', 'ssn' => '111-11-1111'],
    );

    expect($out['values']['status'])->toBe([
        'before' => 'active',
        'after' => 'terminated',
        'before_absent' => false,
        'after_absent' => false,
    ]);
    expect($out['values']['is_active'])->toBe([
        'before' => true,
        'after' => false,
        'before_absent' => false,
        'after_absent' => false,
    ]);
    expect($out['values'])->not->toHaveKey('ssn');
});

it('does not let an adjacent-looking field match the allowlist', function () {
    $out = (new RedactionPolicy(false))->apply(
        ['status_notes' => 'left on good terms'],
        ['status_notes' => 'escorted out'],
    );

    expect($out['changed_fields'])->toBe(['status_notes']);
    expect($out['values'])->toBe([]);
});

it('unlocks every changed value when the values permission is held', function () {
    $out = (new RedactionPolicy(true))->apply(
        ['salary' => '50000'],
        ['salary' => '60000'],
    );

    expect($out['values']['salary'])->toBe([
        'before' => '50000',
        'after' => '60000',
        'before_absent' => false,
        'after_absent' => false,
    ]);
});

it('treats a create as every field changed and a delete as every field removed', function () {
    $p = new RedactionPolicy(false);

    expect($p->apply(null, ['a' => 1, 'b' => 2])['changed_fields'])->toEqualCanonicalizing(['a', 'b']);
    expect($p->apply(['a' => 1, 'b' => 2], null)['changed_fields'])->toEqualCanonicalizing(['a', 'b']);
    // Fail-closed must hold on exactly the two paths where the `?? null` fallback fires.
    expect($p->apply(null, ['a' => 1, 'b' => 2])['values'])->toBe([]);
    expect($p->apply(['a' => 1, 'b' => 2], null)['values'])->toBe([]);
});

it('rejects a case-variant or whitespace-padded allowlist near-miss', function () {
    $p = new RedactionPolicy(false);

    foreach (['Status', 'STATUS', ' status', 'status ', 'is_Active', 'status.'] as $field) {
        expect($p->apply([$field => 'a'], [$field => 'b'])['values'])->toBe([]);
    }
});

it('reports no changed fields when nothing changed', function () {
    $out = (new RedactionPolicy(false))->apply(['a' => 1], ['a' => 1]);

    expect($out['changed_fields'])->toBe([]);
    expect($out['values'])->toBe([]);
});

it('exposes whether it is a full-value extract so callers can stamp the artifact', function () {
    expect((new RedactionPolicy(true))->includesAllValues())->toBeTrue();
    expect((new RedactionPolicy(false))->includesAllValues())->toBeFalse();
});

it('reports a disclosure level that does not understate a redacted export', function () {
    // `values_included: false` alone would tell an auditor no field values were
    // disclosed, which is untrue -- the allowlist still emits four of them.
    expect((new RedactionPolicy(false))->disclosureLevel())
        ->toBe('changed_field_names_plus_reviewed_non_pii_allowlist');
    expect((new RedactionPolicy(true))->disclosureLevel())->toBe('all_field_values');
});

it('does not fabricate a change from the observer cast asymmetry', function () {
    // AuditObserver::updated() passes getOriginal() (cast-transformed) as before and
    // getAttributes() (raw) as after. A model with 'is_active' => 'boolean' therefore
    // yields true vs 1 on an update that never touched the column. Under === that
    // reads as a change -- and is_active is allowlisted, so the fabricated delta would
    // ship WITH VALUES into the deprovisioning family.
    $out = (new RedactionPolicy(false))->apply(
        ['is_active' => true, 'phone' => '555-0100'],
        ['is_active' => 1, 'phone' => '555-0199'],
    );

    expect($out['changed_fields'])->toBe(['phone']);
    expect($out['values'])->toBe([]);
});

it('does not fabricate a change from a date cast', function () {
    // A 'date' cast renders midnight-UTC ISO while the raw column is a bare date.
    // Live on staff_hub_employees (hire_date, termination_date, probation_ends_at)
    // and inventory_vehicles.date_in_stock.
    $out = (new RedactionPolicy(false))->apply(
        ['hire_date' => '2026-08-19T00:00:00.000000Z', 'phone' => '555-0100'],
        ['hire_date' => '2026-08-19', 'phone' => '555-0199'],
    );

    expect($out['changed_fields'])->toBe(['phone']);
});

it('does not fabricate a change from an array or json cast', function () {
    // getOriginal() decodes a json cast; getAttributes() returns the encoded string.
    // Live on context_records.body_json, which is on core's own audit allowlist.
    $out = (new RedactionPolicy(false))->apply(
        ['body_json' => ['state' => 'active', 'by' => 'hr@acme.test'], 'title' => 'a'],
        ['body_json' => '{"by":"hr@acme.test","state":"active"}', 'title' => 'b'],
    );

    expect($out['changed_fields'])->toBe(['title']);
});

it('withholds a json payload arriving as a raw string on an allowlisted field', function () {
    // The raw side of a json cast is a SHORT STRING, so a length check alone would
    // emit the whole payload verbatim under the redacted default.
    $out = (new RedactionPolicy(false))->apply(
        ['status' => ['state' => 'active']],
        ['status' => '{"state":"terminated","note":"hr@acme.test"}'],
    );

    expect($out['values']['status']['after'])->toBe(['withheld' => 'structured']);
});

it('withholds a malformed or truncated structured payload', function () {
    // A varchar overflow truncates a JSON write; under a parse-success gate the
    // remaining fragment -- still carrying the PII -- would leak verbatim.
    $p = new RedactionPolicy(false);

    foreach ([
        '{"ssn":"111-11-1111"',
        '["111-11-1111"',
        "{'ssn':'111-11-1111'}",
        '{"ssn":"111-11-1111",}',
        '{"ssn":"111-11-1111"} trailing',
    ] as $payload) {
        $out = $p->apply(['status' => 'ok'], ['status' => $payload]);
        expect($out['values']['status']['after'])->toBe(['withheld' => 'structured']);
    }
});

it('does not mask a real change between two uninspectable values', function () {
    // Any two objects previously canonicalised to the same gettype() token.
    $a = new stdClass;
    $a->x = 1;
    $b = new stdClass;
    $b->x = 2;

    expect((new RedactionPolicy(false))->apply(['o' => $a], ['o' => $b])['changed_fields'])
        ->toBe(['o']);
});

it('does not mask a formatting change that no cast produces', function () {
    // Leading zeros, surrounding whitespace and a leading + are never introduced by a
    // cast round-trip, so normalising them away would suppress a real edit.
    $p = new RedactionPolicy(false);

    foreach ([['0007', '7'], ['00', '0'], [' 1', '1'], ['+5', '5'], ['-0', '0']] as [$before, $after]) {
        expect($p->apply(['code' => $before], ['code' => $after])['changed_fields'])
            ->toBe(['code']);
    }
});

it('does not mask a real change in a high-precision number', function () {
    // Canonicalising through (string)(0 + $v) would silently equate these, which is
    // evidence suppression rather than a formatting collapse.
    $p = new RedactionPolicy(false);

    expect($p->apply(['n' => '10000000000000000001'], ['n' => '10000000000000000002'])['changed_fields'])
        ->toBe(['n']);
    expect($p->apply(['n' => '0.1'], ['n' => '0.10000000000000001'])['changed_fields'])
        ->toBe(['n']);
    // But a decimal-cast round trip is still not a change.
    expect($p->apply(['n' => '50000'], ['n' => '50000.0'])['changed_fields'])->toBe([]);
});

it('does not mask a sub-second timestamp change', function () {
    $out = (new RedactionPolicy(false))->apply(
        ['deleted_at' => '2026-08-19 13:32:31.100000'],
        ['deleted_at' => '2026-08-19 13:32:31.900000'],
    );

    expect($out['changed_fields'])->toBe(['deleted_at']);
});

it('does not treat a date-shaped but invalid string as a date', function () {
    $out = (new RedactionPolicy(false))->apply(
        ['at' => '2026-13-45 99:99:99'],
        ['at' => '2026-13-46 99:99:99'],
    );

    expect($out['changed_fields'])->toBe(['at']);
});

it('does not fabricate a change from datetime formatting', function () {
    // The same instant renders as "2026-08-19T13:32:31.000000Z" through a datetime
    // cast and "2026-08-19 13:32:31" raw. deleted_at is allowlisted, so this would
    // manufacture a record-removal event out of an unrelated edit.
    $out = (new RedactionPolicy(false))->apply(
        ['deleted_at' => '2026-08-19T13:32:31.000000Z'],
        ['deleted_at' => '2026-08-19 13:32:31'],
    );

    expect($out['changed_fields'])->toBe([]);
});

it('still detects a real change on an allowlisted field', function () {
    // The normalisation must not mask genuine deltas -- especially null vs a value,
    // which are different facts ("unknown" is not "false").
    expect((new RedactionPolicy(false))->apply(['is_active' => true], ['is_active' => false])['changed_fields'])
        ->toBe(['is_active']);
    expect((new RedactionPolicy(false))->apply(['is_active' => null], ['is_active' => false])['changed_fields'])
        ->toBe(['is_active']);
    expect((new RedactionPolicy(false))->apply(['deleted_at' => null], ['deleted_at' => '2026-08-19 13:32:31'])['changed_fields'])
        ->toBe(['deleted_at']);
});

it('withholds an allowlisted value that is not a short scalar', function () {
    // The allowlist constrains the field NAME, not what that name holds. A future
    // plugin table with a JSON or free-text `status` column must not inherit
    // unreviewed disclosure just by installing.
    $out = (new RedactionPolicy(false))->apply(
        ['status' => ['ssn' => 'SSN-999-88-7777']],
        ['status' => 'terminated'],
    );

    expect($out['values']['status']['before'])->toBe(['withheld' => 'array']);
    expect($out['values']['status']['after'])->toBe('terminated');

    $long = str_repeat('x', 300);
    $out2 = (new RedactionPolicy(false))->apply(['status' => $long], ['status' => 'ok']);
    expect($out2['values']['status']['before'])->toBe(['withheld' => 'string']);
});

it('distinguishes an absent key from a stored null', function () {
    // On an update the action verb tells a consumer nothing about which side a key
    // was missing from, so "status was NULL, now terminated" would misread an
    // absent key as a recorded null.
    $out = (new RedactionPolicy(false))->apply(['id' => 'e1'], ['id' => 'e1', 'status' => 'terminated']);

    expect($out['values']['status']['before_absent'])->toBeTrue();
    expect($out['values']['status']['after_absent'])->toBeFalse();

    $out2 = (new RedactionPolicy(false))->apply(['status' => null], ['status' => 'terminated']);
    expect($out2['values']['status']['before_absent'])->toBeFalse();
});

it('keeps a numeric field name as a string key in values', function () {
    $out = (new RedactionPolicy(true))->apply(['0' => 'v'], ['0' => 'w']);

    // PHP canonicalises an integer-like array key back to int on assignment, so the
    // (string) cast cannot survive in the key ITSELF -- array_keys() reports int 0.
    // What must hold, and what consumers depend on, is that the values entry is
    // addressable by exactly the name reported in changed_fields, and that the two
    // key sets agree. NOTE for Tasks 7/8: a values map keyed only by a numeric name
    // json_encodes as a JSON ARRAY, not an object.
    expect($out['changed_fields'])->toBe(['0']);
    expect(array_map(strval(...), array_keys($out['values'])))->toBe($out['changed_fields']);
    expect($out['values']['0']['before'])->toBe('v');
    expect($out['values']['0']['after'])->toBe('w');
});
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `bash scripts/test-in-app.sh`
Expected: FAIL — `Class "…\RedactionPolicy" not found`.

- [ ] **Step 3: Write the implementation**

Create `src/Compliance/RedactionPolicy.php`:
```php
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

    /**
     * Is this a FULL-value extract?
     *
     * Named precisely because it is stamped on the ledger row and the artifact header.
     * `false` does NOT mean "no values present" -- the reviewed non-PII allowlist still
     * emits four fields. An auditor reading a bare `values_included: false` would
     * conclude no field values were disclosed at all, which is untrue, so callers must
     * render the disclosure level rather than the raw boolean. See disclosureLevel().
     */
    public function includesAllValues(): bool
    {
        return $this->includeValues;
    }

    /**
     * Machine-readable disclosure level for the artifact header and the ledger row.
     * Exists so the stamp cannot understate what actually left the building.
     */
    public function disclosureLevel(): string
    {
        return $this->includeValues
            ? 'all_field_values'
            : 'changed_field_names_plus_reviewed_non_pii_allowlist';
    }

    /**
     * Longest allowlisted value emitted verbatim. Beyond this the value is withheld
     * even though its field name is allowlisted -- see redactableValue().
     */
    private const MAX_VALUE_LENGTH = 256;

    /**
     * @param  array<string, mixed>|null  $before  null on a create
     * @param  array<string, mixed>|null  $after   null on a delete
     * @return array{changed_fields: array<int, string>, values: array<string, array{before: mixed, after: mixed, before_absent: bool, after_absent: bool}>}
     */
    public function apply(?array $before, ?array $after): array
    {
        $before ??= [];
        $after ??= [];

        $changed = [];
        foreach (array_keys($before + $after) as $field) {
            $wasSet = array_key_exists($field, $before);
            $isSet = array_key_exists($field, $after);

            if ($wasSet && $isSet && self::equivalent($before[$field], $after[$field])) {
                continue;
            }

            $changed[] = (string) $field;
        }

        $values = [];
        foreach ($changed as $field) {
            if (! $this->includeValues && ! in_array($field, self::VALUE_ALLOWLIST, true)) {
                continue;
            }

            // String key cast: a numeric field name would otherwise become an int key
            // and break the declared array<string, ...> shape.
            $values[(string) $field] = [
                'before' => $this->redactableValue($before[$field] ?? null),
                'after' => $this->redactableValue($after[$field] ?? null),
                'before_absent' => ! array_key_exists($field, $before),
                'after_absent' => ! array_key_exists($field, $after),
            ];
        }

        return ['changed_fields' => $changed, 'values' => $values];
    }

    /**
     * Are these two payload values the same fact?
     *
     * NOT `===`, and that is load-bearing. AuditObserver::updated() passes
     * $model->getOriginal() as before and $model->getAttributes() as after, and those
     * are NOT symmetric: getOriginal() runs every attribute through
     * transformModelValue() (casts + accessors) while getAttributes() returns the raw
     * attribute array. Every cast therefore produces a spurious delta:
     *
     *   'boolean'      true                          vs  1
     *   'datetime'     "2026-08-19T13:32:31.000000Z" vs  "2026-08-19 13:32:31"
     *   'date'         "2026-08-19T00:00:00.000000Z" vs  "2026-08-19"
     *   'array'/'json' ['state' => 'active']         vs  '{"state":"active"}'
     *   'integer'      3                             vs  "3"
     *
     * Under `===` all five read as changes on an update that touched none of them.
     * Because is_active, status and deleted_at are allowlisted, those fabricated
     * deltas would ship WITH VALUES into the deprovisioning and record-removal
     * families -- telling a regulator an employee was deactivated on an edit that
     * only corrected a phone number. Fabricating evidence is worse than withholding it.
     *
     * Rather than special-case each cast, both sides are reduced to a canonical token
     * and compared. A new cast flavour is then handled by construction rather than by
     * remembering to add a branch.
     *
     * null is deliberately never equivalent to a non-null value: "unknown" and "false"
     * are different facts, and collapsing them would mask a real change.
     */
    private static function equivalent(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }

        if ($a === null || $b === null) {
            return false;
        }

        $ca = self::canonical($a);
        $cb = self::canonical($b);

        // An uninspectable value is never equivalent. For a class whose stated job is
        // never to mask a real change, "I cannot compare these" must resolve to
        // "changed" -- the old default made ANY two objects, resources or closures
        // compare equal.
        if ($ca === null || $cb === null) {
            return false;
        }

        return $ca === $cb;
    }

    /**
     * Reduce a payload value to a comparable token. The `n:` / `t:` / `j:` / `s:`
     * prefixes keep the spaces disjoint, so a string "1" and a number 1 collapse
     * together (a boolean cast round-trip) while the string "true" stays distinct.
     */
    private static function canonical(mixed $v): ?string
    {
        // Booleans canonicalise INTO the numeric space so a 'boolean' cast (true)
        // matches its raw column value (1 or "1").
        if (is_bool($v)) {
            return 'n:'.($v ? '1' : '0');
        }

        if (is_int($v) || is_float($v)) {
            return 'n:'.(self::canonicalNumber((string) $v) ?? (string) $v);
        }

        if (is_array($v)) {
            $json = self::canonicalJson($v);

            return $json === null ? null : 'j:'.$json;
        }

        if (is_string($v)) {
            $decoded = self::decodeStructured($v);
            if ($decoded !== null) {
                $json = self::canonicalJson($decoded);

                return $json === null ? null : 'j:'.$json;
            }

            $timestamp = self::canonicalTimestamp($v);
            if ($timestamp !== null) {
                return 't:'.$timestamp;
            }

            $number = self::canonicalNumber($v);
            if ($number !== null) {
                return 'n:'.$number;
            }

            return 's:'.$v;
        }

        return null; // object, resource, closure -- not comparable, so never equal
    }

    /**
     * Decode a JSON object/array string, so an 'array'/'json' cast (decoded) compares
     * equal to its raw column value (the encoded string). Only `{`/`[` payloads are
     * considered -- "123" and "\"abc\"" are valid JSON but are not structures, and
     * treating them as such would collide with the numeric and string spaces.
     *
     * @return array<mixed>|null
     */
    private static function decodeStructured(string $v): ?array
    {
        if (! self::looksStructured($v)) {
            return null;
        }

        $decoded = json_decode($v, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Does this string LOOK like an encoded structure, whether or not it parses?
     *
     * Deliberately shape-based. redactableValue() must withhold a payload that failed
     * to parse just as firmly as one that parsed -- a truncated or malformed blob is
     * still a blob, and is exactly what a parse-success gate lets through. Withholding
     * a legitimate literal "[archived]" is the fail-closed direction.
     */
    private static function looksStructured(string $v): bool
    {
        $trimmed = ltrim($v);

        return $trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[');
    }

    /**
     * Stable JSON for a structure, recursively key-sorted so that a decoded cast and a
     * raw encoded string compare equal regardless of key order.
     *
     * @param  array<mixed>  $v
     */
    private static function canonicalJson(array $v): ?string
    {
        $sort = static function (array $a) use (&$sort): array {
            foreach ($a as $k => $item) {
                if (is_array($item)) {
                    $a[$k] = $sort($item);
                }
            }
            if (! array_is_list($a)) {
                ksort($a);
            }

            return $a;
        };

        $json = json_encode($sort($v), JSON_INVALID_UTF8_SUBSTITUTE);

        // An encode failure (nesting past the depth limit) previously became '',
        // collapsing every unencodable structure together. Null propagates to
        // "not equivalent" instead.
        return $json === false ? null : $json;
    }

    /**
     * Canonical UTC instant for a date-shaped string, covering BOTH a bare date
     * ('date' cast raw value) and a date with a time part ('datetime'). Microseconds
     * are preserved so a genuine sub-second change is not masked.
     *
     * Parsed with an explicit UTC zone rather than strtotime(), so the result does not
     * depend on the process default timezone -- under a non-UTC default the cast and
     * raw forms of the same instant would otherwise compare unequal and restore the
     * whole defect.
     */
    private static function canonicalTimestamp(string $v): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?/', $v) !== 1) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($v, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.u');
        } catch (\Exception) {
            return null; // date-shaped but not a real date, e.g. 2026-13-45
        }
    }

    /**
     * Exact decimal canonicalisation, done on the STRING rather than through a float.
     * `(string) (0 + $v)` would silently equate '10000000000000000001' with
     * '...002' and '0.1' with '0.10000000000000001' -- masking a real change, which is
     * the one thing this helper must never do.
     *
     * Exponent forms are deliberately not canonicalised: they are not a cast
     * round-trip artefact, so they fall through and are reported as changed.
     */
    private static function canonicalNumber(string $v): ?string
    {
        // No trim, no leading-zero strip, no '+' handling: a cast round-trip never
        // introduces any of those, so normalising them would mask a REAL edit --
        // '0007' to '7' on a zero-padded code, or a whitespace-trim data cleanup. The
        // only difference a decimal round-trip actually produces is trailing zeros in
        // the fraction ('50000' vs '50000.0'), so that is the only thing normalised.
        if (preg_match('/^-?\d+(\.\d+)?$/', $v) !== 1) {
            return null;
        }

        if (! str_contains($v, '.')) {
            return $v;
        }

        [$int, $fraction] = explode('.', $v, 2);
        $fraction = rtrim($fraction, '0');

        return $fraction === '' ? $int : $int.'.'.$fraction;
    }

    /**
     * Second gate on the allowlist: it constrains the field NAME, not the shape or size
     * of what that name holds.
     *
     * The four names were reviewed against today's tables, but the match is
     * table-agnostic -- a future plugin table with a free-text `status` column of
     * operator notes, or a JSON `status`, would inherit unreviewed disclosure the day it
     * installs. That is the fail-closed design being re-entered through its own
     * sanctioned door. So an allowlisted value is emitted only when it is a short scalar;
     * anything else is withheld and reported as its type.
     */
    private function redactableValue(mixed $value): mixed
    {
        if ($this->includeValues) {
            return $value; // caller holds the full-extract permission
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && mb_strlen($value) <= self::MAX_VALUE_LENGTH) {
            // A json-cast column's RAW value is an encoded string, not an array, so a
            // length check alone would emit the whole payload verbatim. Withhold any
            // string that is actually a structure.
            // Gate on the SHAPE, not on json_decode() succeeding. A truncated write
            // ('{"ssn":"111-11-1111"' from a varchar overflow), single-quoted or
            // trailing-comma JSON, or a php-serialize() payload all fail to parse --
            // and under a parse-success gate every one of them leaks whole.
            return self::looksStructured($value)
                ? ['withheld' => 'structured']
                : $value;
        }

        return ['withheld' => is_object($value) ? 'object' : gettype($value)];
    }
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh`
Expected: PASS, whole suite green.

- [ ] **Step 5: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add src/Compliance/RedactionPolicy.php tests/Feature/RedactionPolicyTest.php
git commit -m "feat(compliance): fail-closed RedactionPolicy with a reviewed non-PII value allowlist"
```

---

### Task 4: `AuditEventReader` — the sole core-model seam

**Files:**
- Create: `src/Compliance/ExportFilters.php`
- Create: `src/Compliance/AuditEventReader.php`
- Test: `tests/Feature/AuditEventReaderTest.php`

**Interfaces:**
- Consumes: nothing from earlier tasks.
- Produces:
  - `ExportFilters::__construct(string $tenantType, string $tenantId, CarbonInterface $from, CarbonInterface $to, array $actorIds = [], array $actions = [], array $resourceTypes = [], array $families = [])`
  - `ExportFilters::toArray(): array` — for the ledger's `filters_json`
  - `AuditEventReader::stream(ExportFilters $f, int $batchSize = 500): \Generator` yielding `App\Models\AuditEvent`
  - `AuditEventReader::aggregate(ExportFilters $f): array` of `['actor_id' => ?string, 'resource_type' => ?string, 'action' => string, 'total' => int]`
  - `AuditEventReader::facets(ExportFilters $f): array{actions: array<int,string>, resourceTypes: array<int,string>, actorIds: array<int,string>}`

**THIS IS THE ONLY FILE IN THE PLUGIN THAT MAY IMPORT `App\Models\AuditEvent`.** Keeping that true is what makes a future core `AuditDirectory` seam a one-file retrofit.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/AuditEventReaderTest.php`:
```php
<?php

declare(strict_types=1);

use App\Models\AuditEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Vctrs\Plugins\VbComplianceExport\Compliance\AuditEventReader;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportRunRecorder;

/**
 * audit_events.created_at is DB-defaulted and AuditEvent sets $timestamps = false,
 * so every fixture must set created_at explicitly or rows land at now() and the
 * date-range assertions become meaningless.
 */
function auditRow(array $overrides = []): AuditEvent
{
    $attrs = array_merge([
        'id' => (string) Str::uuid(),
        'tenant_type' => 'rooftop',
        'tenant_id' => '11111111-1111-1111-1111-111111111111',
        'actor_id' => '22222222-2222-2222-2222-222222222222',
        'actor_type' => 'user',
        'procedure' => 'update',
        'action' => 'update',
        'resource_type' => 'inventory_vehicles',
        'resource_id' => 'veh-1',
        'before_json' => ['price' => 1],
        'after_json' => ['price' => 2],
        'trace_id' => (string) Str::uuid(),
        'created_at' => '2026-06-15 12:00:00',
    ], $overrides);

    $e = new AuditEvent;
    $e->forceFill($attrs);
    $e->save();

    // Restamp created_at through the query builder rather than trusting the model.
    // Eloquent's date cast round-trips every date attribute through
    // HasAttributes::fromDateTime(), which formats with the grammar's 'Y-m-d H:i:s' --
    // so a microsecond-precision fixture written via the model silently lands
    // TRUNCATED, and the microsecond regression test below would then pass against the
    // very cursor bug it exists to catch. In production created_at is filled by
    // Postgres' now() default, which does carry microseconds. A plain string binding
    // preserves the fraction.
    DB::table('audit_events')->where('id', $attrs['id'])->update([
        'created_at' => $attrs['created_at'],
    ]);

    return $e;
}

function filters(array $overrides = []): ExportFilters
{
    return new ExportFilters(
        $overrides['tenantType'] ?? 'rooftop',
        $overrides['tenantId'] ?? '11111111-1111-1111-1111-111111111111',
        \Carbon\Carbon::parse($overrides['from'] ?? '2026-01-01 00:00:00'),
        \Carbon\Carbon::parse($overrides['to'] ?? '2026-12-31 23:59:59'),
        $overrides['actorIds'] ?? [],
        $overrides['actions'] ?? [],
        $overrides['resourceTypes'] ?? [],
        $overrides['families'] ?? [],
    );
}

it('returns only rows belonging to the requested tenant', function () {
    auditRow();
    auditRow(['tenant_id' => '99999999-9999-9999-9999-999999999999']);

    $rows = iterator_to_array((new AuditEventReader)->stream(filters()));

    expect($rows)->toHaveCount(1);
    expect($rows[0]->tenant_id)->toBe('11111111-1111-1111-1111-111111111111');
});

it('never returns platform-level null-tenant rows', function () {
    auditRow();
    auditRow(['tenant_type' => null, 'tenant_id' => null]);

    $rows = iterator_to_array((new AuditEventReader)->stream(filters()));

    expect($rows)->toHaveCount(1);
    foreach ($rows as $row) {
        expect($row->tenant_id)->not->toBeNull();
        expect($row->tenant_type)->not->toBeNull();
    }
});

it('honours the date range', function () {
    auditRow(['created_at' => '2026-06-15 12:00:00']);
    auditRow(['created_at' => '2025-01-01 12:00:00']);

    $rows = iterator_to_array((new AuditEventReader)->stream(filters()));

    expect($rows)->toHaveCount(1);
});

it('pages past a created_at tie by breaking on id', function () {
    // A naive created_at-only cursor either loses or repeats tied rows. Three rows
    // share a timestamp and the batch size is 2, forcing the boundary mid-tie.
    foreach (['a', 'b', 'c'] as $suffix) {
        auditRow(['resource_id' => $suffix, 'created_at' => '2026-06-15 12:00:00']);
    }

    $rows = iterator_to_array((new AuditEventReader)->stream(filters(), 2));

    expect($rows)->toHaveCount(3);
    expect(collect($rows)->pluck('resource_id')->unique())->toHaveCount(3);
});

it('filters by actor, action and resource type', function () {
    auditRow();
    auditRow(['action' => 'delete']);
    auditRow(['resource_type' => 'vendor_profiles']);
    auditRow(['actor_id' => '33333333-3333-3333-3333-333333333333']);

    expect(iterator_to_array((new AuditEventReader)->stream(filters(['actions' => ['delete']]))))
        ->toHaveCount(1);
    expect(iterator_to_array((new AuditEventReader)->stream(filters(['resourceTypes' => ['vendor_profiles']]))))
        ->toHaveCount(1);
    expect(iterator_to_array((new AuditEventReader)->stream(filters(['actorIds' => ['33333333-3333-3333-3333-333333333333']]))))
        ->toHaveCount(1);
});

it('aggregates counts by actor, resource type and action', function () {
    auditRow();
    auditRow();
    auditRow(['action' => 'delete']);

    $agg = (new AuditEventReader)->aggregate(filters());

    $updates = collect($agg)->firstWhere('action', 'update');
    expect($updates['total'])->toBe(2);
    expect($updates['resource_type'])->toBe('inventory_vehicles');
    expect(collect($agg)->firstWhere('action', 'delete')['total'])->toBe(1);
});

it('excludes null-tenant rows from the aggregate too', function () {
    auditRow();
    auditRow(['tenant_type' => null, 'tenant_id' => null]);

    expect(collect((new AuditEventReader)->aggregate(filters()))->sum('total'))->toBe(1);
});

it('agrees with the PHP predicate when a stale tag contradicts the payload', function () {
    // The SQL is a MIRROR of ControlFamilyMap::isSoftRemoval(). If it counts a
    // stale-tagged create as a removal while the PHP files it as change management,
    // COVERAGE and the event listing contradict each other inside one document — and a
    // families=[record_removal] filter counts a row it never lists.
    auditRow([
        'resource_id' => 'stale',
        'action' => 'create',
        'procedure' => 'inventory.admin.softDelete',
        'before_json' => null,
        'after_json' => ['id' => 'veh-9', 'deleted_at' => null],
    ]);
    auditRow([ // tagged with no deleted_at key at all — cannot contradict, still a removal
        'resource_id' => 'tagged',
        'procedure' => 'inventory.admin.softDelete',
        'before_json' => null,
        'after_json' => ['id' => 'veh-8'],
    ]);

    $agg = (new AuditEventReader)->aggregate(filters());

    expect(collect($agg)->where('is_soft_removal', true)->sum('total'))->toBe(1);
    expect(collect($agg)->where('is_soft_removal', false)->sum('total'))->toBe(1);

    // And the PHP predicate says the same about each payload.
    expect(ControlFamilyMap::isSoftRemoval(null, ['id' => 'veh-9', 'deleted_at' => null], 'inventory.admin.softDelete'))
        ->toBeFalse();
    expect(ControlFamilyMap::isSoftRemoval(null, ['id' => 'veh-8'], 'inventory.admin.softDelete'))
        ->toBeTrue();
});

it('flags soft removals in the aggregate so coverage counts match the streamed events', function () {
    // The SQL predicate must agree with ControlFamilyMap::isSoftRemoval(). If it does
    // not, the COVERAGE section contradicts the event listing in the same document.
    auditRow(); // ordinary edit
    auditRow([ // untagged soft delete, detected by the deleted_at transition
        'resource_id' => 'doc-1',
        'procedure' => 'update',
        'before_json' => ['deleted_at' => null],
        'after_json' => ['deleted_at' => '2026-08-19 10:00:00'],
    ]);
    auditRow([ // tagged soft delete, no payload at all
        'resource_id' => 'doc-2',
        'procedure' => 'vault.admin.softDelete',
        'before_json' => null,
        'after_json' => null,
    ]);
    auditRow([ // a restore is NOT a removal
        'resource_id' => 'doc-3',
        'procedure' => 'update',
        'before_json' => ['deleted_at' => '2026-08-19 10:00:00'],
        'after_json' => ['deleted_at' => null],
    ]);

    $agg = (new AuditEventReader)->aggregate(filters());

    expect(collect($agg)->where('is_soft_removal', true)->sum('total'))->toBe(2);
    expect(collect($agg)->where('is_soft_removal', false)->sum('total'))->toBe(2);
});

it('does not drop rows when timestamps carry microseconds', function () {
    // audit_events.created_at is filled by now() at microsecond precision, but Laravel
    // binds a Carbon through Grammar::getDateFormat() = 'Y-m-d H:i:s'. A truncated
    // cursor excludes every not-yet-emitted row in the same second, silently, while
    // aggregate() still counts them -- COVERAGE then contradicts the event listing.
    foreach (['a', 'b', 'c', 'd', 'e'] as $i => $suffix) {
        auditRow(['resource_id' => $suffix, 'created_at' => '2026-06-15 12:00:00.'.str_pad((string) ($i + 1), 6, '0')]);
    }

    $rows = iterator_to_array((new AuditEventReader)->stream(filters(), 2));

    expect($rows)->toHaveCount(5);
    expect(collect($rows)->pluck('resource_id')->unique())->toHaveCount(5);
    expect(collect((new AuditEventReader)->aggregate(filters()))->sum('total'))->toBe(5);
});

it('rejects an inverted range rather than exporting nothing', function () {
    // An inverted range returns zero rows, and the pipeline would then sign and ledger
    // an empty artifact reading as "no activity in this period".
    expect(fn () => filters(['from' => '2026-12-31 00:00:00', 'to' => '2026-01-01 00:00:00']))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects a family that cannot filter rows', function () {
    // access_controls is a memberships snapshot and activity_monitoring a derived
    // cross-cut, so familyFor() never returns either -- filtering on one made the
    // aggregate empty by construction, and COVERAGE then reported "source installed,
    // nothing happened" for a scope that could not have returned a row.
    foreach ([ControlFamilyMap::ACCESS_CONTROLS, ControlFamilyMap::ACTIVITY_MONITORING] as $family) {
        expect(fn () => new ExportFilters(
            'rooftop', '11111111-1111-1111-1111-111111111111',
            Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
            [], [], [], [$family],
        ))->toThrow(InvalidArgumentException::class);
    }
});

it('rejects a non-string filter element', function () {
    // These reach whereIn(), and Grammar::parameter() inlines an Expression rather
    // than binding it -- a non-string element is an injection path.
    expect(fn () => new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [new Illuminate\Database\Query\Expression('1=1')],
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [], [], [], ['not_a_real_family'],
    ))->toThrow(InvalidArgumentException::class);
});

it('filters both the stream and the aggregate by control family', function () {
    // Applied in the reader so the counts and the events share one definition. Split
    // across reader and consumer, they drift and the artifact contradicts itself.
    auditRow();                                            // update -> change_management
    auditRow(['action' => 'delete', 'resource_id' => 'x']); // delete -> secure_disposal

    $only = filters(['families' => [ControlFamilyMap::SECURE_DISPOSAL]]);

    expect(iterator_to_array((new AuditEventReader)->stream($only)))->toHaveCount(1);
    expect(collect((new AuditEventReader)->aggregate($only))->sum('total'))->toBe(1);
});

it('offers facets from the whole range, not narrowed by the filters they populate', function () {
    // Otherwise picking action=delete and round-tripping makes 'delete' the only
    // action the UI will ever offer again.
    auditRow();
    auditRow(['action' => 'delete', 'resource_id' => 'x']);

    $facets = (new AuditEventReader)->facets(filters(['actions' => ['delete']]));

    expect($facets['actions'])->toEqualCanonicalizing(['update', 'delete']);
});

it('offers distinct facet values for the filter UI', function () {
    auditRow();
    auditRow(['action' => 'delete', 'resource_type' => 'vendor_profiles']);

    $facets = (new AuditEventReader)->facets(filters());

    expect($facets['actions'])->toEqualCanonicalizing(['update', 'delete']);
    expect($facets['resourceTypes'])->toEqualCanonicalizing(['inventory_vehicles', 'vendor_profiles']);
});
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `bash scripts/test-in-app.sh`
Expected: FAIL — `Class "…\ExportFilters" not found`.

- [ ] **Step 3: Write `ExportFilters`**

Create `src/Compliance/ExportFilters.php`:
```php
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
        // and nothing happened" for a scope that could not have returned a row.
        $unfilterable = array_diff($families, ControlFamilyMap::rowFamilies());
        if ($unfilterable !== []) {
            throw new InvalidArgumentException(
                'These control families cannot be used as a filter: '
                .implode(', ', $unfilterable),
            );
        }
    }

    /**
     * The same scope with the three list filters cleared, keeping tenant and range.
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
```

- [ ] **Step 4: Write `AuditEventReader`**

Create `src/Compliance/AuditEventReader.php`:
```php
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
```

- [ ] **Step 5: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh`
Expected: PASS, whole suite green.

- [ ] **Step 6: Assert the sole-import contract**

Run:
```bash
grep -rln "App\\\\Models\\\\AuditEvent" src/
```
Expected: exactly `src/Compliance/AuditEventReader.php`. Any other file is a contract violation — fix it before committing.

- [ ] **Step 7: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add src/Compliance/ExportFilters.php src/Compliance/AuditEventReader.php tests/Feature/AuditEventReaderTest.php
git commit -m "feat(compliance): AuditEventReader keyset seam - tenant-scoped, null-tenant safe"
```

---

### Task 5: `CoverageReporter` — three-state honesty

**Files:**
- Create: `src/Compliance/CoverageReporter.php`
- Test: `tests/Feature/CoverageReporterTest.php`

**Interfaces:**
- Consumes: `ControlFamilyMap` (Task 2), `AuditEventReader::aggregate()` (Task 4).
- Produces:
  - `CoverageReporter::report(array $aggregate, ?array $installedTables = null, ?ExportFilters $filters = null): array` returning
    `['families' => array<int, array{key: string, label: string, citation: string, state: string, count: int, caveat: string|null, crossCut: bool}>, 'notEvidenceable' => array<int, array{citation: string, subject: string, reason: string}>, 'platformGaps' => array<int, string>]`
  - Constants `STATE_POPULATED`, `STATE_EMPTY_SOURCE_PRESENT`, `STATE_SOURCE_NOT_INSTALLED`, `STATE_EXCLUDED_BY_FILTER`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/CoverageReporterTest.php`:
```php
<?php

declare(strict_types=1);

use App\Audit\AuditableRegistry;
use Carbon\Carbon;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap as M;
use Vctrs\Plugins\VbComplianceExport\Compliance\CoverageReporter as C;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters;

afterEach(function () {
    AuditableRegistry::flush();
});

function familyState(array $report, string $key): array
{
    return collect($report['families'])->firstWhere('key', $key);
}

it('reports a family with rows as populated', function () {
    $report = (new C)->report([
        ['actor_id' => 'a', 'resource_type' => 'inventory_vehicles', 'action' => 'update',
            'is_soft_removal' => false, 'total' => 3],
    ]);

    $f = familyState($report, M::CHANGE_MANAGEMENT);
    expect($f['state'])->toBe(C::STATE_POPULATED);
    expect($f['count'])->toBe(3);
});

it('distinguishes an installed-but-quiet source from an absent one', function () {
    // This distinction is the whole point. "Nothing happened" and "not instrumented"
    // are different statements to a regulator and must never be conflated.
    AuditableRegistry::flush();

    $absent = (new C)->report([]);
    expect(familyState($absent, M::SERVICE_PROVIDER_OVERSIGHT)['state'])
        ->toBe(C::STATE_SOURCE_NOT_INSTALLED);

    AuditableRegistry::flush();
    $present = (new C)->report([], ['vendor_profiles']);
    expect(familyState($present, M::SERVICE_PROVIDER_OVERSIGHT)['state'])
        ->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('treats change management as always instrumented', function () {
    // Change management has no override tables -- it is the action-derived default,
    // so as long as auditing exists at all its source is present.
    expect(familyState((new C)->report([], ['inventory_vehicles']), M::CHANGE_MANAGEMENT)['state'])
        ->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('carries the exact activity-monitoring caveat', function () {
    $f = familyState((new C)->report([]), M::ACTIVITY_MONITORING);

    expect($f['caveat'])->toContain('does not cover authentication');
    expect($f['caveat'])->toContain('customer records');
});

it('declares every not-evidenceable control family', function () {
    $report = (new C)->report([]);
    $citations = collect($report['notEvidenceable'])->pluck('citation')->all();

    foreach (['§314.4(a)', '§314.4(b)', '§314.4(c)(2)', '§314.4(c)(3)', '§314.4(c)(4)',
              '§314.4(c)(5)', '§314.4(d)', '§314.4(g)', '§314.4(h)', '§314.4(i)'] as $c) {
        expect($citations)->toContain($c);
    }

    foreach ($report['notEvidenceable'] as $entry) {
        expect($entry['reason'])->not->toBe('');
    }
});

it('declares the five platform gaps', function () {
    $gaps = implode(' ', (new C)->report([])['platformGaps']);

    expect($gaps)->toContain('authentication');
    expect($gaps)->toContain('IP');
    expect($gaps)->toContain('customer');
    expect($gaps)->toContain('retention');
    expect($gaps)->toContain('impersonat');
});

it('reports a family the scope excluded as excluded_by_filter, not as empty', function () {
    // Exclusion is not absence. Under actions=[create,update] the disposal family has
    // no rows -- but saying "the source is installed and nothing happened" about
    // deletions that were deliberately filtered out is a false statement under
    // 314.4(c)(6), and it gets signed and ledgered.
    $filters = new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [], ['create', 'update'],
    );

    $report = (new C)->report([], null, $filters);

    expect(familyState($report, M::SECURE_DISPOSAL)['state'])->toBe(C::STATE_EXCLUDED_BY_FILTER);
    // Change management IS reachable under that scope, so it stays a genuine gap.
    expect(familyState($report, M::CHANGE_MANAGEMENT)['state'])->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('marks a family excluded when a resource-type filter cannot reach it', function () {
    // The third row-narrowing dimension. Exporting inventory_vehicles only, on a host
    // running staff-hub and the vendor plugins, previously reported personnel_training
    // and service_provider_oversight as "source installed, nothing happened" under
    // 314.4(e) and (f) -- for a scope that could not have returned one of their rows.
    $filters = new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [], [], ['inventory_vehicles'],
    );

    $report = (new C)->report([], ['staff_hub_employees', 'vendor_profiles'], $filters);

    expect(familyState($report, M::PERSONNEL_TRAINING)['state'])->toBe(C::STATE_EXCLUDED_BY_FILTER);
    expect(familyState($report, M::SERVICE_PROVIDER_OVERSIGHT)['state'])->toBe(C::STATE_EXCLUDED_BY_FILTER);
    // Change management IS reachable for that resource type, so it stays a real gap.
    expect(familyState($report, M::CHANGE_MANAGEMENT)['state'])->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
    // And the cross-cut still delegates correctly rather than reporting excluded.
    expect(familyState($report, M::ACTIVITY_MONITORING)['state'])->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('never falsely excludes the activity-monitoring cross-cut', function () {
    // familyFor() can never RETURN activity_monitoring, but its count sums every
    // admitted row -- so asking "can familyFor() return it?" answered no under any
    // action filter and reported excluded_by_filter while create/update rows were
    // feeding its count. A false exclusion hides a genuine gap, the worse error.
    $filters = new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [], ['create', 'update'],
    );

    expect(familyState((new C)->report([], null, $filters), M::ACTIVITY_MONITORING)['state'])
        ->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('marks both non-disjoint counts as crossCut', function () {
    // access_controls counts PEOPLE once Task 7 writes the roster size, so summing it
    // into an event total is the same arithmetic error crossCut exists to prevent.
    $report = (new C)->report([]);

    expect(familyState($report, M::ACTIVITY_MONITORING)['crossCut'])->toBeTrue();
    expect(familyState($report, M::ACCESS_CONTROLS)['crossCut'])->toBeTrue();
    expect(familyState($report, M::CHANGE_MANAGEMENT)['crossCut'])->toBeFalse();
});

it('never marks the access-controls snapshot excluded by an action filter', function () {
    // It is a memberships snapshot, not an event stream, and Task 7 overwrites its
    // count with the roster size -- an "excluded" state there would contradict a
    // non-zero count in the same row.
    $filters = new ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
        [], ['create'],
    );

    expect(familyState((new C)->report([], null, $filters), M::ACCESS_CONTROLS)['state'])
        ->not->toBe(C::STATE_EXCLUDED_BY_FILTER);
});

it('does not mark a family excluded when no filter narrows it', function () {
    $report = (new C)->report([]);

    foreach ($report['families'] as $family) {
        expect($family['state'])->not->toBe(C::STATE_EXCLUDED_BY_FILTER);
    }
});

it('probes the real source of sensitive-data access, not its routing overrides', function () {
    // Its only writer platform-wide is staff-hub's viewEmployeePII, and it has no
    // override tables -- so the old short-circuit claimed "source installed" on a host
    // without staff-hub, for the highest-stakes family in the report.
    AuditableRegistry::flush();

    expect(familyState((new C)->report([]), M::SENSITIVE_DATA_ACCESS)['state'])
        ->toBe(C::STATE_SOURCE_NOT_INSTALLED);

    expect(familyState((new C)->report([], ['staff_hub_employees']), M::SENSITIVE_DATA_ACCESS)['state'])
        ->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('does not call personnel training uninstrumented when staff-hub is present', function () {
    // staff_hub_training_records is NEVER in AuditableRegistry -- its rows come from a
    // hand-written AuditEvent::create, not AuditObserver. Probing it returned a false
    // "not instrumented", the direction that excuses a dealer with no training records.
    expect(familyState((new C)->report([], ['staff_hub_employees']), M::PERSONNEL_TRAINING)['state'])
        ->toBe(C::STATE_EMPTY_SOURCE_PRESENT);
});

it('marks activity monitoring as a cross-cut so its count is not summed', function () {
    // Its total is the sum of every other family, so a regulator adding the count
    // column would otherwise get twice the true event total.
    $report = (new C)->report([]);

    expect(familyState($report, M::ACTIVITY_MONITORING)['crossCut'])->toBeTrue();
    expect(familyState($report, M::CHANGE_MANAGEMENT)['crossCut'])->toBeFalse();
});

it('discloses both training-record audit gaps', function () {
    // Two distinct gaps, and the caveat must not assert entry is evidenced: staff-hub
    // screen entries audit on creation only, and a completion recorded automatically by
    // the training module writes no audit event at all — and upserts, so a second
    // completion silently rewrites the first.
    $caveat = familyState((new C)->report([]), M::PERSONNEL_TRAINING)['caveat'];

    expect($caveat)->toContain('only on creation');
    expect($caveat)->toContain('NO audit event at all');
    expect($caveat)->toContain('evidences neither');
});

it('distinguishes secure disposal from record removal in its caveats', function () {
    $report = (new C)->report([]);

    expect(familyState($report, M::SECURE_DISPOSAL)['caveat'])->toContain('Destructions only');
    expect(familyState($report, M::RECORD_REMOVAL)['caveat'])->toContain('restorable');
    expect(familyState($report, M::PERSONNEL_TRAINING)['caveat'])
        ->toContain('not specifically');
});

it('covers every declared family exactly once', function () {
    $report = (new C)->report([]);

    expect(collect($report['families'])->pluck('key')->all())
        ->toEqualCanonicalizing(M::families());
});
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `bash scripts/test-in-app.sh`
Expected: FAIL — `Class "…\CoverageReporter" not found`.

- [ ] **Step 3: Write the implementation**

Create `src/Compliance/CoverageReporter.php`:
```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use App\Audit\AuditableRegistry;

/**
 * Builds the COVERAGE section: what this artifact does and does not evidence.
 *
 * This is the feature that makes the export honest rather than misleading, so it is
 * generated from the live host rather than written as prose a dealer could outrun.
 *
 * The three states exist because "no rows for this family" is ambiguous, and the two
 * readings mean opposite things to a regulator:
 *   populated              -- rows found in range.
 *   empty_source_present   -- the source is installed; nothing happened in range.
 *   source_not_installed   -- nothing that would populate this family exists here.
 */
final class CoverageReporter
{
    public const STATE_POPULATED = 'populated';
    public const STATE_EMPTY_SOURCE_PRESENT = 'empty_source_present';
    public const STATE_SOURCE_NOT_INSTALLED = 'source_not_installed';
    public const STATE_EXCLUDED_BY_FILTER = 'excluded_by_filter';

    /**
     * Which INSTALLED tables actually feed each family, for the coverage probe.
     *
     * Deliberately NOT ControlFamilyMap::overrideTables(). That answers "which tables
     * route TO this family", which is a different question from "what source FEEDS
     * this family", and using it produced two wrong answers:
     *
     *  - sensitive_data_access has no override tables, so it short-circuited to
     *    "source installed, nothing happened" -- but its ONLY writer platform-wide is
     *    staff-hub's viewEmployeePII (EmployeeController:236 and :275). On a host
     *    without staff-hub the highest-stakes family asserted a source it never checked.
     *  - staff_hub_training_records is NEVER in AuditableRegistry: its rows come from a
     *    hand-written AuditEvent::create in TrainingRecordController, not from
     *    AuditObserver. Probing it returned a false "not instrumented" -- the direction
     *    that conveniently excuses a dealer with no training records.
     *
     * So each family names the tables whose PRESENCE IN THE REGISTRY is evidence its
     * source is installed. A family absent from this map is action-derived: auditing
     * itself is its source and it is always instrumented.
     *
     * @var array<string, array<int, string>>
     */
    private const SOURCE_PROBE_TABLES = [
        ControlFamilyMap::SENSITIVE_DATA_ACCESS => ['staff_hub_employees'],
        ControlFamilyMap::PERSONNEL_TRAINING => [
            'staff_hub_employees',   // proxy for staff-hub, which writes training rows
            'training_modules',
            'oem_cert_staff_certifications',
            'oem_cert_requirements',
        ],
        ControlFamilyMap::SERVICE_PROVIDER_OVERSIGHT => [
            'vendor_profiles',
            'vendor_documents',
            'vendor_credentials',
            'vendor_onboarding', // not registered today; kept in step with TABLE_OVERRIDES
        ],
    ];

    private const ACTIVITY_CAVEAT = 'Activity monitoring covers record mutations across '
        .'audited resources, plus employee-PII view events where the staff-hub plugin is '
        .'installed. It does not cover authentication (no login trail exists), network or '
        .'session origin (no IP or user-agent is recorded), or access to customer records '
        .'(the customers table is not audited).';

    private const SENSITIVE_ACCESS_CAVEAT = 'The platform records exactly one kind of read: '
        .'employee-PII views in the staff-hub plugin. No other read access is logged anywhere.';

    private const ACCESS_CONTROLS_CAVEAT = 'A point-in-time roster of current role '
        .'assignments, not an event history. Role changes over the reporting period are not '
        .'reconstructable, and no authentication activity is recorded.';

    private const RECORD_REMOVAL_CAVEAT = 'Records withdrawn from service but NOT destroyed: '
        .'the data remains present and restorable. This is the platform\'s primary removal '
        .'mechanism and it is recorded as an ordinary update, so it is reported separately '
        .'from secure disposal rather than counted as disposal under 314.4(c)(6).';

    private const SECURE_DISPOSAL_CAVEAT = 'Destructions only -- rows actually removed. '
        .'Records withdrawn via soft delete are reported under Record removal (retained). '
        .'Scheduled retention purges that run through the query builder emit no audit event '
        .'and therefore do not appear here at all.';

    private const PERSONNEL_CAVEAT = 'Training records cover onboarding, OEM certification, '
        .'compliance, product and safety training. They are not specifically '
        .'information-security awareness training, and the platform records no field '
        .'distinguishing which is which. Training records are audited ON CREATION ONLY: '
        .'later edits to a record, including a change of completion date, produce no '
        .'audit event, so this section evidences that records were entered and not that '
        .'they have remained unaltered.';

    /** @var array<int, array{citation: string, subject: string, reason: string}> */
    private const NOT_EVIDENCEABLE = [
        ['citation' => '§314.4(a)', 'subject' => 'Qualified individual',
            'reason' => 'A governance appointment; not represented as platform data.'],
        ['citation' => '§314.4(b)', 'subject' => 'Risk assessment',
            'reason' => 'A written assessment held outside the platform.'],
        ['citation' => '§314.4(c)(2)', 'subject' => 'Data inventory and mapping',
            'reason' => 'No data-map registry exists in the platform.'],
        ['citation' => '§314.4(c)(3)', 'subject' => 'Encryption',
            'reason' => 'A deployment configuration property, not an event stream.'],
        ['citation' => '§314.4(c)(4)', 'subject' => 'Secure development practices',
            'reason' => 'Evidenced by engineering process records, not platform data.'],
        ['citation' => '§314.4(c)(5)', 'subject' => 'Multi-factor authentication',
            'reason' => 'No authentication events are recorded, so MFA cannot be evidenced.'],
        ['citation' => '§314.4(d)', 'subject' => 'Monitoring and testing',
            'reason' => 'No penetration-test or vulnerability-assessment records are held here.'],
        ['citation' => '§314.4(g)', 'subject' => 'Programme evaluation and adjustment',
            'reason' => 'A governance activity held outside the platform.'],
        ['citation' => '§314.4(h)', 'subject' => 'Incident response plan',
            'reason' => 'A written plan held outside the platform.'],
        ['citation' => '§314.4(i)', 'subject' => 'Annual report to the board',
            'reason' => 'A governance deliverable held outside the platform.'],
    ];

    /** @var array<int, string> */
    private const PLATFORM_GAPS = [
        'No authentication trail is produced by this application. It writes no login, '
            .'logout or failed sign-in record, and none appears in the audit log.',
        'No network or session origin is recorded by this application: no IP address '
            .'and no user agent. The audit table has ip_address and user_agent columns, '
            .'but this application never writes them.',
        'Customer records are not audited. Access to and modification of the customers '
            .'table produces no audit events.',
        'Scheduled retention enforcement is invisible. Retention purges delete through the '
            .'query builder, which fires no model events and therefore writes no audit row, '
            .'so no evidence of retention enforcement appears in this export.',
        'Impersonation is not recorded by this application. The audit table has '
            .'is_impersonated and impersonated_by columns, but this application never '
            .'writes them, so this export cannot show whether an action was performed '
            .'by an administrator acting as another user.',
    ];

    /**
     * @param  array<int, array{actor_id: string|null, resource_type: string|null, action: string, is_soft_removal: bool, total: int}>  $aggregate
     * @param  array<int, string>|null  $installedTables  test seam; defaults to the live registry
     * @return array{families: array<int, array{key: string, label: string, citation: string, state: string, count: int, caveat: string|null}>, notEvidenceable: array<int, array{citation: string, subject: string, reason: string}>, platformGaps: array<int, string>}
     */
    public function report(
        array $aggregate,
        ?array $installedTables = null,
        ?ExportFilters $filters = null,
    ): array {
        $counts = [];
        foreach ($aggregate as $row) {
            $family = ControlFamilyMap::familyFor(
                $row['resource_type'],
                $row['action'],
                // NOT defaulted. Live aggregate() rows always carry the flag, so a
                // default could only fire off the live path -- and it would silently
                // misfile every soft removal as change management, the exact
                // distinction this plugin exists to draw. A loud failure is the safer
                // one for a legal artifact; fixtures must supply the key.
                $row['is_soft_removal'],
            );
            $counts[$family] = ($counts[$family] ?? 0) + $row['total'];
        }

        // Activity monitoring is a derived cross-cut over every mutation, not a bucket
        // rows land in, so its count is the total rather than a per-family tally.
        $counts[ControlFamilyMap::ACTIVITY_MONITORING] = array_sum(
            array_map(static fn (array $r): int => $r['total'], $aggregate),
        );

        $families = [];
        foreach (ControlFamilyMap::families() as $key) {
            $count = $counts[$key] ?? 0;

            $families[] = [
                'key' => $key,
                'label' => ControlFamilyMap::label($key),
                'citation' => ControlFamilyMap::citation($key),
                'state' => $this->stateFor($key, $count, $installedTables, $filters),
                // crossCut marks a count that is NOT a disjoint subset of the event
                // total, so a reader summing the column does not double-count.
                // activity_monitoring sums every other family; access_controls counts
                // PEOPLE, not events, once Task 7 writes the roster size into it.
                'crossCut' => in_array($key, [
                    ControlFamilyMap::ACTIVITY_MONITORING,
                    ControlFamilyMap::ACCESS_CONTROLS,
                ], true),
                'count' => $count,
                'caveat' => $this->caveatFor($key),
            ];
        }

        return [
            'families' => $families,
            'notEvidenceable' => self::NOT_EVIDENCEABLE,
            'platformGaps' => self::PLATFORM_GAPS,
        ];
    }

    /**
     * @param  array<int, string>|null  $installedTables
     */
    private function stateFor(
        string $family,
        int $count,
        ?array $installedTables,
        ?ExportFilters $filters,
    ): string {
        if ($count > 0) {
            return self::STATE_POPULATED;
        }

        // Exclusion is not absence. An operator exporting with actions=[create,update]
        // would otherwise make secure_disposal read "the source is installed and
        // nothing happened in range" under 314.4(c)(6) -- for deletions that DID
        // happen and were filtered out. Checked before the source probe, because a
        // family the scope could not have populated says nothing about its source.
        if ($filters !== null && ! $this->reachableUnderFilters($family, $filters)) {
            return self::STATE_EXCLUDED_BY_FILTER;
        }

        $required = self::SOURCE_PROBE_TABLES[$family] ?? [];

        // A family with no probe tables is action-derived: auditing itself is its
        // source, so it is always instrumented.
        if ($required === []) {
            return self::STATE_EMPTY_SOURCE_PRESENT;
        }

        foreach ($required as $table) {
            if ($this->tableInstalled($table, $installedTables)) {
                return self::STATE_EMPTY_SOURCE_PRESENT;
            }
        }

        return self::STATE_SOURCE_NOT_INSTALLED;
    }

    /**
     * Could the active scope have produced a row in this family at all?
     *
     * Conservative: only reports unreachable when the filter DEMONSTRABLY excludes the
     * family. A false "excluded" would hide a genuine gap, which is the worse error.
     */
    private function reachableUnderFilters(string $family, ExportFilters $filters): bool
    {
        // THE TWO NON-ROW FAMILIES ARE ANSWERED FIRST, BEFORE THE MEMBERSHIP TEST.
        //
        // Ordering is load-bearing, not style. ExportFilters rejects both of these as
        // filter VALUES (familyFor() can never return either, so filtering on one
        // emptied the aggregate by construction) -- which means neither can ever appear
        // in $filters->families, and a plain membership test therefore answers "not
        // listed, so excluded" for both under ANY families filter. That is the same
        // false exclusion the action-filter bug produced, just reached from the other
        // side, and a false exclusion hides a genuine gap: the worse of the two errors.
        //
        // Access controls is a memberships SNAPSHOT, not an event stream, so neither an
        // action nor a family filter narrows it. Marking it excluded would also
        // contradict Task 7, which overwrites the row with the roster size -- a non-zero
        // count sitting beside a state saying the scope excluded it.
        if ($family === ControlFamilyMap::ACCESS_CONTROLS) {
            return true;
        }

        // Activity monitoring is a CROSS-CUT: familyFor() never returns it, but its
        // count sums every admitted row. Asking "can familyFor() return it?" answered
        // no under any action filter, so it reported excluded_by_filter while
        // create/update rows were feeding its count. It is reachable whenever ANY row
        // family is -- and delegating to those row families applies both the action and
        // the family filter correctly, which a membership test on the cross-cut's own
        // key cannot do.
        if ($family === ControlFamilyMap::ACTIVITY_MONITORING) {
            foreach (ControlFamilyMap::rowFamilies() as $rowFamily) {
                if ($this->reachableUnderFilters($rowFamily, $filters)) {
                    return true;
                }
            }

            return false;
        }

        if ($filters->families !== [] && ! in_array($family, $filters->families, true)) {
            return false;
        }

        if ($filters->actions === [] && $filters->resourceTypes === []) {
            return true;
        }

        // All three row-narrowing dimensions must be considered together. An earlier
        // revision checked families and actions but not resourceTypes, which reproduced
        // the very wrong this state exists to prevent: exporting with
        // resourceTypes=['inventory_vehicles'] on a host running staff-hub and the
        // vendor plugins reported personnel_training and service_provider_oversight as
        // "the source is installed and nothing happened in range" under 314.4(e) and
        // (f) -- for a scope that could not have returned one of their rows.
        //
        // Candidate resource types: the operator's list if they gave one, otherwise
        // null (the action-derived default) plus this family's override tables.
        $candidates = $filters->resourceTypes !== []
            ? $filters->resourceTypes
            : array_merge([null], ControlFamilyMap::overrideTables($family));

        // An empty actions filter means "any action the platform emits".
        $actions = $filters->actions !== []
            ? $filters->actions
            : ['create', 'update', 'delete', 'read', 'training.record'];

        foreach ($actions as $action) {
            foreach ([true, false] as $isSoftRemoval) {
                foreach ($candidates as $table) {
                    if (ControlFamilyMap::familyFor($table, $action, $isSoftRemoval) === $family) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>|null  $installedTables
     */
    private function tableInstalled(string $table, ?array $installedTables): bool
    {
        if ($installedTables !== null) {
            return in_array($table, $installedTables, true);
        }

        // AuditableRegistry is populated eagerly by plugin ServiceProviders, so an
        // absent table means the owning plugin is not installed or not enabled here.
        // A standalone harness may run with siblings disabled; that reports
        // source_not_installed, which is accurate for that host, and never throws.
        return AuditableRegistry::hasTable($table);
    }

    private function caveatFor(string $family): ?string
    {
        return match ($family) {
            ControlFamilyMap::ACTIVITY_MONITORING => self::ACTIVITY_CAVEAT,
            ControlFamilyMap::SENSITIVE_DATA_ACCESS => self::SENSITIVE_ACCESS_CAVEAT,
            ControlFamilyMap::ACCESS_CONTROLS => self::ACCESS_CONTROLS_CAVEAT,
            ControlFamilyMap::RECORD_REMOVAL => self::RECORD_REMOVAL_CAVEAT,
            ControlFamilyMap::SECURE_DISPOSAL => self::SECURE_DISPOSAL_CAVEAT,
            ControlFamilyMap::PERSONNEL_TRAINING => self::PERSONNEL_CAVEAT,
            default => null,
        };
    }
}
```

Note the `ACCESS_CONTROLS` family: it is populated by the memberships snapshot in Task 7, never by `$aggregate`, so `report()` will show it `empty_source_present` with count 0. Task 7 overwrites its `count` with the roster size before writing the bundle.

- [ ] **Step 4: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh`
Expected: PASS, whole suite green.

- [ ] **Step 5: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add src/Compliance/CoverageReporter.php tests/Feature/CoverageReporterTest.php
git commit -m "feat(compliance): CoverageReporter - three-state coverage plus declared gaps"
```

---

### Task 6: `ExportRunRecorder` — chain of custody

**Files:**
- Create: `src/Compliance/ExportRunRecorder.php`
- Test: `tests/Feature/ExportRunRecorderTest.php`

**Interfaces:**
- Consumes: `ExportRun` (Task 1), `ExportFilters` (Task 4).
- Produces:
  - `ExportRunRecorder::begin(ExportFilters $f, string $actorId, string $matter, string $format, bool $valuesIncluded): ExportRun`
  - `ExportRunRecorder::hash(string $chunk): void`
  - `ExportRunRecorder::countRow(): void`
  - `ExportRunRecorder::finish(): void`
  - `ExportRunRecorder::fail(): void`
  - `ExportRunRecorder::run(): ?ExportRun`
  - Constants `STATUS_RUNNING`, `STATUS_COMPLETED`, `STATUS_ABORTED`, `STATUS_FAILED`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/ExportRunRecorderTest.php`:
```php
<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use App\Models\Membership;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportRunRecorder;
use Vctrs\Plugins\VbComplianceExport\Models\ExportRun;

function recorderFilters(): \Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters
{
    return new \Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters(
        'rooftop',
        '11111111-1111-1111-1111-111111111111',
        \Carbon\Carbon::parse('2026-01-01 00:00:00'),
        \Carbon\Carbon::parse('2026-12-31 23:59:59'),
    );
}

it('writes a running ledger row before any byte is streamed', function () {
    $r = new ExportRunRecorder;

    $run = $r->begin(recorderFilters(), 'actor-1', 'FTC annual review', 'json', false);

    expect($run->status)->toBe(ExportRunRecorder::STATUS_RUNNING);
    expect($run->sha256)->toBeNull();
    expect($run->row_count)->toBeNull();
    expect(ExportRun::query()->find($run->id))->not->toBeNull();
});

it('records the matter, format and values flag for the regulator', function () {
    $run = (new ExportRunRecorder)
        ->begin(recorderFilters(), 'actor-1', 'State AG request 2026-114', 'csv', true);

    expect($run->matter)->toBe('State AG request 2026-114');
    expect($run->format)->toBe('csv');
    expect($run->values_included)->toBeTrue();
    expect($run->filters_json['from'])->toContain('2026-01-01');
});

it('writes the digest and row count on finish', function () {
    Event::fake([FeedEventRequested::class]);
    $r = new ExportRunRecorder;
    $run = $r->begin(recorderFilters(), 'actor-1', 'matter', 'json', false);

    $r->hash('hello ');
    $r->hash('world');
    $r->countRow();
    $r->countRow();
    $r->finish();

    $run->refresh();
    expect($run->status)->toBe(ExportRunRecorder::STATUS_COMPLETED);
    expect($run->row_count)->toBe(2);
    expect($run->sha256)->toBe(hash('sha256', 'hello world'));
});

it('dispatches a feed event so a bulk extract is not invisible to other admins', function () {
    Event::fake([FeedEventRequested::class]);
    $r = new ExportRunRecorder;
    $r->begin(recorderFilters(), 'actor-1', 'matter', 'json', true);
    $r->finish();

    Event::assertDispatched(FeedEventRequested::class, function (FeedEventRequested $e): bool {
        return $e->pluginNamespace === 'vb-compliance-export'
            && $e->sourceType === 'vb_compliance_export_run'
            && str_contains($e->summary, 'matter');
    });
});

it('ignores fail() after a successful finish, so a finally block cannot invert it', function () {
    // The natural disconnect handler is try { ...; finish(); } finally { fail(ABORTED); }.
    // Without a terminal guard that marks EVERY successful export aborted, with the
    // correct digest still attached — chain of custody inverted.
    Event::fake([FeedEventRequested::class]);
    $r = new ExportRunRecorder;
    $run = $r->begin(recorderFilters(), pluginTestActorId(), 'matter', 'json', false);

    $r->hash('bytes');
    $r->countRow();
    $r->finish();
    $r->fail(ExportRunRecorder::STATUS_ABORTED);

    $run->refresh();
    expect($run->status)->toBe(ExportRunRecorder::STATUS_COMPLETED);
    expect($run->sha256)->toBe(hash('sha256', 'bytes'));
    expect($r->isFinished())->toBeTrue();
});

it('does not resurrect a failed run as certified', function () {
    $r = new ExportRunRecorder;
    $run = $r->begin(recorderFilters(), pluginTestActorId(), 'matter', 'json', false);

    $r->fail();
    $r->finish();

    expect($run->refresh()->status)->toBe(ExportRunRecorder::STATUS_FAILED);
    expect($run->sha256)->toBeNull();
});

it('does not throw when finish is called twice', function () {
    // A second hash_final() on a finalised context is a TypeError -- thrown after the
    // headers have gone out, inside the streamed response.
    Event::fake([FeedEventRequested::class]);
    $r = new ExportRunRecorder;
    $r->begin(recorderFilters(), pluginTestActorId(), 'matter', 'json', false);
    $r->finish();

    expect(fn () => $r->finish())->not->toThrow(Throwable::class);
    Event::assertDispatchedTimes(FeedEventRequested::class, 1);
});

it('requires a stated purpose before any byte streams', function () {
    $r = new ExportRunRecorder;

    foreach (['', '   ', str_repeat('x', 256)] as $bad) {
        expect(fn () => $r->begin(recorderFilters(), pluginTestActorId(), $bad, 'json', false))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(ExportRun::query()->count())->toBe(0);
});

it('refuses to record an export scoped to a tenant other than the active one', function () {
    // The tenant columns are stamped from the ambient context and are deliberately
    // not fillable, and ExportFilters::toArray() omits tenant identity -- so a
    // divergent scope would file the evidence under the wrong tenant with the real
    // one unrecoverable from the record.
    $other = new ExportFilters(
        'rooftop', '99999999-9999-9999-9999-999999999999',
        Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'),
    );

    expect(fn () => (new ExportRunRecorder)->begin($other, pluginTestActorId(), 'm', 'json', false))
        ->toThrow(InvalidArgumentException::class);
});

it('refuses to hash bytes outside an open run', function () {
    $r = new ExportRunRecorder;

    expect(fn () => $r->hash('bytes'))->toThrow(LogicException::class);
    expect(fn () => $r->countRow())->toThrow(LogicException::class);
});

it('leaves an aborted run recorded rather than vanishing', function () {
    $r = new ExportRunRecorder;
    $run = $r->begin(recorderFilters(), 'actor-1', 'matter', 'json', false);

    // No finish() -- the client disconnected mid-stream.
    $r->fail();

    expect($run->refresh()->status)->toBe(ExportRunRecorder::STATUS_FAILED);
});

it('is a no-op when finished without ever having begun', function () {
    $r = new ExportRunRecorder;

    $r->finish();

    expect($r->run())->toBeNull();
    expect(ExportRun::query()->count())->toBe(0);
});
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `bash scripts/test-in-app.sh`
Expected: FAIL — `Class "…\ExportRunRecorder" not found`.

- [ ] **Step 3: Write the implementation**

Create `src/Compliance/ExportRunRecorder.php`:
```php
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
        // varchar, which '' and '   ' both satisfy, so without this a chain-of-custody
        // row could be filed with no stated purpose at all -- and the feed summary
        // would read: run for "   ". Rejected BEFORE any byte streams.
        $matter = trim($matter);
        if ($matter === '') {
            throw new InvalidArgumentException('A matter or purpose label is required.');
        }
        if (mb_strlen($matter) > self::MATTER_MAX_LENGTH) {
            throw new InvalidArgumentException('The matter label must be '.self::MATTER_MAX_LENGTH.' characters or fewer.');
        }

        // The ledger row's tenant columns are stamped by BelongsToTenant from the
        // AMBIENT context -- they are deliberately not fillable, because a forgeable
        // tenant column on an audit record is worse than an inconvenient one. So the
        // scope being exported must match the context we are running in, or the
        // evidence files under the wrong tenant behind the wrong RLS policy. And
        // ExportFilters::toArray() omits tenant identity by design, so on a divergent
        // path the tenant actually exported would be UNRECOVERABLE from the record.
        $ctx = app(TenantContext::class);
        if ($filters->tenantType !== $ctx->activeTenantType()
            || $filters->tenantId !== $ctx->activeTenantId()) {
            throw new InvalidArgumentException(
                'Refusing to record an export whose scope is not the active tenant.',
            );
        }

        $this->hashContext = hash_init('sha256');
        $this->rowCount = 0;

        // tenant_type / tenant_id are deliberately NOT passed: they are absent from
        // $fillable so BelongsToTenant stamps them from the active context, which the
        // assertion above has just proved is the scope being exported. Passing them
        // would be silently discarded, and making them fillable would hand a caller a
        // forgeable tenant column on an audit record.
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
        if ($this->terminal || $this->run === null || $this->hashContext === null) {
            return;
        }

        $digest = hash_final($this->hashContext);
        // Finalised contexts cannot be reused; nulling it turns a second finish() into
        // a no-op instead of a TypeError thrown after the headers have gone out.
        $this->hashContext = null;

        // One transaction so the row and its outbox entry commit together. The
        // OutboxDispatcher writes the feed event inside the caller's transaction by
        // contract; without one, a crash between the two leaves a certified extract
        // with no visibility entry. This runs after the last byte, so it holds no
        // transaction open across the stream.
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
        // that marks every SUCCESSFUL export aborted.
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
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh`
Expected: PASS, whole suite green.

- [ ] **Step 5: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add src/Compliance/ExportRunRecorder.php tests/Feature/ExportRunRecorderTest.php
git commit -m "feat(compliance): ExportRunRecorder - pre-stream ledger row, streamed digest, feed event"
```

---

### Task 7: `MembershipRosterReader`, `JsonBundleWriter` and the orchestrating service

**Files:**
- Create: `src/Compliance/MembershipRosterReader.php`
- Create: `src/Compliance/JsonBundleWriter.php`
- Create: `src/Compliance/ComplianceExportService.php`
- Test: `tests/Feature/JsonBundleTest.php`

**Interfaces:**
- Consumes: everything from Tasks 2–6.
- Produces:
  - `MembershipRosterReader::roster(string $tenantType, string $tenantId): array<int, array{user_id: string, role_key: string, status: string, invited_by: string|null, granted_at: string|null, has_permission_overrides: bool}>`
  - `JsonBundleWriter::__construct(RedactionPolicy $redaction, ExportRunRecorder $recorder)`
  - `JsonBundleWriter::write(callable $emit, ExportFilters $f, array $header, array $coverage, iterable $rows, array $roster, array $aggregate): void`
  - `ComplianceExportService::__construct(AuditEventReader $reader, CoverageReporter $coverageReporter, MembershipRosterReader $rosterReader)`
  - `ComplianceExportService::streamJson(ExportFilters $f, string $actorId, string $matter, bool $includeValues): \Symfony\Component\HttpFoundation\StreamedResponse`
  - `ComplianceExportService::streamCsv(ExportFilters $f, string $actorId, string $matter, bool $includeValues): \Symfony\Component\HttpFoundation\StreamedResponse`
  - `ComplianceExportService::coverage(ExportFilters $f): array`

`$emit` is a `callable(string): void` so the writer is testable against a buffer instead of a live response.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/JsonBundleTest.php`:
```php
<?php

declare(strict_types=1);

use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap as M;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportRunRecorder;
use Vctrs\Plugins\VbComplianceExport\Compliance\JsonBundleWriter;
use Vctrs\Plugins\VbComplianceExport\Compliance\RedactionPolicy;

function bundle(bool $includeValues = false, array $rows = []): array
{
    $buffer = '';
    $emit = function (string $chunk) use (&$buffer): void {
        $buffer .= $chunk;
    };

    $filters = new \Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters(
        'rooftop',
        '11111111-1111-1111-1111-111111111111',
        \Carbon\Carbon::parse('2026-01-01 00:00:00'),
        \Carbon\Carbon::parse('2026-12-31 23:59:59'),
    );

    $writer = new JsonBundleWriter(new RedactionPolicy($includeValues), new ExportRunRecorder);

    $writer->write(
        $emit,
        $filters,
        ['runId' => 'run-1', 'generatedAt' => '2026-08-17T00:00:00+00:00', 'valuesIncluded' => $includeValues],
        (new \Vctrs\Plugins\VbComplianceExport\Compliance\CoverageReporter)->report([]),
        $rows,
        [['user_id' => 'u1', 'role_key' => 'rooftop_admin', 'status' => 'active',
          'invited_by' => null, 'granted_at' => '2026-01-02T00:00:00+00:00',
          'has_permission_overrides' => false]],
        [],
    );

    $decoded = json_decode($buffer, true, 512, JSON_THROW_ON_ERROR);

    return [$buffer, $decoded];
}

function eventRow(array $overrides = []): array
{
    return array_merge([
        'id' => 'evt-1',
        'created_at' => '2026-06-15T12:00:00+00:00',
        'actor_id' => 'actor-1',
        'actor_type' => 'user',
        'action' => 'update',
        'procedure' => 'update',
        'resource_type' => 'inventory_vehicles',
        'resource_id' => 'veh-1',
        'trace_id' => 'trace-1',
        'before_json' => ['price' => 1, 'ssn' => 'x'],
        'after_json' => ['price' => 2, 'ssn' => 'y'],
    ], $overrides);
}

it('emits a single valid JSON document', function () {
    [$raw, $decoded] = bundle();

    expect($decoded)->toBeArray();
    expect($raw)->toStartWith('{');
    expect(trim($raw))->toEndWith('}');
});

it('leads with the header and the coverage section', function () {
    [, $d] = bundle();

    // A reader must meet the caveats before the evidence, and a header already on the
    // wire is what lets a failed stream close into a document that still parses.
    expect(array_slice(array_keys($d), 0, 3))->toBe(['header', 'coverage', 'events']);
    expect($d['header']['runId'])->toBe('run-1');
    expect($d['coverage']['platformGaps'])->toHaveCount(3);
    expect($d['coverage']['notEvidenceable'])->not->toBeEmpty();
});

it('stamps every event with its control family', function () {
    // The artifact is a FLAT stream -- grouping would force the whole result set into
    // memory before the first byte. The grouping stays legible via this field plus the
    // coverage section, which carries each family's label, citation, state and count.
    [, $d] = bundle(false, [eventRow(), eventRow(['id' => 'evt-2', 'action' => 'delete'])]);

    expect($d['events'])->toHaveCount(2);
    expect(collect($d['events'])->pluck('controlFamily')->all())
        ->toEqualCanonicalizing([M::CHANGE_MANAGEMENT, M::SECURE_DISPOSAL]);
    expect($d['events'][0]['resourceId'])->toBe('veh-1');
});

it('does not append a second closing object when finish fails after a complete write', function () {
    // finish() runs inside the caller's try. A throw from IT would otherwise make
    // abort() append `,"complete":false,...}` after `,"complete":true}` — the exact
    // unparseable body the abort mechanism exists to prevent.
    $buffer = '';
    $emit = function (string $c) use (&$buffer): void { $buffer .= $c; };

    $recorder = new ExportRunRecorder;
    $writer = new JsonBundleWriter(new RedactionPolicy(false), $recorder);
    $filters = bundleFilters();
    $recorder->begin($filters, recorderActor(), 'matter', 'json', false);

    $writer->write($emit, $filters, [], (new CoverageReporter)->report([]), [eventRow()], [], []);
    $writer->abort($emit, 'run-1', 'finish blew up');

    $decoded = json_decode($buffer, true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['complete'])->toBeTrue();
    expect($decoded)->not->toHaveKey('error');
});

it('never leaves a digest on a failed run', function () {
    // If finish()'s UPDATE throws, sha256 is still dirty on the instance and a plain
    // update() would flush it alongside status='failed' — certifying bytes the client
    // never fully received.
    $recorder = new ExportRunRecorder;
    $run = $recorder->begin(bundleFilters(), recorderActor(), 'matter', 'json', false);

    $recorder->hash('some bytes');
    $run->sha256 = 'a-digest-that-must-not-survive';
    $recorder->fail();

    expect($run->refresh()->sha256)->toBeNull();
    expect($run->status)->toBe(ExportRunRecorder::STATUS_FAILED);
});

it('reports an empty roster as an empty source, not as populated', function () {
    // A regression flipping this ternary would publish "count 0 / populated" under
    // 314.4(c)(1) on a tenant with no memberships, and the suite would stay green.
    Membership::query()->delete();

    $report = app(ComplianceExportService::class)->coverage(bundleFilters());
    $ac = collect($report['families'])->firstWhere('key', M::ACCESS_CONTROLS);

    expect($ac['count'])->toBe(0);
    expect($ac['state'])->toBe(CoverageReporter::STATE_EMPTY_SOURCE_PRESENT);
});

it('closes a failed stream into a document that still parses', function () {
    // An unparseable body is indistinguishable from a truncation in transit, and in a
    // discovery dispute that difference matters.
    $buffer = '';
    $emit = function (string $c) use (&$buffer): void { $buffer .= $c; };

    $recorder = new ExportRunRecorder;
    $writer = new JsonBundleWriter(new RedactionPolicy(false), $recorder);
    $filters = bundleFilters();
    $recorder->begin($filters, recorderActor(), 'matter', 'json', false);

    $rows = (function () { yield eventRow(); throw new RuntimeException('connection lost'); })();

    try {
        $writer->write($emit, $filters, [], (new CoverageReporter)->report([]), $rows, [], []);
    } catch (RuntimeException) {
        $writer->abort($emit, 'run-1', 'Export failed before completion; this artifact is incomplete.');
    }

    $decoded = json_decode($buffer, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['complete'])->toBeFalse();
    expect($decoded['error']['runId'])->toBe('run-1');
    expect($decoded)->toHaveKey('header');
    expect($decoded['events'])->toHaveCount(1);
});

it('withholds values by default and never emits raw before/after payloads', function () {
    [$raw, $d] = bundle(false, [eventRow()]);

    $event = $d['events'][0];

    expect($event['changedFields'])->toEqualCanonicalizing(['price', 'ssn']);
    expect($event['values'])->toBe([]);
    expect($raw)->not->toContain('beforeJson');
    // The redacted artifact must not carry the sensitive value anywhere at all.
    expect($raw)->not->toContain('"y"');
});

it('stamps a full-value extract in the header and emits the values', function () {
    [, $d] = bundle(true, [eventRow()]);

    expect($d['header']['valuesIncluded'])->toBeTrue();
    $event = $d['events'][0];
    expect($event['values']['ssn']['before'])->toBe('x');
    expect($event['values']['ssn']['after'])->toBe('y');
});

it('carries the memberships roster as the access-controls snapshot', function () {
    [, $d] = bundle();

    expect($d['accessControlRoster'])->toHaveCount(1);
    expect($d['accessControlRoster'][0]['role_key'])->toBe('rooftop_admin');
});

it('counts every emitted row on the recorder', function () {
    // Exercises the writer/recorder seam end to end: begin() persists the row,
    // write() must call countRow() per event, and finish() must land that count
    // and a digest over exactly the bytes emitted.
    $recorder = new ExportRunRecorder;
    $filters = new \Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters(
        'rooftop', '11111111-1111-1111-1111-111111111111',
        \Carbon\Carbon::parse('2026-01-01'), \Carbon\Carbon::parse('2026-12-31'),
    );

    $run = $recorder->begin($filters, 'actor-1', 'seam check', 'json', false);

    $buffer = '';
    (new JsonBundleWriter(new RedactionPolicy(false), $recorder))->write(
        function (string $c) use (&$buffer): void { $buffer .= $c; },
        $filters,
        [],
        (new \Vctrs\Plugins\VbComplianceExport\Compliance\CoverageReporter)->report([]),
        [eventRow(), eventRow(['id' => 'evt-2'])],
        [],
        [],
    );

    $recorder->finish();

    expect($run->refresh()->row_count)->toBe(2);
    expect($run->sha256)->toBe(hash('sha256', $buffer));
});
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `bash scripts/test-in-app.sh`
Expected: FAIL — `Class "…\JsonBundleWriter" not found`.

- [ ] **Step 3: Write `MembershipRosterReader`**

Create `src/Compliance/MembershipRosterReader.php`:
```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use App\Models\Membership;

/**
 * The §314.4(c)(1) access-control exhibit: who currently holds which role in this
 * tenant.
 *
 * ARCHITECTURAL CONTRACT: the only file permitted to import App\Models\Membership,
 * on the same basis as AuditEventReader's AuditEvent import.
 *
 * This is a point-in-time snapshot, not a history -- memberships carries no change
 * log, so role churn over the reporting period is not reconstructable. The caveat
 * travels with the family in CoverageReporter.
 *
 * permission_overrides_json is reported as a BOOLEAN presence flag, never as content.
 * Whether overrides exist is the access-control fact a regulator needs; the specific
 * grant list is configuration detail that does not belong in an export.
 */
final class MembershipRosterReader
{
    /**
     * @return array<int, array{user_id: string, role_key: string, status: string, invited_by: string|null, granted_at: string|null, has_permission_overrides: bool}>
     */
    public function roster(string $tenantType, string $tenantId): array
    {
        return Membership::query()
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->orderBy('role_key')
            ->orderBy('created_at')
            ->get()
            ->map(static fn (Membership $m): array => [
                'user_id' => (string) $m->user_id,
                'role_key' => (string) $m->role_key,
                'status' => (string) $m->status,
                'invited_by' => $m->invited_by === null ? null : (string) $m->invited_by,
                'granted_at' => $m->created_at?->toIso8601String(),
                'has_permission_overrides' => ! empty($m->permission_overrides_json),
            ])
            ->all();
    }
}
```

- [ ] **Step 4: Write `JsonBundleWriter`**

Create `src/Compliance/JsonBundleWriter.php`:
```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

/**
 * Writes the artifact of record as ONE valid JSON document, incrementally.
 *
 * Hand-assembled rather than json_encode()d in one shot because a multi-year range
 * must never be buffered in memory. Every fragment goes through emit(), which also
 * feeds the digest, so the hash covers exactly the bytes the client received.
 *
 * Section order is header, coverage, families -- coverage sits near the top where a
 * reader meets the caveats BEFORE the evidence, which is the entire point of the
 * declared-gaps framing. That is affordable because per-family counts come from a
 * cheap aggregate query rather than from the scan.
 */
final class JsonBundleWriter
{
    public function __construct(
        private readonly RedactionPolicy $redaction,
        private readonly ExportRunRecorder $recorder,
    ) {}

    /**
     * @param  callable(string): void  $emit
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $coverage
     * @param  iterable<array<string, mixed>>  $rows      normalised event arrays
     * @param  array<int, array<string, mixed>>  $roster
     * @param  array<int, array{actor_id: string|null, resource_type: string|null, action: string, total: int}>  $aggregate
     */
    /** Tracks what is open, so abort() can close the document rather than truncate it. */
    private bool $started = false;

    private bool $eventsOpen = false;

    /**
     * Set once write() has emitted a complete document. abort() must then do nothing:
     * finish() runs inside the caller's try, and a throw from IT (a deadlock, a lost
     * connection, a failed outbox insert) would otherwise append a second closing
     * object after `,"complete":true}` -- producing exactly the unparseable body this
     * whole abort mechanism exists to prevent. The bytes really are complete and the
     * digest really does cover them; the failed ledger row is the honest signal.
     */
    private bool $closed = false;

    /**
     * @param  callable(string): void  $emit
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $coverage
     * @param  iterable<array<string, mixed>>  $rows      normalised event arrays
     * @param  array<int, array<string, mixed>>  $roster
     * @param  array<int, array{actor_id: string|null, resource_type: string|null, action: string, is_soft_removal: bool, total: int}>  $aggregate
     */
    public function write(
        callable $emit,
        ExportFilters $filters,
        array $header,
        array $coverage,
        iterable $rows,
        array $roster,
        array $aggregate,
    ): void {
        $out = function (string $chunk) use ($emit): void {
            $this->recorder->hash($chunk);
            $emit($chunk);
        };

        // Header and coverage FIRST, before a single row is touched. Two reasons, and
        // both are load-bearing:
        //
        //  - A reader must meet the caveats before the evidence. That is the entire
        //    point of the declared-gaps framing.
        //  - Anything that throws from the row generator -- a dropped connection during
        //    a multi-year keyset scan is the realistic case -- then happens with a
        //    header already on the wire, so abort() can close a document that PARSES
        //    and self-declares incomplete. An unparseable body is indistinguishable
        //    from a truncation in transit, and in a discovery dispute that difference
        //    matters.
        $this->started = true;

        // array_merge, NOT `+`. The computed disclosure stamp must WIN over anything
        // the caller passed: under `+` a caller-supplied valuesIncluded:false would
        // survive on a full-value extract, forging the disclosure stamp on a legal
        // document.
        $out('{"header":'.$this->json(array_merge($header, [
            'tenantType' => $filters->tenantType,
            'tenantId' => $filters->tenantId,
            'filters' => $filters->toArray(),
            'valuesIncluded' => $this->redaction->includesAllValues(),
            // A bare valuesIncluded:false understates an export that still emits the
            // reviewed non-PII allowlist, so the machine-readable level is stamped
            // alongside the boolean rather than left to be inferred from it.
            'valueDisclosure' => $this->redaction->disclosureLevel(),
        ])));

        $out(',"coverage":'.$this->json($coverage));

        // Events are a FLAT stream, each carrying its own controlFamily, rather than
        // nested under per-family sections. Grouping would force the whole result set
        // into memory before the first byte -- O(total rows), and in a full-value
        // export each entry carries raw before/after payloads. The regulator-legible
        // grouping still lives in the coverage section, which carries every family's
        // label, citation, state, count and caveat; a consumer groups on the field.
        $out(',"events":[');
        $this->eventsOpen = true;

        $first = true;
        foreach ($rows as $row) {
            $out(($first ? '' : ',').$this->json($this->normalise($row)));
            $first = false;
            $this->recorder->countRow();
        }

        $out(']');
        $this->eventsOpen = false;

        // The two families familyFor() can never populate, carried as their own keys.
        $out(',"accessControlRoster":'.$this->json($roster));
        $out(',"activitySummary":'.$this->json($this->actorSummary($aggregate)));

        $out(',"complete":true}');
        $this->closed = true;
    }

    /**
     * Close a document whose stream failed, so it still parses.
     *
     * Deliberately writes through $emit and NOT through $out: these bytes are not part
     * of the evidence, and the ledger row keeps a null digest on this path.
     *
     * @param  callable(string): void  $emit
     */
    public function abort(callable $emit, string $runId, string $message): void
    {
        if ($this->closed) {
            return; // a complete document; nothing to close
        }

        if (! $this->started) {
            // Nothing has been emitted, so there is no open structure to close.
            $emit($this->json([
                'complete' => false,
                'error' => ['message' => $message, 'runId' => $runId],
            ]));

            return;
        }

        if ($this->eventsOpen) {
            $emit(']');
            $this->eventsOpen = false;
        }

        $emit(',"complete":false,"error":'.$this->json([
            'message' => $message,
            'runId' => $runId,
        ]).'}');
    }

    /**
     * Project one audit row into the exported shape, with redaction applied. Note
     * there is no beforeJson/afterJson key at all -- the raw payloads have no
     * representation in the output, redacted or otherwise.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalise(array $row): array
    {
        $redacted = $this->redaction->apply(
            $row['before_json'] ?? null,
            $row['after_json'] ?? null,
        );

        return [
            'id' => (string) ($row['id'] ?? ''),
            // The grouping key, carried on every event now that the artifact is a flat
            // stream. Derived through the SAME ControlFamilyMap call the coverage
            // aggregate uses, so the counts and the listing cannot disagree.
            'controlFamily' => ControlFamilyMap::familyFor(
                $row['resource_type'] ?? null,
                (string) ($row['action'] ?? ''),
                ControlFamilyMap::isSoftRemoval(
                    $row['before_json'] ?? null,
                    $row['after_json'] ?? null,
                    $row['procedure'] ?? null,
                ),
            ),
            'occurredAt' => $row['created_at'] ?? null,
            'actorId' => $row['actor_id'] ?? null,
            'actorType' => $row['actor_type'] ?? null,
            'action' => (string) ($row['action'] ?? ''),
            'procedure' => $row['procedure'] ?? null,
            'resourceType' => $row['resource_type'] ?? null,
            'resourceId' => $row['resource_id'] ?? null,
            'traceId' => $row['trace_id'] ?? null,
            'changedFields' => $redacted['changed_fields'],
            'values' => $redacted['values'],
        ];
    }

    /**
     * @param  array<int, array{actor_id: string|null, resource_type: string|null, action: string, total: int}>  $aggregate
     * @return array<int, array<string, mixed>>
     */
    private function actorSummary(array $aggregate): array
    {
        $byActor = [];
        foreach ($aggregate as $row) {
            $actor = $row['actor_id'] ?? 'unknown';
            $byActor[$actor]['actorId'] = $actor;
            $byActor[$actor]['total'] = ($byActor[$actor]['total'] ?? 0) + $row['total'];
            $byActor[$actor]['breakdown'][] = [
                'resourceType' => $row['resource_type'],
                'action' => $row['action'],
                'count' => $row['total'],
            ];
        }

        usort($byActor, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return array_values($byActor);
    }

    /** @param array<string, mixed>|array<int, mixed> $value */
    private function json(array $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }
}
```

- [ ] **Step 5: Write `ComplianceExportService`**

Create `src/Compliance/ComplianceExportService.php`:
```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Orchestration: reader -> map -> redaction -> formatter -> recorder.
 *
 * This file deliberately does NOT import App\Models\AuditEvent. rowToArray() takes
 * `object` so that AuditEventReader remains the single grep-provable importer of the
 * core model, keeping the future AuditDirectory retrofit a one-file change.
 */
final class ComplianceExportService
{
    public function __construct(
        private readonly AuditEventReader $reader,
        private readonly CoverageReporter $coverageReporter,
        private readonly MembershipRosterReader $rosterReader,
    ) {}

    /** @return array<string, mixed> */
    public function coverage(ExportFilters $filters): array
    {
        return $this->coverageFor(
            $filters,
            $this->reader->aggregate($filters),
            $this->rosterReader->roster($filters->tenantType, $filters->tenantId),
        );
    }

    /**
     * The ONLY place the coverage report is assembled.
     *
     * Both the preview endpoint and the streamed artifact go through here. An earlier
     * revision had streamJson() call the reporter directly, so the access-controls
     * overwrite reached the artifact's families listing but not its coverage block --
     * the same document then said "count 3, populated" in one section and "count 0,
     * the source is installed and nothing happened" in the other, under 314.4(c)(1).
     *
     * @param  array<int, array<string, mixed>>  $aggregate
     * @param  array<int, array<string, mixed>>  $roster
     * @return array<string, mixed>
     */
    private function coverageFor(ExportFilters $filters, array $aggregate, array $roster): array
    {
        $report = $this->coverageReporter->report(
            $aggregate,
            null,
            $filters, // so an excluded family reads excluded_by_filter, not "nothing happened"
        );

        // Keep the preview honest about the one family the aggregate cannot see.
        // BOTH count and state must be overwritten: a count with the untouched
        // empty_source_present state is a self-contradicting row, and leaving both
        // untouched publishes "Access controls - 0" on a host that necessarily has
        // role assignments.
        foreach ($report['families'] as $i => $family) {
            if ($family['key'] === ControlFamilyMap::ACCESS_CONTROLS) {
                $report['families'][$i]['count'] = count($roster);
                $report['families'][$i]['state'] = $roster === []
                    ? CoverageReporter::STATE_EMPTY_SOURCE_PRESENT
                    : CoverageReporter::STATE_POPULATED;
            }
        }

        return $report;
    }

    public function streamJson(
        ExportFilters $filters,
        string $actorId,
        string $matter,
        bool $includeValues,
    ): StreamedResponse {
        // begin() BEFORE the StreamedResponse, never inside its callback: it can throw
        // (bad matter, divergent tenant, already begun), and inside the callback that
        // would surface after the headers are out instead of as a clean 4xx.
        $recorder = new ExportRunRecorder;
        $writer = new JsonBundleWriter(new RedactionPolicy($includeValues), $recorder);

        // Every query that can fault runs BEFORE begin() opens the ledger row. A
        // malformed filter reaching Postgres (a non-uuid actor id, say) would otherwise
        // throw with the row already inserted, stranding a permanent chain-of-custody
        // entry at 'running' for an export that emitted nothing -- and no reaper for
        // stale running rows exists.
        $aggregate = $this->reader->aggregate($filters);
        $roster = $this->rosterReader->roster($filters->tenantType, $filters->tenantId);

        $run = $recorder->begin($filters, $actorId, $matter, 'json', $includeValues);
        // Through coverageFor(), so the artifact's coverage block carries the same
        // access-controls overwrite the preview does.
        $coverage = $this->coverageFor($filters, $aggregate, $roster);

        $response = new StreamedResponse(function () use (
            $writer, $filters, $coverage, $roster, $aggregate, $recorder, $run, $matter
        ): void {
            $emit = static function (string $chunk): void {
                echo $chunk;
                flush();
            };

            try {
                $writer->write(
                    $emit,
                    $filters,
                    [
                'runId' => $run->id,
                'matter' => $matter, // the artifact states its own stated purpose
                'generatedAt' => now()->toIso8601String(),
            ],
                    $coverage,
                    $this->rows($filters),
                    $roster,
                    $aggregate,
                );
                $recorder->finish();
            } catch (Throwable $e) {
                // Headers are long gone, so the status code cannot change. Close the
                // document so it still PARSES and says so about itself: a consumer must
                // be able to tell "the platform reported a failed extract" from "the
                // file was corrupted in transit".
                $recorder->fail();
                $writer->abort(
                    $emit,
                    $run->id,
                    'Export failed before completion; this artifact is incomplete.',
                );

                report($e);
            } finally {
                // No-op after a successful finish() -- the recorder is terminal-guarded.
                $recorder->fail(ExportRunRecorder::STATUS_ABORTED);
            }
        });

        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set(
            'Content-Disposition',
            'attachment; filename="'.$this->filename($filters, 'json').'"',
        );
        $response->headers->set('X-Compliance-Export-Run', $run->id);

        return $response;
    }

    public function streamCsv(
        ExportFilters $filters,
        string $actorId,
        string $matter,
        bool $includeValues,
    ): StreamedResponse {
        // Construct the writer BEFORE begin(). Otherwise a failure here (a missing
        // class, a bad policy) leaves a permanent orphan ledger row at 'running' for
        // an export that never emitted a byte.
        $recorder = new ExportRunRecorder;
        $writer = new CsvWriter(new RedactionPolicy($includeValues), $recorder);

        $run = $recorder->begin($filters, $actorId, $matter, 'csv', $includeValues);

        $response = new StreamedResponse(function () use ($writer, $filters, $recorder): void {
            $emit = static function (string $chunk): void {
                echo $chunk;
                flush();
            };

            try {
                $writer->write($emit, $this->rows($filters));
                $recorder->finish();
            } catch (Throwable $e) {
                $recorder->fail();
                $emit("#ERROR,export failed before completion; this file is incomplete\n");
                report($e);
            }
        });

        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set(
            'Content-Disposition',
            'attachment; filename="'.$this->filename($filters, 'csv').'"',
        );
        $response->headers->set('X-Compliance-Export-Run', $run->id);

        return $response;
    }

    /**
     * Normalise the reader's models into plain arrays so the formatters never touch
     * an Eloquent model -- that is what keeps the core-model surface inside
     * AuditEventReader.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function rows(ExportFilters $filters): \Generator
    {
        foreach ($this->reader->stream($filters) as $event) {
            yield $this->rowToArray($event);
        }
    }

    /**
     * @param  object  $e  an App\Models\AuditEvent, typed loosely on purpose -- see the
     *                     class docblock's note on the sole-import contract.
     * @return array<string, mixed>
     */
    private function rowToArray(object $e): array
    {
        return [
            'id' => $e->id,
            'created_at' => $e->created_at?->toIso8601String(),
            'actor_id' => $e->actor_id,
            'actor_type' => $e->actor_type,
            'action' => $e->action,
            'procedure' => $e->procedure,
            'resource_type' => $e->resource_type,
            'resource_id' => $e->resource_id,
            'trace_id' => $e->trace_id,
            'before_json' => $e->before_json,
            'after_json' => $e->after_json,
        ];
    }

    private function filename(ExportFilters $filters, string $ext): string
    {
        return sprintf(
            'compliance-export-%s-to-%s.%s',
            $filters->from->format('Ymd'),
            $filters->to->format('Ymd'),
            $ext,
        );
    }
}
```

- [ ] **Step 6: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh`
Expected: PASS, whole suite green. `CsvWriter` does not exist yet, but nothing in this task's tests constructs it and PHP resolves classes lazily — if the suite fails on a missing `CsvWriter`, move `streamCsv()` into Task 8 rather than stubbing it.

- [ ] **Step 7: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add src/Compliance/MembershipRosterReader.php src/Compliance/JsonBundleWriter.php src/Compliance/ComplianceExportService.php tests/Feature/JsonBundleTest.php
git commit -m "feat(compliance): JSON bundle artifact, memberships roster, orchestration"
```

---

### Task 8: `CsvWriter` — the supplementary listing

**Files:**
- Create: `src/Compliance/CsvWriter.php`
- Test: `tests/Feature/CsvWriterTest.php`

**Interfaces:**
- Consumes: `RedactionPolicy` (Task 3), `ExportRunRecorder` (Task 6), `ControlFamilyMap` (Task 2).
- Produces:
  - `CsvWriter::__construct(RedactionPolicy $redaction, ExportRunRecorder $recorder)`
  - `CsvWriter::write(callable $emit, iterable $rows): void`
  - `CsvWriter::HEADERS` — the column list

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/CsvWriterTest.php`:
```php
<?php

declare(strict_types=1);

use Vctrs\Plugins\VbComplianceExport\Compliance\CsvWriter;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportRunRecorder;
use Vctrs\Plugins\VbComplianceExport\Compliance\RedactionPolicy;

function csv(bool $includeValues, array $rows): string
{
    $buffer = '';
    (new CsvWriter(new RedactionPolicy($includeValues), new ExportRunRecorder))->write(
        function (string $c) use (&$buffer): void { $buffer .= $c; },
        $rows,
    );

    return $buffer;
}

function csvRow(array $overrides = []): array
{
    return array_merge([
        'id' => 'evt-1',
        'created_at' => '2026-06-15T12:00:00+00:00',
        'actor_id' => 'actor-1',
        'actor_type' => 'user',
        'action' => 'update',
        'procedure' => 'update',
        'resource_type' => 'inventory_vehicles',
        'resource_id' => 'veh-1',
        'trace_id' => 'trace-1',
        'before_json' => ['price' => 1, 'ssn' => 'x'],
        'after_json' => ['price' => 2, 'ssn' => 'y'],
    ], $overrides);
}

it('constructs the CSV writer before opening a ledger row', function () {
    // A promoted-property constructor cannot throw, so nothing behavioural asserts this
    // ordering — yet a refactor hoisting begin() above the writer construction would
    // orphan a permanent 'running' ledger row the moment a throwing constructor lands.
    // Asserted on source order, which is the only thing that can fail here today.
    $src = file_get_contents(
        (new ReflectionClass(ComplianceExportService::class))->getFileName(),
    );
    $body = substr($src, strpos($src, 'function streamCsv'));
    $body = substr($body, 0, strpos($body, 'return $response;'));

    expect(strpos($body, 'new CsvWriter'))->toBeLessThan(strpos($body, '->begin('));
});

it('starts with the header row and no leading comment', function () {
    $out = csv(false, []);

    // A leading # note would offset the columns in a spreadsheet, which is the CSV's
    // only reason to exist. Caveats live in the UI and README instead.
    expect($out)->not->toStartWith('#');
    // The BOM leads the file: every citation cell carries a literal section sign, and
    // without it Excel on Windows renders mojibake on every row.
    expect($out)->toStartWith("\xEF\xBB\xBF");
    expect(strtok(substr($out, 3), "\n"))->toBe(implode(',', CsvWriter::HEADERS));
});

it('emits one row per event tagged with its control family', function () {
    $out = csv(false, [csvRow(), csvRow(['id' => 'evt-2', 'action' => 'delete'])]);
    $lines = array_values(array_filter(explode("\n", trim($out))));

    expect($lines)->toHaveCount(3);
    expect($lines[1])->toContain('change_management');
    expect($lines[2])->toContain('secure_disposal');
});

it('lists changed field names and withholds values by default', function () {
    $out = csv(false, [csvRow()]);

    expect($out)->toContain('price ssn');
    expect($out)->not->toContain('"y"');
});

it('includes values when the values permission is held', function () {
    $out = csv(true, [csvRow()]);

    expect($out)->toContain('ssn');
    expect($out)->toContain('y');
});

it('quotes and escapes a value containing a comma or quote', function () {
    $out = csv(true, [csvRow([
        'before_json' => ['status' => 'a,b'],
        'after_json' => ['status' => 'say "hi"'],
    ])]);

    expect($out)->toContain('""hi""');
    expect(str_contains($out, '"'))->toBeTrue();
});

it('counts each row on the recorder', function () {
    $recorder = new ExportRunRecorder;
    $buffer = '';
    (new CsvWriter(new RedactionPolicy(false), $recorder))->write(
        function (string $c) use (&$buffer): void { $buffer .= $c; },
        [csvRow(), csvRow(['id' => 'evt-2'])],
    );

    expect(substr_count(trim($buffer), "\n"))->toBe(2); // header + 2 rows => 2 newlines
});
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `bash scripts/test-in-app.sh`
Expected: FAIL — `Class "…\CsvWriter" not found`.

- [ ] **Step 3: Write the implementation**

Create `src/Compliance/CsvWriter.php`:
```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Compliance;

/**
 * Supplementary flat listing -- explicitly NOT the artifact of record.
 *
 * One row per audit event with a control_family column, for a reviewer who wants a
 * spreadsheet. The memberships roster and the coverage section are absent: they are
 * different shapes and would corrupt the grid. That omission is surfaced in the UI
 * beside the download and in the README -- deliberately not as a comment line in the
 * file, since a leading `#` row offsets every column in a spreadsheet.
 *
 * Written through fputcsv on a memory stream so quoting and escaping are RFC-correct
 * rather than hand-rolled.
 */
final class CsvWriter
{
    /** @var array<int, string> */
    public const HEADERS = [
        'occurred_at',
        'control_family',
        'citation',
        'action',
        'procedure',
        'actor_id',
        'actor_type',
        'resource_type',
        'resource_id',
        'changed_fields',
        'values',
        'trace_id',
        'event_id',
    ];

    public function __construct(
        private readonly RedactionPolicy $redaction,
        private readonly ExportRunRecorder $recorder,
    ) {}

    /**
     * @param  callable(string): void  $emit
     * @param  iterable<array<string, mixed>>  $rows
     */
    public function write(callable $emit, iterable $rows): void
    {
        $out = function (string $chunk) use ($emit): void {
            $this->recorder->hash($chunk);
            $emit($chunk);
        };

        $out($this->line(self::HEADERS));

        foreach ($rows as $row) {
            $redacted = $this->redaction->apply(
                $row['before_json'] ?? null,
                $row['after_json'] ?? null,
            );

            $family = ControlFamilyMap::familyFor(
                $row['resource_type'] ?? null,
                (string) ($row['action'] ?? ''),
                ControlFamilyMap::isSoftRemoval(
                    $row['before_json'] ?? null,
                    $row['after_json'] ?? null,
                    $row['procedure'] ?? null,
                ),
            );

            $out($this->line([
                (string) ($row['created_at'] ?? ''),
                $family,
                ControlFamilyMap::citation($family),
                (string) ($row['action'] ?? ''),
                (string) ($row['procedure'] ?? ''),
                (string) ($row['actor_id'] ?? ''),
                (string) ($row['actor_type'] ?? ''),
                (string) ($row['resource_type'] ?? ''),
                (string) ($row['resource_id'] ?? ''),
                implode(' ', $redacted['changed_fields']),
                $this->formatValues($redacted['values']),
                (string) ($row['trace_id'] ?? ''),
                (string) ($row['id'] ?? ''),
            ]));

            $this->recorder->countRow();
        }
    }

    /**
     * Render the kept values as `field: before -> after` pairs. Flattened rather than
     * JSON-embedded so the cell stays readable in a spreadsheet.
     *
     * @param  array<string, array{before: mixed, after: mixed}>  $values
     */
    private function formatValues(array $values): string
    {
        $parts = [];
        foreach ($values as $field => $pair) {
            $parts[] = sprintf(
                '%s: %s -> %s',
                $field,
                $this->scalar($pair['before']),
                $this->scalar($pair['after']),
            );
        }

        return implode('; ', $parts);
    }

    private function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => '(null)',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '(unencodable)',
        };
    }

    /** @param array<int, string> $fields */
    private function line(array $fields): string
    {
        $fh = fopen('php://memory', 'r+');
        // The empty $escape is REQUIRED, not stylistic. PHP's default proprietary
        // backslash escape means a value ending in a backslash emits `x,"ends\\",z`,
        // where the backslash escapes the closing quote and the record parses as TWO
        // columns instead of three -- silently corrupting the grid while the file still
        // opens. It also raises a PHP 8.4 deprecation on every line, which with
        // display_errors would be echoed into the streamed artifact AND its digest.
        fputcsv($fh, $fields, ',', '"', '');
        rewind($fh);
        $line = (string) stream_get_contents($fh);
        fclose($fh);

        return $line;
    }
}
```

- [ ] **Step 4: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh`
Expected: PASS, whole suite green.

- [ ] **Step 5: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add src/Compliance/CsvWriter.php tests/Feature/CsvWriterTest.php
git commit -m "feat(compliance): CsvWriter supplementary flat listing with control_family column"
```

---

### Task 9: HTTP surface — routes, controllers, gates, validation

**Files:**
- Modify: `src/routes.php` (replace the generated stub wiring)
- Modify: `src/Http/Controllers/ExportsController.php`
- Modify: `src/Http/Controllers/RunsController.php`
- Modify: `src/VbComplianceExportServiceProvider.php` (confirm `register()` loads routes; `widgets()` returns `[]`)
- Test: `tests/Feature/HttpEndpointsTest.php`

**Interfaces:**
- Consumes: `ComplianceExportService` (Task 7), `ExportFilters` (Task 4), `ExportRun` (Task 1).
- Produces: the five routes named `vb-compliance-export.api.*`.

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/HttpEndpointsTest.php`. Follow the host `TestCase`'s existing helper for authenticating a user into a tenant with a permission set — read `tests/Feature/Plugins/VbGratitude/Feature/HttpEndpointsTest.php` in the worktree for the established pattern and mirror it rather than inventing one.

```php
<?php

declare(strict_types=1);

use Vctrs\Plugins\VbComplianceExport\Compliance\ExportRunRecorder;
use Vctrs\Plugins\VbComplianceExport\Models\ExportRun;

// Replace actingAsTenantUser() with the host TestCase helper the sibling plugin
// tests use; the permission list is what matters here.
beforeEach(function () {
    $this->baseQuery = '?from=2026-01-01&to=2026-12-31&matter=FTC+annual+review';
});

it('rejects an unauthenticated request', function () {
    $this->getJson('/api/v1/vb-compliance-export/coverage'.$this->baseQuery)
        ->assertStatus(401);
});

it('gates every route on its declared permission', function () {
    actingAsTenantUser(permissions: []);

    $this->getJson('/api/v1/vb-compliance-export/coverage'.$this->baseQuery)->assertStatus(403);
    $this->getJson('/api/v1/vb-compliance-export/filters'.$this->baseQuery)->assertStatus(403);
    $this->get('/api/v1/vb-compliance-export/export.json'.$this->baseQuery)->assertStatus(403);
    $this->get('/api/v1/vb-compliance-export/export.csv'.$this->baseQuery)->assertStatus(403);
    $this->getJson('/api/v1/vb-compliance-export/runs')->assertStatus(403);
});

it('returns the coverage report in the canonical envelope', function () {
    actingAsTenantUser(permissions: ['vb-compliance-export.exports.run.rooftop']);

    $this->getJson('/api/v1/vb-compliance-export/coverage'.$this->baseQuery)
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonStructure([
            'traceId',
            'data' => ['families', 'notEvidenceable', 'platformGaps', 'canIncludeValues'],
        ]);
});

it('reports that the caller cannot include values without the grant', function () {
    actingAsTenantUser(permissions: ['vb-compliance-export.exports.run.rooftop']);

    $this->getJson('/api/v1/vb-compliance-export/coverage'.$this->baseQuery)
        ->assertJsonPath('data.canIncludeValues', false);

    actingAsTenantUser(permissions: [
        'vb-compliance-export.exports.run.rooftop',
        'vb-compliance-export.values.include.rooftop',
    ]);

    $this->getJson('/api/v1/vb-compliance-export/coverage'.$this->baseQuery)
        ->assertJsonPath('data.canIncludeValues', true);
});

it('refuses values=1 without the values grant, before streaming a byte', function () {
    actingAsTenantUser(permissions: ['vb-compliance-export.exports.run.rooftop']);

    $response = $this->getJson('/api/v1/vb-compliance-export/export.json'.$this->baseQuery.'&values=1');

    $response->assertStatus(403)->assertJsonPath('status', 'error');
    expect(ExportRun::query()->count())->toBe(0);
});

it('rejects a range whose end precedes its start', function () {
    actingAsTenantUser(permissions: ['vb-compliance-export.exports.run.rooftop']);

    $this->getJson('/api/v1/vb-compliance-export/export.json?from=2026-12-31&to=2026-01-01&matter=x')
        ->assertStatus(422);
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
    actingAsTenantUser(permissions: ['vb-compliance-export.exports.run.rooftop']);

    $this->getJson('/api/v1/vb-compliance-export/export.json?from=2026-01-01&to=2026-12-31')
        ->assertStatus(422);
});

it('streams the JSON bundle as a named attachment and records the run', function () {
    actingAsTenantUser(permissions: ['vb-compliance-export.exports.run.rooftop']);

    $response = $this->get('/api/v1/vb-compliance-export/export.json'.$this->baseQuery);

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('application/json');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment');
    expect($response->headers->get('Content-Disposition'))->toContain('.json');

    $body = $response->streamedContent();
    expect(json_decode($body, true))->toBeArray();

    $run = ExportRun::query()->firstOrFail();
    expect($run->status)->toBe(ExportRunRecorder::STATUS_COMPLETED);
    expect($run->matter)->toBe('FTC annual review');
    expect($run->sha256)->toBe(hash('sha256', $body));
});

it('streams the CSV companion as a text/csv attachment', function () {
    actingAsTenantUser(permissions: ['vb-compliance-export.exports.run.rooftop']);

    $response = $this->get('/api/v1/vb-compliance-export/export.csv'.$this->baseQuery);

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/csv');
    expect($response->streamedContent())->toContain('control_family');
});

it('lists run history for the chain of custody', function () {
    actingAsTenantUser(permissions: [
        'vb-compliance-export.exports.run.rooftop',
        'vb-compliance-export.runs.read.rooftop',
    ]);

    $this->get('/api/v1/vb-compliance-export/export.json'.$this->baseQuery)->assertOk();

    $this->getJson('/api/v1/vb-compliance-export/runs')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.runs.0.matter', 'FTC annual review')
        ->assertJsonStructure(['data' => ['runs' => [['id', 'matter', 'actorId', 'format',
            'valuesIncluded', 'rowCount', 'sha256', 'status', 'createdAt']]]]);
});

it('offers filter facets', function () {
    actingAsTenantUser(permissions: ['vb-compliance-export.exports.run.rooftop']);

    $this->getJson('/api/v1/vb-compliance-export/filters'.$this->baseQuery)
        ->assertOk()
        ->assertJsonStructure(['data' => ['actions', 'resourceTypes', 'actorIds', 'families']]);
});
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `bash scripts/test-in-app.sh`
Expected: FAIL — 404s on every route.

- [ ] **Step 3: Write `src/routes.php`**

Replace the generated file's route group with:
```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbComplianceExport\Http\Controllers\ExportsController;
use Vctrs\Plugins\VbComplianceExport\Http\Controllers\RunsController;

// Session-authed browser surface for the extracted vb-compliance-export plugin.
//
// The ESM UI (dist/entry.js) fetches these as the logged-in user via the
// `session-api` group (auth:sanctum + tenant). Permissions are declared in
// manifest.json and follow vb-compliance-export.<resource>.<action>.<scope>.
//
// ENVELOPE DEVIATION: /filters, /coverage and /runs return the canonical
// {traceId, data, status} ApiResponse envelope. The two export.* routes return a
// StreamedResponse attachment instead -- an envelope cannot wrap a stream without
// buffering the whole artifact, which defeats the point. The UI therefore downloads
// them with plain anchors rather than the vendored axios kit.
Route::middleware(['web', 'session-api'])
    ->prefix('api/v1/vb-compliance-export')
    ->name('vb-compliance-export.api.')
    ->group(function () {
        Route::get('/filters', [ExportsController::class, 'filters'])
            ->middleware('can:vb-compliance-export.exports.run.rooftop')
            ->name('filters');

        Route::get('/coverage', [ExportsController::class, 'coverage'])
            ->middleware('can:vb-compliance-export.exports.run.rooftop')
            ->name('coverage');

        Route::get('/export.json', [ExportsController::class, 'exportJson'])
            ->middleware('can:vb-compliance-export.exports.run.rooftop')
            ->name('export.json');

        Route::get('/export.csv', [ExportsController::class, 'exportCsv'])
            ->middleware('can:vb-compliance-export.exports.run.rooftop')
            ->name('export.csv');

        Route::get('/runs', [RunsController::class, 'index'])
            ->middleware('can:vb-compliance-export.runs.read.rooftop')
            ->name('runs.index');
    });
```

- [ ] **Step 4: Write `ExportsController`**

Replace `src/Http/Controllers/ExportsController.php`:
```php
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
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vctrs\Plugins\VbComplianceExport\Compliance\ComplianceExportService;
use Vctrs\Plugins\VbComplianceExport\Compliance\ControlFamilyMap;
use Vctrs\Plugins\VbComplianceExport\Compliance\ExportFilters;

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

        $wantsValues = $request->boolean('values');

        // Checked here rather than in middleware because it is conditional on a query
        // parameter. Fail closed and return BEFORE a single byte streams -- once the
        // response has begun the status code can no longer be changed.
        if ($wantsValues && ! $this->canIncludeValues()) {
            return ApiResponse::error(
                'Including raw field values requires the '.self::VALUES_PERMISSION.' permission.',
                403,
            );
        }

        $includeValues = $wantsValues && $this->canIncludeValues();
        $actorId = app(TenantContext::class)->userId();
        $matter = trim((string) $request->string('matter'));

        return $format === 'json'
            ? $this->service->streamJson($filters, $actorId, $matter, $includeValues)
            : $this->service->streamCsv($filters, $actorId, $matter, $includeValues);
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
        // Every rule below has a matching throw in ExportFilters or ExportRunRecorder.
        // Validating first turns each of those into a clean 422 that names the offending
        // value, instead of an uncaught InvalidArgumentException surfacing as a 500.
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
            // Constrained to rowFamilies(): access_controls is a memberships snapshot
            // and activity_monitoring a derived cross-cut, so neither can filter rows
            // and ExportFilters rejects both.
            'family.*' => ['string', Rule::in(ControlFamilyMap::rowFamilies())],
        ];

        if ($requireMatter) {
            // Chain of custody requires a stated purpose; an unlabelled extract is
            // not answerable to "who pulled this and why".
            // Trimmed before validation, so a whitespace-only label is rejected here
            // rather than by begin()'s own guard. NOTE: the floor now lives in two
            // places -- this rule and ExportRunRecorder::begin() -- and they must move
            // together.
            $request->merge(['matter' => trim((string) $request->input('matter'))]);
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

        if ($to->lessThan($from)) {
            throw ValidationException::withMessages([
                'to' => 'The end of the range must not precede its start.',
            ]);
        }

        $ctx = app(TenantContext::class);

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
    }
}
```

- [ ] **Step 5: Add `facets()` to the service**

`ExportsController::filters()` needs it. Add to `src/Compliance/ComplianceExportService.php`:
```php
    /** @return array{actions: array<int, string>, resourceTypes: array<int, string>, actorIds: array<int, string>} */
    public function facets(ExportFilters $filters): array
    {
        return $this->reader->facets($filters);
    }
```

- [ ] **Step 6: Write `RunsController`**

Replace `src/Http/Controllers/RunsController.php`:
```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbComplianceExport\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbComplianceExport\Models\ExportRun;

class RunsController
{
    private const LIMIT = 50;

    /**
     * Chain-of-custody history. Columns are projected explicitly rather than
     * returning the model, so adding a column to the table never silently widens
     * this response.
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
                'sha256' => $r->sha256,
                'status' => $r->status,
                'filters' => $r->filters_json,
                'createdAt' => $r->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return ApiResponse::success(['runs' => $runs]);
    }
}
```

- [ ] **Step 7: Confirm the service provider**

Check `src/VbComplianceExportServiceProvider.php`: `register()` must call `Route::group([], $this->dir.'/src/routes.php')`, `navItems()` returns `$this->manifest->nav`, `widgets()` returns `[]`, and `permissions()` returns `[]`. Confirm `manifest.json` has **no** `widgets` key — the widget contract requires both or neither.

- [ ] **Step 8: Run the test to verify it passes**

Run: `bash scripts/test-in-app.sh`
Expected: PASS, whole suite green.

- [ ] **Step 9: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add src/routes.php src/Http/Controllers src/Compliance/ComplianceExportService.php src/VbComplianceExportServiceProvider.php tests/Feature/HttpEndpointsTest.php
git commit -m "feat(http): five gated routes, fail-closed values check, streamed attachments"
```

---

### Task 10: RLS isolation and migration proof

A dedicated task because guardrail 2 is the one defect that cannot be caught by reading code — it needs a live `app_user` connection.

**Files:**
- Test: `tests/RlsIsolationTest.php` (replace or extend the generated one)
- Test: `tests/Feature/MigrationsTest.php`

**Interfaces:**
- Consumes: `ExportRun` (Task 1).
- Produces: nothing consumed by later tasks.

- [ ] **Step 1: Write the migration-shape test**

Create `tests/Feature/MigrationsTest.php`:
```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('protects the ledger table with fail-closed FORCE row level security', function () {
    $table = 'vb_compliance_export_runs';

    $flags = DB::selectOne(
        'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ?',
        [$table],
    );

    expect($flags)->not->toBeNull();
    expect($flags->relrowsecurity)->toBeTrue();
    // Without FORCE, the table owner bypasses the policy entirely and an extracted
    // install silently grants app_user access across tenants.
    expect($flags->relforcerowsecurity)->toBeTrue();

    $policy = DB::selectOne(
        'SELECT polname, pg_get_expr(polqual, polrelid) AS predicate
           FROM pg_policy
           JOIN pg_class ON pg_class.oid = pg_policy.polrelid
          WHERE relname = ?',
        [$table],
    );

    expect($policy)->not->toBeNull();
    expect($policy->polname)->toBe($table.'_tenant_isolation');
    expect($policy->predicate)->toContain('app.bypass_rls');
    expect($policy->predicate)->toContain('app.tenant_type');
    expect($policy->predicate)->toContain('app.tenant_id');
});

it('leaves the ledger table owned by postgres', function () {
    $owner = DB::selectOne(
        "SELECT pg_get_userbyid(relowner) AS owner FROM pg_class WHERE relname = 'vb_compliance_export_runs'",
    );

    expect($owner->owner)->toBe('postgres');
});
```

```php
it('carries its own guarded app_user grant in the migration source', function () {
    // The live-catalog grant assertion above proves the END STATE, but it passes even
    // with this migration's whole RLS/grant block deleted — core's baseline runs
    // ALTER DEFAULT PRIVILEGES ... TO app_user, so the grant exists here regardless.
    // On a foreign host installing this plugin as an extracted artifact there is no
    // such baseline, and the migration's own GRANT is the only thing standing between
    // app_user and a table it cannot query. Asserted on the source, because that is
    // the only place the difference is visible from this harness.
    $migration = glob(__DIR__.'/../../database/migrations/*_create_vb_compliance_export_runs_table.php')[0]
        ?? glob(dirname(__DIR__, 2).'/database/migrations/*_create_vb_compliance_export_runs_table.php')[0]
        ?? null;

    if ($migration === null) {
        $migration = glob('/plugin-src/database/migrations/*_create_vb_compliance_export_runs_table.php')[0] ?? null;
    }

    expect($migration)->not->toBeNull();

    $sql = file_get_contents($migration);

    expect($sql)->toContain("rolname = 'app_user'");
    expect($sql)->toContain('GRANT SELECT, INSERT, UPDATE, DELETE ON public.');
});
```

- [ ] **Step 2: Write the cross-tenant isolation test**

No generated `tests/RlsIsolationTest.php` exists — write it from scratch, following `docs/test-harness-notes.md`, which records that NO shared `appdb()`/`setGuc()`/`clearGucs()` helper is reachable from a plugin test (they live at file scope inside core's own RLS tests) and reproduces the `function_exists`-guarded copies verbatim.

**Seed on `pgsql_app` under `bypass_rls=1`, not on the owner connection.** `DatabaseTransactions` runs on `pgsql` and its writes are invisible across connections, so a fixture seeded there yields an empty result on the connection doing the asserting — the sketch below is illustrative of the assertion, not of the seeding. Clean rows up manually in `afterEach` for the same reason.

On the RLS connection with `app.tenant_type`/`app.tenant_id` set to tenant A:

```php
it('hides another tenant ledger row on the app_user connection', function () {
    // Seed two runs on the privileged connection, one per tenant.
    $mine = '11111111-1111-1111-1111-111111111111';
    $theirs = '99999999-9999-9999-9999-999999999999';

    foreach ([$mine, $theirs] as $tenantId) {
        DB::table('vb_compliance_export_runs')->insert([
            'id' => (string) Illuminate\Support\Str::uuid(),
            'tenant_type' => 'rooftop',
            'tenant_id' => $tenantId,
            'actor_id' => (string) Illuminate\Support\Str::uuid(),
            'matter' => 'seed',
            'filters_json' => json_encode([]),
            'format' => 'json',
            'values_included' => false,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // Then, on the app_user RLS connection scoped to $mine:
    $visible = DB::connection('pgsql_app')
        ->table('vb_compliance_export_runs')
        ->pluck('tenant_id')
        ->all();

    expect($visible)->toBe([$mine]);
});
```

- [ ] **Step 3: Run the tests**

Run: `bash scripts/test-in-app.sh`
Expected: PASS. A failure here is a **release blocker**, not a test to relax — report it.

- [ ] **Step 4: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add tests/RlsIsolationTest.php tests/Feature/MigrationsTest.php
git commit -m "test(rls): prove fail-closed FORCE-RLS and cross-tenant isolation on the ledger"
```

---

### Task 11: UI bundle

**Files:**
- Modify: `ui/entry.tsx`
- Modify: `ui/__tests__/entry.test.tsx`

**Interfaces:**
- Consumes: the five routes from Task 9.
- Produces: `dist/entry.js`.

- [ ] **Step 1: Write the failing Vitest spec**

Replace `ui/__tests__/entry.test.tsx`. Read the generated file first and keep its host-injection harness (it already fakes `host.React` / `host.ReactDOM`); add:

```tsx
it('hides the raw-values checkbox when the caller lacks the permission', async () => {
  mockCoverage({ canIncludeValues: false });
  await mountPlugin();

  expect(screen.queryByLabelText(/include raw values/i)).toBeNull();
});

it('shows the raw-values checkbox with a warning when the permission is held', async () => {
  mockCoverage({ canIncludeValues: true });
  await mountPlugin();

  expect(screen.getByLabelText(/include raw values/i)).toBeTruthy();
  expect(screen.getByText(/PII extract/i)).toBeTruthy();
});

it('renders each family with its state so gaps are visible before download', async () => {
  mockCoverage({
    families: [
      { key: 'change_management', label: 'Change management', citation: '§314.4(c)(7)', state: 'populated', count: 12, caveat: null },
      { key: 'service_provider_oversight', label: 'Service provider oversight', citation: '§314.4(f)', state: 'source_not_installed', count: 0, caveat: null },
    ],
  });
  await mountPlugin();

  expect(screen.getByText(/Change management/)).toBeTruthy();
  expect(screen.getByText(/12/)).toBeTruthy();
  // The two empty readings must be distinguishable to the human, not just the JSON.
  expect(screen.getByText(/not installed/i)).toBeTruthy();
});

it('lists the declared platform gaps', async () => {
  mockCoverage({ platformGaps: ['No authentication trail exists.'] });
  await mountPlugin();

  expect(screen.getByText(/No authentication trail exists/)).toBeTruthy();
});

it('builds download links carrying the filters and the matter label', async () => {
  mockCoverage({ canIncludeValues: false });
  await mountPlugin();

  await userEvent.type(screen.getByLabelText(/matter/i), 'FTC annual review');

  const json = screen.getByRole('link', { name: /JSON/i }) as HTMLAnchorElement;
  expect(json.href).toContain('/api/v1/vb-compliance-export/export.json');
  expect(json.href).toContain('matter=FTC+annual+review');
  expect(json.href).toContain('from=');
});

it('disables the downloads until a matter label is supplied', async () => {
  mockCoverage({});
  await mountPlugin();

  expect(screen.getByRole('button', { name: /JSON/i })).toBeDisabled();
});
```

- [ ] **Step 2: Run it to verify it fails**

Run: `npm run test`
Expected: FAIL — the coverage panel and matter field do not exist yet.

- [ ] **Step 3: Implement `ui/entry.tsx`**

Keep the generated file's `PluginModule` / `mount(el, host)` shape and its `import { apiGet, createApiClient } from './plugin-ui/client'`. Never `import react`. Build one page containing:

1. A date-range pair (`from`, `to`), defaulting to the last 12 months.
2. Multi-selects for actor / action / resource type / family, populated from `GET /filters`.
3. A **required** `matter` text input, labelled "Matter / purpose", with helper text explaining it is recorded for chain of custody.
4. An "Include raw values" checkbox rendered **only** when `coverage.canIncludeValues` is true, with adjacent warning copy containing the phrase "PII extract".
5. A coverage panel listing every family with its label, citation, count and a human-readable state — render `source_not_installed` as "source not installed" and `empty_source_present` as "no activity in range", because collapsing them into one "empty" label in the UI reproduces exactly the ambiguity the artifact avoids. Below it, the `notEvidenceable` list and `platformGaps`.
6. Two download **anchors** (`<a href download>`), built from the current filters. Render them as disabled buttons until `matter.trim().length >= 3`. Beside the CSV link, note that it contains events only — the coverage section and the memberships roster are in the JSON bundle.
7. A run-history table from `GET /runs`: matter, actor, when, format, row count, values-included, truncated digest, status.

Re-fetch `/coverage` whenever the date range or filters change, so the panel always describes what would actually be exported.

- [ ] **Step 4: Run the tests and build**

Run:
```bash
npm run test
npm run build
```
Expected: Vitest PASS; `dist/entry.js` written with no bare runtime imports of react.

Verify the externals held:
```bash
grep -c "from\"react\"\|from 'react'" dist/entry.js || true
```
Expected: react appears only as an external import specifier, never bundled. If `dist/entry.js` contains React's own source, the Vite `rollupOptions.external` list has regressed.

- [ ] **Step 5: Prove the firewall and commit**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git add ui
# NOT `git add dist` -- /dist/ is gitignored by design and vb-gratitude does not
# track it either. Both .github/workflows/release.yml and scripts/build-zip.sh run
# `npm run build` themselves, so the bundle in a release artifact is always built
# from the committed source rather than from a checked-in copy that could drift.
git commit -m "feat(ui): filter form, live coverage panel, gated values checkbox, run history"
```

---

### Task 12: README, manifest verification, full gate, handoff

**Files:**
- Modify: `README.md`
- Modify: `CHANGELOG.md`
- Create: `docs/HANDOFF.md`

**Interfaces:**
- Consumes: everything.
- Produces: the deliverable.

- [ ] **Step 1: Write the README**

Replace the generated `README.md`. It must state, in its own words:
- What the artifact is: a Change Control Evidence Package, **not** an FTC Safeguards compliance report.
- The control-family table and the declared-gaps list.
- **The retrofit contract:** `src/Compliance/AuditEventReader.php` is the sole importer of `App\Models\AuditEvent` and `MembershipRosterReader` the sole importer of `App\Models\Membership`, both by owner decision because core exposes no `AuditDirectory` seam; retrofitting onto one later is a one-file change. Do not add core-model imports elsewhere.
- The redaction model: field names by default, the four-field non-PII value allowlist, and that `values=1` requires a separate permission and is stamped on the artifact and the ledger.
- The streaming consequences: the digest is on the ledger row rather than in the file header; a mid-stream failure terminates the JSON with an `error` key and the CSV with a `#ERROR` line; the CSV contains events only.
- The harness: `bash scripts/test-in-app.sh`, pinned to core `f7ad1f7` via `CORE_REF`.

- [ ] **Step 2: Verify the manifest against the guardrails**

Run:
```bash
php tools/plugin-lint.php
grep -n '"distribution"\|"keyId"\|"widgets"' manifest.json
grep -c "vb-compliance-export\." manifest.json
```
Expected: lint clean; `"distribution": "extracted"`; `keyId` is `angusfox-ed25519-2026`; **no** `widgets` key; every permission key slug-prefixed. Confirm `.github/workflows/release.yml` exists and is unmodified from the template.

- [ ] **Step 3: Run the complete gate**

Run:
```bash
bash scripts/test-in-app.sh
npm run test
npm run build
```
Expected: all green, whole suite, including `SignedInstallBootTest` and `SigningByteCompatTest`. Record the actual pass counts — the handoff quotes them.

- [ ] **Step 4: Final firewall proof**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
git -C /home/carmelo/Work/VCTRS/vctrbase-php log --oneline -3
```
Expected: porcelain empty. Note that core `master` may have advanced from concurrent workstreams; confirm no commit in that log was authored by this build.

- [ ] **Step 5: Write `docs/HANDOFF.md`**

Cover: what was built (unit by unit); the core-firewall proof and its command output; the gate results with real numbers; the recon findings that shaped the design; deferred items (scheduled exports, ObjectStore archival, PDF, non-FTC frameworks, cross-tenant rollups) and the four core follow-ups from spec §14; and the exact release steps **left unexecuted** — bump `manifest.json` version, `tools/sign.php`, tag, push, `gh release create`, marketplace submission — each labelled as requiring explicit owner approval.

- [ ] **Step 6: Commit**

```bash
git add README.md CHANGELOG.md docs/HANDOFF.md
git commit -m "docs: README, changelog and ready-to-release handoff

Gate green. Core firewall clean. HALTED before merge/push/tag/publish
pending explicit owner approval."
```

- [ ] **Step 7: Request the whole-branch review**

Use `superpowers:requesting-code-review` for a review of the entire `feat/compliance-export` branch, with an Opus 4.8 reviewer. Focus the reviewer on: the redaction fail-closed guarantee, the sole-import contract, RLS on the ledger table, tenant scoping and null-tenant exclusion in `AuditEventReader`, and whether the COVERAGE section's claims are actually supported by the data. **Do not merge, push, or tag** — halt and report.

---

## Self-Review

**Spec coverage.** §1 framing → Tasks 5, 7, 12. §2 data reality → Tasks 4, 5. §3 core firewall → every task's firewall step, plus the grep in Task 4 Step 6. §4 mapping → Task 2. §5 redaction → Task 3. §6 permissions → Tasks 1, 9. §7 architecture → Tasks 4–8. §8 run ledger → Tasks 1, 6, 10. §9 routes/validation/errors → Task 9, with mid-stream failure in Task 7 Step 5 and Task 8. §10 UI → Task 11. §11 repo/distribution → Tasks 1, 12. §12 testing → every task, gate in Task 12. §13 release posture → Task 12 Step 7. §14 core follow-ups → Task 12 Step 5.

**Test-harness helpers — resolved in pre-flight.** Tasks 9–11 depend on the host `TestCase`'s tenant-auth helper, the `pgsql_app` RLS connection, and the generated Vitest host-injection harness. None can be verified from outside the throwaway worktree, and inventing signatures would be worse than discovering them. Rather than leave three tasks working from prose, **Task 1 Step 8** now resolves all three once and records them in `docs/test-harness-notes.md`, which the Task 9–11 briefs reference. Where a helper turns out not to exist, that step records the concrete setup lines instead.

**Type consistency.** `familyFor(?string, string, bool)` is used identically in Tasks 5, 7, 8, and every caller derives the third argument from `ControlFamilyMap::isSoftRemoval()` (Tasks 7, 8) or from the aggregate's `is_soft_removal` column (Task 5). `RedactionPolicy::apply()` returns `changed_fields`/`values` in Tasks 3, 7, 8. `ExportFilters` construction order is identical in Tasks 4, 6, 7, 9. `ExportRunRecorder` uses `begin`/`hash`/`countRow`/`finish`/`fail` consistently in Tasks 6, 7, 8. `CoverageReporter::report()`'s `families`/`notEvidenceable`/`platformGaps` keys match their consumers in Tasks 7, 9, 11. `ComplianceExportService::facets()` is added in Task 9 Step 5 because Task 7 does not define it — flagged rather than left as a dangling call.

**Sole-import contract — resolved in pre-flight.** An earlier draft had `ComplianceExportService` import `App\Models\AuditEvent` for a typehint, which would have made Task 4 Step 6's grep return two files and read as a contract violation. `rowToArray()` now takes `object`, so `AuditEventReader` is the single grep-provable importer and the retrofit claim is literally true.
