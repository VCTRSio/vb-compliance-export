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
- Per-task ledger: `.superpowers/sdd/progress.md` (local scratch, gitignored)
- Behaviour contract for a reader: `README.md` — it is the operative document, not marketing.

---

## 1. Gate results (re-run for this handoff, not copied)

Run 2026-08-19 on this machine, after the one behavioural-adjacent change in Task 12
(a new test assertion — see §5).

| Gate | Command | Result |
|---|---|---|
| Pest, whole suite | `bash scripts/test-in-app.sh` | **154 passed, 550 assertions**, 23.94s, exit 0 |
| Plugin lint | `php tools/plugin-lint.php` | **clean — no violations**, exit 0 |
| Vitest | `npm run test` | **24 passed** (1 file), 1.47s |
| Build | `npm run build` | **clean** — 55 modules, `dist/entry.js` 92.24 kB (gzip 27.68 kB) |

The Pest run included `SignedInstallBootTest` and `SigningByteCompatTest`. Harness output
confirmed the pin on this run:

```
>> core pin verified: /home/carmelo/Work/VCTRS/vctrbase-php-vb-compliance-export-test
   @ f7ad1f781ddae1550d39bdbcd7e9cc81f3410aeb (CORE_REF=f7ad1f7)
```

Assertion count moved 548 → 550 because of the new `manifest.ui.entry` assertion added in
Task 12 (§5). Test count is unchanged at 154.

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
| `keyId` | `angusfox-ed25519-2026` ✅ — in `marketplace/manifest.json` and `.github/workflows/release.yml`. Correctly **not** in the plugin `manifest.json`; artifact digest/signature/keyId belong to the marketplace manifest. |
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
| Ledger table | `database/migrations/2026_08_17_000001_…` | `vb_compliance_export_runs` with fail-closed FORCE-RLS applied unconditionally outside the `hasTable` guard | All six RLS elements mutation-proved live |
| `ExportRun` | `src/Models/ExportRun.php` | Ledger model, `extends PluginModel` | `$fillable` deliberately excludes the tenant columns |
| `ControlFamilyMap` | `src/Compliance/` | Nine families; action-derived default + table overrides | Reviewed domain content. `training.record` is a recognised verb; soft removal split from disposal |
| `RedactionPolicy` | `src/Compliance/` | Fail-closed field-name redaction, 4-field non-PII allowlist, `disclosureLevel()` | `canonical()` reduction handles every Eloquent cast flavour; `looksStructured()` gates on shape |
| `ExportFilters` | `src/Compliance/` | Validated filter value object + `facets()` | Range bounds bind `'Y-m-d H:i:s.u'`; guards inverted ranges, non-string list elements, unknown families |
| `AuditEventReader` | `src/Compliance/` | Keyset-paginated tenant-scoped generator | **Sole importer of `App\Models\AuditEvent`.** Null-tenant rows structurally excluded, asserted by test |
| `MembershipRosterReader` | `src/Compliance/` | Access-control roster snapshot | **Sole importer of `App\Models\Membership`** |
| `CoverageReporter` | `src/Compliance/` | Four-state per-family coverage, 10 not-evidenceable subsections, 5 platform gaps, per-family caveats | Takes the active `ExportFilters` so an excluded family is never reported as absent |
| `ExportRunRecorder` | `src/Compliance/` | `begin`/`hash`/`countRow`/`finish`/`fail` | Terminal guard on `fail()`; `matter` validated; asserts the ambient tenant |
| `JsonBundleWriter` | `src/Compliance/` | The artifact of record, truly streamed | Flat memory (18.5 KB at 100 and at 10,000 rows); `abort()` closes a parseable `"complete": false` document behind a `$closed` guard |
| `CsvWriter` | `src/Compliance/` | Supplementary flat listing, events only | Explicit empty `fputcsv` escape; `#ERROR` terminator |
| `ComplianceExportService` | `src/Compliance/` | Orchestration; normalises models to arrays | Writers constructed before `begin()`; one private `coverageFor()` shared by both formats |
| HTTP | `src/Http/Controllers/`, `src/routes.php` | 5 routes under `api/v1/vb-compliance-export` | Every faulting query runs ahead of `begin()`; `values=1` checked in the controller |
| UI | `ui/entry.tsx` → `dist/entry.js` | One page: filters, required matter, live coverage panel, gated values checkbox, two anchors, run history | Stale out-of-range selections stay visible and labelled |
| Proof suites | `tests/` | Signed install + boot, signing byte-compat, RLS isolation, per-unit feature tests | RLS suite mutation-tested all six elements; UI suite mutation-tested six ways |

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
| `CsvWriter` | `fputcsv` with PHP's default proprietary escape emits `x,"ends\",z` for a value ending in a backslash; conforming readers parse 2 columns instead of 3, silently corrupting the grid while the file still opens. Also raised a PHP 8.4 deprecation per line that `display_errors` would echo into the artifact **and its digest**. |
| `ExportsController` | A non-uuid `actorId` raised SQLSTATE 22P02 *after* `begin()` had run, leaving a permanent orphan `running` chain-of-custody row for an export that emitted nothing. A NUL in `matter` survived `trim()`, streamed a full artifact, made `finish()` throw — so the delivered document asserted `"complete": true` with **no digest**, while PDO truncated the bound parameter so the ledger's purpose differed from the header's. |
| `tools/plugin-lint.php` | Had been exiting 1 since Task 4 (it forbids all `App\Models\*` imports), so CI was red for four tasks because the standing gate did not include the linter CI runs. Fixed with a **per-file allowlist**, which is what makes the sole-importer contract mechanically enforced rather than grep-enforced. `plugin-lint` is now part of the standing gate. |
| `scripts/test-in-app.sh` | `docker compose run` was missing `--no-deps`, which recreates the shared postgres service, dangles a network endpoint, and downs the stack for every other session. |

## 7. Deferred items and known limitations

Nothing here is a blocker; all of it is what the next person needs to know.

### Deferred by scope (owner-approved YAGNI, v1)

Scheduled or recurring exports; `ObjectStore` archival; PDF rendering; compliance frameworks
beyond FTC Safeguards §314.4; cross-tenant or group-rollup exports; any read of the `customers`
table.

### Core follow-ups (spec §14 — each its own owner-gated core round)

1. Write `ip_address` / `user_agent` in `AuditObserver`. The columns already exist.
2. Add an authentication trail (login success/failure). The largest single Safeguards gap.
3. Audit the `customers` table, or add a deliberate PII-access log. The Safeguards Rule's own
   subject matter is currently uninstrumented.
4. Expose an `AuditDirectory` read seam so `AuditEventReader` can drop its direct core-model
   import — a one-file change, by construction.

### Product / behaviour limits

- **The digest is not in the artifact.** It is computed over the streaming bytes and lands on
  the ledger row. Verification means hashing the file and comparing against `/runs`.
- **`/runs` is hard-capped at 50 with no pagination**, and it is the one endpoint a regulator
  would page through. (Task 9.)
- **A real socket abort may not record.** `finally { fail(ABORTED) }` is best-effort; under
  default `ignore_user_abort` a genuine client disconnect terminates the request without
  running `finally`, so a **reaper for stale `running` rows is owed**. (Task 7.)
- **The CSV carries no coverage section and no roster**, and by hard requirement says so
  **only** in the README and the UI — a leading `#` comment row would offset every column in a
  spreadsheet. (Task 8.)
- **No UTF-8 BOM on the CSV**, so Excel on Windows may mangle non-ASCII. (Task 8.)
- **Formula-injection reachability is undocumented** for the five verbatim CSV columns
  (`resource_id`, `procedure`, `actor_id`, `actor_type`, `resource_type`). (Task 8.)
- **Training records are audited on creation only** — `update()` writes no audit row, so a
  completion date can be backdated invisibly. Disclosed in the coverage caveats. (Task 5.)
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
- **M13 — `isSoftRemoval()` checks the procedure tag before the `deleted_at` state.**
  `AuditContext::$procedure` is a process-static and `AuditObserver` returns early *before*
  `takeProcedure()`, so a leaked `.admin.softDelete` tag could be consumed by the next audited
  write and file a create as `RECORD_REMOVAL`. Pre-existing core behaviour; consider
  state-first ordering.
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

### Resolved during the build (recorded so they are not re-reported)

- **M5** — `ExportRun::$hidden` is empty, justified by controllers projecting explicitly.
  `RunsController` now genuinely does project field by field. **Closed.**
- **M17** — `ExportFilters` now validates the families list against `rowFamilies()` rather than
  `families()`, so `access_controls` / `activity_monitoring` can no longer be requested as row
  filters and yield a signed zero-row artifact. **Closed.**

## 8. Release steps — LEFT UNEXECUTED

**None of the following has been done, and none may be done without explicit owner approval in
chat.** Listed in order.

1. **Whole-branch code review of `feat/compliance-export`** — the one remaining process step
   before release, run by the owner. Focus areas: the redaction fail-closed guarantee; the
   sole-import contract; RLS on the ledger table; tenant scoping and null-tenant exclusion in
   `AuditEventReader`; and whether the COVERAGE section's claims are actually supported by the
   data. *Requires owner approval.*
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
   signature, `keyId: angusfox-ed25519-2026`) into
   `marketplace-repository/plugins/vb-compliance-export/manifest.json`, replacing the two
   `REPLACE-WITH-VALUE-PRINTED-BY-RELEASE-CI` placeholders. **Use CI's digest and signature,
   never a local build's** — local ZIP bytes differ from CI ZIP bytes, so locally computed
   values fail verification on every install. *Requires owner approval.*

A local commit on `feat/compliance-export` is expected and is the correct end state for this
build. Everything past that is gated.
