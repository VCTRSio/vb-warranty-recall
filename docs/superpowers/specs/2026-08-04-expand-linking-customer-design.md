# vb-warranty-recall Expand — Linking + Customer Design

**Status:** approved-scope, pending spec review. **Phase 4 (Expand), plugin 1 of 8** in the
marketplace-expansion order (warranty-recall → loaner-fleet → oem-cert → vendor-manager →
spreadsheets → looker-studio → gbp → hrizn). Captured 2026-08-04.

Repo: `/home/carmelo/Work/VCTRS/vctrbase-plugins/vb-warranty-recall` (extracted, signed,
Angus-authored, tip `a414464`). Ships as **v1.1.0**.

## Goal

Make warranty-recall the first genuine consumer of the two Phase-3 core seams that fit it —
`CustomerDirectory` and the `EntityReference` graph (`link` + `resolveManyForSources`) — by
building a real customer-outreach capability and replacing VIN-string cross-plugin joins with
durable reference edges. Full-stack: PHP data layer + the `dist/entry.js` ESM UI, with customer
PII conditionally displayed behind the core `customer.pii.view.rooftop` ability.

## Recon findings that shaped this design

- **No customer data source exists today.** The scan pipeline is VIN-only (NHTSA returns no
  customer); `warranty_recall_matches.customer_name/phone` and
  `warranty_recall_vehicles.customer_name/phone/email/customer_id` are **empty dead
  scaffolding** — referenced only in a model docblock, never written or read. inventory-hub
  exposes no owner/customer either. So "customer" is a **net-new capability to build**, not a
  column swap. There is no data to migrate or dedupe (greenfield — no live customers).
- **`match.vehicle_id` already links the plugin's OWN vehicle registry** (inline, wired). The
  only *cross-plugin* vehicle link is the VIN-string join to inventory-hub via
  `InventoryResolver::lookupByVin`. That VIN-string join is what the reference edge replaces.
- **`EntityReferenceService::link` does NOT enforce `EntityRelation::isValid()`** — relation is
  a free-form string; the 6 core consts (markets/evidence/certifies/loaner_of/mirrors/
  fulfilled_by) are a shared-vocabulary convention, not a gate. **None of them fit a recall→
  vehicle or match→customer edge.** warranty-recall therefore defines *plugin-local* relation
  constants — this keeps the pass **zero-core**.
- **`CustomerDirectory` has `upsert`/`lookup`/`search` but no batch read** (`lookupMany`),
  whereas `EntityReferenceService` has `resolveManyForSources`. List views resolve distinct
  customer ids per-row (bounded by page size ≤100) until a core `lookupMany` lands.

## Owner decisions (settled in brainstorm)

- Pass scope: **Linking + Customer**, full-stack (includes the entry.js UI refresh).
- Customer posture: **build the assign-customer capability** (net-new inflow) — the honest way
  to make warranty-recall a real `CustomerDirectory` consumer.
- ExpiryScheduler (Component B) and VaultDirectory (Component D): **not in this pass** —
  neither fits warranty-recall (staleness ≠ due-date; no `vault_document_id`).

---

## Component 1 — Customer canonicalization capability *(net-new)*

**1a. Schema (edit genesis migrations — greenfield, no ALTER/backfill).**
- `2026_07_15_000003_..._matches`: **drop** `customer_name`, `customer_phone`; **keep**
  `customer_id` (uuid, nullable) — now the canonical link to core `customers.id`.
- `2026_07_15_000007_..._vehicles`: **drop** all four dead customer columns
  (`customer_name`, `customer_phone`, `customer_email`, `customer_id`). The vehicle registry is
  not the outreach target; customer attaches to the *match*.
- The adopt-existing genesis guard (`if (! Schema::hasTable(...))`) is unchanged; only the
  column set inside the create closure changes. RLS policy block untouched.

**1b. Assign-customer endpoint (net-new).**
`POST /api/v1/recall/matches/{matchId}/customer`, gated `can:recall.outreach.create.rooftop`
(assigning a customer *is* an outreach action). Body: `display_name` (required, ≤200),
`email` (nullable email ≤200), `phone` (nullable string ≤50). Flow, inside a DB transaction:
1. Resolve the match (404 if absent, tenant-scoped by RLS).
2. `app(CustomerDirectory::class)->upsert($tt, $tid, ['display_name'=>…, 'email'=>…, 'phone'=>…], $uid)` — dedupe (email→phone) handled by the directory; returns `customer_id`.
3. Set `match.customer_id`.
4. Write the cross-plugin discovery edge:
   `app(EntityReferenceService::class)->link($tt,$tid, 'vb-warranty-recall.match', $matchId, 'customer', $customerId, RecallRelation::OUTREACH_TO, $uid)`.
5. Append a `customer_assigned` `warranty_recall_timeline` event.
Report-and-continue is **not** used here — the edge + column are one logical write, so the
transaction covers them together; a failure rolls the whole assign back and returns 422/500.

**1c. Reads + PII gate.**
- Customer `display_name` is resolved through `CustomerDirectory::lookup` (SAFE_FIELDS) —
  never a stored string.
- **Contact PII (email/phone) is returned ONLY when the requester holds
  `customer.pii.view.rooftop`.** The controller computes `$includePii` once (mirroring the
  staff-hub `EmployeeController` PII split — resolve via the tenant-scoped permission check the
  plugin already uses for its own `recall.*` gates, i.e. `PermissionResolver->grants(...)`
  against `TenantContext` permissions, **not** `$user->can()`), and passes it to
  `CustomerDirectory::lookup(..., includePii: $includePii)`. The server omits PII when
  unauthorized — the UI renders whatever it receives (never trust the client).

## Component 2 — `EntityReference` adoption *(the linking proof)*

**2a. `RecallRelation` (plugin-local vocabulary).** New
`src/Support/RecallRelation.php`:
- `AFFECTS = 'affects'` — a recall match affects an inventory-hub vehicle.
- `OUTREACH_TO = 'outreach_to'` — a recall match's outreach targets a customer.
Zero core. (Promotion of these into the shared core `EntityRelation` vocabulary is a future
touchpoint — see Deferred.)

**2b. match → inventory-vehicle edge, written on scan.** In `RecallScanner::insertMatch`,
after a *new* match is inserted, if `InventoryResolver::available()` and `lookupByVin` returns
an inventory vehicle with an `id`, write
`link($tt,$tid, 'vb-warranty-recall.match', $matchId, 'inventory.vehicle', $inventoryVehicleId, RecallRelation::AFFECTS, TenantContext::SYSTEM_ACTOR)`.
This **replaces the VIN-string join with a durable graph edge** and later lets inventory-hub
surface "open recall on this unit" via `forTarget`. Guarded exactly like the existing
InventoryResolver usage (absent/disabled inventory-hub → no edge, no fatal). Requires injecting
`InventoryResolver` + `EntityReferenceService` into `RecallScanner`.

**2c. Batch resolution in the match list — the N+1 kill.**
`RecallMatchController::index` calls
`resolveManyForSources($tt,$tid, 'vb-warranty-recall.match', $matchIds)` **once** for the whole
page, then attaches to each match row its linked `customer` (display_name via
`CustomerDirectory::lookup` on the distinct customer ids; PII per 1c) and its linked
`inventoryVehicle` (the existing cost-safe projection). The current per-VIN inventory loop is
kept for the projection payload, but relationship discovery now flows through the edge graph.

## Component 3 — ESM UI (`dist/entry.js`) + conditional display

Rebuild `ui/` → `dist/entry.js` (`npm run build`):
- **Match list:** render the canonical customer `display_name` and a "linked vehicle" badge
  derived from the `affects` edge / inventory projection.
- **Assign-customer control:** a small form (name / email / phone) on a match that POSTs 1b;
  shown to users who can `recall.outreach.create` (mirror the existing capability-hint pattern
  the plugin's ESM kit already uses; a 403 is the backstop).
- **Conditional PII display:** email/phone appear only when present in the response (the server
  already gates them per 1c) — no client-side ability logic.

---

## Firewall (this pass)

**Zero edits to `vctrbase-php` core.** All work is inside the plugin repo. The core seams
(`App\Support\CustomerDirectory`, `App\Support\EntityReferenceService`,
`App\Support\EntityRelation`) and the core ability `customer.pii.view.rooftop` are **consumed,
never modified**. The plugin's throwaway test worktree (`../../vctrbase-php-recall-test`) must
sit on core `dda744c`+ so those seams resolve — that is a checkout requirement, not a core
edit. A pass audit confirms no file under the `vctrbase-php` tree is written.

## Deferred to explicit core touchpoints (flagged, NOT this pass)

1. **Promote `affects` / `outreach_to` into core `EntityRelation`** — warranted only once a
   *reader* plugin (inventory-hub / a CRM plugin) needs the canonical string cross-plugin. Core
   edit → touchpoint.
2. **`CustomerDirectory::lookupMany`** — a batch read mirroring `resolveManyForSources`, to
   kill the per-row customer lookup in list views. Core edit → touchpoint.
3. **`outreach_task_id` backlink** — `TaskRequested` is fire-and-forget via the outbox; no
   synchronous task id returns, so persisting a match→task edge needs a tasks-side write-back
   (cross-plugin). Deferred.

## Testing

Run via `scripts/test-in-app.sh` (mounts a throwaway `dda744c`+ worktree; the plugin's Pest
suite is synced into `tests/Feature/Plugins/VbWarrantyRecall/`).

- **Migration:** dropped columns are gone from both tables; `matches.customer_id` present;
  existing RLS-isolation test stays green.
- **Assign endpoint:** upsert creates a customer + sets `customer_id` + writes the
  `outreach_to` edge + a `customer_assigned` timeline row; a second assign with the same email
  returns the **same** customer id (dedupe); assign is tenant-isolated.
- **Scan edge:** with inventory-hub present, a new match gets a `match→inventory.vehicle` edge
  with relation `affects`; with inventory-hub absent/disabled, no edge and no fatal.
- **Batch resolution:** `index` returns each match's linked customer + vehicle sourced from a
  single `resolveManyForSources` call.
- **PII gate:** a requester **without** `customer.pii.view.rooftop` gets a response with
  email/phone omitted; **with** it, present. (Both assign-response and list.)
- **UI:** `npm run build` produces a `dist/entry.js`; a contract assertion that the assign
  endpoint + list response shapes match what the UI consumes.
- Full plugin Pest suite green at the end.

## Execution

Opus SDD (house rule — implementer + reviewer both Opus 4.8). Owner holds the release button
(Touchpoint 5); no push/tag/publish without explicit go. The assign endpoint touches PII flow,
so its task gets attention on the PII gate in review.
