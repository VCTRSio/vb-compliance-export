// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';
import { screen, fireEvent, act } from '@testing-library/react';

// React 19 wants this flag before act() is used, otherwise every flush logs
// "the current testing environment is not configured to support act".
(globalThis as Record<string, unknown>).IS_REACT_ACT_ENVIRONMENT = true;

// The vendored kit builds its client with axios.create() and reads the
// {traceId,data,status} envelope off response.data. Mock axios so
// createApiClient() returns a stub whose .get resolves enveloped payloads —
// no real network, session-authed shape preserved.
//
// vi.hoisted() is load-bearing: the factory below is hoisted above every import,
// so it may not close over an ordinary top-level binding. The hoisted box is the
// one thing both the factory and the tests can reach.
const stub = vi.hoisted(() => ({
  filters: {} as Record<string, unknown>,
  coverage: {} as Record<string, unknown>,
  runs: {} as Record<string, unknown>,
  /** every path apiGet asked for, so a re-fetch can be asserted */
  calls: [] as string[],
  /** when set, every GET answers with the canonical error envelope */
  fail: false,
}));

vi.mock('axios', () => ({
  default: {
    create: () => ({
      get: (path: string) => {
        stub.calls.push(path);

        if (stub.fail) {
          return Promise.resolve({
            data: { traceId: 't-1', status: 'error', data: null, error: 'No active tenant scope.' },
          });
        }

        const data = path.startsWith('/filters')
          ? stub.filters
          : path.startsWith('/coverage')
            ? stub.coverage
            : path.startsWith('/runs')
              ? stub.runs
              : {};

        return Promise.resolve({ data: { traceId: 't-1', status: 'success', data } });
      },
      post: vi.fn(),
      put: vi.fn(),
      delete: vi.fn(),
    }),
  },
}));

import plugin from '../entry';

function mockFilters(overrides: Record<string, unknown> = {}): void {
  stub.filters = { actions: [], resourceTypes: [], actorIds: [], families: [], ...overrides };
}

function mockCoverage(overrides: Record<string, unknown> = {}): void {
  stub.coverage = {
    families: [],
    notEvidenceable: [],
    platformGaps: [],
    canIncludeValues: false,
    ...overrides,
  };
}

function mockRuns(runs: unknown[] = []): void {
  stub.runs = { runs };
}

let el: HTMLElement | null = null;
let unmount: (() => void) | void;

async function mountPlugin(): Promise<void> {
  el = document.createElement('div');
  document.body.appendChild(el);

  await act(async () => {
    unmount = plugin.mount(el as HTMLElement, {
      React,
      ReactDOM: ReactDOMClient,
      ui: {},
    }, {});
  });
}

beforeEach(() => {
  mockFilters();
  mockCoverage();
  mockRuns();
  stub.calls = [];
  stub.fail = false;
});

afterEach(() => {
  act(() => {
    unmount?.();
  });
  unmount = undefined;
  el?.remove();
  el = null;
});

describe('vb-compliance-export ESM mount contract', () => {
  it('exports a default object with a mount function', () => {
    expect(typeof plugin.mount).toBe('function');
  });

  it('mounts into a host element and returns an unmount function', async () => {
    await mountPlugin();

    expect(typeof unmount).toBe('function');
  });
});

describe('raw-values gating', () => {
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

  it('carries values=1 into the download links only once the box is ticked', async () => {
    mockCoverage({ canIncludeValues: true });
    await mountPlugin();

    fireEvent.change(screen.getByLabelText(/matter/i), { target: { value: 'FTC annual review' } });

    expect((screen.getByRole('link', { name: /JSON/i }) as HTMLAnchorElement).href)
      .not.toContain('values=1');

    fireEvent.click(screen.getByLabelText(/include raw values/i));

    expect((screen.getByRole('link', { name: /JSON/i }) as HTMLAnchorElement).href)
      .toContain('values=1');
  });
});

describe('the coverage panel', () => {
  it('renders each family with its state so gaps are visible before download', async () => {
    mockCoverage({
      families: [
        { key: 'change_management', label: 'Change management', citation: '§314.4(c)(7)', state: 'populated', count: 12, caveat: null, crossCut: false },
        { key: 'service_provider_oversight', label: 'Service provider oversight', citation: '§314.4(f)', state: 'source_not_installed', count: 0, caveat: null, crossCut: false },
      ],
    });
    await mountPlugin();

    expect(screen.getByText(/Change management/)).toBeTruthy();
    expect(screen.getByText(/12/)).toBeTruthy();
    // The two empty readings must be distinguishable to the human, not just the JSON.
    expect(screen.getByText(/not installed/i)).toBeTruthy();
  });

  it('gives all four states four distinct sentences', async () => {
    mockCoverage({
      families: [
        { key: 'change_management', label: 'Change management', citation: '§314.4(c)(7)', state: 'populated', count: 4, caveat: null, crossCut: false },
        { key: 'record_removal', label: 'Record removal', citation: '§314.4(c)(6)', state: 'empty_source_present', count: 0, caveat: null, crossCut: false },
        { key: 'service_provider_oversight', label: 'Service provider oversight', citation: '§314.4(f)', state: 'source_not_installed', count: 0, caveat: null, crossCut: false },
        { key: 'secure_disposal', label: 'Secure disposal', citation: '§314.4(c)(6)', state: 'excluded_by_filter', count: 0, caveat: null, crossCut: false },
      ],
    });
    await mountPlugin();

    const sentences = Array.from(document.querySelectorAll('[data-coverage-state]'))
      .map((n) => (n.textContent ?? '').trim());

    expect(sentences).toHaveLength(4);
    expect(new Set(sentences).size).toBe(4);
    expect(sentences[1]).toMatch(/no activity in range/i);
    expect(sentences[2]).toMatch(/source not installed/i);
    expect(sentences[3]).toMatch(/not covered by this export's scope/i);
  });

  it('marks a cross-cut family so a reader does not add the column up', async () => {
    mockCoverage({
      families: [
        { key: 'activity_monitoring', label: 'Activity monitoring', citation: '§314.4(c)(1)', state: 'populated', count: 9, caveat: 'Covers mutations only.', crossCut: true },
      ],
    });
    await mountPlugin();

    expect(screen.getByText(/cross-cutting/i)).toBeTruthy();
    expect(screen.getByText(/Covers mutations only\./)).toBeTruthy();
    // No column total anywhere: the counts are not all disjoint subsets of one whole.
    expect(document.querySelector('[data-coverage-total]')).toBeNull();
  });

  it('renders each family citation', async () => {
    mockCoverage({
      families: [
        { key: 'change_management', label: 'Change management', citation: '§314.4(c)(7)', state: 'populated', count: 1, caveat: null, crossCut: false },
      ],
    });
    await mountPlugin();

    expect(screen.getByText('§314.4(c)(7)')).toBeTruthy();
  });

  it('lists what the artifact cannot evidence at all', async () => {
    mockCoverage({
      notEvidenceable: [
        { citation: '§314.4(c)(5)', subject: 'Multi-factor authentication', reason: 'No authentication events are recorded.' },
      ],
    });
    await mountPlugin();

    expect(screen.getByText(/Multi-factor authentication/)).toBeTruthy();
    expect(screen.getByText(/No authentication events are recorded\./)).toBeTruthy();
  });

  it('lists the declared platform gaps', async () => {
    mockCoverage({ platformGaps: ['No authentication trail exists.'] });
    await mountPlugin();

    expect(screen.getByText(/No authentication trail exists/)).toBeTruthy();
  });

  it('re-fetches coverage when the range changes', async () => {
    await mountPlugin();
    const before = stub.calls.filter((p) => p.startsWith('/coverage')).length;

    await act(async () => {
      fireEvent.change(screen.getByLabelText(/^from$/i), { target: { value: '2026-01-01' } });
    });

    const after = stub.calls.filter((p) => p.startsWith('/coverage'));
    expect(after.length).toBeGreaterThan(before);
    expect(after[after.length - 1]).toContain('from=2026-01-01');
  });

  it('re-fetches coverage when a filter changes', async () => {
    mockFilters({ actions: ['create', 'delete'] });
    await mountPlugin();
    const before = stub.calls.filter((p) => p.startsWith('/coverage')).length;

    const select = screen.getByLabelText(/^action$/i) as HTMLSelectElement;
    (Array.from(select.options).find((o) => o.value === 'delete') as HTMLOptionElement).selected = true;

    await act(async () => {
      fireEvent.change(select);
    });

    const after = stub.calls.filter((p) => p.startsWith('/coverage'));
    expect(after.length).toBeGreaterThan(before);
    expect(after[after.length - 1]).toContain('action%5B%5D=delete');
  });
});

describe('the filter facets', () => {
  it('offers only the seven row families the API will accept', async () => {
    mockFilters({
      families: [
        { key: 'change_management', label: 'Change management', citation: '§314.4(c)(7)' },
        { key: 'secure_disposal', label: 'Secure disposal', citation: '§314.4(c)(6)' },
      ],
    });
    await mountPlugin();

    const select = screen.getByLabelText(/control family/i) as HTMLSelectElement;
    expect(Array.from(select.options).map((o) => o.value)).toEqual([
      'change_management',
      'secure_disposal',
    ]);
    expect(Array.from(select.options).map((o) => o.value)).not.toContain('activity_monitoring');
    expect(Array.from(select.options).map((o) => o.value)).not.toContain('access_controls');
  });
});

describe('the downloads', () => {
  it('builds download links carrying the filters and the matter label', async () => {
    mockCoverage({ canIncludeValues: false });
    await mountPlugin();

    fireEvent.change(screen.getByLabelText(/matter/i), { target: { value: 'FTC annual review' } });

    const json = screen.getByRole('link', { name: /JSON/i }) as HTMLAnchorElement;
    expect(json.href).toContain('/api/v1/vb-compliance-export/export.json');
    expect(json.href).toContain('matter=FTC+annual+review');
    expect(json.href).toContain('from=');
    expect(json.href).toContain('to=');
    expect(json.hasAttribute('download')).toBe(true);

    const csv = screen.getByRole('link', { name: /CSV/i }) as HTMLAnchorElement;
    expect(csv.href).toContain('/api/v1/vb-compliance-export/export.csv');
    expect(csv.href).toContain('matter=FTC+annual+review');
  });

  it('carries the whole active filter set into the link, not just the range', async () => {
    mockFilters({ actions: ['create', 'delete'] });
    await mountPlugin();

    const select = screen.getByLabelText(/^action$/i) as HTMLSelectElement;
    (Array.from(select.options).find((o) => o.value === 'delete') as HTMLOptionElement).selected = true;
    await act(async () => {
      fireEvent.change(select);
    });

    fireEvent.change(screen.getByLabelText(/matter/i), { target: { value: 'FTC annual review' } });

    const json = screen.getByRole('link', { name: /JSON/i }) as HTMLAnchorElement;
    expect(json.href).toContain('action%5B%5D=delete');
    expect(json.href).toContain('matter=FTC+annual+review');
  });

  it('disables the downloads until a matter label is supplied', async () => {
    mockCoverage({});
    await mountPlugin();

    expect((screen.getByRole('button', { name: /JSON/i }) as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByRole('button', { name: /CSV/i }) as HTMLButtonElement).disabled).toBe(true);
    expect(screen.queryByRole('link', { name: /JSON/i })).toBeNull();
  });

  it('still refuses a matter of only whitespace', async () => {
    await mountPlugin();

    fireEvent.change(screen.getByLabelText(/matter/i), { target: { value: '   ' } });

    expect((screen.getByRole('button', { name: /JSON/i }) as HTMLButtonElement).disabled).toBe(true);
  });

  it('says beside the CSV that it is events only and not the artifact of record', async () => {
    await mountPlugin();

    const note = screen.getByTestId('csv-omission-note').textContent ?? '';
    expect(note).toMatch(/events only/i);
    expect(note).toMatch(/coverage/i);
    expect(note).toMatch(/roster/i);
  });

  it('explains that the matter is recorded for chain of custody', async () => {
    await mountPlugin();

    expect(screen.getByText(/chain of custody/i)).toBeTruthy();
  });
});

describe('the run history', () => {
  it('renders the ledger rows', async () => {
    mockRuns([
      {
        id: 'r-1',
        matter: 'FTC annual review',
        actorId: '11111111-1111-1111-1111-111111111111',
        format: 'json',
        valuesIncluded: true,
        rowCount: 42,
        sha256: 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789',
        status: 'complete',
        filters: {},
        createdAt: '2026-08-19T12:00:00+00:00',
      },
    ]);
    await mountPlugin();

    expect(screen.getByText('FTC annual review')).toBeTruthy();
    expect(screen.getByText('42')).toBeTruthy();
    expect(screen.getByText('complete')).toBeTruthy();
    // Truncated, never the whole digest.
    const digest = screen.getByTestId('run-digest-r-1').textContent ?? '';
    expect(digest).toContain('abcdef0123');
    expect(digest.length).toBeLessThan(40);
  });

  it('says so when a run carries no digest', async () => {
    mockRuns([
      {
        id: 'r-2',
        matter: 'Interrupted pull',
        actorId: null,
        format: 'csv',
        valuesIncluded: false,
        rowCount: null,
        sha256: null,
        status: 'running',
        filters: {},
        createdAt: '2026-08-19T12:00:00+00:00',
      },
    ]);
    await mountPlugin();

    expect(screen.getByTestId('run-digest-r-2').textContent).toMatch(/no digest/i);
  });
});

describe('failure reporting', () => {
  it('surfaces an API error instead of rendering an empty coverage panel silently', async () => {
    stub.fail = true;
    await mountPlugin();

    // An empty coverage panel must never be mistaken for "this export has no gaps".
    expect(screen.getByTestId('vbce-error').textContent).toMatch(/tenant scope/i);
  });
});

it('keeps a selected filter visible after it leaves the facet list', async () => {
  // Facets are range-scoped, so moving the range can drop an action the operator
  // already picked -- while the filter is still applied to the coverage query AND the
  // download. Rendering only the offered options would show a WIDER scope than the
  // export actually uses, on the one page whose purpose is telling the operator the
  // true scope before they download.
  mockFilters({ actions: ['delete', 'create'] });
  await mountPlugin();

  const select = screen.getByLabelText(/^action$/i) as HTMLSelectElement;
  (Array.from(select.options).find((o) => o.value === 'delete') as HTMLOptionElement).selected = true;
  await act(async () => {
    fireEvent.change(select);
  });

  // The next facet payload no longer offers 'delete'.
  mockFilters({ actions: ['create'] });
  const from = screen.getByLabelText(/^from$/i) as HTMLInputElement;
  await act(async () => {
    fireEvent.change(from, { target: { value: '2026-02-01' } });
  });

  const after = screen.getByLabelText(/^action$/i) as HTMLSelectElement;
  const values = Array.from(after.options).map((o) => o.value);

  expect(values).toContain('delete');
  expect(document.querySelector('[data-stale-filter="action"]')).not.toBeNull();
});
