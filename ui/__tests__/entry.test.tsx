// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';

// The vendored kit builds its client with axios.create() and reads the {traceId,data,status}
// envelope off response.data. Mock axios so createApiClient('/api/v1/recall') returns a stub
// whose .get resolves enveloped payloads — no real network, session-authed shape preserved.
const envelope = (data: unknown) => ({ data: { traceId: 't-1', status: 'success', data } });

// Flipped by the assign-customer POST so the follow-up /matches fetch shows m3 as assigned —
// lets a test prove the list re-fetches after a successful assign.
let matchesAssigned = false;

// Assign-customer mutation stub (module scope so tests can inspect/clear it, mirroring `get`).
const post = vi.fn(async (path: string, _body: unknown) => {
  if (/^\/matches\/.+\/customer$/.test(path)) {
    matchesAssigned = true;
    return envelope({ ok: true });
  }
  return envelope({});
});

const get = vi.fn(async (path: string) => {
  if (path.startsWith('/matches'))
    return envelope({
      matches: [
        // PII authorized by the server: email + phone keys present on the customer object.
        {
          id: 'm1', vin: '1HGCV1F34LA999888', make: 'Honda', model: 'Civic', model_year: '2021', severity: 'high',
          customer: { display_name: 'Jane Doe', email: 'jane@example.com', phone: '555-0100' },
          inventoryVehicle: { id: 'inv-1', stock_number: 'A100' },
          links: [{ relation: 'affects', target_type: 'inventory.vehicle', target_id: 'inv-1' }],
        },
        // PII NOT authorized: display_name only, no email/phone keys → nothing to render.
        {
          id: 'm2', vin: '1HGCV1F34LA222222', make: 'Toyota', model: 'Camry', model_year: '2020', severity: 'medium',
          customer: { display_name: 'No PII Person' },
          inventoryVehicle: null, links: [],
        },
        // No customer yet, but an `affects` link → "Linked vehicle" indicator via the link path.
        matchesAssigned
          ? {
              id: 'm3', vin: '1HGCV1F34LA333333', make: 'Ford', model: 'F-150', model_year: '2019', severity: 'low',
              customer: { display_name: 'Assigned Customer' }, inventoryVehicle: null,
              links: [{ relation: 'affects', target_type: 'inventory.vehicle', target_id: 'inv-9' }],
            }
          : {
              id: 'm3', vin: '1HGCV1F34LA333333', make: 'Ford', model: 'F-150', model_year: '2019', severity: 'low',
              customer: null, inventoryVehicle: null,
              links: [{ relation: 'affects', target_type: 'inventory.vehicle', target_id: 'inv-9' }],
            },
      ],
    });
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
  const client = { get, post, delete: vi.fn() };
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
  post.mockClear();
  matchesAssigned = false;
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

  it('navigates to the Matches list and renders match rows with VIN + customer display_name', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-warranty-recall', route: '' });

    const btn = await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Matches'));
    (btn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => el.querySelector('[data-testid="recall-match-row"]'));
    expect(el.querySelector('[data-testid="recall-matches"]')).not.toBeNull();
    expect(el.textContent).toContain('1HGCV1F34LA999888');
    expect(el.textContent).toContain('Jane Doe');
    // m3 has customer: null → the "No customer" placeholder renders.
    expect(el.textContent).toContain('No customer');
    cleanup?.();
  });

  it('shows PII (email/phone) only when those keys are present on the customer object', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-warranty-recall', route: '' });

    const btn = await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Matches'));
    (btn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => el.querySelector('[data-testid="recall-match-row"]'));

    // m1 was returned WITH email/phone keys → they render.
    expect(el.textContent).toContain('jane@example.com');
    expect(el.textContent).toContain('555-0100');

    // m2 ("No PII Person") had no email/phone keys → nothing PII-ish leaks into its row.
    const rows = Array.from(el.querySelectorAll('[data-testid="recall-match-row"]'));
    const m2Row = rows.find((r) => r.textContent?.includes('No PII Person'))!;
    expect(m2Row).toBeTruthy();
    expect(m2Row.textContent).not.toContain('@');
    cleanup?.();
  });

  it('shows a Linked vehicle indicator when a row has an inventoryVehicle or an affects link', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-warranty-recall', route: '' });

    const btn = await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Matches'));
    (btn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => el.querySelector('[data-testid="recall-match-row"]'));
    const rows = Array.from(el.querySelectorAll('[data-testid="recall-match-row"]'));

    // m1 (inventoryVehicle) and m3 (affects link) are linked; m2 (neither) is not.
    const linked = rows.filter((r) => r.textContent?.includes('Linked vehicle'));
    expect(linked.length).toBe(2);
    const m2Row = rows.find((r) => r.textContent?.includes('No PII Person'))!;
    expect(m2Row.textContent).not.toContain('Linked vehicle');
    cleanup?.();
  });

  it('assign-customer POSTs to /matches/{id}/customer and refreshes the list', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-warranty-recall', route: '' });

    const btn = await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Matches'));
    (btn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    // Open the assign form on the customer-less m3 row.
    await waitFor(() => el.querySelector('[data-testid="recall-match-row"]'));
    const rows = Array.from(el.querySelectorAll('[data-testid="recall-match-row"]'));
    const m3Row = rows.find((r) => r.textContent?.includes('No customer'))!;
    const assignBtn = Array.from(m3Row.querySelectorAll('button')).find((b) => b.textContent === 'Assign customer')!;
    assignBtn.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    // Fill the name field then submit.
    const nameInput = await waitFor(() => el.querySelector('[data-testid="recall-assign-name"]') as HTMLInputElement | null);
    const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value')!.set!;
    setter.call(nameInput, 'Assigned Customer');
    nameInput.dispatchEvent(new window.Event('input', { bubbles: true }));

    const saveBtn = await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Save'));
    (saveBtn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    // POST hit the assign route with the entered name mapped to the server's display_name field…
    await waitFor(() => (post.mock.calls.length > 0 ? true : null));
    expect(post).toHaveBeenCalledWith('/matches/m3/customer', expect.objectContaining({ display_name: 'Assigned Customer' }));

    // …and the list re-fetched, now showing the assigned customer on m3.
    await waitFor(() => (el.textContent?.includes('Assigned Customer') ? true : null));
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
