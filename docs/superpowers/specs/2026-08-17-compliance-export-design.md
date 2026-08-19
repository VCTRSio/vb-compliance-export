# Compliance Export — design

> Owner-approved design for the external VCTRbase marketplace plugin `vb-compliance-export`.
> Upstream decision record: `vctrbase-php` `docs/superpowers/specs/2026-08-17-next-plugin-build-shortlist.md`
> (branch `claude/relaxed-meitner-002684`, commit `1084f8f`), shortlist item 2.
> Grounded against core **`f7ad1f7`** (= tag `v1.0.0-rc.4`). Deployed host runs **rc3**; every
> seam this plugin touches shipped pre-rc, so it is releasable against rc3.
> Date: 2026-08-17.

## 1. What this is

A regulator-facing **Change Control Evidence Package**: a scoped, filtered, attested export of
what the platform already records in `public.audit_events`, organised into FTC Safeguards Rule
§314.4 control families, and shipped with a machine-generated COVERAGE section that states in
writing what the platform does *not* log.

It is deliberately **not** "an FTC Safeguards compliance report". Recon established that several
control families a full Safeguards report would have to assert have no underlying evidence in
this platform (§2). An export that implied otherwise would misrepresent a dealer's posture to a
regulator, which is worse than shipping nothing. The declared-gaps section is therefore a
first-class feature, not a disclaimer — and it doubles as a driver for the core roadmap.

### Not in scope (YAGNI, v1)

Scheduled or recurring exports; `ObjectStore` archival; PDF rendering; compliance frameworks
beyond FTC Safeguards §314.4; cross-tenant or group-rollup exports; any read of the `customers`
table.

## 2. Verified data reality

Read from the tree at `f7ad1f7`, not from memory. These findings constrain the whole design.

### What exists and is usable

- `public.audit_events` — core, `FORCE ROW LEVEL SECURITY` + tenant policy, `OWNER TO postgres`.
  Columns per `docker/postgres/init/01-schema.sql:558`. Indexed
  `(tenant_type, tenant_id, created_at DESC)` and
  `(tenant_type, tenant_id, actor_id, created_at DESC)`.
- Coverage is broad. `App\Audit\AuditObserver` writes a row for any table in
  `config('audit.allowlist')` (`dealergraph_entities`, `context_records`, `feed_events`) **or**
  registered in `App\Audit\AuditableRegistry`. 19 in-tree plugin models and 10 external-plugin
  models register, spanning inventory, staff, vault documents, tasks, channels, timeline,
  partner-hub, gamification, training, vendor profiles/documents/credentials, certifications,
  recall claims, loaner fleet, hrizn content and spreadsheets.
- `plugins/staff-hub` additionally writes explicit audit rows with a semantic `procedure`:
  `training.record` on `staff_hub_training_records`
  (`TrainingRecordController.php:68`), and `procedure='staff-hub.viewEmployeePII'` with
  `action='read'` on `staff_hub_employees` (`EmployeeController.php:235` and `:274`).
  `procedure` is therefore richer than `action` and both matter to the mapping.
- **The platform logs exactly one kind of read.** Those two `viewEmployeePII` sites are the
  *only* `action='read'` writers in the entire codebase — a genuine sensitive-data access log
  (who viewed which employee's PII, when). Everything else is a mutation. Any claim about
  read-access monitoring must be scoped to exactly this.
- `public.memberships` — `FORCE ROW LEVEL SECURITY`, carries `role_key`, `status`, `invited_by`,
  `permission_overrides_json`, `created_at`/`updated_at`. A genuine current-state access-control
  roster.

### What does NOT exist — and is why the framing is narrow

1. **`ip_address`, `user_agent`, `is_impersonated`, `impersonated_by` are dead columns.** They
   exist in the DDL and have **zero writers** anywhere in core or any plugin — `AuditObserver`
   never sets them, and no impersonation feature exists in the codebase at all. No session or
   network forensics are available.
2. **There is no authentication trail.** No login events, no `last_login`, no listener on
   Laravel's `Authenticated`/`Login` events, no failed-attempt log. Authentication activity
   cannot be evidenced from this data at all.
3. **`customers` is not audited.** `App\Models\Customer` — the table holding the very
   "customer information" the Safeguards Rule governs — has no observer, is absent from
   `config/audit.php`'s allowlist, and is not registered in `AuditableRegistry`. Access to and
   modification of customer records produce **no** audit rows.
4. **Soft delete is widespread — and invisible to a naive reading.** *(Corrected 2026-08-19
   after Task 2's review; the original text here was wrong and is worth recording as a trap.)*
   Grepping models for the `SoftDeletes` trait finds only `Customer`, which looks like thin
   infrastructure. It is not: `App\Plugins\Concerns\AdminManageable::softDeleteWithReason()`
   writes `deleted_at` **directly via `update()`**, without the trait, and has 12 call sites —
   the generic admin delete for every `AdminManageable` resource, plus vault, OEM certification
   revocation, loaner-fleet and warranty-recall. Because it is an `update()`, it fires Eloquent
   `updated` and audits as **`action='update'`**, not `delete`. `AuditObserver::deleted()` fires
   only on genuine hard deletes.

   So the platform's *primary* removal mechanism is indistinguishable from an ordinary edit
   unless you look at `deleted_at`. Any deletion claim built only on `action='delete'` reports a
   handful of destructions as the whole removal picture. See §4's soft-delete rule.
5. **`before_json` / `after_json` are unredacted.** `AuditObserver::write()` stores raw
   `$model->getAttributes()`. For `staff_hub_employees`, `vendor_credentials` or vault document
   rows that means identifiers, credentials and contact details. This is the security surface
   §5 exists to close.
6. **`tenant_type` / `tenant_id` are NULLABLE.** Platform-level rows exist and must never appear
   in a tenant export.

## 3. Core firewall

**Zero `vctrbase-php` edits.** `git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain`
must be empty after every task.

Per the owner-resolved fork, this plugin **imports `App\Models\AuditEvent` directly** — there is
no `AuditDirectory` read seam and building one is a separate owner-gated core round, explicitly
out of scope. Precedent for an external plugin importing a core model:
`vb-hrizn/src/Support/HriznNamespace.php` imports `App\Models\PluginNamespace`.

`App\Models\Membership` is imported on the same basis for the access-control roster.

**Retrofit contract:** `AuditEventReader` is the *only* file in this plugin that imports
`App\Models\AuditEvent`. If core later grows an `AuditDirectory` seam, migrating to it is a
one-file change. This is stated in the README so the constraint survives the author.

## 4. Control-family mapping (the domain content)

Owner-approved. This table is reviewed domain content, not an implementation detail — changing
it changes what the artifact claims to a regulator.

| Family | §314.4 | Evidence | Source |
|---|---|---|---|
| Change management | (c)(7) | `action IN ('create','update')` on business records, with changed-field names, actor, `trace_id` | `audit_events` |
| Secure disposal | (c)(6) | `action='delete'` — the row is actually gone | `audit_events` |
| Record removal (retained) | (c)(6) | Soft deletes: withdrawn from service, data still present and restorable | `audit_events` — see the soft-delete rule below |
| Authorised user activity monitoring | (c)(8) | Per-actor mutation summary (counts by action × resource) | `audit_events` |
| Sensitive-data access monitoring | (c)(8) | Who viewed which employee's PII, and when | `audit_events` where `action='read'` AND `procedure='staff-hub.viewEmployeePII'` — the platform's only read log; `source_not_installed` without staff-hub |
| Access controls | (c)(1) | Current role roster: `role_key`, `status`, `invited_by`, granted-at | `memberships` (state snapshot, not events) |
| Personnel and training | (e) | Training completion and certification lifecycle | `staff_hub_training_records` (via `action='training.record'`), `training_modules`, `oem_cert_staff_certifications`, `oem_cert_requirements` |
| Service provider oversight | (f) | Vendor onboarding, document and credential lifecycle | `vendor_profiles`, `vendor_documents`, `vendor_credentials`, `vendor_onboarding` |
| **Unclassified activity** | — | Any audited `resource_type` absent from the map | `audit_events` |

### The (c)(8) caveat — exact wording

Emitted verbatim in the artifact, because a loose version of this sentence is how the export
would become misleading:

> Activity monitoring covers record mutations across audited resources, plus employee-PII view
> events where the staff-hub plugin is installed. It does **not** cover authentication
> (no login trail exists), network or session origin (no IP or user-agent is recorded), or
> access to customer records (the customers table is not audited).

### Mapping mechanism

- `ControlFamilyMap` resolves a family using an **action-derived default plus explicit table
  overrides**, rather than an exhaustive table→family list. Resolution order:
  `delete` → secure disposal; `read` → sensitive-data access; a soft removal → record removal;
  an unrecognised action verb → unclassified; then the table override; then change management.

**Two corrections made after Task 2's review, both found by enumerating the platform's real
audit writers rather than reasoning from the schema.** The complete set of `action` values the
platform emits is `create`, `update`, `delete`, `read`, `training.record` — nothing else.

1. **`training.record` is an action, not just a procedure.**
   `plugins/staff-hub/src/Http/Controllers/TrainingRecordController.php:63-72` is the only
   writer a training record ever produces, and it sets `action` AND `procedure` to
   `training.record`. `StaffHubTrainingRecord` is not in `AuditableRegistry` and not
   allowlisted, so no observer row exists either. An earlier draft treated any non-CRUD verb
   as unclassified *before* consulting the table override, which sent every training
   completion to "Unclassified activity" and made the `staff_hub_training_records` override
   dead code. `training.record` is now a recognised verb that falls through to the override.

2. **Soft delete is the platform's primary removal mechanism and audits as `update`.**
   `App\Plugins\Concerns\AdminManageable::softDeleteWithReason()` is
   `$this->update(['deleted_at' => now(), ...])`, which fires Eloquent `updated` and so writes
   `action='update'`. It has 12 call sites — the generic admin delete for every
   `AdminManageable` resource, plus vault, OEM certification revocation, loaner-fleet and
   warranty-recall. `AuditObserver::deleted()` fires only on genuine hard deletes.
   An earlier draft therefore reported a handful of destructions as the entire disposal
   picture while hundreds of withdrawals sat in change management.

   **Detection reads the procedure tag first, but the payload state overrules it.**
   *(Corrected after the closing review — the original wording here said detection was by state
   transition alone, which the shipped predicate does not do.)* A tagged event whose `after`
   explicitly carries `deleted_at => null` is refused, because a stale process-static tag
   consumed by the next audited write would otherwise file a `create` as a §314.4(c)(6) record
   removal. A payload with no `deleted_at` key cannot contradict the tag, so that still stands.
   `AuditEventReader::SOFT_REMOVAL_SQL` mirrors this exactly and the two must stay in lockstep.
   The admin controllers do tag
   `<prefix>.admin.softDelete`, but the two exceptions fail in *different* ways: `VaultApiController.php:542` tags
   `vault.delete` — a real procedure that simply does not match the admin pattern — while
   `vb-oem-cert/.../CertificationController.php:298` tags nothing at all, so its procedure
   falls back to `'update'`. A procedure-only rule would silently miss both. `ControlFamilyMap::isSoftRemoval()` therefore
   returns true when the procedure ends in `.admin.softDelete` — **unless the payload
   contradicts it**, i.e. `after` explicitly carries `deleted_at => null` — **or** when
   `deleted_at` transitions from null to set. Direction matters: the reverse transition is
   `restoreSoftDeleted()`, which is not a removal.

   The two are reported as **separate families**, both citing §314.4(c)(6). A soft delete is
   not disposal — the data is fully present and restorable, so counting it as disposal would
   overclaim to a regulator. But reporting three destructions when two hundred records were
   withdrawn understates just as badly. Reporting them distinctly is the only framing that
   overstates neither.

  This is deliberate. An exhaustive list of all ~29 audited tables would silently misfile every
  future plugin's records the day it is installed, and getting one table name wrong misfiles
  evidence invisibly (the spec itself originally had `staff_certifications` where the real table
  is `oem_cert_staff_certifications`). With an action-derived default, a newly installed plugin's
  record changes land in change management — which is *correct*, since a record change is change
  management — and `unclassified` narrows to its true meaning: an `action` verb the map does not
  recognise. Overrides carry only the two families that are about *what* the record is rather
  than *what happened to it*.
- Verified override tables — personnel/training: `staff_hub_training_records`, `training_modules`,
  `oem_cert_staff_certifications`, `oem_cert_requirements`. Service-provider oversight:
  `vendor_profiles`, `vendor_documents`, `vendor_credentials`, `vendor_onboarding` (the last is
  mapped for future-proofing but is **not** currently in `AuditableRegistry`, so it emits no rows
  today). A `delete` on an override table still resolves to disposal & retention.
- `action='read'` is what routes the `staff-hub.viewEmployeePII` rows to **sensitive-data access
  monitoring**. Without that rule they would land in change management on the strength of their
  `staff_hub_employees` resource type, which is factually wrong — nothing changed. `procedure` is
  carried through onto every exported row so a reader can see *which* read it was, but it is not
  itself a routing input.
- Anything unmapped falls into **Unclassified activity** and is still exported. Silent dropping
  is forbidden — a newly installed plugin's events must remain visible.
- Every family reports exactly one of **three states**, and conflating them is the failure mode
  this design exists to prevent:
  - `populated` — rows found in range.
  - `empty_source_present` — the source table is registered/installed, nothing happened in range.
  - `source_not_installed` — nothing that would populate this family is installed on this host.

  Resolved against `AuditableRegistry` plus the host plugin-install list. "Nothing happened" and
  "not instrumented" are never the same sentence.

### Declared not evidenceable

Two further caveats travel with their families, for the same reason:

- **§314.4(e)** is labelled "Personnel and training", not "Personnel and security awareness
  training". `StaffHubTrainingRecord`'s `training_type` enum is `onboarding, oem_cert,
  compliance, product, safety, custom` — mostly *not* information-security training, and the
  map has no field-level granularity to filter. Presenting an OEM product certification as
  security-awareness evidence would be a soft overclaim, so the family says what it holds.
- **Retention purges are invisible.** `plugins/feed/src/Jobs/FeedRetentionJob.php:27` deletes
  through the query builder, which fires no model events and therefore writes no audit row.
  Scheduled retention enforcement produces no evidence in this export at all.

Emitted verbatim in the COVERAGE section of every artifact: §314.4(a) qualified individual,
(b) risk assessment, (c)(2) data inventory, (c)(3) encryption, (c)(4) secure development,
(c)(5) MFA, (d) monitoring & testing, (g) program evaluation, (h) incident response,
(i) board report — plus the three platform gaps: **no authentication trail**, **no session or
IP data**, **customer records are not audited**.

## 5. PII / redaction gate — fail-closed

The default artifact carries **changed-field names, not values**: "actor X changed fields
`[salary, ssn]` on `staff_hub_employees/abc` at T". That is what a change-control exhibit needs,
and it is fail-closed — a newly installed plugin table with a new PII column leaks nothing by
default, with no denylist to maintain.

Raw `before_json`/`after_json` values require `vb-compliance-export.values.include.rooftop`.
When used, the fact is stamped on the ledger row **and** in the artifact header, so a reader can
see the export was a full-value extract.

### The non-PII value allowlist

One reviewed exception, because without it two families are unreadable. Employee termination is
not an explicit audit row — it is an observer `update` on `staff_hub_employees` setting
`is_active=false`, `status='terminated'`. Rendered as "changed fields `[is_active, status]`" it
does not evidence deprovisioning at all, and neither field is PII.

`RedactionPolicy` therefore keeps before/after **values** for a hard-coded, explicitly reviewed
allowlist of non-PII status fields, and redacts every other field to its name:

`is_active`, `status`, `role_key`, `deleted_at`

This stays fail-closed by construction: it is an **allowlist, never a denylist**, so any new,
unlisted or unrecognised column redacts by default and no future plugin table can widen it
implicitly. The allowlist is reviewed domain content and is unit-tested field by field, including
a negative test that an adjacent-looking field (e.g. `status_notes`) does **not** match.

`RedactionPolicy` is its own unit precisely so both the fail-closed default and the allowlist are
directly unit-testable rather than only reachable through an endpoint.

## 6. Permissions

Slug-prefixed (`vb-compliance-export.*`), declared in `manifest.json` under `permissions` and
`permissionGrants`.

| Key | Purpose | Granted to |
|---|---|---|
| `vb-compliance-export.exports.run.rooftop` | Run a redacted export | `agency_owner`, `agency_admin`, `group_owner`, `group_admin`, `rooftop_owner`, `rooftop_admin`, `read_only_auditor` |
| `vb-compliance-export.values.include.rooftop` | Unlock raw before/after values | `agency_owner`, `agency_admin`, `group_owner`, `group_admin`, `rooftop_owner`, `rooftop_admin` |
| `vb-compliance-export.runs.read.rooftop` | Read chain-of-custody history | same as `exports.run` |

`read_only_auditor` holds `audit.read.rooftop` in `config/rbac.php:695` and can already read
audit data in core's admin UI, so a redacted export grants no new visibility. It is deliberately
excluded from `values.include`, as are `department_manager` and `employee`.

## 7. Architecture

Layered pipeline over a single generator scan. Thin controllers.

| Unit | Responsibility | Depends on |
|---|---|---|
| `AuditEventReader` | **Sole** importer of `App\Models\AuditEvent`. Yields a keyset-paginated `Generator` of tenant-scoped rows. | core model |
| `ControlFamilyMap` | Static `resource_type`(+`procedure`) → family. Unmapped → `unclassified`. | — |
| `CoverageReporter` | Per-family three-state resolution + the not-evidenceable list. | `AuditableRegistry`, install list |
| `RedactionPolicy` | Values → changed-field names unless the values permission is held. | — |
| `MembershipRosterReader` | Access-control state snapshot. Sole importer of `App\Models\Membership`. | core model |
| `ExportRunRecorder` | Ledger row, running SHA-256, row count, `FeedEventRequested`. | ledger model |
| `JsonBundleWriter` | Canonical streamed artifact. | formatter input |
| `CsvWriter` | Supplementary flat streamed listing. | formatter input |
| `ComplianceExportService` | Orchestrates reader → map → redaction → formatter → recorder. | all of the above |

### Data flow

1. Validate filters (§9). Reject before any byte streams.
2. `ExportRunRecorder::begin()` writes the ledger row with `status='running'` **before** streaming
   starts, so a client abort still leaves a record rather than vanishing.
3. `AuditEventReader::stream()` keysets on `(created_at DESC, id DESC)` behind an explicit
   `tenant_type = ? AND tenant_id = ?` pair, matching core's
   `(tenant_type, tenant_id, created_at DESC)` index. Batch size 500. Because `NULL = 'rooftop'`
   is never true, null-tenant platform rows are structurally excluded — **asserted by test, not
   assumed**.
4. Each row → `ControlFamilyMap` → `RedactionPolicy` → formatter, which writes incrementally
   while `ExportRunRecorder` hashes each emitted chunk.
5. `MembershipRosterReader` supplies the access-controls snapshot — **JSON bundle only**. It is a
   different shape from an event, so it is excluded from the CSV. That exclusion is surfaced in
   the UI next to the CSV download and in the README — deliberately *not* as a comment line in
   the file itself, since a leading `#` row offsets the columns in a spreadsheet, which is the
   CSV's whole reason for existing.
6. `ExportRunRecorder::finish()` updates the ledger with `row_count` + `sha256`, sets
   `status='completed'`, and dispatches `FeedEventRequested`.

### Artifact shape

- **`GET /export.json` — the artifact of record.** Header (tenant, date range, filters, actor,
  `values_included`, run id), then the COVERAGE section (per-family state, caveats, the
  not-evidenceable list), then events grouped by control family, then the memberships snapshot.
- **`GET /export.csv` — supplementary.** One row per event with a `control_family` column.
  Labelled in the UI as *not* the attested artifact.

Both stream row-by-row, so a multi-year range never buffers in memory. The digest is computed
*while* streaming and therefore cannot appear in the file header — it lands on the ledger row and
surfaces in the run-history table. This is a deliberate, documented consequence of streaming.

## 8. Run ledger

One new tenant table, `vb_compliance_export_runs`:

`id`, `tenant_type`, `tenant_id`, `actor_id`, `matter` (required free-text purpose label, e.g.
"FTC Safeguards annual review" or "State AG request 2026-114"), `filters_json`, `format`,
`values_included` (bool), `row_count` (nullable), `sha256` (nullable),
`status` (`running` | `completed` | `aborted` | `failed`), `created_at`/`updated_at`.

**Fail-closed FORCE-RLS is mandatory** (guardrail 2), applied unconditionally outside the
`hasTable` guard so a host that already owns the table still gets the policy reasserted:
`ENABLE ROW LEVEL SECURITY` + `<table>_tenant_isolation` policy with the `app.bypass_rls` escape
and `app.tenant_type`/`app.tenant_id` match + `FORCE ROW LEVEL SECURITY` + `OWNER TO postgres` +
the guarded `app_user` grant. Predicate copied byte-for-byte from core's `enforce_real_rls`
sweep. Template: the `entity_references` / `webhook_deliveries` core migrations, mirrored by
`vb-gratitude`'s `2026_08_08_000001` migration.

The generator historically did not emit RLS — **verify the generated migration carries it
regardless of what scaffolding produced it.**

## 9. Routes, validation, error handling

Prefix `api/v1/vb-compliance-export`, middleware `['web', 'session-api']`. `session-api` is only
`auth:sanctum` + `tenant`, so nothing mutates a streamed body.

| Route | Response | Gate |
|---|---|---|
| `GET /filters` | `ApiResponse` envelope — distinct actions, resource types, actors | `exports.run` |
| `GET /coverage` | `ApiResponse` envelope — per-family state + counts for a range, not-evidenceable list, whether caller holds `values.include` | `exports.run` |
| `GET /export.json` | `StreamedResponse`, `application/json`, attachment | `exports.run` |
| `GET /export.csv` | `StreamedResponse`, `text/csv`, attachment | `exports.run` |
| `GET /runs` | `ApiResponse` envelope — ledger history | `runs.read` |

The streamed endpoints deliberately do **not** emit the canonical envelope — an envelope cannot
wrap a stream. Documented in `routes.php` and the README, and the UI consequently triggers
downloads with plain anchors rather than the vendored axios kit.

**Validation:** `from`/`to` required ISO dates, `to >= from` (else 422); `matter` required (else
422 — chain of custody requires a stated purpose); `actorId[]`, `action[]`, `resourceType[]`,
`family[]` optional. `values=1` is checked **in the controller**, not middleware, because it is
conditional — 403 before a single byte streams. Absent or malformed `values` → redacted.

**Mid-stream failure:** headers are already sent, so the status code cannot change. The JSON
bundle gets a terminating `error` key, the CSV a final `#ERROR` line, and the ledger row
`status='failed'`. Recorded as a known limitation of streaming rather than papered over.

**Empty `AuditableRegistry`** (siblings disabled in a standalone harness) reports
`source_not_installed` for affected families and never crashes.

## 10. UI

Client-fetch ESM bundle (`dist/entry.js`), **not** Inertia. React/ReactDOM come from `host` at
mount and are never bundled; the vendored `@vctrs/plugin-ui` client kit plus axios are bundled
inline. Pattern copied from `vb-gratitude`.

One page:

- Date range, plus actor / action / resource-type / family multi-selects fed by `/filters`.
- A **required** "Matter / purpose" field.
- An "Include raw values" checkbox rendered **only** when `/coverage` reports the caller holds
  `values.include`, with an explicit warning that the export becomes a PII extract.
- A live **coverage panel** showing each family's state and row count *before* download — the
  honest-artifact surface, and the main reason the UI exists rather than a bare download link.
- Two download anchors (plain `<a href>`, carrying the filter query string).
- Run-history table from `/runs`: matter, actor, when, row count, values-included, digest.

No dashboard widgets in v1 — nothing here earns a metric card, and the manifest `widgets[]` /
`widgets()` contract requires declaring both or neither.

## 11. Repo & distribution

Own git repo at `vctrbase-plugins/vb-compliance-export`. Structure `src/ ui/ database/ tests/
dist/ docs/ scripts/`. `manifest.json` with `"distribution": "extracted"`, provider
`Vctrs\Plugins\VbComplianceExport\VbComplianceExportServiceProvider`, `uiMode: "module"`.
Own `.github/workflows/release.yml`. Angus signing key id `angusfox-ed25519-2026`, pubkey
`Jf8T1JxrKQMZDJhVa5IsbY8GHFPUEHkEdUxaOE6ildw=`.

Prefer scaffolding with `vb-plugin-generator:vb-plugin-new`, then verify the output against
guardrail 2 (RLS) and guardrail 3 (structure) regardless of what it emitted.

## 12. Testing

Harness: `bash scripts/test-in-app.sh` against a throwaway `vctrbase-php` worktree
(`git worktree add --detach`) pinned to core **`f7ad1f7`**, with gitignored `vendor/` and `.env`
copied from the main checkout. Plugin migrations are **pre-migrated COMMITTED** inside
`test-in-app.sh` (the gbp pattern: a second `artisan migrate --realpath --path=…`). **Do not**
add a `beforeEach` migration hook — creating plugin tables inside the owner-connection test
transaction deadlocks any job on the `app_user` RLS connection.

Full gate, run as the **whole suite, never per-file**: Pest + vitest + `npm run build`.

| Test | Asserts |
|---|---|
| `MigrationsTest` | `vb_compliance_export_runs` has ENABLE + FORCE + `tenant_isolation` policy + `OWNER TO postgres` |
| `RlsIsolationTest` | Ledger rows are invisible cross-tenant on the `app_user` connection |
| `RedactionPolicyTest` | Default redacts values and keeps field names; an unknown/new table redacts (fail-closed); the permission unlocks values; each of the 4 allowlisted fields keeps its value; an adjacent-looking field (`status_notes`) does **not** match the allowlist |
| `ControlFamilyMapTest` | The reviewed map is asserted explicitly; both `procedure` narrowing rules fire (a `viewEmployeePII` read maps to sensitive-data access, **not** change management); unmapped types land in `unclassified` and are never dropped |
| `CoverageReporterTest` | The three states are distinguished — `empty_source_present` is never reported as `source_not_installed` or vice versa |
| `AuditEventReaderTest` | Tenant scoping; **null-tenant platform rows are never returned**; keyset boundary where `created_at` ties and `id` breaks |
| `HttpEndpointsTest` | Every route's gate; `values=1` → 403 without the grant, with no partial stream; content-type + `Content-Disposition`; the 422s |
| `ExportRunRecorderTest` | Ledger row exists pre-stream; digest + count written post-stream; an aborted run leaves `status='aborted'`; `FeedEventRequested` dispatched |
| `SignedInstallBootTest`, `SigningByteCompatTest` | Mandatory signed-install gate |
| vitest `entry.test.tsx` | Filter form; coverage panel states; download anchors carry the right query string; values checkbox absent without permission |

**Fixture gotchas.** `audit_events.created_at` is DB-defaulted and `AuditEvent` sets
`$timestamps = false`, so fixtures must set `created_at` explicitly. Sibling plugins may be
disabled in a standalone harness — bind fakes with `app()->instance(...)` (test-only, never a
`src/` change). **Do not copy test mocks** from `vb-loaner-fleet`, `vb-looker-studio`,
`vb-google-business-profile`, `vb-hrizn` or `vb-vendor-manager` — their stale 3-arg
`StaffDirectory::lookup` mocks fatal against current core.

## 13. Release posture

**HALT AT READY-TO-RELEASE.** No merge to main, push, tag, publish or marketplace submission
without explicit owner approval in chat. The deliverable is a reviewed feature branch, the SDD
ledger, and a handoff recording what was built, the core-firewall proof, gate results, deferred
items, and the exact release steps.

## 14. Open follow-ups for core (not this build)

Recorded here because the COVERAGE section makes them visible to customers, and each is its own
owner-gated core round:

1. Write `ip_address` / `user_agent` in `AuditObserver` — the columns already exist.
2. Add an authentication trail (login success/failure), the largest single Safeguards gap.
3. Audit the `customers` table, or add a deliberate PII-access log — currently the Safeguards
   Rule's own subject matter is uninstrumented.
4. Expose an `AuditDirectory` read seam so this plugin's `AuditEventReader` can drop its direct
   core-model import.
