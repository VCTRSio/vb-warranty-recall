// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';

// The vendored kit builds its client with axios.create() and reads the {traceId,data,status}
// envelope off response.data. Mock axios so createApiClient('/api/v1/recall') returns a stub
// whose .get resolves enveloped payloads — no real network, session-authed shape preserved.
const envelope = (data: unknown) => ({ data: { traceId: 't-1', status: 'success', data } });

const get = vi.fn(async (path: string) => {
  if (path === '/overview')
    return envelope({
      stats: {
        openRecalls: { high: 2, medium: 1, low: 0, total: 3 },
        claims: { total: 4, stalled: 1 },
        activeCampaigns: 2,
      },
      highSeverityMatches: [
        { id: 'm1', vin: '1HGCV1F34LA999888', make: 'Honda', model: 'Civic', model_year: '2021', component: 'AIR BAGS', severity: 'high', status: 'identified' },
      ],
      activeCampaigns: [
        { id: 'cp1', campaign_number: '21V001000', manufacturer: 'Honda', component: 'AIR BAGS', severity: 'high', open_match_count: 3 },
      ],
    });
  if (path.startsWith('/campaigns'))
    return envelope({
      campaigns: [
        { id: 'cp1', campaign_number: '21V001000', manufacturer: 'Honda', component: 'AIR BAGS', severity: 'high', affected_vehicle_count: 5, open_match_count: 3, is_active: true },
      ],
      stats: { high: 1, medium: 0, low: 0 },
    });
  if (path.startsWith('/claims'))
    return envelope({
      claims: [
        { id: 'cl1', vin: '1HGCV1F34LA111111', claim_number: 'WC-1', manufacturer: 'Honda', component: 'Airbag', status: 'submitted', is_stalled: false, amount: '999.99' },
      ],
    });
  if (path.startsWith('/lookup/vin'))
    return envelope({
      vehicle: { vin: '1HGCV1F34LA999888', make: 'HONDA', model: 'Civic', modelYear: '2021', vehicleType: 'TRUCK', bodyClass: 'Pickup' },
      inventoryVehicle: null,
      recalls: [{ NHTSACampaignNumber: '21V001000', Component: 'AIR BAGS', Consequence: 'may rupture', severity: 'high' }],
    });
  return envelope({});
});

vi.mock('axios', () => {
  const client = { get, post: vi.fn(), delete: vi.fn() };
  return { default: { create: () => client } };
});

// Import AFTER the mock is registered so the vendored kit picks up the stub.
const plugin = (await import('../entry')).default;

const host = {
  React,
  ReactDOM: ReactDOMClient,
  // The real host singletons forward arbitrary props (className/style/data-*) to the
  // underlying element, so these stubs spread `...rest` to preserve data-testid on Cards.
  ui: {
    Card: ({ children, ...rest }: any) => React.createElement('div', rest, children),
    CardHeader: ({ children, ...rest }: any) => React.createElement('div', rest, children),
    CardContent: ({ children, ...rest }: any) => React.createElement('div', rest, children),
    CardTitle: ({ children, ...rest }: any) => React.createElement('div', rest, children),
    Badge: ({ children, ...rest }: any) => React.createElement('span', rest, children),
    Button: ({ children, ...rest }: any) => React.createElement('button', rest, children),
  },
};

const flush = () => new Promise((r) => setTimeout(r, 0));

async function waitFor<T>(check: () => T | null | undefined, tries = 50): Promise<T> {
  for (let i = 0; i < tries; i++) {
    const v = check();
    if (v) return v;
    await flush();
  }
  throw new Error('waitFor: condition never met');
}

beforeEach(() => {
  get.mockClear();
});

describe('vb-warranty-recall esm entry', () => {
  it('exports a mount function that renders and returns cleanup', async () => {
    const el = document.createElement('div');
    expect(typeof plugin.mount).toBe('function');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-warranty-recall', route: '' });
    await flush();
    expect(typeof cleanup).toBe('function');
    cleanup?.();
  });

  it('renders the overview with stats + a high-severity row from the mocked /overview envelope', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-warranty-recall', route: '' });

    await waitFor(() => (el.textContent?.includes('High Severity') ? true : null));
    expect(el.querySelector('[data-testid="recall-overview"]')).not.toBeNull();
    expect(el.textContent).toContain('Recall & Warranty Intelligence');
    expect(el.querySelector('[data-testid="recall-high-row"]')).not.toBeNull();
    expect(el.textContent).toContain('1HGCV1F34LA999888');
    cleanup?.();
  });

  it('navigates to the Campaigns list and renders a campaign row', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-warranty-recall', route: '' });

    const btn = await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Campaigns'));
    (btn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => el.querySelector('[data-testid="recall-campaign-row"]'));
    expect(el.querySelector('[data-testid="recall-campaigns"]')).not.toBeNull();
    expect(el.textContent).toContain('Campaign #21V001000');
    cleanup?.();
  });

  it('navigates to the Claims list and renders a claim row', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-warranty-recall', route: '' });

    const btn = await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Claims'));
    (btn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => el.querySelector('[data-testid="recall-claim-row"]'));
    expect(el.querySelector('[data-testid="recall-claims"]')).not.toBeNull();
    expect(el.textContent).toContain('1HGCV1F34LA111111');
    cleanup?.();
  });

  it('cleanup unmounts the tree', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-warranty-recall', route: '' });
    await waitFor(() => (el.textContent?.includes('Recall & Warranty Intelligence') ? true : null));
    cleanup?.();
    await flush();
    expect(el.textContent).toBe('');
  });
});
