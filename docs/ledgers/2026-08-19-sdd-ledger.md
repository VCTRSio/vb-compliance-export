> **ARCHIVED SDD LEDGER — vb-compliance-export.**
>
> Preserved verbatim from `.superpowers/sdd/progress.md` on 2026-08-20. That directory is
> **gitignored**, so this record did not travel with any commit, clone or fresh checkout — it
> existed only on one workstation and would have been lost silently.
>
> Kept because it is the verification provenance for shipped software: the per-task reviewer
> verdicts, the defects found and fixed during the build, and the gate numbers behind each
> release. The README and CHANGELOG carry the behaviour contract; this is the working record
> behind it.
>
> History, not live guidance. Where this and the code disagree, the code is right.

---

# SDD progress — vb-compliance-export

Plan: docs/superpowers/plans/2026-08-17-compliance-export.md
Branch: feat/compliance-export
Models: Opus implementer + Opus reviewer (owner override; never Sonnet)

## Pre-flight resolutions (owner-approved before Task 1)
- Sole-import contract enforced strictly: rowToArray() takes `object`, no AuditEvent import in the service.
- Task 7 row-count test rewritten to assert the persisted ledger row_count + digest.
- Task 1 gained Step 8: capture real test-harness helper signatures into docs/test-harness-notes.md.

## Tasks
### Task 1 — scaffold, harness, ledger table
Implementer: DONE_WITH_CONCERNS. Review: Spec OK, Quality Approved w/ 3 Important.
Found 2 real generator defects (fixed in-repo, NOT upstream — toolbox untouched):
  a) writeModel() always emits `extends Model`, but the migration it generates
     gives a uuid PK + NOT NULL tenant cols => ExportRun::create() could not
     insert. Fixed to `extends App\Plugins\PluginModel` (vb-gratitude convention).
  b) Generator emits 5 of the 6 required FORCE-RLS elements; OWNER TO postgres
     missing from generator, generated migration, AND vb-gratitude.
Owner call: vendor/ stays mounted from the main checkout per the original
mandate; the partial-pin limitation is documented rather than fixed.

MINOR findings deferred to the final whole-branch review:
  M4 migration down() not idempotent (NO FORCE before dropIfExists) — contradicts
     the file's own "must be idempotent" header. Generator-inherited.
  M5 ExportRun $hidden justification asserts controllers project explicitly, but
     both controllers are still stubs — becomes a real Task 9 obligation.
  M6 filters_json / values_included are NOT NULL with no default; an omitted key
     in ExportRun::create() raises a DB error, not a validation error.
  M7 docs/test-harness-notes.md says "verbatim from what exists" but the
     bootComplianceExportAs() snippet is an adaptation of vb-gratitude's.
  M8 test-in-app.sh:68-70 retains template residue naming /dashboard/certifications
     and an in-tree plugin dir that does not exist for this plugin.
Task 1: complete (commits 0498634..dd3bf3d, re-review clean — all 3 Important RESOLVED)
  New MINORs from the fix pass, also deferred to the final review:
  M9  migration: ownership step degrades silently on a managed host — no
      RAISE WARNING, so an operator cannot tell the table ended up owned by the
      migrating role rather than postgres.
  M10 test-in-app.sh: if $WT exists but is not a git worktree, aborts with a raw
      `fatal: not a git repository` instead of the clear pin-mismatch message.
  M11 migration: 56 lines of comment for 14 lines of SQL, framed as a changelog
      addressed to a past reviewer.
Task 2: complete (commits d178588..9165093 + comment sync, re-review clean —
  2 Critical + 3 Important RESOLVED). The brief was wrong, not the code:
  C1 training.record filed as Unclassified (override was dead code);
  C2 soft delete audits as update, so disposal counted hard deletes only.
  Split into SECURE_DISPOSAL / RECORD_REMOVAL. Rippled into the plan:
  aggregate() now computes is_soft_removal in SQL so COVERAGE counts cannot
  contradict the streamed events (Tasks 4, 5, 7, 8 all updated).

  MINORs deferred to the final review:
  M12 §314.4(e) citation still attaches to every training row, incl. product
      and safety training — accepted granularity trade-off, keep visible when
      Task 9 renders the citation column.
  M13 isSoftRemoval() checks the procedure tag before the deleted_at state.
      AuditContext::$procedure is a process-static and AuditObserver returns
      early BEFORE takeProcedure(), so a leaked .admin.softDelete tag could be
      consumed by the next audited write and file a create as RECORD_REMOVAL.
      Pre-existing core behaviour; consider state-first ordering.
  M14 overrideTables() declaration-order contract is untested
      (toEqualCanonicalizing is order-insensitive); rowFamilies() is only
      asserted negatively, so a 10th family could join it with no familyFor()
      path and stay green.
  M15 familyFor($t,'create',true) yields RECORD_REMOVAL; no such path exists today.
Task 3: RedactionPolicy — impl c092a19, review found 1 Critical + 3 Important,
  plan fixed 7760f26, fix applied 9cce82c. Suite 38 passed / 126 assertions.
  CRITICAL was mine: comparing before/after with === fabricated changed fields,
  because AuditObserver passes getOriginal() (cast-transformed) vs
  getAttributes() (raw) — is_active reads true vs 1, datetimes read as two
  formats of one instant. Allowlisted fields meant those fake deltas shipped
  WITH VALUES into the deprovisioning family. Fixed via equivalent().
  Also: includesValues() -> includesAllValues() + disclosureLevel();
  allowlisted values gated to short scalars; before_absent/after_absent added.
  NOTE for Tasks 7/8: a `values` map keyed only by a numeric field name
  json_encodes as a JSON array, not an object (PHP int-key canonicalisation).
  MINOR: equivalent()'s numeric branch treats "50000" == "50000.0", so a
  formatting-only change on a numeric field is not reported.
Task 3: complete (c092a19 -> 639d2bc, three review rounds). RedactionPolicy.
  R1 CRITICAL: === fabricated changed fields (observer passes cast-transformed
     getOriginal() vs raw getAttributes()). R2 CRITICAL x2: date casts and
     array/json casts still unhandled; json leak via redactableValue.
     R3 CRITICAL: redaction gate tested parse-success not structure shape, so
     truncated/malformed/serialized payloads leaked whole.
  Final shape: canonical() reduction handles every cast flavour by
  construction; looksStructured() gates redaction on shape (incl. php
  serialize prefix); uninspectable values and encode failures resolve to
  "changed" rather than "same"; canonicalNumber only trims fraction zeros.
  Gate: Pest 47/146, vitest 2, build clean. Firewalls clean.
Task 4: complete (e01e925 -> efe5b24 + plan sync 4e50669, re-review APPROVED).
  ExportFilters + AuditEventReader. Suite 61 passed / 174 assertions.
  CRITICAL was mine: keyset cursor bound a Carbon, and Laravel formats every
  DateTimeInterface binding with 'Y-m-d H:i:s' — but created_at is filled by
  now() at microsecond precision, so rows in the boundary second were dropped
  silently while aggregate() still counted them. Reviewer reproduced 5 of 7
  rows lost. Cursor + range bounds now bind 'Y-m-d H:i:s.u'.
  Also: families filter applied in the reader (was recorded on the ledger but
  never applied); ExportFilters constructor guards (inverted range, non-string
  list elements -> whereIn injection path, unknown family keys); facets() built
  from withoutListFilters() to stop the one-way ratchet; batchSize >= 1.
  TRAP for any later task writing audit fixtures: forceFill() round-trips
  created_at through Eloquent's date cast at 'Y-m-d H:i:s', so a sub-second
  fixture lands TRUNCATED. auditRow() restamps via the query builder.

  MINORs deferred to the final review:
  M16 stream() throws TypeError on a jsonb SCALAR payload (isSoftRemoval is
      typed ?array) where aggregate() tolerates it. Unreachable via core's
      AuditObserver today; needs out-of-band SQL. Coerce at the call site.
  M17 ExportFilters validates families against families() (9 keys) not
      rowFamilies() (7), so access_controls / activity_monitoring are accepted
      and yield a signed zero-row artifact. Task 9 (controller) should decide.
Task 5: complete (d8c50bb -> 17f6a57, three review rounds, APPROVED).
  CoverageReporter. Suite 82 passed / 252 assertions, vitest 2, build clean.
  R1 found 3 CRITICALs, all mine:
   C1 exclusion read as absence — a filtered-out family reported "source
      installed, nothing happened". Owner approved a 4th state,
      excluded_by_filter, and report() now takes the active ExportFilters.
   C2 the source probe used overrideTables() ("which tables route TO this
      family") instead of "what source FEEDS it". sensitive_data_access
      claimed a source it never checked; staff_hub_training_records is never
      in AuditableRegistry (hand-written writer, not the observer) so probing
      it gave a false "not instrumented". New SOURCE_PROBE_TABLES map.
   C3 training records are audited on CREATION ONLY — update() has no audit,
      so a completion date can be backdated invisibly. Disclosed.
  R2 found C1 surviving in activity_monitoring (checked as a row family,
      counted as a cross-cut sum) and via families=[non-row-family].
  R3 approved; I then closed the same bug in the resourceTypes dimension.
  Also: impersonation added as a 5th platform gap; all gap sentences scoped
  to "this application" (public.sessions does carry ip/user_agent);
  crossCut marks activity_monitoring AND access_controls.

  CARRY INTO TASK 7 (hard requirement, no test forces it):
  access_controls always emits state=empty_source_present, count=0 —
  Task 7 must overwrite BOTH state and count with the roster, or the row
  reads "the source is installed; nothing happened" beside N people holding
  roles. Suppress the roster entirely if a families filter excludes it.
Task 6: complete (0dfdd53 -> 10e73d6, re-review APPROVED).
  ExportRunRecorder. Suite 95 passed / 284 assertions, vitest 2, build clean.
  5 Importants, the worst inverting the whole record: fail() had no terminal
  guard, so the only shape that can set STATUS_ABORTED —
  try { finish(); } finally { fail(ABORTED); } — would have marked EVERY
  successful export aborted with the correct digest attached. Also: finish()
  twice threw TypeError after headers were sent; fail()+finish() re-certified
  a failed run; matter was never validated ('' and '   ' pass a NOT NULL
  varchar); and the ledger filed under the AMBIENT tenant. Widening $fillable
  was rejected — the RLS policy has no WITH CHECK so USING applies to INSERT,
  making it useless on the runtime connection AND a forgeable tenant column
  on an audit record; begin() asserts instead.
  Harness fixed: `docker compose run` was missing --no-deps (shared-postgres
  recreate trap that downs the stack for other sessions).

  HARD CARRIES INTO TASK 7:
  - access_controls must have BOTH state and count overwritten with the
    roster, or the row reads "source installed, nothing happened" beside N
    people holding roles. No test forces this.
  - begin() can now throw (matter, tenant, double-begin) — call it OUTSIDE
    the StreamedResponse callback or a rejection lands after headers.
  - fail(STATUS_ABORTED) in a finally is now safe and is how a disconnect
    gets recorded.
  - coverage report must receive the active ExportFilters.
  - a `values` map keyed only by a numeric field name json_encodes as a JSON
    ARRAY, not an object.
Task 7: complete (10e73d6 -> cf65072, two review rounds, APPROVED + 2 follow-ups).
  MembershipRosterReader + JsonBundleWriter + ComplianceExportService.
  Suite 114 passed / 347 assertions, vitest 2, build clean.
  C1: streamJson() bypassed the service's coverage assembly, so the same
      document said "count 3, populated" in families and "count 0, source
      installed and nothing happened" in coverage, under 314.4(c)(1) — and
      coverage is what a regulator reads first. One private coverageFor() now.
  C2: write() drained the whole iterable before the first byte, so any throw
      from the row generator gave a 132-byte unparseable non-document, and
      memory was O(total rows) despite the docblock. OWNER APPROVED RESHAPING
      THE ARTIFACT: header -> coverage -> FLAT events array (controlFamily on
      each event) -> accessControlRoster -> activitySummary -> complete.
      Verified flat memory: 100 vs 10,000 rows both peak at 18,576 B while
      output grew 84x. New abort() closes an open document so it still parses.
  Follow-ups: abort() after a complete write() appended a second closing
      object (finish() is inside the caller's try) — $closed guard; and
      fail() could flush a dirty sha256 onto a failed row — now nulls it.
  Also: header carries `matter`; writers constructed before begin() so a
      construction failure cannot orphan a running ledger row; array_merge
      keeps the disclosure stamp unforgeable by a caller-supplied header.

  KNOWN DEFERRED: finally{fail(ABORTED)} is best-effort — under default
  ignore_user_abort a real socket abort terminates the request without
  running finally, so a reaper for stale 'running' rows is owed later.
Task 8: implemented (709df96) + lint fix. CsvWriter.
  Suite 122 passed / 406 assertions, vitest 2, build clean, LINT CLEAN.
  Implementer found a real defect in my brief: fputcsv() with PHP's default
  proprietary escape emits `x,"ends\",z` for a value ending in a backslash —
  the backslash escapes the closing quote and the record parses as 2 columns
  instead of 3, silently corrupting the grid while the file still opens. Also
  raises a PHP 8.4 deprecation per line that display_errors would echo into
  the artifact AND its digest. Fixed with an explicit empty $escape.
  ALSO: php tools/plugin-lint.php had been exiting 1 since Task 4 (it forbids
  all App\Models\* imports). CI was red for four tasks because my gate did not
  include the linter CI runs. Fixed with a PER-FILE allowlist, which makes the
  sole-importer contract mechanically enforced rather than grep-enforced.
  plugin-lint added to the standing gate.
Task 8: complete (cf65072 -> gate green, review APPROVED + 2 follow-ups).
  Suite 123 passed / 407 assertions, vitest 2, build clean, lint clean.
  Follow-ups: the escape docblock had the wrong reason (trailing backslash is
  the MILD case; the real corruption is a backslash-quote pair read wrongly by
  conforming readers) — corrected so nobody reverts it; and the retired Task 7
  ledger-ordering test was re-covered with a source-order assertion.
  DEFERRED to final review: formula-injection reachability for the five
  verbatim columns (resource_id, procedure, actor_id, actor_type,
  resource_type) is undocumented; no UTF-8 BOM, so Excel on Windows may mangle
  non-ASCII; the linter's guarantee is `use`-only (an inline \App\Models\X::
  reference passes).
Task 9: complete (81f9eb8 -> gate green, re-review APPROVED + comment fixes).
  HTTP surface. Suite 144 passed / 519 assertions, vitest 2, build, lint clean.
  Two Criticals, both reachable from a query string by any exports.run holder:
  C1 actorId validated as string not uuid, so a non-uuid raised SQLSTATE 22P02
     — and begin() ran BEFORE the query, leaving a permanent orphan
     chain-of-custody row at 'running' for an export that emitted nothing.
     Fixed both halves: uuid rule, and every faulting query moved ahead of
     begin() (now also ahead of coverageFor(), making the invariant total).
  C2 a NUL in `matter` survived trim() and validation, streamed a full
     artifact, made finish() throw on the outbox payload — so the delivered
     document asserted "complete": true with NO digest — while PDO truncated
     the bound parameter so the ledger's purpose differed from the header's.
     Control characters now rejected in matter and the free-text filters.
  KNOWN GAP for the handoff: /runs is hard-capped at 50 with no pagination,
  and it is the one endpoint a regulator would page through.
Task 10: complete (24bd813 -> gate green, review APPROVED, no Critical/Important).
  RLS proof suite. Suite 154 passed / 548 assertions, vitest 2, build, lint clean.
  Reviewer mutation-tested all six FORCE-RLS elements on the live table: every
  one goes red when broken. Adversarial extra: a policy that MENTIONS
  app.tenant_id without matching on it is caught by the live isolation tests
  though not by the catalog substring check — defence in depth confirmed.
  Verified the isolation assertions really run as app_user (rolsuper=f,
  rolbypassrls=f), not on the owner connection where RLS is inert.
  Closed the Minors: source grant assertion is now one regex pinning guard +
  table + grantee (mutation-tested three ways); pluginSrc() instead of a
  hard-coded mount path; markTestSkipped instead of a tautology on a substrate
  with no app_user; schema-qualified pg_class lookups.
  KNOWN LIMIT: the managed-host branch (owner step legitimately skipped) is
  correct by inspection but unexercised — DB_USERNAME=postgres here.
Task 11: complete (688dc13 -> 00da39a, review APPROVED, no Criticals).
  UI bundle. Pest 154/548, Vitest 24, build clean, lint clean.
  Reviewer mutation-tested the UI suite six ways — every Critical failure mode
  is detected, incl. collapsing two coverage states into one label.
  Fixed one Important: facets are range-scoped, so a selected actor/action
  could leave the facet list while still being applied to the coverage query
  AND the download — the page showed a WIDER scope than it would export, on
  the one screen whose purpose is showing the true scope. Stale selections now
  render as selected options labelled "no longer in this range" with a notice.
  Also: matter maxLength 200 -> 255 (server bound); default range uses the
  local calendar date, not toISOString().
  CONFIRMED: dist/ is NOT committed and must not be — it is gitignored,
  vb-gratitude does not track it, and release.yml + build-zip.sh both build it.
  Plan corrected (it said `git add ui dist`).
Task 12: complete (00da39a -> 61263c5). README, CHANGELOG, docs/HANDOFF.md.
  Gate RE-RUN, not copied: Pest 154 passed / 550 assertions, plugin-lint clean,
  Vitest 24, build clean (dist/entry.js 92.24 kB). 548 -> 550 is the two new
  assertions below; a pre-change run in the same session returned 154/548,
  matching the ledger exactly and confirming nothing else drifted.
  Core + toolbox porcelain empty. Core master advanced during the build from the
  integration/latestPerIdentity workstream (a93cac8..88cef0e) — none of it ours;
  the harness's per-run pin re-verification caught nothing amiss (f7ad1f7).
  Manifest verified: distribution=extracted, NO widgets key, 6 slug-prefixed
  permission lines, release.yml + ci.yml present. keyId angusfox-ed25519-2026 is
  in marketplace/manifest.json + release.yml, NOT plugin manifest.json — correct;
  the Task 12 brief's Step 2 grep implies otherwise and should be corrected.
  OPEN ITEM CLOSED: SignedInstallBootTest now asserts the installed artifact
  contains the file manifest.ui.entry names. pluginZip() ships dist/ if present
  and silently omits it if not, and dist/ is gitignored — so a green harness run
  could install a plugin with a missing ESM entry. Mutation-tested: fails with
  dist/ moved aside, passes restored. No CI risk (ci.yml runs no PHP tests).
  LEDGER CORRECTIONS from re-checking the tree rather than transcribing:
  M5 CLOSED (RunsController projects field-by-field via ->map()).
  M17 CLOSED (ExportFilters validates against rowFamilies(), not families()).
  M4, M6, M8 CONFIRMED STILL OPEN.
  HALTED: local commit only. No merge/push/tag/publish/marketplace. Step 7
  (whole-branch review) deliberately NOT run — owner runs it.

Task 12: complete. README + CHANGELOG + HANDOFF + manifest verification.

WHOLE-BRANCH REVIEW: ran 4 rounds. R1 "not ready" (M13 reproduced end-to-end
producing a false 314.4(c)(6) row; six false coverage sentences). R2 "not
ready" (SOFT_REMOVAL_SQL never got M13's fix, so COVERAGE and the event
listing would disagree inside one document; README stated the inverse of the
shipped detection order). R3 "not ready" (a rewrite introduced a NEW
overstatement — the personnel caveat asserted entry was evidenced when the
training module's automated path writes no audit row at all; two HANDOFF
passages still declared a fixed defect open, one inside the owner sign-off
step). R4 APPROVED — merge-ready, no blocking findings.

FINAL STATE (f0dd5b9, 63 commits):
  Pest 156 passed / 561 assertions · plugin-lint clean · Vitest 24 · build clean
  Core firewall EMPTY. Toolbox EMPTY. No remotes, no tags, nothing published.

OWNER DECISIONS TAKEN DURING THE BUILD (beyond the original design):
  - 4th coverage state excluded_by_filter (exclusion must not read as absence)
  - JSON bundle reshaped to a flat streamed events array (the nested-per-family
    shape forced O(total rows) buffering and an unparseable failure mode)
  - partner_hub_* mapped to 314.4(f) service-provider oversight

TWICE-BITTEN LESSON: a python edit script that asserts then writes at the END
aborts atomically, so edits reported as applied never landed. It cost two
review rounds. Write each edit independently, or verify after writing.
