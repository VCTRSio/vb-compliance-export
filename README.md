# `vb-compliance-export` — Compliance Export

Export a scoped, attested change-control evidence package from the platform audit log, organised into FTC Safeguards Rule 314.4 control families, with a declared-coverage section stating what the platform does not log.

## Architecture

- **PHP** — `src/VbComplianceExportServiceProvider.php` implements `App\Plugins\Contracts\PluginModule`.
  Routes in `src/routes.php`, models in `src/Models/`, namespace `Vctrs\Plugins\VbComplianceExport`.
- **UI** — `ui/entry.tsx` builds to a single ESM bundle at `dist/entry.js`. React comes
  from the host at mount; it is never bundled.
- **Migrations** — `database/migrations/`, tables prefixed `vb_compliance_export_`. Every
  tenant table (one with a `tenant_id` column) carries fail-closed Postgres RLS —
  `ENABLE` + a `tenant_isolation` policy + `FORCE` — applied in `up()`. Do not drop
  that block; `tools/plugin-lint.php` and CI reject a tenant migration without it.
- **Trust** — ships a `provider`, so the artifact must be signed by a trusted
  marketplace key to install.

## Development

```bash
npm install
npm run test                  # Vitest — the ESM mount contract
npm run build                 # -> dist/entry.js
php tools/plugin-lint.php      # tenant-RLS + cross-plugin import boundary (fail-closed)
bash scripts/test-in-app.sh   # full Pest suite in a throwaway app worktree
bash scripts/build-zip.sh     # deterministic shippable ZIP
```

`tools/plugin-lint.php` is dependency-free and also runs in CI. It fails the build if a
tenant migration is missing its RLS block, or if `src/` imports another plugin's
internals (only published `*Directory` seams are allowed) or a core `App\Models\*`.

## Publishing

Tag `v<version>` to build, sign, and release. Copy the `artifact` block that CI prints
to the job summary into `marketplace-repository/plugins/vb-compliance-export/manifest.json`.

**Use CI's digest and signature, never a local build's.** Local ZIP bytes differ from
CI ZIP bytes, so locally computed values fail verification on every install.

## License

AGPL-3.0-or-later with the VCTRbase plugin exception. See [LICENSE](LICENSE).
