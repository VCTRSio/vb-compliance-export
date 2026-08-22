# Changelog

All notable changes to `vb-compliance-export` are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/), and the project adheres to
[Semantic Versioning](https://semver.org/).

## [0.1.2] - 2026-08-22

### Fixed

- **Sargable keyset pagination in `AuditEventReader::stream()`** — added a leading
  `created_at <= cursor` conjunct before the keyset OR-group so Postgres pushes the bound
  into the `(tenant_type, tenant_id, created_at DESC)` index instead of re-scanning from
  the top each page (quadratic on deep, multi-year regulator exports). Correctness
  unchanged; the OR-group remains the exact `(created_at, id)` keyset tiebreak.

## [Unreleased]

Feature-complete and ready to release. **Not released** — no tag, no push, no publish, no
marketplace submission; each of those requires explicit owner approval. See
[`docs/HANDOFF.md`](docs/HANDOFF.md).

### Added

- **Change Control Evidence Package export** over `public.audit_events`, organised into FTC
  Safeguards Rule §314.4 control families. Deliberately framed as a change-control evidence
  package rather than a Safeguards compliance report — see the README §1.
- **`ControlFamilyMap`** — reviewed domain mapping of audit events onto nine control families
  via an action-derived default plus a table-override list. Recognises `training.record` as a
  first-class action verb, and splits soft removals (`record_removal`) from hard deletions
  (`secure_disposal`), both citing §314.4(c)(6).
- **`CoverageReporter`** — per-family four-state coverage (`populated`,
  `empty_source_present`, `source_not_installed`, `excluded_by_filter`), the ten
  not-evidenceable §314.4 subsections, and five declared platform gaps (no authentication
  trail, no session/IP data, customers unaudited, retention purges invisible, impersonation
  unrecorded), plus per-family caveats emitted verbatim into every artifact.
- **`RedactionPolicy`** — fail-closed redaction to changed-field names, with a reviewed
  four-field non-PII value allowlist (`is_active`, `status`, `role_key`, `deleted_at`) gated
  to short scalars. `disclosureLevel()` reports the true disclosure level, because a bare
  `values_included: false` understates an export that still emits the allowlist.
- **`AuditEventReader`** — keyset-paginated, tenant-scoped generator over the audit log, the
  per-family/per-actor aggregate, and `facets()` for the filter UI, built from an unfiltered
  base so the selects cannot ratchet. The **sole** importer of `App\Models\AuditEvent`.
  Null-tenant platform rows are structurally excluded and asserted by test.
- **`MembershipRosterReader`** — access-control roster snapshot; the **sole** importer of
  `App\Models\Membership`.
- **`ExportFilters`** — validated filter object (range, actors, actions, resource types,
  families), with `withoutListFilters()` supplying the unfiltered base the facets are built
  from.
- **`ExportRunRecorder`** + `vb_compliance_export_runs` ledger table — chain-of-custody row per
  export with required `matter`, running SHA-256, row count and terminal status; fail-closed
  FORCE-RLS with `OWNER TO postgres` and a guarded `app_user` grant.
- **`JsonBundleWriter`** — the artifact of record. Truly streamed (flat memory regardless of
  row count); `abort()` closes a failed stream into a document that still parses and reports
  `"complete": false`.
- **`CsvWriter`** — supplementary flat listing, events only, RFC-correct quoting with an
  explicit empty `fputcsv` escape; terminates a failed stream with a `#ERROR` line.
- **HTTP surface** — `GET /filters`, `/coverage`, `/export.json`, `/export.csv`, `/runs` under
  `api/v1/vb-compliance-export` with `['web', 'session-api']`. Raw values require a separate
  permission, checked in the controller so refusal is a 403 before any byte streams.
- **UI** — one client-fetch ESM page: filter form with a required matter field, live coverage
  panel showing every family's state before download, permission-gated raw-values checkbox,
  two plain download anchors, and run history. Stale filter selections that leave the facet
  range stay visible, labelled "no longer in this range", so the page never shows a wider
  scope than it would export.
- **Proof suites** — signed-install boot, signing byte-compatibility, RLS isolation
  (mutation-proved on the live table), and unit coverage for every pipeline stage.

### Known limitations

Carried into [`docs/HANDOFF.md`](docs/HANDOFF.md) in full. The headline ones: the digest lands
on the ledger row rather than in the artifact header (a consequence of streaming); the CSV
carries neither coverage nor the roster and says so only in the README and the UI; `/runs` is
hard-capped at 50 with no pagination; the harness's core pin is partial (`vendor/` is not
pinned); and a real socket abort under default `ignore_user_abort` can leave a stale `running`
ledger row with no reaper.
