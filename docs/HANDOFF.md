# `vb-compliance-export` — handoff

**Status: READY TO RELEASE, HALTED. Not released.** No merge, no push, no tag, no
`gh release create`, no marketplace submission. Every one of those requires explicit owner
approval in chat. The deliverable is the reviewed feature branch `feat/compliance-export`, the
SDD ledger, and this document.

- Branch: `feat/compliance-export`
- Core pin: `f7ad1f7` (= `v1.0.0-rc.4`); deployed host runs rc3, and every seam this plugin
  touches shipped pre-rc, so it is releasable against rc3.
- Design spec: `docs/superpowers/specs/2026-08-17-compliance-export-design.md`
- Plan: `docs/superpowers/plans/2026-08-17-compliance-export.md`
- Per-task ledger: `.superpowers/sdd/progress.md`, plus a brief, a report and a review diff per
  task. **`.superpowers/` is gitignored — none of it travels with this branch.** It is local
  scratch on one machine and will not survive a clone, a fresh checkout or this workstation.
  **This document and `README.md` are the entire written record that ships**, which is why §7
  below is exhaustive rather than curated: anything not written down here is lost at handover.
- Behaviour contract for a reader: `README.md` — it is the operative document, not marketing.
  Where the two disagree, the code is right and both should be fixed.

---

## 1. Gate results (re-run for this handoff, not copied)

Re-run 2026-08-19 on this machine, after the final-review code fixes (`cfdbf1f`) and again
after the documentation corrections that follow them. No code, test or config changed in the
documentation pass, and the numbers are identical across both runs.

| Gate | Command | Result |
|---|---|---|
| Pest, whole suite | `bash scripts/test-in-app.sh` | **156 passed, 561 assertions**, 23.8s, exit 0 |
| Plugin lint | `php tools/plugin-lint.php` | **clean — no violations**, exit 0 |
| Vitest | `npm run test` | **24 passed** (1 file), 1.52s |
| Build | `npm run build` | **clean** — 55 modules, `dist/entry.js` 92.24 kB (gzip 27.68 kB) |

The Pest run included `SignedInstallBootTest` and `SigningByteCompatTest`. Harness output
confirmed the pin on this run:

```
>> core pin verified: /home/carmelo/Work/VCTRS/vctrbase-php-vb-compliance-export-test
   @ f7ad1f781ddae1550d39bdbcd7e9cc81f3410aeb (CORE_REF=f7ad1f7)
```

History of the counts, so a future drift is legible: 154 / 548 through Task 11; 154 / 550 after
Task 12 added the `manifest.ui.entry` assertion (§5); 155 / 555 after the final-review fixes
added a soft-removal-refusal case and CSV BOM coverage; 156 / 561 after the documentation pass
surfaced the SQL-mirror defect, which was fixed in `4b9b99c` with an agreement test covering a
procedure tag contradicted by its payload.

## 2. Core firewall proof

Both protected trees are untouched. Real output:

```
$ git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
                                    (no output)
$ git -C /home/carmelo/Work/VCTRS/vctrbase-toolbox status --porcelain
                                    (no output)
```

Core `master` **has** advanced during this build, from a concurrent workstream. Confirmed that
no commit in the recent log was authored by this build — they are all from the `integration` /
`latestPerIdentity` roster-seam workstream:

```
$ git -C /home/carmelo/Work/VCTRS/vctrbase-php log -5 --format='%h %an %ad %s' --date=short
a93cac8 Carmelo Santana 2026-08-17 docs(integration): handoff brief — record merge+push, CORE_PIN=63ace1b, deploy gate still closed
63ace1b Carmelo Santana 2026-08-17 Merge core/integration-run-latest-per-identity: full-roster read seam
930e9ee Carmelo Santana 2026-08-17 docs(integration): handoff brief — core seam ready, CORE_PIN target + deferred tiebreaker finding
e1d80f3 Carmelo Santana 2026-08-17 docs(integration): sharpen latestPerIdentity() seam contract for external consumers
88cef0e Carmelo Santana 2026-08-17 refactor(integration): share one tenant-fenced roster query between overdue() and latestPerIdentity()
```

This is precisely why the harness re-verifies `CORE_REF` on every run rather than trusting the
worktree to have stayed put.

Two generator defects were found during Task 1 and fixed **in this repo only** —
`vctrbase-toolbox` was deliberately not touched, and the fixes were reported upward rather than
applied upstream from here:

1. `writeModel()` always emitted `extends Model`, but the migration it generates gives a uuid
   PK and NOT NULL tenant columns, so `ExportRun::create()` could not insert. Changed to
   `extends App\Plugins\PluginModel`.
2. The generator emits 5 of the 6 required FORCE-RLS elements — `OWNER TO postgres` was missing
   from the generator, from the generated migration, **and** from `vb-gratitude`'s migration.

## 3. Manifest and release-plumbing verification

Verified for this handoff, not assumed.

| Check | Result |
|---|---|
| `php tools/plugin-lint.php` | `plugin-lint: clean — no violations.` (exit 0) |
| `manifest.json` `"distribution"` | `"extracted"` ✅ |
| `manifest.json` `widgets` key | **absent** ✅ (the `widgets[]` / `widgets()` contract requires both or neither, and v1 declares no widget) |
| Permission keys slug-prefixed | ✅ all 3 under `permissions` and all 3 under `permissionGrants` are `vb-compliance-export.*` (6 matching lines) |
| `keyId` | `vctrs-ed25519-2026` ✅ — in `marketplace/manifest.json` and `.github/workflows/release.yml`. Correctly **not** in the plugin `manifest.json`; artifact digest/signature/keyId belong to the marketplace manifest. |
| `.github/workflows/release.yml` | present, 2729 bytes, unmodified from the template; tags `v*`, builds, runs `scripts/build-zip.sh`, signs with `tools/sign.php`, publishes, and prints the marketplace `artifact` block to the job summary. |
| `.github/workflows/ci.yml` | present — vitest + build + `php -l` sweep + `php tools/plugin-lint.php`. |
| `dist/` committed? | **No**, and must stay that way. It is gitignored; `release.yml` and `scripts/build-zip.sh` build it. |

`marketplace/manifest.json` still carries the two intended placeholders
(`REPLACE-WITH-VALUE-PRINTED-BY-RELEASE-CI` for `digest` and `signature`). Those are filled from
CI output at release time — never from a local build, whose ZIP bytes differ and whose digest
therefore fails verification on every install.

## 4. Recon findings that shaped the design

Read from the tree at `f7ad1f7`, not from memory. These constrained everything.

**Usable:**

- `public.audit_events` — FORCE RLS + tenant policy + `OWNER TO postgres`, indexed
  `(tenant_type, tenant_id, created_at DESC)`. Coverage is broad: `AuditObserver` writes a row
  for any allowlisted table or any model in `AuditableRegistry` — 19 in-tree and 10
  external-plugin models across inventory, staff, vault, tasks, channels, timeline,
  partner-hub, gamification, training, vendors, certifications, recalls, loaner fleet and
  hrizn.
- staff-hub additionally writes explicit rows with a semantic `procedure` — `training.record`,
  and `staff-hub.viewEmployeePII` with `action='read'`. `procedure` is therefore richer than
  `action`, and both matter.
- `public.memberships` — FORCE RLS, carries `role_key`, `status`, `invited_by`. A genuine
  current-state access-control roster.

**Missing — and the reason the framing is narrow:**

1. `ip_address`, `user_agent`, `is_impersonated`, `impersonated_by` are **dead columns**: they
   exist in the DDL with zero writers anywhere in core or any plugin. No session or network
   forensics are available, and no impersonation feature exists at all.
2. **There is no authentication trail.** No login events, no `last_login`, no listener on
   Laravel's auth events, no failed-attempt log. Authentication cannot be evidenced from this
   data.
3. **`customers` is not audited.** The table holding the very "customer information" the
   Safeguards Rule governs has no observer, is not allowlisted, and is not in
   `AuditableRegistry`.
4. **Soft delete is widespread and invisible to a naive reading.** Grepping for the
   `SoftDeletes` trait finds only `Customer`. The real mechanism is
   `AdminManageable::softDeleteWithReason()`, a direct `update(['deleted_at' => now()])` with
   12 call sites, which audits as `action='update'`. A deletion claim built only on
   `action='delete'` reports a handful of destructions as the whole removal picture.
5. **`before_json` / `after_json` are unredacted** — `AuditObserver::write()` stores raw
   `getAttributes()`.
6. **`tenant_type` / `tenant_id` are nullable.** Platform-level rows exist and must never
   appear in a tenant export.

**The single most consequential finding:** the platform logs exactly **one** kind of read —
the two `viewEmployeePII` sites. Any claim about read-access monitoring must be scoped to
exactly that, which is why the (c)(8) caveat is emitted verbatim rather than paraphrased.

## 5. What was built, unit by unit

| Unit | File | What it does | Notes worth carrying |
|---|---|---|---|
| Ledger table | `database/migrations/2026_08_17_000001_…` | `vb_compliance_export_runs` with fail-closed FORCE-RLS applied unconditionally outside the `hasTable` guard | **Five** of the six RLS elements mutation-proved live; the `app_user` grant is covered by a source assertion instead — see §7 |
| `ExportRun` | `src/Models/ExportRun.php` | Ledger model, `extends PluginModel` | `$fillable` deliberately excludes the tenant columns |
| `ControlFamilyMap` | `src/Compliance/` | Nine families; action-derived default + table overrides | Reviewed domain content. `training.record` is a recognised verb; soft removal split from disposal; `isSoftRemoval()` reads the procedure tag as a hint the payload state can overrule; partner-hub's three tables map to §314.4(f) |
| `RedactionPolicy` | `src/Compliance/` | Fail-closed field-name redaction, 4-field non-PII allowlist, `disclosureLevel()` | `canonical()` reduction handles every Eloquent cast flavour; `looksStructured()` gates on shape |
| `ExportFilters` | `src/Compliance/` | Validated filter value object; `withoutListFilters()` for the facet base | Range bounds bind `'Y-m-d H:i:s.u'`; guards inverted ranges, non-string list elements, unknown families |
| `AuditEventReader` | `src/Compliance/` | Keyset-paginated tenant-scoped generator, the aggregate, **and `facets()`** (not `ExportFilters`, which only supplies the unfiltered base) | **Sole importer of `App\Models\AuditEvent`.** Null-tenant rows structurally excluded, asserted by test |
| `MembershipRosterReader` | `src/Compliance/` | Access-control roster snapshot | **Sole importer of `App\Models\Membership`** |
| `CoverageReporter` | `src/Compliance/` | Four-state per-family coverage, 10 not-evidenceable subsections, 5 platform gaps, per-family caveats | Takes the active `ExportFilters` so an excluded family is never reported as absent |
| `ExportRunRecorder` | `src/Compliance/` | `begin`/`hash`/`countRow`/`finish`/`fail` | Terminal guard on `fail()`; `matter` validated; asserts the ambient tenant |
| `JsonBundleWriter` | `src/Compliance/` | The artifact of record, truly streamed: header → coverage → **flat** `events` array (`controlFamily` on each event) → `accessControlRoster` → `activitySummary` → `complete`. **Events are not nested per family** | Flat memory (18.5 KB at 100 and at 10,000 rows); `abort()` closes a parseable `"complete": false` document behind a `$closed` guard; `occurredAt` keeps microseconds |
| `CsvWriter` | `src/Compliance/` | Supplementary flat listing, events only | Leading UTF-8 BOM (hashed); explicit empty `fputcsv` escape; `#ERROR` terminator |
| `ComplianceExportService` | `src/Compliance/` | Orchestration; normalises models to arrays | Writers constructed before `begin()`; one private `coverageFor()` shared by both formats |
| HTTP | `src/Http/Controllers/`, `src/routes.php` | 5 routes under `api/v1/vb-compliance-export` | Every faulting query runs ahead of `begin()`; `values=1` checked in the controller; `/runs` returns `total` + `hasMore` beside the newest 50 |
| UI | `ui/entry.tsx` → `dist/entry.js` | One page: filters, required matter, live coverage panel, gated values checkbox, two anchors, run history | Stale out-of-range selections stay visible and labelled |
| Proof suites | `tests/` | Signed install + boot, signing byte-compat, RLS isolation, per-unit feature tests | RLS suite mutation-tested five of the six elements (see §7 on the grant); UI suite mutation-tested six ways. **Nothing has ever been exercised in a live browser** — see §7 |

### Task 12's one code change

The only non-documentation change in Task 12: `tests/SignedInstallBootTest.php` now asserts
that the installed artifact actually contains the file `manifest.ui.entry` names.

`tests/bootstrap.php`'s `pluginZip()` ships `dist/` if it exists and **silently omits it if it
does not**, and `dist/` is gitignored — so a harness run with an unbuilt `dist/` would install
a plugin whose declared ESM entry was simply absent, and every server-side assertion would
still pass green. `scripts/build-zip.sh` already guarded the release path; this guards the test
path. Mutation-tested: with `dist/` moved aside the test fails with
`manifest.ui.entry 'dist/entry.js' is missing from the installed artifact`, and passes with it
restored.

## 6. Defects found and fixed during the build

Recorded because several were reachable by a user and every one of them was mine, not the
platform's.

| Where | Defect |
|---|---|
| `RedactionPolicy` | Comparing before/after with `===` fabricated changed fields, because `AuditObserver` passes cast-transformed `getOriginal()` against raw `getAttributes()`. Since `is_active` and `status` are allowlisted, those fabricated deltas shipped **with values** into the deprovisioning family. Also: date casts, array/json casts, and a JSON leak via `redactableValue`; and the redaction gate tested parse-success rather than structure shape, so truncated/serialized payloads leaked whole. |
| `AuditEventReader` | The keyset cursor bound a `Carbon`, and Laravel formats every `DateTimeInterface` binding as `'Y-m-d H:i:s'` — but `created_at` is filled by `now()` at microsecond precision, so rows in the boundary second were dropped **silently** while `aggregate()` still counted them. The reviewer reproduced 5 of 7 rows lost. Also: the families filter was recorded on the ledger but never applied. |
| `ControlFamilyMap` | `training.record` was filed as Unclassified (the override was dead code), and soft deletes audit as `update`, so disposal counted hard deletes only. |
| `CoverageReporter` | Exclusion read as absence — a filtered-out family reported "source installed, nothing happened". The source probe asked "which tables route to this family" instead of "what source feeds it". |
| `ExportRunRecorder` | `fail()` had no terminal guard, so the only shape that can set `aborted` (`try { finish(); } finally { fail(ABORTED); }`) would have marked **every successful export aborted** with the correct digest attached. Also: the ledger filed under the ambient tenant rather than the export's. |
| `JsonBundleWriter` | `write()` drained the whole iterable before the first byte — any throw from the row generator produced a 132-byte unparseable non-document, and memory was O(total rows) despite the docblock. Owner approved reshaping the artifact to a flat events array to fix it. |
| `CsvWriter` | `fputcsv` with PHP's default proprietary escape corrupts values. **The reason first recorded here was wrong and is corrected:** a *trailing* backslash (`x,"ends\",z`) round-trips fine in conforming readers and mis-parses only under PHP's own default-escape `fgetcsv`. The real corruption is a **backslash-quote pair** — `a\"b` emits as `x,"a\"b",z` with the inner quote left unescaped instead of doubled, so Excel, LibreOffice and Python's `csv` read the **wrong value** out of that cell while the file opens perfectly. Fixed with an explicit empty `$escape`. Do not re-test with `fgetcsv` defaults and revert it. Also raised a PHP 8.4 deprecation per line that `display_errors` would echo into the artifact **and its digest**. |
| `ControlFamilyMap` (M13, final review) | `isSoftRemoval()` trusted the `.admin.softDelete` procedure tag over the payload state. `AuditContext::$procedure` is a process-static that `AuditObserver` abandons on its early returns, so a stale tag consumed by the next audited write filed a `create` as a §314.4(c)(6) record removal whose own value cell read `deleted_at: (null) -> (null)`. **Reproduced end-to-end.** The state now overrules the tag; a tagged event whose payload carries no `deleted_at` key still stands as a removal. |
| `CoverageReporter` (final review) | Six emitted statements were false or overstated against core `f7ad1f7`: §314.4(f) told a **default** host "source not installed" while partner-hub's audited vendor-relationship tables sat under change management; "no data-map registry exists" (two partial catalogues do); "no other read access is logged anywhere" (inventory-hub keeps a bulk-export log outside the audit log); activity monitoring "covers record mutations across audited resources" (the feed and gamification ledger suppress their own rows); the retention gap named only purges (timeline auto-archive and the context-hub scheduler also mutate audited tables with no audit row); and "training records are audited ON CREATION ONLY" was true of staff-hub only. |
| `ExportsController` | A non-uuid `actorId` raised SQLSTATE 22P02 *after* `begin()` had run, leaving a permanent orphan `running` chain-of-custody row for an export that emitted nothing. A NUL in `matter` survived `trim()`, streamed a full artifact, made `finish()` throw — so the delivered document asserted `"complete": true` with **no digest**, while PDO truncated the bound parameter so the ledger's purpose differed from the header's. |
| `tools/plugin-lint.php` | Had been exiting 1 since Task 4 (it forbids all `App\Models\*` imports), so CI was red for four tasks because the standing gate did not include the linter CI runs. Fixed with a **per-file allowlist**, which is what makes the sole-importer contract mechanically enforced rather than grep-enforced. `plugin-lint` is now part of the standing gate. |
| `scripts/test-in-app.sh` | `docker compose run` was missing `--no-deps`, which recreates the shared postgres service, dangles a network endpoint, and downs the stack for every other session. |

## 7. Deferred items and known limitations

**Read this section as the deliverable it is.** The SDD ledger under `.superpowers/` —
`progress.md`, every per-task brief and report, every review diff — is **gitignored and does
not travel with this branch**. Nothing in it reaches whoever picks this up next. This document
and `README.md` are the only record that ships, so anything omitted here is lost permanently at
handover. When you close an item, close it *here*.

Most of what follows is a known limit rather than an obstacle to release, and the one item that
was a genuine blocker (M13) reproduced end-to-end and is now fixed — but the list below is not
pre-filtered for you. Judge each on its own.

### Deferred by scope (owner-approved YAGNI, v1)

Scheduled or recurring exports; `ObjectStore` archival; PDF rendering; compliance frameworks
beyond FTC Safeguards §314.4; cross-tenant or group-rollup exports; any read of the `customers`
table.

### Core follow-ups (spec §14 — each its own owner-gated core round)

1. Write `ip_address` / `user_agent` in `AuditObserver`. The columns already exist.
2. Add an authentication trail (login success/failure). The largest single Safeguards gap.
3. Audit the `customers` table, or add a deliberate PII-access log. The Safeguards Rule's own
   subject matter is currently uninstrumented.
4. **Log customer-PII reads.** `App\Support\CustomerDirectory` returns `email` / `phone` only
   when the caller has asserted `customer.pii.view.rooftop` — the read is permission-gated but
   writes **no audit row**, while the structurally identical employee-PII read in staff-hub
   *does* (`staff-hub.viewEmployeePII`). So §314.4(c)(8) can evidence one PII read and not the
   other, on the very data the Safeguards Rule is about. Smaller than item 3 and worth doing
   with it.
5. Expose an `AuditDirectory` read seam so `AuditEventReader` can drop its direct core-model
   import — a one-file change, by construction.

### Product / behaviour limits

- **The digest is not in the artifact, and not in any header.** It is computed over the
  streaming bytes and lands on the ledger row. Verification means hashing the file and
  comparing against `/runs`. Note the run-history table renders only the first 12 characters
  (full value in the cell's `title`), so compare against `/runs`, not the screen.
- **`X-Compliance-Export-Run` is emitted on both stream routes and consumed by nothing.** It
  carries the run **id**, not the digest. The UI downloads through plain `<a href>` anchors and
  cannot read it, and no other client exists. It is a hook for a future consumer, not a working
  part of the verification path — do not describe it as one.
- **`/runs` is hard-capped at 50 with no pagination**, and it is the one endpoint a regulator
  would page through. It now returns `total` and `hasMore` so a caller can at least *tell* the
  chain is partial — but **the UI ignores both fields**; it reads only `runs`, so the browser
  still gives no partial-chain signal. Surfacing them is a small UI follow-up. (Task 9.)
- **`/filters` and `/coverage` are gated on `exports.run`.** There is no read-only "what would
  this export contain" capability, so a reviewer who should be able to inspect scope and
  coverage without being able to take an extract cannot be granted that today.
- **`matter`'s `min:3` floor lives in `ExportsController`, not in the domain.**
  `ExportRunRecorder::begin()` enforces only non-blank and `MATTER_MAX_LENGTH` (the maximum
  *is* shared). A second entry point — a job, a console command — would inherit the maximum
  and not the minimum.
- **A real socket abort may not record.** `finally { fail(ABORTED) }` is best-effort; under
  default `ignore_user_abort` a genuine client disconnect terminates the request without
  running `finally`, so a **reaper for stale `running` rows is owed**. (Task 7.)
- **The CSV carries no coverage section and no roster**, and by hard requirement says so
  **only** in the README and the UI — a leading `#` comment row would offset every column in a
  spreadsheet. (Task 8.)
- **The CSV carries no run identity either** — no run id, no digest, no `matter`, no tenant.
  A downloaded CSV cannot be tied back to its ledger row from its own contents; only the JSON
  bundle's header states its own run id and matter. Anyone treating the CSV as evidence needs
  to record the pairing out of band.
- **A `#ERROR` line can be appended to a *complete* CSV.** `CsvWriter` has no equivalent of
  `JsonBundleWriter`'s `$closed` guard, so a throw from `finish()` after a successful write —
  the failure path that exists precisely because `finish()` touches the DB and the outbox —
  lands in the `catch` and emits a 2-column `#ERROR` row at the bottom of a 13-column grid.
  The bytes above it are genuine and the ledger row is the authoritative signal.
- **Spreadsheet formula injection: present, not currently reachable.** Four CSV columns are
  emitted verbatim with no `'`-prefixing or equivalent — `resource_id`, `procedure`,
  `actor_type`, `resource_type` — so a value beginning `=`, `+`, `@` or `-` would be evaluated
  by Excel or LibreOffice on open. Nothing user-controlled reaches them today: every platform
  writer puts uuids in `resource_id`, table names in `resource_type`, and code constants in
  `procedure` / `actor_type` (`actor_id` and the event id are uuid columns; `trace_id` is
  platform-generated). **It becomes reachable the day an audited model uses a user-supplied
  primary key.** `changed_fields` (column names) and `values` (always prefixed `<field>: `)
  are safe by construction. Treat this as a standing constraint on what may be audited.
- **staff-hub training records have TWO audit gaps.** (a) Records entered through the staff-hub
  screen are audited on creation only — `update()` writes no audit row, so a completion date can
  be backdated invisibly. (b) A completion recorded automatically by the training module writes
  **no audit event at all**: `TrainingController` → `StaffDirectory::recordTrainingCompletion`
  upserts with no audit reference, and `StaffHubTrainingRecord` is in neither `AuditableRegistry`
  nor the allowlist. Both plugins are in-tree and enabled by default, so (b) is the MAJORITY
  path — and because it upserts, a second completion silently overwrites the first. The other
  sources in the family (training modules, OEM certifications) **do** audit updates. Both gaps
  are disclosed in the emitted caveat and in README §5; do not restate this as "training records
  are audited on creation only", which is true of one entry path for one source. (Task 5; gap
  (b) found by the closing review.)
- **`values` is a JSON array, not an object, when it is empty or keyed only numerically.**
  PHP canonicalises integer-like array keys to `int`, so `json_encode` emits `[]` / a list. It
  is a consumer contract on the artifact of record and it is not going to be caught by a
  schema written from one happy-path sample.
- **`activitySummary[].breakdown` double-lists a resource/action pair** that differs only by
  the soft-removal flag: `aggregate()` groups by that flag and the breakdown does not carry it.
  The `total` per actor is correct; the breakdown just reads oddly.
- **§314.4(e) citation attaches to every training row**, including product and safety training.
  An accepted granularity trade-off; the family label says what it holds. (M12.)

### Engineering limits and open MINORs

- **The harness core pin is PARTIAL.** The app tree is pinned to `f7ad1f7` and re-verified on
  every run; the **Composer dependency graph is not** — `vendor/` is mounted from the main
  checkout, which tracks core `master`. This is per the project mandate and was an explicit
  owner call, not an oversight. Consequence: a `composer install` in the main checkout can move
  gate results with no commit here and no change to `CORE_REF`.
- **M4 — `down()` is not idempotent.** It issues `ALTER TABLE … NO FORCE ROW LEVEL SECURITY`
  before `dropIfExists`, so a rollback against a host that never had the table errors —
  contradicting the file's own "must be idempotent" header. Generator-inherited. **Confirmed
  still open.**
- **M6 — `filters_json` and `values_included` are NOT NULL with no default.** An omitted key in
  `ExportRun::create()` raises a DB error rather than a validation error. **Confirmed still
  open.**
- **M9 — the migration's ownership step degrades silently on a managed host.** No
  `RAISE WARNING`, so an operator cannot tell the table ended up owned by the migrating role
  rather than `postgres`.
- **M10 — `test-in-app.sh` aborts with a raw `fatal: not a git repository`** if `$WT` exists but
  is not a git worktree, instead of the clear pin-mismatch message.
- **M11 — 56 lines of comment for 14 lines of SQL** in the migration, framed as a changelog
  addressed to a past reviewer.
- **M8 — template residue in `test-in-app.sh`'s comments**: the in-tree-plugin removal block
  still names `/dashboard/certifications` routes and an in-tree plugin dir that does not exist
  for this plugin. Comment-only; the code is correct.
- **M7 — `docs/test-harness-notes.md` says "verbatim from what exists"**, but the
  `bootComplianceExportAs()` snippet is an adaptation of `vb-gratitude`'s.
- **M13 — FIXED in `cfdbf1f`, and it was not "pre-existing core behaviour".** The stale
  process-static tag is core's; **trusting it over a contradicting `deleted_at` state was this
  plugin's decision**, in this plugin's code, and it was reproduced end-to-end filing a `create`
  as a §314.4(c)(6) record removal. `isSoftRemoval()` now reads the tag as a hint the payload
  state can overrule: a tagged event whose `after` carries `deleted_at => null` is refused,
  while a tagged event with no `deleted_at` key still stands (a payload cannot contradict what
  it does not carry). **Do not revert to UNCONDITIONAL tag-first ordering** — the tag winning outright, with no state overrule. The shipped predicate does read the tag first; what it must never do again is trust it over a payload that contradicts it. See the successor item below.
- **CLOSED — `AuditEventReader::SOFT_REMOVAL_SQL` now mirrors M13's fix.** Found during the
  documentation pass: the SQL predicate feeding `aggregate()` still returned true on the tag
  alone, so a stale-tagged event whose `after` carried `deleted_at => null` was **counted**
  under Record removal by COVERAGE while the event listing filed it under Change management —
  the two halves of one legal document disagreeing, and a `family=record_removal` filter
  counting a row it never listed. Fixed in `4b9b99c` with the same overrule, using
  `jsonb_exists()` rather than the `?` operator (which collides with PDO placeholders) to
  distinguish an absent `deleted_at` key from one explicitly set to null. Covered by a test
  asserting both predicates agree on the contradicting and non-contradicting shapes; the
  previous agreement test had no case for a tag contradicted by its payload. **The two
  predicates must stay in lockstep.**
- **M14 — `overrideTables()`'s declaration-order contract is untested**
  (`toEqualCanonicalizing` is order-insensitive), and `rowFamilies()` is only asserted
  negatively, so a tenth family could join it with no `familyFor()` path and stay green.
- **M15 — `familyFor($t, 'create', true)` yields `RECORD_REMOVAL`**; no such path exists today.
- **M16 — `stream()` throws `TypeError` on a jsonb SCALAR payload** (`isSoftRemoval` is typed
  `?array`) where `aggregate()` tolerates it. Unreachable via core's `AuditObserver` today;
  needs out-of-band SQL. Coerce at the call site.
- **`RedactionPolicy::equivalent()`'s numeric branch treats `"50000"` and `"50000.0"` as
  equal**, so a formatting-only change on a numeric field is not reported.
- **The linter's guarantee is `use`-statement-only.** An inline `\App\Models\X::` reference
  passes it. Stated in the README.
- **The migration's managed-host branch is unexercised.** The owner step is legitimately
  skipped there, and it is correct by inspection, but `DB_USERNAME=postgres` on this substrate
  so the branch never runs in the gate. (Task 10.)
- **The `app_user` grant is not mutation-provable on this substrate.** With `applyRls()`
  removed from the migration *entirely*, the live grant test still passed: core's baseline
  schema runs `ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE
  ON TABLES TO app_user`, so any new public table gets `app_user` DML here regardless. Five of
  the six FORCE-RLS elements go red under mutation; this one cannot. It is covered instead by a
  **source-level assertion** — one regex over the migration text pinning the `pg_roles` guard,
  the target table and the grantee together (mutation-tested three ways), because the
  extracted-install host the guarded grant exists for is exactly the host this harness is not.
  Never read a green live grant test as proof the migration's own `GRANT` executed.
- **The family filter is applied in PHP, after the SQL scan.** A family is derived
  (`ControlFamilyMap::familyFor()`), so `stream()` filters it per row and `aggregate()` filters
  the returned collection. A single-family request still scans the whole tenant range. Fine at
  current volumes; the first performance complaint on a multi-year export will be this.
- **`vendor_onboarding` is in `TABLE_OVERRIDES` and `SOURCE_PROBE_TABLES` but has never been in
  `AuditableRegistry`.** It is mapped for future-proofing, so today it can only ever contribute
  `source_not_installed` to the §314.4(f) probe and can never produce a row. Harmless, but
  anyone auditing the map against the registry will trip over it — it is deliberate.
- **Regenerating the scaffold silently reverts both generator fixes.** `writeModel()` emits
  `extends Model` (breaks `ExportRun::create()` against a uuid PK and NOT NULL tenant columns)
  and the generated migration omits `OWNER TO postgres` (removes FORCE-RLS element 6). Both
  were fixed **in this repo only** — `vctrbase-toolbox` was deliberately not touched — so a
  re-run of the generator over this tree undoes them with no test failure at generation time.
- **The throwaway core worktree persists.** `scripts/test-in-app.sh` never removes
  `../../vctrbase-php-vb-compliance-export-test`; it reuses it and re-pins it on every run (a
  changed `CORE_REF` re-checks-out rather than recreates). It stays in the main checkout's
  `git worktree list` indefinitely — `git worktree remove` it when the build is done, and
  remove it first if anything about it looks wrong before repinning.
- **Vitest runs with no config file.** There is no `vitest.config.*` and no root
  `vite.config.ts`, so `npm run test` uses Vitest defaults (each suite carries
  `// @vitest-environment jsdom` in a docblock) while `npm run build` resolves through
  `vite.plugin.config.ts`. Tests and build therefore resolve the same sources through
  different configs; anything added to the build config is not in force under test.

### Verification limits — read before repeating "ready to release"

- **Nothing has ever been verified in a live browser.** No install-and-enable cycle was run
  against a running stack, the page has never been rendered by a browser, and the Tailwind
  utility classes in `ui/entry.tsx` are unverified against the host's stylesheet. Every UI
  guarantee in this document rests on jsdom tests and on the signed-install boot test, which
  proves the ESM entry is *present in the artifact*, not that it mounts and renders in the
  product. This is material to any "ready to release" claim and is the first thing to close.
- The RLS proof is **substrate-bound**: it proves the migration produces a correct end state on
  the pinned harness substrate, not on a managed host whose ownership branch differs.

### Resolved during the build (recorded so they are not re-reported)

- **M5** — `ExportRun::$hidden` is empty, justified by controllers projecting explicitly.
  `RunsController` now genuinely does project field by field. **Closed.**
- **M17** — `ExportFilters` now validates the families list against `rowFamilies()` rather than
  `families()`, so `access_controls` / `activity_monitoring` can no longer be requested as row
  filters and yield a signed zero-row artifact. **Closed.**
- **M13** — state now overrules the procedure tag in `isSoftRemoval()`, and
  `AuditEventReader::SOFT_REMOVAL_SQL` mirrors that refusal (`4b9b99c`). **Closed on both
  sides.** The two predicates must stay in lockstep: if only one overruled the tag, COVERAGE
  and the event listing would disagree inside one document.
- **No UTF-8 BOM on the CSV** — closed in `cfdbf1f`. The file now leads with `EF BB BF`, hashed
  with every other byte, because every row's `citation` cell carries a literal `§` and Excel on
  Windows would otherwise render mojibake on every line.
- **`occurredAt` truncated to the second** — closed in `cfdbf1f`; it now formats
  `Y-m-d\TH:i:s.uP`, so two events 800 ms apart no longer export identically.
- **`/runs` gave no signal that the chain was partial** — closed in `cfdbf1f` on the SERVER
  (`total` + `hasMore`). **The UI half is still open** and is listed again under "Open, carried
  forward" below, because `ui/entry.tsx` reads only `runs` and so still shows no partial-chain
  signal to a human reading the table it labels "the chain-of-custody ledger".
- **The CSV escape rationale was wrong in the docs** — the trailing-backslash story was the
  mild case, not the corruption. Corrected in `CsvWriter`'s docblock, the README and §6 above.
  The argument itself was always right.


### Open, carried forward (NOT resolved)

These are latent or accepted rather than fixed. They are listed separately from the resolved
set above precisely so the next engineer does not read them as closed.

- **The `/runs` partial-chain signal is server-side only.** `total` and `hasMore` are returned
  but `ui/entry.tsx` ignores them, so the run-history table still silently shows the newest 50
  of however many exist, under a heading calling it the chain-of-custody ledger.
- **`ExportRunRecorder::finish()` updates the ledger, then announces the feed event.** They share
  one transaction, but a listener that throws would leave a certified run with no feed entry —
  defeating the "a bulk PII extract is never invisible to other admins" requirement. No listener
  runs in-request today (`OutboxDispatcher` intercepts and writes one outbox row), so this is
  latent.
- **The CSV drops `before_absent` / `after_absent`.** `(null)` in its `values` column therefore
  means "null OR not present" — a fourth CSV loss alongside the coverage section, the roster and
  run identity. The JSON bundle keeps all four keys; a reviewer who needs the distinction must
  read the bundle.
- **On a create or delete, an allowlisted field's `values` entry carries `null` on the
  non-existent side**, indistinguishable from a real SQL NULL without reading the action verb.
- **Fixture trap for the next test author.** `AuditEvent::forceFill()` round-trips `created_at`
  through Eloquent's date cast at `'Y-m-d H:i:s'`, so a sub-second fixture lands TRUNCATED.
  `auditRow()` restamps through the query builder. This is the trap that hid the keyset
  microsecond bug, and a test written without it can pass against the bug it exists to catch.
- **`filters_json` is a `text` column with an array cast**, so runs cannot be filtered by anything
  inside it without a real column. And the entire static gate is `plugin-lint` plus Pest — no
  Pint, PHPStan or Rector ships with this plugin.

## 8. Release steps — LEFT UNEXECUTED

**None of the following has been done, and none may be done without explicit owner approval in
chat.** Listed in order.

1. **Whole-branch code review of `feat/compliance-export`** — **this has now been run.** It
   confirmed the expensive properties hold (no value leak in either disclosure mode, the digest
   covers exactly the delivered bytes, CSV and JSON classify identically, the SQL and PHP
   soft-removal predicates agree across the divergence cases it examined) and found the
   failures concentrated in the *emitted text*, which for this plugin is the product. Its code
   blockers were fixed in `cfdbf1f` (M13 plus six false coverage statements, and three cheap
   wins: microsecond `occurredAt`, the CSV BOM, `/runs` `total` + `hasMore`); its documentation
   blockers — five false claims in `README.md` and this file — were fixed in the commit that
   carries this sentence. The SQL-mirror finding raised during that pass was fixed in `4b9b99c`
   and is recorded as closed in §7. **No blocking finding is open.** Owner sign-off on the
   branch is what remains.
   *Requires owner approval.*
2. **Bump `manifest.json` `version`** from `0.1.0` (and `marketplace/manifest.json` to match),
   and move the `[Unreleased]` block in `CHANGELOG.md` under the new version heading.
   *Requires owner approval.*
3. **Merge `feat/compliance-export`** into the default branch. *Requires owner approval.*
4. **Push the branch / the merge.** Nothing has been pushed. *Requires owner approval.*
5. **Tag `v<version>` and push the tag** — this is what fires `release.yml`. *Requires owner
   approval.*
6. **CI signs the artifact** with `tools/sign.php` against `secrets.PLUGIN_SIGNING_KEY` and
   publishes the release. Nothing local signs anything. *Requires owner approval (implied by
   step 5).*
7. **`gh release create` / release verification** — confirm the ZIP and `.sig` are attached and
   that the job summary printed the `artifact` block. *Requires owner approval.*
8. **Marketplace submission** — copy CI's `artifact` block **verbatim** (URL, digest,
   signature, `keyId: vctrs-ed25519-2026`) into
   `marketplace-repository/plugins/vb-compliance-export/manifest.json`, replacing the two
   `REPLACE-WITH-VALUE-PRINTED-BY-RELEASE-CI` placeholders. **Use CI's digest and signature,
   never a local build's** — local ZIP bytes differ from CI ZIP bytes, so locally computed
   values fail verification on every install. *Requires owner approval.*

A local commit on `feat/compliance-export` is expected and is the correct end state for this
build. Everything past that is gated.

---

## AMENDMENT — 2026-08-19 (post-review, owner-directed)

Two changes were made to this reviewed branch after the final review, on owner
instruction, in commit `0a9e801`. The full gate was re-run afterwards and is green.

**1. Publisher identity → VCTRS.** `author` is now `"VCTRS"` and the signing key is
`vctrs-ed25519-2026` (pubkey `xwrZM4oG+MTlm5a2CVi3DEkE3zl1ctsHGA9j5kDuluw=`) across
`manifest.json`, `plugin.spec.json`, `marketplace/manifest.json`,
`.github/workflows/release.yml` and `scripts/test-in-app.sh`. That key was **already**
present in `marketplace-repository/trusted-keys.json` as publisher "VCTRS" and the local
`vctrs.pubkey.b64` matches it byte for byte, so **no keyring change is required**.
sign→verify was round-tripped against the local private key before the swap (rc=0), and
verified to reject a foreign pubkey (rc=1).

Any earlier reference in this document to Angus Fox or `angusfox-ed25519-2026` has been
corrected. The release step that read a key file named
`angusfox-ed25519-2026.privkey.b64` was **broken** — no such file exists; the real file
is `vctrs.privkey.b64`. That command would have failed as written.

**2. FORCE-RLS recipe standardized across all three sibling plugins.** All tenant
migrations in vb-departure-debrief, vb-compliance-export and vb-integration-health now
carry the identical six elements: `ENABLE` + `FORCE ROW LEVEL SECURITY` + a
`tenant_isolation` policy with explicit `USING` **and** `WITH CHECK` + a
`pg_has_role`-guarded `OWNER TO postgres` + the `app_user` grant, with RLS applied
**before** ownership so a failed owner step degrades to "isolated but not postgres-owned"
rather than fail-open.

Before this pass the three repos each implemented the guardrail differently — one omitted
`OWNER TO postgres` entirely, one left `WITH CHECK` implicit (Postgres defaults it to
the `USING` predicate, so this was never a hole), and one used a **bare**
`ALTER TABLE … OWNER TO postgres` that raises `must be able to SET ROLE "postgres"`
(SQLSTATE 42501) and aborts the whole install on a managed host (RDS, Cloud SQL) where the
migrating role is not a member of `postgres`. None of the three individual reviews could
see this, because each only looked at its own repo.

**Gate re-run after both changes** — `bash scripts/test-in-app.sh`: **156 passed (561 assertions)**;
`npm run test`: **24 passed**; `npm run build`: clean; `php tools/plugin-lint.php`: clean.
Core firewall re-verified EMPTY (`vctrbase-php` and `vctrbase-toolbox` both untouched).
