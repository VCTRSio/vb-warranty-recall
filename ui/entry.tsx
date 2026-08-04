// ESM single-bundle UI for the extracted vb-warranty-recall plugin.
//
// Runtime model: React / ReactDOM / the host UI kit are injected via `host` at mount — this file
// NEVER `import`s react. The only things bundled into dist/entry.js are this code, the vendored
// @vctrs/plugin-ui client kit, and axios (pulled in by the kit). All chrome (DashboardLayout /
// PageContainer / Head) is dropped; the host provides it.
//
// Data layer: the vendored kit at ./plugin-ui/client.ts. `apiGet` unwraps the canonical
// {traceId,data,status} envelope; mutations use the axios instance directly so axios
// auto-attaches X-XSRF-TOKEN from the session cookie.
import { apiGet, createApiClient, ApiClientError } from './plugin-ui/client';

type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};

// Internal navigation state (no URL router — list ↔ form ↔ lookup is component state).
type View =
  | { name: 'overview' }
  | { name: 'campaigns' }
  | { name: 'claims' }
  | { name: 'claimNew' }
  | { name: 'matches' }
  | { name: 'lookup' };

// One session-cookie-authed client for the whole plugin surface.
const api = createApiClient('/api/v1/recall');

const CLAIM_STATUSES = ['submitted', 'pending', 'approved', 'denied', 'reopened', 'paid'];

function severityVariant(s: string): string {
  if (s === 'high') return 'destructive';
  if (s === 'medium') return 'secondary';
  return 'outline';
}

function claimStatusVariant(s: string): string {
  if (s === 'approved' || s === 'paid') return 'default';
  if (s === 'denied') return 'destructive';
  if (s === 'submitted' || s === 'pending') return 'secondary';
  return 'outline';
}

const plugin: PluginModule = {
  mount(el, host, _props) {
    const R = host.React;
    const { Card, CardHeader, CardContent, CardTitle, Badge, Button } = host.ui;
    const root = host.ReactDOM.createRoot(el);

    // ── Inline SVG icons (self-bundled; no icon package) ─────────────────────────
    function IconShield() {
      return R.createElement(
        'svg',
        { width: 20, height: 20, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' },
        R.createElement('path', { d: 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z' }),
        R.createElement('path', { d: 'M12 8v4' }),
        R.createElement('path', { d: 'M12 16h.01' }),
      );
    }

    function IconArrowLeft() {
      return R.createElement(
        'svg',
        { width: 16, height: 16, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' },
        R.createElement('path', { d: 'M19 12H5M12 19l-7-7 7-7' }),
      );
    }

    // ── Tiny query hook: apiGet over host.React ──────────────────────────────────
    function useQuery<T>(path: string | null, deps: any[] = []) {
      const [data, setData] = R.useState<T | null>(null);
      const [error, setError] = R.useState<string | null>(null);
      const [loading, setLoading] = R.useState<boolean>(path !== null);

      R.useEffect(() => {
        if (path === null) {
          setLoading(false);
          return;
        }
        let alive = true;
        setLoading(true);
        apiGet<T>(path, api)
          .then((d) => {
            if (alive) {
              setData(d);
              setError(null);
            }
          })
          .catch((e) => alive && setError(e instanceof ApiClientError ? e.message : String(e)))
          .finally(() => alive && setLoading(false));
        return () => {
          alive = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
      }, [path, ...deps]);

      return { data, error, loading };
    }

    // ── Shared presentational bits ───────────────────────────────────────────────
    function PageHeader({ title, description, actions }: { title: string; description?: string; actions?: any }) {
      return R.createElement(
        'div',
        { style: { display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 16, flexWrap: 'wrap' } },
        R.createElement(
          'div',
          null,
          R.createElement(
            'div',
            { style: { display: 'flex', alignItems: 'center', gap: 8 } },
            R.createElement(IconShield, null),
            R.createElement('h1', { style: { fontSize: 24, fontWeight: 600, letterSpacing: '-0.01em' } }, title),
          ),
          description && R.createElement('p', { style: { fontSize: 14, opacity: 0.7, marginTop: 4 } }, description),
        ),
        actions && R.createElement('div', { style: { display: 'flex', gap: 8, flexWrap: 'wrap' } }, actions),
      );
    }

    function ErrorBanner({ error }: { error: string | null }) {
      if (!error) return null;
      return R.createElement('div', { 'data-testid': 'recall-error', style: { color: 'crimson', fontSize: 14, padding: '8px 0' } }, error);
    }

    function Loading() {
      return R.createElement('div', { style: { padding: 32, textAlign: 'center', fontSize: 14, opacity: 0.7 } }, 'Loading…');
    }

    function Empty({ text }: { text: string }) {
      return R.createElement('div', { style: { padding: 32, textAlign: 'center', fontSize: 14, opacity: 0.7 } }, text);
    }

    function NavButton({ label, onClick }: { label: string; onClick: () => void }) {
      return R.createElement(Button, { variant: 'outline', size: 'sm', onClick }, label);
    }

    function SeverityBadge({ severity }: { severity: string }) {
      return R.createElement(Badge, { variant: severityVariant(severity), style: { textTransform: 'capitalize' } }, severity);
    }

    // ── Overview (GET /overview) — was Recall/Index ──────────────────────────────
    function Overview({ nav }: { nav: (v: View) => void }) {
      const { data, error, loading } = useQuery<{ stats: any; highSeverityMatches: any[]; activeCampaigns: any[] }>('/overview');
      const stats = data?.stats;
      const highMatches = data?.highSeverityMatches ?? [];
      const campaigns = data?.activeCampaigns ?? [];

      const statCards: [string, any, string][] = stats
        ? [
            ['High Severity', stats.openRecalls?.high ?? 0, 'Requires immediate action'],
            ['Medium Severity', stats.openRecalls?.medium ?? 0, 'Monitor and schedule'],
            ['Claims Stalled', stats.claims?.stalled ?? 0, 'Needs attention'],
            ['Active Campaigns', stats.activeCampaigns ?? 0, 'Manufacturer recall campaigns'],
          ]
        : [];

      return R.createElement(
        'div',
        { 'data-testid': 'recall-overview', style: { display: 'grid', gap: 16 } },
        R.createElement(PageHeader, {
          title: 'Recall & Warranty Intelligence',
          description: 'Track open recalls, manage outreach, and monitor warranty claims across your fleet.',
          actions: [
            R.createElement(NavButton, { key: 'lk', label: 'Lookup VIN', onClick: () => nav({ name: 'lookup' }) }),
            R.createElement(NavButton, { key: 'mt', label: 'Matches', onClick: () => nav({ name: 'matches' }) }),
            R.createElement(NavButton, { key: 'cp', label: 'Campaigns', onClick: () => nav({ name: 'campaigns' }) }),
            R.createElement(NavButton, { key: 'cl', label: 'Claims', onClick: () => nav({ name: 'claims' }) }),
          ],
        }),
        R.createElement(ErrorBanner, { error }),
        loading
          ? R.createElement(Loading, null)
          : R.createElement(
              R.Fragment,
              null,
              R.createElement(
                'div',
                { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(160px,1fr))', gap: 12 } },
                statCards.map(([label, value, hint]) =>
                  R.createElement(
                    Card,
                    { key: label },
                    R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 14, fontWeight: 500, opacity: 0.7 } }, label)),
                    R.createElement(
                      CardContent,
                      null,
                      R.createElement('div', { style: { fontSize: 24, fontWeight: 700 } }, String(value ?? 0)),
                      R.createElement('p', { style: { fontSize: 12, opacity: 0.6 } }, hint),
                    ),
                  ),
                ),
              ),
              R.createElement(
                'div',
                { style: { display: 'grid', gap: 16, gridTemplateColumns: 'repeat(auto-fit,minmax(320px,1fr))' } },
                R.createElement(
                  Card,
                  null,
                  R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'High Severity Recalls')),
                  R.createElement(
                    CardContent,
                    { style: { display: 'grid', gap: 8 } },
                    highMatches.length === 0
                      ? R.createElement(Empty, { text: 'No high severity recalls' })
                      : highMatches.map((m: any) =>
                          R.createElement(
                            'div',
                            { key: m.id, 'data-testid': 'recall-high-row', style: { display: 'flex', justifyContent: 'space-between', gap: 8, borderBottom: '1px solid rgba(128,128,128,0.2)', paddingBottom: 6 } },
                            R.createElement(
                              'div',
                              null,
                              R.createElement('p', { style: { fontFamily: 'monospace', fontSize: 13 } }, m.vin),
                              R.createElement('p', { style: { fontSize: 12, opacity: 0.7 } }, [m.model_year, m.make, m.model].filter(Boolean).join(' ') + (m.component ? ` · ${m.component}` : '')),
                            ),
                            R.createElement(SeverityBadge, { severity: m.severity }),
                          ),
                        ),
                  ),
                ),
                R.createElement(
                  Card,
                  null,
                  R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Active Recall Campaigns')),
                  R.createElement(
                    CardContent,
                    { style: { display: 'grid', gap: 8 } },
                    campaigns.length === 0
                      ? R.createElement(Empty, { text: 'No active campaigns' })
                      : campaigns.map((c: any) =>
                          R.createElement(
                            'div',
                            { key: c.id, style: { display: 'flex', justifyContent: 'space-between', gap: 8, borderBottom: '1px solid rgba(128,128,128,0.2)', paddingBottom: 6 } },
                            R.createElement(
                              'div',
                              null,
                              R.createElement('p', { style: { fontWeight: 600, fontSize: 14 } }, '#' + c.campaign_number),
                              R.createElement('p', { style: { fontSize: 12, opacity: 0.7 } }, [c.manufacturer, c.component].filter(Boolean).join(' — ')),
                            ),
                            R.createElement('span', { style: { fontSize: 12, opacity: 0.7 } }, `${c.open_match_count} open`),
                          ),
                        ),
                  ),
                ),
              ),
            ),
      );
    }

    // ── Campaigns (GET /campaigns) — was Recall/Campaigns ────────────────────────
    function Campaigns({ nav }: { nav: (v: View) => void }) {
      const [activeOnly, setActiveOnly] = R.useState(true);
      const { data, error, loading } = useQuery<{ campaigns: any[]; stats: any }>(`/campaigns?active=${activeOnly ? 1 : 0}`, [activeOnly]);
      const campaigns = data?.campaigns ?? [];
      const stats = data?.stats ?? { high: 0, medium: 0, low: 0 };

      return R.createElement(
        'div',
        { 'data-testid': 'recall-campaigns', style: { display: 'grid', gap: 16 } },
        R.createElement(PageHeader, {
          title: 'Recall Campaigns',
          description: 'Manufacturer-issued recall campaigns affecting your fleet.',
          actions: [
            R.createElement(NavButton, { key: 'home', label: '← Recalls', onClick: () => nav({ name: 'overview' }) }),
            R.createElement(Button, { key: 'toggle', variant: activeOnly ? 'default' : 'outline', size: 'sm', onClick: () => setActiveOnly((v) => !v) }, activeOnly ? 'Active only' : 'All campaigns'),
          ],
        }),
        R.createElement(ErrorBanner, { error }),
        R.createElement(
          'div',
          { style: { display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(160px,1fr))', gap: 12 } },
          ([['High', stats.high], ['Medium', stats.medium], ['Low', stats.low]] as [string, number][]).map(([label, value]) =>
            R.createElement(
              Card,
              { key: label },
              R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 14, fontWeight: 500, opacity: 0.7 } }, `${label} Severity`)),
              R.createElement(CardContent, null, R.createElement('div', { style: { fontSize: 24, fontWeight: 700 } }, String(value ?? 0))),
            ),
          ),
        ),
        loading
          ? R.createElement(Loading, null)
          : campaigns.length === 0
            ? R.createElement(Card, null, R.createElement(CardContent, null, R.createElement(Empty, { text: 'No campaigns found. Run a bulk VIN scan to populate campaign data.' })))
            : R.createElement(
                'div',
                { style: { display: 'grid', gap: 8 } },
                campaigns.map((c: any) =>
                  R.createElement(
                    Card,
                    { key: c.id, 'data-testid': 'recall-campaign-row' },
                    R.createElement(
                      CardContent,
                      { style: { display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' } },
                      R.createElement(
                        'div',
                        null,
                        R.createElement(
                          'div',
                          { style: { display: 'flex', alignItems: 'center', gap: 8 } },
                          R.createElement('p', { style: { fontWeight: 600 } }, 'Campaign #' + c.campaign_number),
                          R.createElement(SeverityBadge, { severity: c.severity }),
                          !c.is_active && R.createElement(Badge, { variant: 'outline' }, 'Closed'),
                        ),
                        c.manufacturer && R.createElement('p', { style: { fontSize: 13, opacity: 0.7 } }, c.manufacturer),
                        c.component && R.createElement('p', { style: { fontSize: 13, fontWeight: 500 } }, c.component),
                      ),
                      R.createElement('span', { style: { fontSize: 13, opacity: 0.7 } }, `${c.affected_vehicle_count} affected · ${c.open_match_count} open`),
                    ),
                  ),
                ),
              ),
      );
    }

    // ── Claims (GET /claims) — was Recall/Claims ─────────────────────────────────
    function Claims({ nav }: { nav: (v: View) => void }) {
      const [status, setStatus] = R.useState('all');
      const [stalled, setStalled] = R.useState(false);
      const qs = [status !== 'all' ? `status=${status}` : '', stalled ? 'stalledOnly=1' : ''].filter(Boolean).join('&');
      const { data, error, loading } = useQuery<{ claims: any[] }>(`/claims${qs ? '?' + qs : ''}`, [status, stalled]);
      const claims = data?.claims ?? [];

      return R.createElement(
        'div',
        { 'data-testid': 'recall-claims', style: { display: 'grid', gap: 16 } },
        R.createElement(PageHeader, {
          title: 'Warranty Claims',
          description: 'Track warranty claim status from submission through payment.',
          actions: [
            R.createElement(NavButton, { key: 'home', label: '← Recalls', onClick: () => nav({ name: 'overview' }) }),
            R.createElement(Button, { key: 'new', size: 'sm', onClick: () => nav({ name: 'claimNew' }) }, '+ New Claim'),
          ],
        }),
        R.createElement(ErrorBanner, { error }),
        R.createElement(
          'div',
          { style: { display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' } },
          R.createElement(
            'select',
            {
              value: status,
              onChange: (e: any) => setStatus(e.target.value),
              style: { padding: '6px 10px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14 },
            },
            R.createElement('option', { value: 'all' }, 'All Statuses'),
            CLAIM_STATUSES.map((s) => R.createElement('option', { key: s, value: s }, s.charAt(0).toUpperCase() + s.slice(1))),
          ),
          R.createElement(Button, { variant: stalled ? 'default' : 'outline', size: 'sm', onClick: () => setStalled((v) => !v) }, 'Stalled Only'),
        ),
        loading
          ? R.createElement(Loading, null)
          : claims.length === 0
            ? R.createElement(Card, null, R.createElement(CardContent, null, R.createElement(Empty, { text: 'No claims found.' })))
            : R.createElement(
                'div',
                { style: { display: 'grid', gap: 8 } },
                claims.map((c: any) =>
                  R.createElement(
                    Card,
                    { key: c.id, 'data-testid': 'recall-claim-row' },
                    R.createElement(
                      CardContent,
                      { style: { display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' } },
                      R.createElement(
                        'div',
                        null,
                        R.createElement(
                          'div',
                          { style: { display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' } },
                          R.createElement('span', { style: { fontFamily: 'monospace', fontSize: 13 } }, c.vin),
                          c.claim_number && R.createElement('span', { style: { fontSize: 13, opacity: 0.7 } }, '#' + c.claim_number),
                          R.createElement(Badge, { variant: claimStatusVariant(c.status), style: { textTransform: 'capitalize' } }, c.status),
                          c.is_stalled && R.createElement(Badge, { variant: 'destructive' }, 'Stalled'),
                        ),
                        (c.manufacturer || c.component) && R.createElement('p', { style: { fontSize: 13, opacity: 0.7 } }, [c.manufacturer, c.component].filter(Boolean).join(' — ')),
                      ),
                      c.amount && R.createElement('span', { style: { fontSize: 14, fontWeight: 600 } }, '$' + c.amount),
                    ),
                  ),
                ),
              ),
      );
    }

    // ── ClaimNew (POST /claims) — was Recall/ClaimNew ────────────────────────────
    function ClaimNew({ nav }: { nav: (v: View) => void }) {
      const [form, setForm] = R.useState({ vin: '', claim_number: '', amount: '', manufacturer: '', component: '', description: '' });
      const [submitting, setSubmitting] = R.useState(false);
      const [formError, setFormError] = R.useState<string | null>(null);

      const set = (k: string) => (e: any) => setForm((f) => ({ ...f, [k]: k === 'vin' ? e.target.value.toUpperCase() : e.target.value }));

      function submit() {
        if (!form.vin.trim() || submitting) return;
        setSubmitting(true);
        setFormError(null);
        api
          .post('/claims', form)
          .then(() => nav({ name: 'claims' }))
          .catch((e: any) => setFormError(e?.response?.data?.error ?? (e?.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(', ') : String(e))))
          .finally(() => setSubmitting(false));
      }

      function Field({ label, k, placeholder }: { label: string; k: string; placeholder?: string }) {
        return R.createElement(
          'div',
          { style: { display: 'grid', gap: 4 } },
          R.createElement('label', { style: { fontSize: 13, fontWeight: 500 } }, label),
          R.createElement('input', {
            value: (form as any)[k],
            onChange: set(k),
            placeholder,
            style: { padding: '8px 10px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14, fontFamily: k === 'vin' ? 'monospace' : undefined },
          }),
        );
      }

      return R.createElement(
        'div',
        { 'data-testid': 'recall-claim-new', style: { display: 'grid', gap: 16, maxWidth: 560 } },
        R.createElement(
          Button,
          { variant: 'ghost', size: 'sm', onClick: () => nav({ name: 'claims' }), style: { width: 'fit-content', display: 'inline-flex', alignItems: 'center', gap: 8 } },
          R.createElement(IconArrowLeft, null),
          'Back to Claims',
        ),
        R.createElement(PageHeader, { title: 'New Warranty Claim', description: 'Create a claim to track from submission through payment.' }),
        R.createElement(ErrorBanner, { error: formError }),
        R.createElement(
          Card,
          null,
          R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Claim Details')),
          R.createElement(
            CardContent,
            { style: { display: 'grid', gap: 12 } },
            R.createElement(Field, { label: 'VIN *', k: 'vin', placeholder: '1HGBH41JXMN109186' }),
            R.createElement(
              'div',
              { style: { display: 'grid', gap: 12, gridTemplateColumns: '1fr 1fr' } },
              R.createElement(Field, { label: 'Claim #', k: 'claim_number', placeholder: 'WC-2026-0001' }),
              R.createElement(Field, { label: 'Amount', k: 'amount', placeholder: '1250.00' }),
            ),
            R.createElement(
              'div',
              { style: { display: 'grid', gap: 12, gridTemplateColumns: '1fr 1fr' } },
              R.createElement(Field, { label: 'Manufacturer', k: 'manufacturer' }),
              R.createElement(Field, { label: 'Component', k: 'component' }),
            ),
            R.createElement(Field, { label: 'Description', k: 'description' }),
            R.createElement(
              'div',
              { style: { display: 'flex', justifyContent: 'flex-end', gap: 8 } },
              R.createElement(Button, { variant: 'ghost', size: 'sm', onClick: () => nav({ name: 'claims' }) }, 'Cancel'),
              R.createElement(Button, { size: 'sm', onClick: submit, disabled: submitting || !form.vin.trim() }, submitting ? 'Creating…' : 'Create Claim'),
            ),
          ),
        ),
      );
    }

    // ── Matches sub-components ───────────────────────────────────────────────────
    // Hoisted to mount scope so they keep a STABLE function identity across Matches
    // re-renders — defining them inside Matches gave each keystroke a fresh component
    // type, which React treated as a remount and dropped input focus. State they need
    // (form, the field setter, error/submitting flags, handlers) is passed as props.
    function CustomerBlock({ m }: { m: any }) {
      const c = m.customer;
      return R.createElement(
        'div',
        { style: { display: 'grid', gap: 2 } },
        R.createElement('p', { style: { fontSize: 13, fontWeight: 500 } }, c?.display_name ?? 'No customer'),
        // PII: only when the key is present in the response (server-authorized).
        c && 'email' in c && R.createElement('p', { 'data-testid': 'recall-match-email', style: { fontSize: 12, opacity: 0.7 } }, c.email),
        c && 'phone' in c && R.createElement('p', { 'data-testid': 'recall-match-phone', style: { fontSize: 12, opacity: 0.7 } }, c.phone),
      );
    }

    function AssignField({ label, k, placeholder, value, onChange }: { label: string; k: string; placeholder?: string; value: string; onChange: (e: any) => void }) {
      return R.createElement(
        'div',
        { style: { display: 'grid', gap: 4 } },
        R.createElement('label', { style: { fontSize: 12, fontWeight: 500 } }, label),
        R.createElement('input', {
          'data-testid': 'recall-assign-' + k,
          value,
          onChange,
          placeholder,
          style: { padding: '6px 10px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14 },
        }),
      );
    }

    function AssignForm({
      form,
      set,
      formError,
      submitting,
      onCancel,
      onSave,
    }: {
      form: { name: string; email: string; phone: string };
      set: (k: string) => (e: any) => void;
      formError: string | null;
      submitting: boolean;
      onCancel: () => void;
      onSave: () => void;
    }) {
      return R.createElement(
        'div',
        { 'data-testid': 'recall-assign-form', style: { display: 'grid', gap: 8, marginTop: 8, borderTop: '1px solid rgba(128,128,128,0.2)', paddingTop: 8 } },
        R.createElement(ErrorBanner, { error: formError }),
        R.createElement(
          'div',
          { style: { display: 'grid', gap: 8, gridTemplateColumns: '1fr 1fr 1fr' } },
          R.createElement(AssignField, { label: 'Name *', k: 'name', placeholder: 'Full name', value: form.name, onChange: set('name') }),
          R.createElement(AssignField, { label: 'Email', k: 'email', placeholder: 'name@example.com', value: form.email, onChange: set('email') }),
          R.createElement(AssignField, { label: 'Phone', k: 'phone', placeholder: '555-0100', value: form.phone, onChange: set('phone') }),
        ),
        R.createElement(
          'div',
          { style: { display: 'flex', justifyContent: 'flex-end', gap: 8 } },
          R.createElement(Button, { variant: 'ghost', size: 'sm', onClick: onCancel }, 'Cancel'),
          R.createElement(Button, { size: 'sm', onClick: onSave, disabled: submitting || !form.name.trim() }, submitting ? 'Saving…' : 'Save'),
        ),
      );
    }

    // ── Matches (GET /matches, POST /matches/{id}/customer) ──────────────────────
    // Lists recall matches with their canonical customer, a linked-vehicle indicator, and an
    // inline assign-customer control. PII (email/phone) is rendered ONLY when the server put the
    // key on the customer object — a present-in-response check, NO client-side ability logic.
    function Matches({ nav }: { nav: (v: View) => void }) {
      const [refresh, setRefresh] = R.useState(0);
      const { data, error, loading } = useQuery<{ matches: any[] }>('/matches', [refresh]);
      const matches = data?.matches ?? [];

      // Which match row currently has its assign form open (null = none).
      const [assigningId, setAssigningId] = R.useState<string | null>(null);
      const [form, setForm] = R.useState({ name: '', email: '', phone: '' });
      const [submitting, setSubmitting] = R.useState(false);
      const [formError, setFormError] = R.useState<string | null>(null);

      const openAssign = (id: string) => {
        setForm({ name: '', email: '', phone: '' });
        setFormError(null);
        setAssigningId(id);
      };

      const set = (k: string) => (e: any) => setForm((f) => ({ ...f, [k]: e.target.value }));

      function submitAssign(id: string) {
        if (!form.name.trim() || submitting) return;
        setSubmitting(true);
        setFormError(null);
        // Map local form state → the server's assignCustomer contract (display_name required;
        // email/phone nullable|email). Send null (not '') for blanks so nullable rules pass
        // without relying on empty-string-to-null middleware.
        api
          .post('/matches/' + id + '/customer', {
            display_name: form.name,
            email: form.email || null,
            phone: form.phone || null,
          })
          .then(() => {
            setAssigningId(null);
            setRefresh((n) => n + 1);
          })
          .catch((e: any) =>
            setFormError(
              e instanceof ApiClientError
                ? e.message
                : e?.response?.data?.error ?? (e?.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(', ') : String(e)),
            ),
          )
          .finally(() => setSubmitting(false));
      }

      function isLinked(m: any): boolean {
        return !!m.inventoryVehicle || (Array.isArray(m.links) && m.links.some((l: any) => l?.relation === 'affects'));
      }

      return R.createElement(
        'div',
        { 'data-testid': 'recall-matches', style: { display: 'grid', gap: 16 } },
        R.createElement(PageHeader, {
          title: 'Recall Matches',
          description: 'Recall matches across your fleet, their canonical customer, and linked vehicle.',
          actions: [R.createElement(NavButton, { key: 'home', label: '← Recalls', onClick: () => nav({ name: 'overview' }) })],
        }),
        R.createElement(ErrorBanner, { error }),
        loading
          ? R.createElement(Loading, null)
          : matches.length === 0
            ? R.createElement(Card, null, R.createElement(CardContent, null, R.createElement(Empty, { text: 'No recall matches found.' })))
            : R.createElement(
                'div',
                { style: { display: 'grid', gap: 8 } },
                matches.map((m: any) =>
                  R.createElement(
                    Card,
                    { key: m.id, 'data-testid': 'recall-match-row' },
                    R.createElement(
                      CardContent,
                      { style: { display: 'grid', gap: 8 } },
                      R.createElement(
                        'div',
                        { style: { display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' } },
                        R.createElement(
                          'div',
                          null,
                          R.createElement(
                            'div',
                            { style: { display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' } },
                            R.createElement('span', { style: { fontFamily: 'monospace', fontSize: 13 } }, m.vin),
                            R.createElement(SeverityBadge, { severity: m.severity ?? 'low' }),
                            isLinked(m) && R.createElement(Badge, { variant: 'secondary' }, 'Linked vehicle'),
                          ),
                          R.createElement('p', { style: { fontSize: 12, opacity: 0.7 } }, [m.model_year, m.make, m.model].filter(Boolean).join(' ') || '—'),
                        ),
                        R.createElement(CustomerBlock, { m }),
                      ),
                      assigningId === m.id
                        ? R.createElement(AssignForm, {
                            form,
                            set,
                            formError,
                            submitting,
                            onCancel: () => setAssigningId(null),
                            onSave: () => submitAssign(m.id),
                          })
                        : R.createElement(
                            'div',
                            { style: { display: 'flex', justifyContent: 'flex-end' } },
                            R.createElement(Button, { variant: 'outline', size: 'sm', onClick: () => openAssign(m.id) }, 'Assign customer'),
                          ),
                    ),
                  ),
                ),
              ),
      );
    }

    // ── Lookup (GET /lookup/vin) — was Recall/Lookup ─────────────────────────────
    function Lookup({ nav }: { nav: (v: View) => void }) {
      const [input, setInput] = R.useState('');
      const [vin, setVin] = R.useState<string | null>(null);
      const { data, error, loading } = useQuery<{ vehicle: any; inventoryVehicle: any; recalls: any[] }>(vin ? `/lookup/vin?vin=${encodeURIComponent(vin)}` : null, [vin]);

      const search = () => {
        const v = input.trim().toUpperCase();
        if (v) setVin(v);
      };

      const vehicle = data?.vehicle;
      const recalls = data?.recalls ?? [];

      return R.createElement(
        'div',
        { 'data-testid': 'recall-lookup', style: { display: 'grid', gap: 16, maxWidth: 720 } },
        R.createElement(PageHeader, {
          title: 'Recall Lookup',
          description: 'Decode a VIN and list its open NHTSA recalls.',
          actions: [R.createElement(NavButton, { key: 'home', label: '← Recalls', onClick: () => nav({ name: 'overview' }) })],
        }),
        R.createElement(
          Card,
          null,
          R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'VIN Lookup')),
          R.createElement(
            CardContent,
            { style: { display: 'flex', gap: 8 } },
            R.createElement('input', {
              value: input,
              maxLength: 17,
              onChange: (e: any) => setInput(e.target.value.toUpperCase()),
              onKeyDown: (e: any) => e.key === 'Enter' && search(),
              placeholder: '1HGBH41JXMN109186',
              style: { flex: 1, padding: '8px 10px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14, fontFamily: 'monospace' },
            }),
            R.createElement(Button, { size: 'sm', onClick: search, disabled: !input.trim() }, 'Search'),
          ),
        ),
        R.createElement(ErrorBanner, { error }),
        vin && loading && R.createElement(Loading, null),
        vin && !loading && vehicle &&
          R.createElement(
            R.Fragment,
            null,
            R.createElement(
              Card,
              null,
              R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, 'Decoded Vehicle')),
              R.createElement(
                CardContent,
                { style: { display: 'grid', gap: 4 } },
                ([['VIN', vehicle.vin], ['Make', vehicle.make], ['Model', vehicle.model], ['Year', vehicle.modelYear], ['Type', vehicle.vehicleType], ['Body', vehicle.bodyClass]] as [string, string][]).map(([label, value]) =>
                  R.createElement(
                    'div',
                    { key: label, style: { display: 'flex', justifyContent: 'space-between', gap: 8, borderBottom: '1px solid rgba(128,128,128,0.15)', paddingBottom: 4, fontSize: 14 } },
                    R.createElement('span', { style: { opacity: 0.6 } }, label),
                    R.createElement('span', { style: { fontWeight: 500 } }, value || '—'),
                  ),
                ),
              ),
            ),
            R.createElement(
              Card,
              null,
              R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 16 } }, recalls.length > 0 ? `${recalls.length} Recall Match${recalls.length === 1 ? '' : 'es'}` : 'Recalls')),
              R.createElement(
                CardContent,
                { style: { display: 'grid', gap: 12 } },
                recalls.length === 0
                  ? R.createElement('p', { style: { fontSize: 14, color: 'seagreen' } }, 'This vehicle has no open recall matches.')
                  : recalls.map((rc: any, i: number) =>
                      R.createElement(
                        'div',
                        { key: rc.NHTSACampaignNumber ?? i, 'data-testid': 'recall-lookup-match', style: { border: '1px solid rgba(128,128,128,0.25)', borderRadius: 8, padding: 12 } },
                        R.createElement(
                          'div',
                          { style: { display: 'flex', justifyContent: 'space-between', gap: 8 } },
                          R.createElement('p', { style: { fontWeight: 600 } }, 'Campaign #' + (rc.NHTSACampaignNumber ?? '—')),
                          R.createElement(SeverityBadge, { severity: rc.severity ?? 'low' }),
                        ),
                        rc.Component && R.createElement('p', { style: { fontSize: 13, opacity: 0.7 } }, rc.Component),
                        rc.Consequence && R.createElement('p', { style: { fontSize: 13, color: 'crimson', marginTop: 4 } }, R.createElement('strong', null, 'Consequence: '), rc.Consequence),
                        rc.Remedy && R.createElement('p', { style: { fontSize: 13, color: 'seagreen', marginTop: 4 } }, R.createElement('strong', null, 'Remedy: '), rc.Remedy),
                      ),
                    ),
              ),
            ),
          ),
      );
    }

    // ── View router (component state only; no URL router) ────────────────────────
    function App() {
      const [view, setView] = R.useState<View>({ name: 'overview' });
      const nav = (v: View) => setView(v);

      switch (view.name) {
        case 'campaigns':
          return R.createElement(Campaigns, { nav });
        case 'claims':
          return R.createElement(Claims, { nav });
        case 'claimNew':
          return R.createElement(ClaimNew, { nav });
        case 'matches':
          return R.createElement(Matches, { nav });
        case 'lookup':
          return R.createElement(Lookup, { nav });
        case 'overview':
        default:
          return R.createElement(Overview, { nav });
      }
    }

    root.render(R.createElement(App));
    return () => root.unmount();
  },
};

export default plugin;
