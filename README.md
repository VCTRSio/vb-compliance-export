# `vb-compliance-export` — Compliance Export

Streams a scoped, attested **Change Control Evidence Package** out of the platform's audit
log (`public.audit_events`), organised into FTC Safeguards Rule §314.4 control families, and
shipped with a machine-generated COVERAGE section that states in writing what this platform
does **not** log.

Read this before touching the plugin. Several of the decisions below look like they could be
simplified and cannot be — the reasons are recorded here so they survive the author.

---

## 1. What the artifact is — and what it is not

The output is a **Change Control Evidence Package**. It is deliberately **not** "an FTC
Safeguards compliance report", and nothing in the artifact, the UI or this README may be
reworded to imply that it is.

The reason is factual, not legal caution. Recon against core `f7ad1f7` established that
several §314.4 control families a full Safeguards report would have to assert **have no
underlying evidence anywhere in this platform** — there is no authentication trail at all, no
session or network origin is recorded, and the `customers` table (the Safeguards Rule's own
subject matter) is not audited. An export that presented itself as a Safeguards report would
therefore be asserting posture it cannot support, and would misrepresent a dealer to a
regulator. That is worse than shipping nothing.

So the declared-gaps section is a **first-class feature, not a disclaimer**. It is emitted
into every artifact, it is rendered in the UI before the download, and it doubles as the
driver for the core roadmap items in §10 below.

The artifact answers exactly one question honestly: *who changed what, when, and what was
removed* — plus a point-in-time roster of who holds which role.

## 2. Control families

Mapped in `src/Compliance/ControlFamilyMap.php`. **That file is reviewed domain content, not
plumbing** — changing it changes what the artifact claims to a regulator.

| Family (key) | §314.4 | Evidence | Source |
|---|---|---|---|
| Change management (`change_management`) | (c)(7) | `create` / `update` on business records, with changed-field names, actor and `trace_id` | `audit_events` |
| Secure disposal (`secure_disposal`) | (c)(6) | `action='delete'` — the row is actually gone | `audit_events` |
| Record removal, retained (`record_removal`) | (c)(6) | Soft deletes: withdrawn from service, data still present and restorable | `audit_events` |
| Authorised user activity monitoring (`activity_monitoring`) | (c)(8) | Derived per-actor mutation summary (counts by action × resource) | `audit_events` |
| Sensitive-data access monitoring (`sensitive_data_access`) | (c)(8) | Who viewed which employee's PII, and when | `audit_events` where `action='read'` |
| Access controls (`access_controls`) | (c)(1) | Current role roster: `role_key`, `status`, `invited_by`, granted-at | `memberships` — **state snapshot, not events** |
| Personnel and training (`personnel_training`) | (e) | Training completion and certification lifecycle | override tables |
| Service provider oversight (`service_provider_oversight`) | (f) | Vendor onboarding, document and credential lifecycle | override tables |
| Unclassified activity (`unclassified`) | — | Any event whose `action` verb the map does not recognise | `audit_events` |

Resolution is an **action-derived default plus a short table-override list**, never an
exhaustive `resource_type → family` table. An exhaustive list would silently misfile every
future plugin's records the day it is installed, and one wrong table name misfiles evidence
invisibly. With an action-derived default a new plugin's record changes land in change
management — which is *correct*; a record change **is** change management — and
`unclassified` keeps its true meaning: an action verb the map does not recognise. Overrides
carry only the two families that are about *what the record is* rather than *what happened to
it*.

Two mapping rules exist because the naive version of each is wrong:

- **`training.record` is an action, not merely a procedure.** staff-hub's
  `TrainingRecordController` sets both `action` and `procedure` to `training.record`, and
  `StaffHubTrainingRecord` is neither allowlisted nor in `AuditableRegistry`, so there is no
  observer row either. Treating any non-CRUD verb as unclassified *before* consulting the
  override sends every training completion to "Unclassified activity" and makes the override
  dead code.
- **Soft delete is the platform's primary removal mechanism and audits as `update`.**
  `AdminManageable::softDeleteWithReason()` is an `update(['deleted_at' => now()])`, so it
  fires Eloquent `updated`. `AuditObserver::deleted()` fires only on genuine hard deletes.
  Detection is therefore by **state transition** (`deleted_at` null → set), not by procedure
  tag: two of the twelve call sites tag something that does not match the admin pattern, or
  tag nothing at all. Direction matters — the reverse transition is a restore.

  Disposal and record-removal are reported as **separate families, both citing (c)(6)**.
  Counting a soft delete as disposal overclaims (the data is fully present and restorable);
  reporting three destructions when two hundred records were withdrawn understates just as
  badly. Reporting them distinctly is the only framing that overstates neither.

Nothing is ever silently dropped. An unmapped event is exported as `unclassified`.

### Family states

Every family reports exactly one of four states, and conflating them is the failure mode this
design exists to prevent:

| State | Means |
|---|---|
| `populated` | Rows found in range. |
| `empty_source_present` | The source is installed and instrumented; nothing happened in range. |
| `source_not_installed` | Nothing that would populate this family is installed on this host. |
| `excluded_by_filter` | The caller's own filters removed this family from scope. |

"Nothing happened", "not instrumented" and "you filtered it out" are never the same sentence.

### Declared gaps — emitted verbatim into every artifact

**Not evidenceable from platform data** (`CoverageReporter::NOT_EVIDENCEABLE`): §314.4(a)
qualified individual, (b) risk assessment, (c)(2) data inventory and mapping, (c)(3)
encryption, (c)(4) secure development practices, (c)(5) multi-factor authentication, (d)
monitoring and testing, (g) programme evaluation, (h) incident response plan, (i) annual
report to the board.

**Platform gaps** (`CoverageReporter::PLATFORM_GAPS`) — things the audit log *could* carry and
does not:

1. **No authentication trail.** No login, logout or failed sign-in record exists anywhere.
2. **No network or session origin.** `audit_events.ip_address` and `.user_agent` exist in the
   DDL and have zero writers.
3. **Customer records are not audited.** Access to and modification of `customers` produces no
   audit rows at all.
4. **Retention purges are invisible.** `FeedRetentionJob` deletes through the query builder,
   which fires no model events, so scheduled retention enforcement produces no evidence.
5. **Impersonation is not recorded.** `is_impersonated` / `impersonated_by` exist in the DDL
   and have zero writers, so the export cannot show whether an action was taken by an
   administrator acting as another user.

Two further caveats travel with their own families: §314.4(e) is labelled "Personnel and
training", **not** "security awareness training" (the `training_type` enum is mostly
onboarding / OEM cert / product / safety, and the map has no field-level granularity to
filter); and training records are audited **on creation only** — an update writes no audit
row, so a completion date can be backdated invisibly.

## 3. The retrofit contract — do not add core-model imports

Core exposes **no `AuditDirectory` read seam**. Building one is a separate, owner-gated core
round and was explicitly out of scope for this build. By owner decision this plugin therefore
imports two core models directly, each in exactly one file:

| File | Sole importer of |
|---|---|
| `src/Compliance/AuditEventReader.php` | `App\Models\AuditEvent` |
| `src/Compliance/MembershipRosterReader.php` | `App\Models\Membership` |

**This is mechanically enforced, not a convention.** `tools/plugin-lint.php` forbids
`App\Models\*` imports across `src/` and carries a **per-file allowlist** naming exactly those
two pairings. Adding the import anywhere else fails the linter, and the linter runs in CI.

Everything downstream of the two readers works on plain arrays — `ComplianceExportService`
normalises models into arrays precisely so no formatter ever touches an Eloquent model. The
practical consequence: **when core grows an `AuditDirectory`, retrofitting onto it is a
one-file change.** Keep it that way.

Known limit of the enforcement: the linter's guarantee is `use`-statement-only. An inline
`\App\Models\AuditEvent::` reference would pass it. Do not write one.

## 4. The redaction model — fail-closed

Default artifacts carry **changed-field names, not values**: *"actor X changed fields
`[salary, ssn]` on `staff_hub_employees/abc` at T"*. That is what a change-control exhibit
needs, and it is fail-closed by construction — a newly installed plugin table with a new PII
column leaks nothing by default, and there is no denylist to maintain.

This matters because `before_json` / `after_json` are stored **unredacted** by core's
`AuditObserver` (it writes raw `getAttributes()`). For `staff_hub_employees`,
`vendor_credentials` or vault rows that means identifiers, credentials and contact details.
`RedactionPolicy` exists to close that surface.

### The reviewed non-PII value allowlist

One explicitly reviewed exception, because without it two families are unreadable. Employee
termination is not an explicit audit row — it is an observer `update` on
`staff_hub_employees` setting `is_active=false, status='terminated'`. Rendered as "changed
fields `[is_active, status]`" it does not evidence deprovisioning at all, and neither field is
PII.

`RedactionPolicy::VALUE_ALLOWLIST` therefore keeps before/after **values** for exactly four
fields and redacts every other field to its name:

```
is_active   status   role_key   deleted_at
```

It is an **allowlist, never a denylist**, so any new, unlisted or unrecognised column redacts
by default and no future plugin table can widen it implicitly. Allowlisted values are further
gated to short scalars (256 chars); beyond that the value is withheld even though the field
name is listed. The allowlist is unit-tested field by field, including a negative test that an
adjacent-looking field (`status_notes`) does **not** match.

### Raw values

Full `before_json` / `after_json` values require the **separate** permission
`vb-compliance-export.values.include.rooftop`. The check lives in `ExportsController`, not in
middleware, because it is conditional on a query parameter — so a caller without the grant
gets a **403 before a single byte streams**. Absent or malformed `values` → redacted.

When used, the fact is stamped in **two** places: the artifact header and the ledger row. The
header stamp is merged with `array_merge` and computed from the objects actually in force, so
a caller cannot hand in `valuesIncluded: false` and have a full-value extract describe itself
as redacted.

### Why `disclosureLevel()` exists

A bare `values_included: false` **understates** the export. A redacted artifact still emits
the four allowlisted values. The header therefore carries a machine-readable level alongside
the boolean:

| `valuesIncluded` | `valueDisclosure` |
|---|---|
| `false` | `changed_field_names_plus_reviewed_non_pii_allowlist` |
| `true` | `all_field_values` |

Read `valueDisclosure`, not the boolean, when you need to know what a given artifact actually
contains.

### One correctness trap worth knowing

Comparing before/after with `===` **fabricates** changed fields, because `AuditObserver`
passes cast-transformed `getOriginal()` against raw `getAttributes()` — `is_active` reads
`true` vs `1`, and a datetime reads as two formats of one instant. Those fake deltas would
have shipped *with values* (both fields are allowlisted) into the deprovisioning family.
`RedactionPolicy::equivalent()` / `canonical()` reduce every cast flavour before comparing;
uninspectable values and encode failures resolve to "changed" rather than "same". Do not
replace that with a simpler comparison.

## 5. Streaming, and what it costs

Both export endpoints return a `StreamedResponse` and write row by row, so a multi-year range
never buffers in memory. Verified: 100 rows and 10,000 rows both peak at ~18.5 KB while output
grew 84×. Three consequences follow, all deliberate and all documented rather than papered
over.

**The digest is not in the file.** SHA-256 is computed over the bytes *as they stream*, so it
cannot appear in a header that has already been sent. It lands on the **ledger row** and
surfaces in the run-history table and the `X-Compliance-Export-Run` response header. To verify
an artifact, hash the file and compare against its run in `/runs`.

**Mid-stream failure cannot change the status code**, because the headers are already sent.
Instead:

- The JSON bundle is **closed into a document that still parses** and reports
  `"complete": false` alongside an `error` key carrying the run id. An unparseable body is
  indistinguishable from a truncation in transit, and in a discovery dispute that is exactly
  the distinction that matters. A successful `write()` sets a `$closed` guard so a later
  `finish()` throw cannot append a second closing object.
- The CSV gets a final `#ERROR,...` line.
- The ledger row goes to `status='failed'` with a **null** digest — a dirty running hash is
  never flushed onto a failed row.

**The envelope is skipped on the two stream routes.** `/filters`, `/coverage` and `/runs`
return the canonical `{traceId, data, status}` `ApiResponse` envelope; `export.json` and
`export.csv` cannot, because an envelope cannot wrap a stream without buffering the whole
artifact. Refusals and validation failures still return the envelope — they happen before the
response begins. The UI consequently downloads with plain `<a href>` anchors rather than the
vendored axios kit.

The ledger row is written by `ExportRunRecorder::begin()` **before** streaming starts, so a
client abort leaves a record rather than vanishing. Every faulting query runs *ahead* of
`begin()`, so a bad filter cannot leave an orphan `running` row for an export that emitted
nothing.

## 6. The CSV is events only

`GET /export.csv` is a **supplementary flat listing, explicitly not the artifact of record.**
It carries one row per audit event with a `control_family` column, and it carries **neither
the COVERAGE section nor the memberships roster** — both are different shapes and would
corrupt the grid.

**There is deliberately no comment line inside the file saying so.** A leading `#` row offsets
every column in a spreadsheet, which is the CSV's entire reason for existing. This README and
the UI (beside the download button) are therefore the **only** places that exclusion is
stated. Do not "helpfully" add a header comment to the file; and if you change the CSV, keep
this section accurate, because nothing else does.

`export.json` is the artifact of record: header → coverage → flat `events` array (with
`controlFamily` on each event) → `accessControlRoster` → `activitySummary` → `complete`.
Both files derive the family through the *same* `ControlFamilyMap` call, so the two artifacts
handed to a regulator cannot disagree about what a row evidences.

Two further CSV notes: `fputcsv` is called with an explicit **empty** `$escape` argument. PHP's
default proprietary escape emits `x,"ends\",z` for a value ending in a backslash — the
backslash escapes the closing quote and a conforming reader parses 2 columns instead of 3,
silently corrupting the grid while the file still opens. It also raises a PHP 8.4 deprecation
per line that `display_errors` would echo into the artifact *and its digest*. Do not revert
that argument. There is also **no UTF-8 BOM**, so Excel on Windows may mangle non-ASCII.

## 7. Permissions

Slug-prefixed, declared in `manifest.json` under `permissions` and `permissionGrants`.

| Key | Purpose | Granted to |
|---|---|---|
| `vb-compliance-export.exports.run.rooftop` | Run a redacted export | agency/group/rooftop owner + admin, `read_only_auditor` |
| `vb-compliance-export.values.include.rooftop` | Unlock raw before/after values | agency/group/rooftop owner + admin |
| `vb-compliance-export.runs.read.rooftop` | Read chain-of-custody history | same as `exports.run` |

`read_only_auditor` already holds `audit.read.rooftop` and can read audit data in core's admin
UI, so a redacted export grants it no new visibility. It is deliberately excluded from
`values.include`, as are `department_manager` and `employee`.

## 8. Run ledger

`vb_compliance_export_runs` — one row per export attempt: `matter` (a **required** free-text
purpose label, e.g. "FTC Safeguards annual review" or "State AG request 2026-114"),
`filters_json`, `format`, `values_included`, `row_count`, `sha256`, `status`
(`running` | `completed` | `aborted` | `failed`), actor and tenant.

The table carries fail-closed Postgres RLS applied unconditionally in `up()`: `ENABLE ROW
LEVEL SECURITY` + a `vb_compliance_export_runs_tenant_isolation` policy (predicate copied
byte-for-byte from core's `enforce_real_rls` sweep) + `FORCE ROW LEVEL SECURITY` +
`OWNER TO postgres` + a guarded `app_user` grant. `tests/RlsIsolationTest.php` mutation-proves
all six elements on the live table.

`$fillable` is deliberately **not** widened to include the tenant columns: the policy has no
`WITH CHECK`, so `USING` applies to `INSERT`, which would make it useless on the runtime
connection *and* leave a forgeable tenant column on an audit record. `begin()` asserts the
ambient tenant instead.

## 9. Development and the full gate

```bash
npm install
bash scripts/test-in-app.sh    # Pest, whole suite, in a throwaway app worktree
php tools/plugin-lint.php      # tenant-RLS + import boundary + the sole-import allowlist
npm run test                   # Vitest — the ESM mount contract
npm run build                  # -> dist/entry.js
```

All four are the gate. Run the Pest suite **whole, never per-file**.

### The harness pin is PARTIAL — read this before debugging a mysterious gate change

`scripts/test-in-app.sh` creates a throwaway `vctrbase-php` worktree with
`git worktree add --detach`, pinned to core **`f7ad1f7`** via `CORE_REF`, and **re-verifies the
pin on every run** (it aborts if the worktree has drifted).

That pins the **app tree**. It does **not** pin the **Composer dependency graph**: `vendor/` is
mounted from the main `vctrbase-php` checkout, which tracks core `master` and is normally many
commits ahead of the pin. This is per the project mandate and is **not** a defect to fix — but
the cost is real and is stated plainly here so the next person finds it. A plain
`composer install` in the main checkout, after a concurrent core workstream bumps
`composer.lock`, silently swaps library versions underneath a pinned app tree. **Gate results
can therefore change with no commit in this plugin, no change to `CORE_REF`, and no change to
the worktree.** If a result moves and nothing in this repo explains it, check
`git -C <main> log --oneline -- composer.lock` and the `vendor/` mtimes *before* suspecting the
plugin.

Other harness facts worth knowing:

- Migrations are **pre-migrated once** inside `test-in-app.sh`. Do **not** add a `beforeEach`
  migration hook — creating plugin tables inside the owner-connection test transaction
  deadlocks any job on the `app_user` RLS connection.
- `docker compose run` must keep `--no-deps`. Without it, `compose run` recreates the shared
  postgres service, dangles a network endpoint, and takes the whole stack down for every other
  session using it.
- `dist/` is **gitignored and must not be committed** — `release.yml` and
  `scripts/build-zip.sh` build it. `SignedInstallBootTest` asserts the installed artifact
  actually contains the file `manifest.ui.entry` names, so a harness run with an unbuilt
  `dist/` fails loudly instead of silently installing a plugin with a missing ESM entry.
- Audit fixtures must set `created_at` explicitly (it is DB-defaulted and `AuditEvent` sets
  `$timestamps = false`), and must be restamped via the **query builder**: `forceFill()`
  round-trips `created_at` through Eloquent's date cast at `'Y-m-d H:i:s'`, truncating
  sub-second fixtures. Keyset cursors bind `'Y-m-d H:i:s.u'` for the same reason — Laravel
  formats every `DateTimeInterface` binding at second precision, which silently dropped rows
  in the boundary second.

## 10. Open follow-ups for core (not this build)

Each is its own owner-gated core round, and each is visible to customers through the COVERAGE
section:

1. Write `ip_address` / `user_agent` in `AuditObserver` — the columns already exist.
2. Add an authentication trail (login success/failure). The largest single Safeguards gap.
3. Audit the `customers` table, or add a deliberate PII-access log. The Safeguards Rule's own
   subject matter is currently uninstrumented.
4. Expose an `AuditDirectory` read seam so `AuditEventReader` can drop its direct core-model
   import (§3).

## 11. Structure and distribution

- **PHP** — `src/VbComplianceExportServiceProvider.php` implements
  `App\Plugins\Contracts\PluginModule`; routes in `src/routes.php`, pipeline in
  `src/Compliance/`, namespace `Vctrs\Plugins\VbComplianceExport`.
- **UI** — `ui/entry.tsx` builds to a single ESM bundle at `dist/entry.js`. React and ReactDOM
  come from `host` at mount and are never bundled; the vendored `@vctrs/plugin-ui` kit and
  axios are bundled inline. One page, no dashboard widgets — the manifest declares no
  `widgets` key, since the `widgets[]` / `widgets()` contract requires declaring both or
  neither.
- **Distribution** — `"distribution": "extracted"`, signing key id `angusfox-ed25519-2026`.
  Ships a `provider`, so the artifact must be signed by a trusted marketplace key to install.

### Publishing

Tag `v<version>` to build, sign, and release. Copy the `artifact` block CI prints to the job
summary into `marketplace-repository/plugins/vb-compliance-export/manifest.json`.

**Use CI's digest and signature, never a local build's.** Local ZIP bytes differ from CI ZIP
bytes, so locally computed values fail verification on every install.

## License

AGPL-3.0-or-later with the VCTRbase plugin exception. See [LICENSE](LICENSE).
