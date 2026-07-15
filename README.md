# Recall & Warranty Intelligence

**NHTSA-backed recall tracking, campaign outreach, and warranty-claim management
for VCTRbase.** Decode any VIN against the free NHTSA vPIC + recalls APIs, bulk-scan
your fleet, drive recall matches through an outreach funnel, and track warranty
claims from submission through payment.

**Verified · by Carmelo Santana.** First-party, signed, PHP-native plugin.
Slug `vb-warranty-recall` · namespace `Vctrs\Plugins\VbWarrantyRecall`. Ships from
outside the monorepo and is autoloaded by `App\Plugins\RuntimeAutoloader`. Its
release ZIP is signed with the VCTRS Ed25519 key (`keyId vctrs-ed25519-2026`), so it
installs as **Verified** and its server code boots under the `signed_first_party`
trust tier. **Touches no core files.**

## What it does (v1.0)

- **VIN lookup** — decode a VIN via NHTSA vPIC, list its open recalls
  (keyword-classified high/medium/low severity), and match against local inventory
  (`RecallLookupController`, `NhtsaClient`).
- **Bulk scan** — queue a `BulkScanJob` over a VIN list or the active inventory,
  materialising `warranty_recall_vehicles` / `_matches` / `_campaigns`
  (`ScanController`, `RecallScanner`), plus a daily `scheduled-scan` re-scan of stale
  vehicles (`ScheduledScanJob`, cron `0 3 * * *`).
- **Recall funnel** — advance matches through an outreach funnel with a per-campaign
  open-count guard and gamification point awards; the funnel accepts any legal enum
  target (`RecallMatchController`, `RecallStateMachine`).
- **Warranty claims** — create/list claims and advance them through a **strict**
  claim state machine (illegal transitions → 422, milestone timestamps set once),
  flag stalled claims, and audit admin edits/soft-deletes/restores (`ClaimController`,
  `ClaimStateMachine`, `RecallClaimAdminController`).
- **Overview & widgets** — an overview page and five dashboard widgets: open claims,
  open cases, repairs this month, open cases by status, recent scans.

## Install

Distributed through the VCTRbase marketplace as a **signed release artifact**.
Install it from **Dashboard → Marketplace** (or the plugin admin at
`/dashboard/plugins`): the platform downloads the release ZIP, verifies its Ed25519
signature against the trusted keyring, and boots the server code under the
`signed_first_party` trust tier.

## Usage

Once enabled, the dashboard UI mounts at `/dashboard/plugins/vb-warranty-recall/view`
as an ESM module and is tenant-scoped + permission-gated. All data flows through the
session-authed `/api/v1/recall/*` surface.

Permissions: `recall.view.rooftop`, `recall.lookup.rooftop`, `recall.scan.rooftop`,
`recall.claims.write.rooftop`, `recall.outreach.create.rooftop`,
`recall.settings.write.rooftop`, `recall.admin.manage.rooftop`.

## Notable divergences from the in-monorepo plugin

Extracting this plugin out of the monorepo forces deliberate divergences from the
in-tree `plugins/warranty-recall`. Each is faithful to the platform contract but must
be reproduced standalone.

1. **Migrations reproduce fail-closed tenant RLS.** As an extracted plugin it owns
   its own schema (seven tables). Its migrations recreate the platform's
   row-level-security posture: `ENABLE` + a verbatim fail-closed `<t>_tenant_isolation`
   policy + `FORCE ROW LEVEL SECURITY` + an `app_user` grant on every table, so a query
   without a tenant GUC set returns nothing rather than everything.

2. **`/api/v1/recall/*` returns the canonical ApiResponse envelope, session-authed via
   the `session-api` group.** The whole browser surface is served through the host's
   `session-api` middleware group (Sanctum SPA-cookie + tenant context + the RLS tenant
   GUC), not Bearer tokens, and every response is wrapped in `ApiResponse` so the
   `@vctrs/plugin-ui` client kit can consume it. The former Inertia pages are dropped in
   favour of a single ESM `dist/entry.js`. There are **no public routes** — the NHTSA
   endpoints are session-authed server-side proxies.

3. **Cross-plugin couplings via graceful seams.** VIN-matching goes through an
   `InventoryResolver` seam that wraps the in-tree `inventory-hub` `InventoryDirectory`
   and degrades to a null/empty result when inventory-hub is absent or disabled;
   gamification point awards are a guarded no-op when the gamification plugin is absent.
   (`inventory-hub` and `gamification` stay in the core monorepo and resolve in-process.)

4. **Missing-permission fix.** The recall-status route gates on
   `recall.outreach.create.rooftop`, which was **absent** from the in-tree manifest's
   `permissions`. It is declared here.

## Migrations & upgrades

The genesis migrations open with an adopt-existing guard
(`if (! Schema::hasTable('<table>'))`) so first-install is idempotent and a host that
already owns the tables (e.g. one that previously ran the in-monorepo plugin) **adopts**
them — data preserved — while the fail-closed RLS is (idempotently) re-applied.

**Upgrade policy:** never mutate a genesis migration to evolve the schema. Ship every
future schema change as a **new, additive, dated migration**, each independently idempotent.

## License

AGPLv3 with a plugin-API exception, mirroring the VCTRbase platform license — see
[`LICENSE`](LICENSE). Copyright (C) 2026 VCTRS LLC; author Carmelo Santana.
