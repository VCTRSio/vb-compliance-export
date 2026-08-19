// ESM single-bundle UI for the extracted vb-compliance-export plugin.
//
// Runtime model: React / ReactDOM / the host UI kit are injected via `host` at
// mount — this file NEVER imports react. The only things bundled into
// dist/entry.js are this code, the vendored @vctrs/plugin-ui client kit, and
// axios (pulled in by the kit). All chrome (layout / page container / head) is
// dropped; the host provides it.
//
// Data layer: the vendored kit at ./plugin-ui/client.ts. apiGet unwraps the
// canonical {traceId, data, status} envelope.
//
// WHY THIS PAGE EXISTS AT ALL, rather than a bare download button: the coverage
// panel. An export whose empty sections are unexplained misleads a regulator, so
// the operator is shown — before they download — exactly what each control family
// will and will not evidence, in the same four states the artifact itself uses.
import { apiGet, createApiClient } from './plugin-ui/client';

type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};

const API_BASE = '/api/v1/vb-compliance-export';

// One session-cookie-authed client for the whole plugin surface. The two export
// routes are DELIBERATELY not fetched through it: they answer with a streamed
// attachment, which carries no {traceId,data,status} envelope for apiGet to
// unwrap. They are plain <a href download> anchors instead.
const api = createApiClient(API_BASE);

type FamilyFacet = { key: string; label: string; citation: string };

type Facets = {
  actions: string[];
  resourceTypes: string[];
  actorIds: string[];
  families: FamilyFacet[];
};

type CoverageFamily = {
  key: string;
  label: string;
  citation: string;
  state: string;
  count: number;
  caveat: string | null;
  crossCut?: boolean;
};

type Coverage = {
  families: CoverageFamily[];
  notEvidenceable: Array<{ citation: string; subject: string; reason: string }>;
  platformGaps: string[];
  canIncludeValues: boolean;
};

type Run = {
  id: string;
  matter: string;
  actorId: string | null;
  format: string;
  valuesIncluded: boolean;
  rowCount: number | null;
  sha256: string | null;
  status: string;
  filters: unknown;
  createdAt: string | null;
};

type ListKey = 'actorId' | 'action' | 'resourceType' | 'family';

type Filters = {
  from: string;
  to: string;
  actorId: string[];
  action: string[];
  resourceType: string[];
  family: string[];
};

/**
 * The four coverage states, as four DIFFERENT human sentences.
 *
 * Collapsing any two of these into one "empty" label would reproduce in the UI
 * precisely the ambiguity the artifact spends its whole design avoiding: to a
 * regulator, "the source is installed and nothing happened" and "nothing on this
 * platform could have populated this" are opposite readings of the same zero.
 */
const STATE_SENTENCES: Record<string, string> = {
  populated: 'Populated — this range carries evidence for this control family.',
  empty_source_present:
    'No activity in range — the source is installed here and recorded nothing in this window.',
  source_not_installed:
    'Source not installed — nothing on this platform feeds this control family, so its emptiness evidences nothing.',
  excluded_by_filter:
    "Not covered by this export's scope — the filters chosen could not have produced a row here.",
};

function sentenceFor(state: string): string {
  return STATE_SENTENCES[state] ?? `Unrecognised state "${state}" — treat this section as unevidenced.`;
}

function isoDay(d: Date): string {
  // Local calendar date, not toISOString(): west of UTC after 19:00 the UTC day has
  // already rolled over, so the default range would show the operator a "today" that
  // is not theirs. The server clamps with startOfDay/endOfDay, so nothing is lost
  // either way -- but the dates on screen should be the ones the operator recognises.
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function defaultRange(): { from: string; to: string } {
  const to = new Date();
  const from = new Date(to.getTime());
  from.setFullYear(from.getFullYear() - 1);

  return { from: isoDay(from), to: isoDay(to) };
}

const LIST_KEYS: ListKey[] = ['actorId', 'action', 'resourceType', 'family'];

/**
 * The single place a request's query string is built, so the coverage preview and
 * the two download anchors can never describe different scopes. `matter` and
 * `values` are appended only for the downloads — /coverage and /filters reject
 * neither, but sending a chain-of-custody label on a read that files no ledger row
 * would be noise in the request log.
 */
function buildQuery(f: Filters, extra?: { matter?: string; values?: boolean }): string {
  const p = new URLSearchParams();
  p.set('from', f.from);
  p.set('to', f.to);

  for (const key of LIST_KEYS) {
    for (const value of f[key]) {
      // Bracketed, because Laravel's validator expects `actorId` to arrive as an array.
      p.append(`${key}[]`, value);
    }
  }

  if (extra?.matter !== undefined) {
    p.set('matter', extra.matter);
  }
  if (extra?.values) {
    p.set('values', '1');
  }

  return p.toString();
}

function selectedValues(select: HTMLSelectElement): string[] {
  return Array.from(select.selectedOptions).map((o) => o.value);
}

function errorText(e: unknown): string {
  if (e && typeof e === 'object' && 'message' in e) {
    return String((e as { message: unknown }).message);
  }

  return String(e);
}

const plugin: PluginModule = {
  mount(el, host) {
    const { React, ReactDOM } = host;
    const e = React.createElement;

    function App() {
      const initial = defaultRange();

      const [filters, setFilters] = React.useState<Filters>({
        from: initial.from,
        to: initial.to,
        actorId: [],
        action: [],
        resourceType: [],
        family: [],
      });
      const [matter, setMatter] = React.useState('');
      const [includeValues, setIncludeValues] = React.useState(false);
      const [facets, setFacets] = React.useState<Facets | null>(null);
      const [coverage, setCoverage] = React.useState<Coverage | null>(null);
      const [runs, setRuns] = React.useState<Run[] | null>(null);
      const [error, setError] = React.useState<string | null>(null);

      const query = buildQuery(filters);
      const { from, to } = filters;

      // Facets depend on the range only. AuditEventReader::facets() deliberately
      // ignores the list filters it populates, so re-fetching on a list change
      // would be a wasted round trip that returns the identical payload.
      React.useEffect(() => {
        let live = true;

        apiGet<Facets>(`/filters?${buildQuery({ ...filters, actorId: [], action: [], resourceType: [], family: [] })}`, api)
          .then((data) => {
            if (live) {
              setFacets(data);
            }
          })
          .catch((err) => {
            if (live) {
              setError(errorText(err));
            }
          });

        return () => {
          live = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
      }, [from, to]);

      // Re-fetched on EVERY scope change, range or filter. A coverage panel that
      // lags the form describes an export the operator is not about to take.
      React.useEffect(() => {
        let live = true;

        apiGet<Coverage>(`/coverage?${query}`, api)
          .then((data) => {
            if (!live) {
              return;
            }
            setCoverage(data);
            setError(null);
            // Fail closed: if the permission is gone, so is any pending intent to
            // use it. Leaving the flag set would put values=1 on the anchor for a
            // caller the controller will now refuse with a 403.
            if (!data?.canIncludeValues) {
              setIncludeValues(false);
            }
          })
          .catch((err) => {
            if (live) {
              setCoverage(null);
              setError(errorText(err));
            }
          });

        return () => {
          live = false;
        };
      }, [query]);

      const loadRuns = React.useCallback(() => {
        apiGet<{ runs: Run[] }>('/runs', api)
          .then((data) => setRuns(data?.runs ?? []))
          .catch((err) => setError(errorText(err)));
      }, []);

      React.useEffect(loadRuns, [loadRuns]);

      const setList = (key: ListKey) => (ev: any) => {
        const values = selectedValues(ev.target as HTMLSelectElement);
        setFilters((prev) => ({ ...prev, [key]: values }));
      };

      const setDate = (key: 'from' | 'to') => (ev: any) => {
        const value = String((ev.target as HTMLInputElement).value);
        setFilters((prev) => ({ ...prev, [key]: value }));
      };

      // Mirrors ExportsController::MATTER_MIN_LENGTH, applied to the TRIMMED value
      // exactly as the controller does before validating.
      const matterOk = matter.trim().length >= 3;
      const downloadQuery = buildQuery(filters, { matter: matter.trim(), values: includeValues });

      const multiSelect = (
        id: string,
        label: string,
        key: ListKey,
        offered: Array<{ value: string; label: string }>,
        hint?: string,
      ) => {
        // A selection that leaves the facet list must STAY VISIBLE. Facets are
        // range-scoped, so moving the date range can drop an actor or action the
        // operator already picked -- and the filter is still applied to both the
        // coverage query and the download. Rendering only the offered options would
        // show a WIDER scope than the export actually uses, on the one page whose
        // whole purpose is telling the operator the true scope before they download.
        const offeredValues = new Set(offered.map((o) => o.value));
        const stale = filters[key]
          .filter((v) => !offeredValues.has(v))
          .map((v) => ({ value: v, label: `${v} — no longer in this range` }));
        const options = [...offered, ...stale];

        return e(
          'div',
          { className: 'flex flex-col gap-1', key: id },
          e('label', { htmlFor: id, className: 'text-sm font-medium' }, label),
          e(
            'select',
            {
              id,
              multiple: true,
              size: 5,
              value: filters[key],
              onChange: setList(key),
              className: 'rounded border px-2 py-1 text-sm',
            },
            options.map((o) => e('option', { key: o.value, value: o.value }, o.label)),
          ),
          hint ? e('p', { className: 'text-xs text-gray-500' }, hint) : null,
          stale.length > 0
            ? e(
                'p',
                { className: 'text-xs text-amber-700', 'data-stale-filter': key },
                `${stale.length} selected value(s) are no longer offered in this range, `
                  + 'but are still applied to this export.',
              )
            : null,
        );
      };

      const coverageRow = (f: CoverageFamily) =>
        e(
          'tbody',
          { key: f.key, className: 'border-b align-top' },
          e(
            'tr',
            null,
            e(
              'td',
              { className: 'py-2 pr-4' },
              e('span', { className: 'font-medium' }, f.label),
              f.crossCut
                ? e(
                    'span',
                    { className: 'block text-xs text-amber-700' },
                    'cross-cutting — not additive with the rows above',
                  )
                : null,
            ),
            e('td', { className: 'py-2 pr-4 whitespace-nowrap' }, f.citation),
            e('td', { className: 'py-2 pr-4 text-right tabular-nums' }, String(f.count)),
            e(
              'td',
              { className: 'py-2', 'data-coverage-state': f.state },
              sentenceFor(f.state),
            ),
          ),
          f.caveat
            ? e(
                'tr',
                null,
                e('td', null, null),
                e(
                  'td',
                  { colSpan: 3, className: 'pb-2 text-xs text-gray-600' },
                  f.caveat,
                ),
              )
            : null,
        );

      return e(
        'div',
        { className: 'flex flex-col gap-8 p-6' },

        e('h1', { className: 'text-xl font-semibold' }, 'Compliance Export'),
        e(
          'p',
          { className: 'max-w-3xl text-sm text-gray-600' },
          'Builds a scoped evidence package from the audit log, organised into FTC '
            + 'Safeguards Rule §314.4 control families. Read the coverage panel before '
            + 'downloading: it states what this export will and will not evidence.',
        ),

        error
          ? e(
              'p',
              {
                'data-testid': 'vbce-error',
                role: 'alert',
                className: 'rounded border border-red-300 bg-red-50 p-3 text-sm text-red-700',
              },
              error,
            )
          : null,

        // ── Scope ────────────────────────────────────────────────────────────
        e(
          'section',
          { className: 'flex flex-col gap-4' },
          e('h2', { className: 'text-lg font-semibold' }, 'Scope'),
          e(
            'div',
            { className: 'flex flex-wrap gap-4' },
            e(
              'div',
              { className: 'flex flex-col gap-1' },
              e('label', { htmlFor: 'vbce-from', className: 'text-sm font-medium' }, 'From'),
              e('input', {
                id: 'vbce-from',
                type: 'date',
                value: filters.from,
                onChange: setDate('from'),
                className: 'rounded border px-2 py-1 text-sm',
              }),
            ),
            e(
              'div',
              { className: 'flex flex-col gap-1' },
              e('label', { htmlFor: 'vbce-to', className: 'text-sm font-medium' }, 'To'),
              e('input', {
                id: 'vbce-to',
                type: 'date',
                value: filters.to,
                onChange: setDate('to'),
                className: 'rounded border px-2 py-1 text-sm',
              }),
            ),
          ),
          e(
            'div',
            { className: 'grid gap-4 md:grid-cols-4' },
            multiSelect(
              'vbce-actor',
              'Actor',
              'actorId',
              (facets?.actorIds ?? []).map((v) => ({ value: v, label: v })),
            ),
            multiSelect(
              'vbce-action',
              'Action',
              'action',
              (facets?.actions ?? []).map((v) => ({ value: v, label: v })),
            ),
            multiSelect(
              'vbce-resource-type',
              'Resource type',
              'resourceType',
              (facets?.resourceTypes ?? []).map((v) => ({ value: v, label: v })),
            ),
            multiSelect(
              'vbce-family',
              'Control family',
              'family',
              (facets?.families ?? []).map((f) => ({ value: f.key, label: f.label })),
              // Seven, never nine. Access controls is a memberships snapshot and
              // activity monitoring is a derived cross-cut, so no individual row
              // belongs to either and the API rejects both as filter values.
              'Only row-level families can narrow an export. Access controls and '
                + 'activity monitoring are always reported and cannot be filtered on.',
            ),
          ),
          e(
            'div',
            { className: 'flex max-w-xl flex-col gap-1' },
            e(
              'label',
              { htmlFor: 'vbce-matter', className: 'text-sm font-medium' },
              'Matter / purpose',
            ),
            e('input', {
              id: 'vbce-matter',
              type: 'text',
              required: true,
              value: matter,
              maxLength: 255,
              placeholder: 'e.g. FTC annual review',
              onChange: (ev: any) => setMatter(String((ev.target as HTMLInputElement).value)),
              className: 'rounded border px-2 py-1 text-sm',
            }),
            e(
              'p',
              { className: 'text-xs text-gray-600' },
              'Required. Recorded on the run ledger for chain of custody, and written '
                + 'into the artifact header, so every extract is answerable to who pulled '
                + 'it and why. Minimum three characters.',
            ),
          ),

          // Rendered ONLY when the caller actually holds
          // vb-compliance-export.values.include.rooftop. Not hidden with CSS and not
          // disabled: an unentitled operator is never shown a control whose only
          // outcome would be a 403.
          coverage?.canIncludeValues
            ? e(
                'div',
                { className: 'flex max-w-xl flex-col gap-1' },
                e(
                  'div',
                  { className: 'flex items-center gap-2' },
                  e('input', {
                    id: 'vbce-values',
                    type: 'checkbox',
                    checked: includeValues,
                    onChange: (ev: any) => setIncludeValues(Boolean((ev.target as HTMLInputElement).checked)),
                  }),
                  e(
                    'label',
                    { htmlFor: 'vbce-values', className: 'text-sm font-medium' },
                    'Include raw values',
                  ),
                ),
                e(
                  'p',
                  { className: 'text-xs text-red-700' },
                  'Warning: this turns the download into a PII extract. Old and new field '
                    + 'values are written unredacted, so the artifact may carry personal data '
                    + 'from every audited record in range. The choice is recorded on the run '
                    + 'ledger.',
                ),
              )
            : null,
        ),

        // ── Coverage ─────────────────────────────────────────────────────────
        e(
          'section',
          { className: 'flex flex-col gap-3' },
          e('h2', { className: 'text-lg font-semibold' }, 'Coverage of this export'),
          e(
            'p',
            { className: 'max-w-3xl text-sm text-gray-600' },
            'Live for the scope above. Counts are deliberately not totalled: some rows '
              + 'summarise the others and one counts people rather than events, so a '
              + 'column sum would be a number that means nothing.',
          ),
          coverage
            ? e(
                'table',
                { className: 'w-full text-left text-sm' },
                e(
                  'thead',
                  null,
                  e(
                    'tr',
                    { className: 'border-b text-xs uppercase text-gray-500' },
                    e('th', { className: 'py-1 pr-4' }, 'Control family'),
                    e('th', { className: 'py-1 pr-4' }, 'Citation'),
                    e('th', { className: 'py-1 pr-4 text-right' }, 'Count'),
                    e('th', { className: 'py-1' }, 'Reading'),
                  ),
                ),
                (coverage.families ?? []).map(coverageRow),
              )
            : e('p', { className: 'text-sm text-gray-500' }, 'Loading coverage…'),

          e('h3', { className: 'mt-4 text-base font-semibold' }, 'Not evidenceable from platform data'),
          e(
            'ul',
            { className: 'list-disc pl-5 text-sm' },
            (coverage?.notEvidenceable ?? []).map((n) =>
              e(
                'li',
                { key: n.citation + n.subject },
                e('span', { className: 'font-medium' }, `${n.citation} ${n.subject}`),
                e('span', { className: 'block text-gray-600' }, n.reason),
              ),
            ),
          ),

          e('h3', { className: 'mt-4 text-base font-semibold' }, 'Declared platform gaps'),
          e(
            'ul',
            { className: 'list-disc pl-5 text-sm text-gray-700' },
            (coverage?.platformGaps ?? []).map((g, i) => e('li', { key: i }, g)),
          ),
        ),

        // ── Downloads ────────────────────────────────────────────────────────
        //
        // Plain anchors, never the axios kit: these routes stream an attachment and
        // carry no {traceId,data,status} envelope for apiGet to unwrap.
        e(
          'section',
          { className: 'flex flex-col gap-3' },
          e('h2', { className: 'text-lg font-semibold' }, 'Download'),
          !matterOk
            ? e(
                'p',
                { className: 'text-sm text-gray-600' },
                'Enter a matter / purpose of at least three characters to enable the downloads.',
              )
            : null,
          e(
            'div',
            { className: 'flex flex-wrap items-start gap-6' },
            e(
              'div',
              { className: 'flex flex-col gap-1' },
              matterOk
                ? e(
                    'a',
                    {
                      href: `${API_BASE}/export.json?${downloadQuery}`,
                      download: '',
                      className: 'rounded bg-blue-600 px-3 py-2 text-sm text-white',
                    },
                    'Download JSON bundle',
                  )
                : e(
                    'button',
                    { type: 'button', disabled: true, className: 'rounded bg-gray-300 px-3 py-2 text-sm' },
                    'Download JSON bundle',
                  ),
              e(
                'p',
                { className: 'max-w-sm text-xs text-gray-600' },
                'The artifact of record: events, the coverage section, the memberships '
                  + 'roster and the attestation header.',
              ),
            ),
            e(
              'div',
              { className: 'flex flex-col gap-1' },
              matterOk
                ? e(
                    'a',
                    {
                      href: `${API_BASE}/export.csv?${downloadQuery}`,
                      download: '',
                      className: 'rounded border px-3 py-2 text-sm',
                    },
                    'Download CSV',
                  )
                : e(
                    'button',
                    { type: 'button', disabled: true, className: 'rounded border px-3 py-2 text-sm text-gray-500' },
                    'Download CSV',
                  ),
              // Stated HERE because it cannot be stated in the file. A leading '#'
              // comment line would offset every column in a spreadsheet, so the UI
              // and the README are the only places this omission is visible.
              e(
                'p',
                { 'data-testid': 'csv-omission-note', className: 'max-w-sm text-xs text-amber-700' },
                'Convenience extract only — this is NOT the artifact of record. The CSV '
                  + 'contains events only: it carries neither the coverage section nor the '
                  + 'memberships roster, and nothing inside the file says so, because a '
                  + 'comment line would offset every column in a spreadsheet. Send the JSON '
                  + 'bundle to a regulator.',
              ),
            ),
          ),
        ),

        // ── Run history ──────────────────────────────────────────────────────
        e(
          'section',
          { className: 'flex flex-col gap-3' },
          e(
            'div',
            { className: 'flex items-center gap-3' },
            e('h2', { className: 'text-lg font-semibold' }, 'Run history'),
            e(
              'button',
              {
                type: 'button',
                onClick: loadRuns,
                className: 'rounded border px-2 py-1 text-xs',
              },
              'Refresh run history',
            ),
          ),
          e(
            'p',
            { className: 'text-sm text-gray-600' },
            'The chain-of-custody ledger. A row is filed when a download begins; refresh '
              + 'after downloading to see it.',
          ),
          e(
            'table',
            { className: 'w-full text-left text-sm' },
            e(
              'thead',
              null,
              e(
                'tr',
                { className: 'border-b text-xs uppercase text-gray-500' },
                e('th', { className: 'py-1 pr-4' }, 'Matter'),
                e('th', { className: 'py-1 pr-4' }, 'Actor'),
                e('th', { className: 'py-1 pr-4' }, 'When'),
                e('th', { className: 'py-1 pr-4' }, 'Format'),
                e('th', { className: 'py-1 pr-4 text-right' }, 'Rows'),
                e('th', { className: 'py-1 pr-4' }, 'Values'),
                e('th', { className: 'py-1 pr-4' }, 'Digest'),
                e('th', { className: 'py-1' }, 'Status'),
              ),
            ),
            e(
              'tbody',
              null,
              (runs ?? []).map((r) =>
                e(
                  'tr',
                  { key: r.id, className: 'border-b' },
                  e('td', { className: 'py-2 pr-4' }, r.matter),
                  e('td', { className: 'py-2 pr-4 font-mono text-xs' }, r.actorId ?? '—'),
                  e(
                    'td',
                    { className: 'py-2 pr-4 whitespace-nowrap' },
                    r.createdAt ? new Date(r.createdAt).toLocaleString() : '—',
                  ),
                  e('td', { className: 'py-2 pr-4 uppercase' }, r.format),
                  e(
                    'td',
                    { className: 'py-2 pr-4 text-right tabular-nums' },
                    r.rowCount === null || r.rowCount === undefined ? '—' : String(r.rowCount),
                  ),
                  e(
                    'td',
                    { className: r.valuesIncluded ? 'py-2 pr-4 text-red-700' : 'py-2 pr-4' },
                    r.valuesIncluded ? 'raw values' : 'redacted',
                  ),
                  e(
                    'td',
                    {
                      className: 'py-2 pr-4 font-mono text-xs',
                      'data-testid': `run-digest-${r.id}`,
                      title: r.sha256 ?? undefined,
                    },
                    // Null on anything but a completed run — that is the signal the
                    // artifact on the far end is incomplete and must not be relied on.
                    r.sha256 ? `${r.sha256.slice(0, 12)}…` : 'no digest',
                  ),
                  e('td', { className: 'py-2' }, r.status),
                ),
              ),
            ),
          ),
          runs !== null && runs.length === 0
            ? e('p', { className: 'text-sm text-gray-500' }, 'No exports have been taken yet.')
            : null,
        ),
      );
    }

    const root = ReactDOM.createRoot(el);
    root.render(React.createElement(App));

    return () => root.unmount();
  },
};

export default plugin;
