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
| Service provider oversight (`service_provider_oversight`) | (f) | Vendor profile, document and credential lifecycle, **plus partner-hub vendor rooms, action items and releases** | override tables |
| Unclassified activity (`unclassified`) | — | Any event whose `action` verb the map does not recognise | `audit_events` |

Resolution is an **action-derived default plus a short table-override list**, never an
exhaustive `resource_type → family` table. An exhaustive list would silently misfile every
future plugin's records the day it is installed, and one wrong table name misfiles evidence
invisibly. With an action-derived default a new plugin's record changes land in change
management — which is *correct*; a record change **is** change management — and
`unclassified` keeps its true meaning: an action verb the map does not recognise. Overrides
carry only the two families that are about *what the record is* rather than *what happened to
it*.

Two notes on the override list itself. `partner_hub_rooms`, `partner_hub_action_items` and
`partner_hub_releases` are on it because partner-hub is in-tree, enabled by default, and holds
the dealer's vendor-relationship records (its room model carries `vendor_id` / `vendor_name`).
Without them a default host running partner-hub but not `vb-vendor-manager` was told "source
not installed" for §314.4(f) while every audited vendor-room mutation sat under change
management. `vendor_onboarding` is the opposite case: it is mapped for future-proofing but is
**not** in `AuditableRegistry` at core `f7ad1f7`, so it emits no rows today.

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

  `ControlFamilyMap::isSoftRemoval()` therefore consults **both** signals, in this order:

  1. **The `.admin.softDelete` procedure tag, first — but only as a hint.** The payload state
     **overrules** it: a tagged event whose `after` carries `deleted_at => null` is refused
     and files as an ordinary change. That refusal is load-bearing, not defensive coding.
     `AuditContext::$procedure` is a *process-static* and `AuditObserver::write()` abandons it
     on its early returns (suppressed model, not allowlisted, no `TenantContext`), so a
     leaked tag can be consumed by the **next** audited write. Trusting it blindly filed a
     `create` as a §314.4(c)(6) record removal whose own value cell read
     `deleted_at: (null) -> (null)` — a wrong row in front of a regulator. Core knows the
     mechanism: `AuditController` drains the static in a `finally` for exactly this reason.
     A tagged event carrying **no** `deleted_at` key at all still counts as a removal — a
     payload cannot contradict what it does not carry.
  2. **Otherwise, the state transition** (`deleted_at` null → set). Direction matters — the
     reverse transition is a restore, not a removal.

  Neither signal alone is sufficient. Tag-only undercounts: two of the twelve call sites tag
  something that does not match the admin pattern (`VaultApiController` tags `vault.delete`)
  or tag nothing at all (vb-oem-cert's `CertificationController`, whose procedure falls back
  to `update`). State-only misses a tagged removal that carries no payload.

  `AuditEventReader::SOFT_REMOVAL_SQL` mirrors that refusal, because the SQL predicate feeds
  `aggregate()` and therefore the COVERAGE counts. If only the PHP side overruled the tag, a
  stale-tagged event would be **counted** under Record removal by coverage while the event
  listing filed it under Change management — the two halves of one legal document disagreeing.
  The SQL uses `jsonb_exists()` rather than the `?` operator, which collides with PDO
  placeholders, to tell an absent `deleted_at` key (cannot contradict the tag) from one
  explicitly set to null (does). **Keep the two predicates in lockstep; do not "fix" either
  back to UNCONDITIONAL tag-first.** ("Tag-first" here means the tag winning outright, with no
  state overrule. The shipped predicate does read the tag first; what it must never do again is
  trust it over a payload that contradicts it.)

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
4. **Scheduled background maintenance is invisible.** Automated retention purges, timeline
   auto-archiving and context-hub scheduled jobs are examples, not an exhaustive list: they
   mutate audited tables through the query builder, which fires no model events, so none of
   that activity produces an audit row.
5. **Impersonation is not recorded.** `is_impersonated` / `impersonated_by` exist in the DDL
   and have zero writers, so the export cannot show whether an action was taken by an
   administrator acting as another user.

Further caveats travel with their own families rather than with the gap list, and each is
emitted verbatim beside the family it qualifies:

- §314.4(e) is labelled "Personnel and training", **not** "security awareness training". The
  `training_type` values are mostly onboarding / OEM cert / product / safety, and the map has
  no field-level granularity to filter. Note those values are a controller *validation rule*,
  not a column constraint — `StaffDirectory` writes `platform_training`.
- **staff-hub training records have TWO audit gaps, and the family evidences neither entry nor
  integrity.** Records entered through the staff-hub screen are audited on creation only, so a
  later edit — including a change of completion date — writes no audit row. And a completion
  recorded automatically by the training module writes **no audit event at all**: the path runs
  `TrainingController` → `StaffDirectory::recordTrainingCompletion`, which upserts with no
  audit reference, and `StaffHubTrainingRecord` is in neither `AuditableRegistry` nor the
  allowlist. Both plugins are in-tree and enabled by default, so that unevidenced path is the
  majority one — and because it upserts, a second completion silently rewrites the first. The
  other sources in the family — training modules and OEM certifications — **do** audit their
  updates. Do not restate this as "training records are audited on creation only": that is
  true of one entry path for one source, and false of the rest.
- The (c)(8) read caveat says no other read is recorded **in the audit log**. The platform does
  keep some read records outside it — an inventory bulk-export log, for one — which this
  export does not draw on. The claim is scoped to the audit log, not to the platform.
- Activity monitoring covers **most** audited resources: the activity feed and the
  gamification ledger deliberately suppress their own audit rows, so their primary writes are
  absent from the count.
- §314.4(c)(2) is reported as not evidenceable because the platform's partial data-source and
  field-lineage catalogues are **not** a data inventory scoped to customer information — not
  because no such catalogue exists at all.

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

**The digest is not in the file, and it is not in any response header.** SHA-256 is computed
over the bytes *as they stream*, so by the time it exists every header has already been sent.
It lands on the **ledger row** only. The `X-Compliance-Export-Run` response header carries the
**run id** — a uuid, not a digest — and exists so a downloaded file can be tied to its ledger
row at all; nothing in this plugin currently reads it back.

To verify an artifact: hash the file, then look up its run in `GET /runs` and compare against
that row's `sha256`. The run-history table in the UI shows the digest **truncated to its first
12 characters** (the full value is the cell's `title` tooltip), so a byte-for-byte comparison
should be made against `/runs`, not against the rendered table. A null digest on a run means
the artifact on the far end is incomplete and must not be relied on.

**Mid-stream failure cannot change the status code**, because the headers are already sent.
Instead:

- The JSON bundle is **closed into a document that still parses** and reports
  `"complete": false` alongside an `error` key carrying the run id. An unparseable body is
  indistinguishable from a truncation in transit, and in a discovery dispute that is exactly
  the distinction that matters. A successful `write()` sets a `$closed` guard so a later
  `finish()` throw cannot append a second closing object.
- The CSV gets a final `#ERROR,...` line. It has **no equivalent of the JSON writer's
  `$closed` guard**, so a throw from `finish()` *after* a complete CSV write appends that
  line to an otherwise-complete file — a 2-column row at the bottom of a 13-column grid. The
  ledger row is the authoritative signal in that case.
- The ledger row goes to `status='failed'` with a **null** digest — a dirty running hash is
  never flushed onto a failed row.

**The envelope is skipped on the two stream routes.** `/filters`, `/coverage` and `/runs`
return the canonical `{traceId, data, status}` `ApiResponse` envelope; `export.json` and
`export.csv` cannot, because an envelope cannot wrap a stream without buffering the whole
artifact. Refusals and validation failures still return the envelope — they happen before the
response begins. The UI consequently downloads with plain `<a href>` anchors rather than the
vendored axios kit.

**The control-family filter is applied in PHP, not in SQL.** `AuditEventReader` scopes tenant,
range, actors, actions and resource types in the query, but a family is a *derived* value
(`ControlFamilyMap::familyFor()` over the row plus its soft-removal state), so `stream()` and
`aggregate()` both filter it in the collection **after** the scan. A narrow single-family
request therefore still scans the whole tenant range. That is deliberate: the SQL predicate and
the PHP predicate would have to be kept in lockstep for the counts and the listing to agree,
and only the soft-removal flag is mirrored into SQL for that reason.

The ledger row is written by `ExportRunRecorder::begin()` **before** streaming starts, so a
client abort leaves a record rather than vanishing. Every faulting query runs *ahead* of
`begin()`, so a bad filter cannot leave an orphan `running` row for an export that emitted
nothing.

## 6. The CSV is events only

`GET /export.csv` is a **supplementary flat listing, explicitly not the artifact of record.**
It carries one row per audit event with a `control_family` column, and it carries **neither
the COVERAGE section nor the memberships roster** — both are different shapes and would
corrupt the grid.

It also carries **no run identity** — no run id, no digest, no `matter`, no tenant. A CSV that
has left the building cannot be tied back to its ledger row from its own contents; only the
JSON bundle's header does that. One more reason it is not the artifact of record.

**There is deliberately no comment line inside the file saying so.** A leading `#` row offsets
every column in a spreadsheet, which is the CSV's entire reason for existing. This README and
the UI (beside the download button) are therefore the **only** places that exclusion is
stated. Do not "helpfully" add a header comment to the file; and if you change the CSV, keep
this section accurate, because nothing else does.

### The shape of the artifact of record

`export.json` is the artifact of record, and it is a **flat stream**, not a per-family tree:

```
{ header, coverage, events: [ … ], accessControlRoster: [ … ], activitySummary: [ … ], complete }
```

Every entry in `events` carries its own `controlFamily`; there are **no per-family sections**
holding events. Grouping would force the whole result set into memory before the first byte —
O(total rows), and in a full-value export each entry carries raw before/after payloads. The
regulator-legible grouping lives in `coverage`, which carries every family's label, citation,
state, count and caveat; a consumer groups on the field. `accessControlRoster` and
`activitySummary` are their own keys because they are the two families `familyFor()` can never
return: a point-in-time roster snapshot and a derived per-actor summary whose underlying rows
are already in `events`.

Two consumer contracts on that document worth knowing before you parse it:

- **`occurredAt` carries microseconds** (`Y-m-d\TH:i:s.uP`). `toIso8601String()` truncates to
  the second, which exported two events 800 ms apart identically — after the keyset cursor had
  fought to preserve exactly that precision internally.
- **`values` is not always a JSON object.** A values map that is empty, or keyed only by
  numerically-named fields, `json_encode`s as a JSON **array** (PHP canonicalises integer-like
  array keys to `int`). Do not assume the key is an object.
- **`activitySummary[].breakdown` can list one resource/action pair twice**, because the
  aggregate groups by the soft-removal flag and the breakdown does not carry it. `total` is
  correct; the breakdown just reads oddly for a resource with both soft removals and ordinary
  updates.

Both files derive the family through the *same* `ControlFamilyMap` call, so the two artifacts
handed to a regulator cannot disagree about what a row evidences.

### The CSV's two byte-level decisions

**`fputcsv` is called with an explicit empty `$escape` argument, and the *reason* matters as
much as the argument** — a maintainer who re-tests it wrongly will revert it.

PHP's default escape is a proprietary backslash mechanism that is not part of RFC 4180. The
real corruption is a **backslash-quote pair** in a value: `a\"b` emits as

```
x,"a\"b",z
```

with the inner quote left *unescaped* instead of doubled, so a **conforming** reader — Excel,
LibreOffice, Python's `csv` — reads the wrong **value** out of that cell. The file opens
perfectly and the regulator never sees it. With `''` the same value emits a correctly doubled
`""` and round-trips exactly.

A merely **trailing** backslash (`x,"ends\",z`) is the milder case and is easy to misdiagnose:
it round-trips correctly in conforming readers and mis-parses **only** under PHP's own
default-escape `fgetcsv`. Do not re-test this with `fgetcsv` defaults, watch that case "break",
and conclude the empty escape is wrong. (Earlier revisions of this README and of
`CsvWriter`'s own docblock gave the trailing backslash as the reason. It was the wrong reason
for the right argument.)

The second reason is the stream itself: on PHP 8.4 the omitted argument raises a deprecation on
**every line**, and under a `StreamedResponse` with `display_errors` that notice is echoed into
the artifact *and certified by its digest* — the bytes really were what the client received.

**The file leads with a UTF-8 BOM** (`EF BB BF`), hashed like every other byte. Not optional
politeness: every row's `citation` column carries a literal `§`, so without it Excel on Windows
opens the file in the locale codepage and renders mojibake on **every line** of a
regulator-facing document.

**Spreadsheet formula injection is present but not currently reachable.** Four columns —
`resource_id`, `procedure`, `actor_type`, `resource_type` — are emitted verbatim, and nothing
prefixes a leading `=`, `+`, `@` or `-`. No platform writer puts user-controlled text in any of
them today: `resource_id` carries model primary keys (uuids everywhere in tree),
`resource_type` a table name, `action` / `procedure` code constants, `actor_type` a fixed
string, and `actor_id`, `trace_id` and `event_id` are uuid or platform-generated. It becomes
reachable the day an audited model uses a user-supplied primary key. Two other columns are
already free-form but safe by construction: `changed_fields` holds column names, and `values`
is prefixed by `<field>: `. Treat this as a live constraint on what may be audited, not as a
closed issue.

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

**There is no read-only "what would this contain" capability.** `/filters` and `/coverage` are
gated on `exports.run` — the same key that authorises taking an extract — so a caller who
should be able to *inspect* scope and coverage without being able to *run* an export cannot be
granted that today.

## 8. Run ledger

`vb_compliance_export_runs` — one row per export attempt: `matter` (a **required** free-text
purpose label, e.g. "FTC Safeguards annual review" or "State AG request 2026-114"),
`filters_json`, `format`, `values_included`, `row_count`, `sha256`, `status`
(`running` | `completed` | `aborted` | `failed`), actor and tenant.

`matter`'s **3-character minimum is a controller-only floor**, deliberately not shared with the
domain: `ExportRunRecorder::begin()` enforces only non-blank and `MATTER_MAX_LENGTH`, so a job
or console caller can legitimately file a 1-character matter. The maximum *is* shared. If you
add a second entry point, it inherits the maximum and not the minimum.

`GET /runs` returns the newest 50 rows and, alongside them, `total` and `hasMore` — a table
labelled "the chain-of-custody ledger" that silently returns the newest 50 of 57 gives an
auditor no signal the chain they are reading is partial. There is still **no pagination**: past
50 rows the older ones are unreachable through the API.

The table carries fail-closed Postgres RLS applied unconditionally in `up()`. Six elements,
every one load-bearing:

1. `ENABLE ROW LEVEL SECURITY`.
2. A `vb_compliance_export_runs_tenant_isolation` policy, whose predicate is copied
   byte-for-byte from core's `enforce_real_rls` sweep and carries
3. the `app.bypass_rls` escape, and
4. the `app.tenant_type` / `app.tenant_id` match.
5. `FORCE ROW LEVEL SECURITY` — without it the table owner bypasses the policy entirely.
6. `OWNER TO postgres` plus a `pg_roles`-guarded `app_user` grant: `app_user` must be able to
   use the table and must never own it (an owner can `DROP POLICY` and clear `FORCE`).

**Five of those are mutation-proved on the live table** by `tests/MigrationsTest.php` and
`tests/RlsIsolationTest.php`: break any one of them and a test goes red. **The `app_user` grant
is not, and cannot be, mutation-proved on this substrate.** With `applyRls()` removed from the
migration *entirely*, the live grant assertion still passed — core's baseline schema runs
`ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO
app_user`, so any new public table gets `app_user` DML here whether or not this migration grants
it. On a foreign host installing this plugin as an extracted artifact there is no such baseline,
and the migration's own `GRANT` is the only thing between `app_user` and a table it cannot
query. That case is covered instead by a **source-level assertion** — one regex over the
migration text pinning the `pg_roles` guard, the target table and the grantee together, so a
migration that guards one statement and grants somewhere else cannot pass. Do not read a green
live grant test as proof the migration's own `GRANT` executed.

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

**Do not re-run the plugin generator over this repo.** Two generator defects were fixed here
and only here (the toolbox was deliberately not touched): `ExportRun` must `extend
App\Plugins\PluginModel`, not `Model`, or `ExportRun::create()` cannot insert against a uuid PK
and NOT NULL tenant columns; and the migration must carry `OWNER TO postgres`, which the
generator omits — that is RLS element 6 in §8. Regenerating the scaffold silently reverts both.

### The harness pin is PARTIAL — read this before debugging a mysterious gate change

`scripts/test-in-app.sh` creates a throwaway `vctrbase-php` worktree with
`git worktree add --detach`, pinned to core **`f7ad1f7`** via `CORE_REF`, and **re-verifies the
pin on every run**. A drifted worktree is not an abort: the script prints the mismatch,
**re-checks-out the worktree to the pin** (`checkout --detach --force`, discarding local edits
— it is a throwaway) and continues. It aborts only if that re-checkout fails or leaves `HEAD`
somewhere other than the pin. Either way the run prints `>> core pin verified: … @ <sha>`, and
that line is the thing to read.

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
- **The throwaway worktree is never removed.** It persists between runs by design (that is
  why the pin is re-verified, and why a changed `CORE_REF` re-checks-out rather than recreates
  it), and it stays in `git worktree list` in the main checkout until someone runs
  `git worktree remove`. Clean it up when the build is done.
- **Vitest runs with no config file.** There is no `vitest.config.*` and no root
  `vite.config.ts`, so `npm run test` uses Vitest's defaults (each suite declares
  `// @vitest-environment jsdom` in a docblock) while `npm run build` resolves through
  `vite.plugin.config.ts`. The same sources are therefore resolved by two different configs;
  a build-only alias or plugin would not be in force under test.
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
4. **Log customer-PII reads.** `CustomerDirectory` returns `email` / `phone` only when the
   caller has asserted `customer.pii.view.rooftop`, but writes no audit row — while the
   structurally identical employee-PII read in staff-hub *does* write one. The asymmetry is
   why (c)(8) can evidence one PII read and not the other, and closing it is a small change
   next to item 3.
5. Expose an `AuditDirectory` read seam so `AuditEventReader` can drop its direct core-model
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
