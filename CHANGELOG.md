# Changelog

All notable changes to Recall & Warranty Intelligence are documented here.

## [1.1.3] - 2026-08-19

Source-hygiene release. No behaviour change, no schema change, no stored-data change.

### Changed

- **Relation vocabulary now aliases core.** `RecallRelation::AFFECTS` and `::OUTREACH_TO` reference
  `App\Support\EntityRelation`'s constants instead of redeclaring their string literals.
  As with the entity types, the values are byte-identical to what is already stored in
  `entity_references.relation`, so this is a no-op on disk. `AFFECTS` / `OUTREACH_TO` were promoted into core on 2026-08-06 **from this plugin's own
  vocabulary** — core's `EntityRelation` docblocks name `vb-warranty-recall.match` as their
  origin, so this release is that promotion finally taking effect.

- **Entity-type constants now alias core.** `RecallRelation::INVENTORY_VEHICLE_TARGET_TYPE` and `::CUSTOMER_TARGET_TYPE` reference `App\Support\EntityType`'s
  constants instead of redeclaring their string literals. The values are byte-identical to
  what is already stored in `entity_references`, so this is a no-op on disk — no migration
  required. `MATCH_SOURCE_TYPE` remains a literal: plugin-owned source types are namespaced to this plugin and have no core registry entry, since `EntityType` catalogs the shared cross-plugin nouns rather than each plugin's own row types.

### Fixed

- **Corrects an inaccurate note shipped in earlier releases.** They justified leaving the
  entity-type constants plugin-local by stating core had no registry for them. That was
  wrong on both counts: `App\Support\EntityType` already existed and simply had no adopters
  anywhere in core or the plugin fleet, and `App\Support\EntityRelation` had already been
  given these very verbs. The notes are corrected in `RecallRelation`'s docblock and both sets
  of constants are now aliased to their registries as they should have been. Documentation
  only — the prior code was correct and no stored data was ever affected.

### Added

- Vocabulary coverage pinning the literal on-disk strings for **both** the entity types and
  the relation verbs, asserting the `EntityType` and `EntityRelation` aliasing, asserting the
  verbs are `EntityRelation::isValid()`, and asserting the plugin-owned source type is
  correctly *absent* from the core registry. Pinning the literal alongside the alias is what
  proves the change is byte-identical on disk.

## [1.1.2] - 2026-08-06

### Changed
- Adopt the core `CustomerDirectory::lookupMany` batch read in the match index
  (`GET /api/v1/recall/matches`) — replaces the per-`customer_id` `foreach` lookup loop with a
  single keyed batch call, removing the per-row N+1. Behavior is identical: the returned map is
  keyed by customer id, the PII gate (`customer.pii.view.rooftop`) is unchanged, and
  unknown/soft-deleted/cross-tenant ids remain omitted.

## [1.1.0] - 2026-08-04

### Added
- Canonical customer capability — a new `POST /api/v1/recall/matches/{id}/customer`
  endpoint (gated `recall.outreach.create.rooftop`) assigns a customer to a recall match
  through the host-core `CustomerDirectory` (dedupe by email→phone), stores the returned
  `customer_id`, records a `match→customer` `outreach_to` reference edge, and appends a
  `customer_assigned` timeline row — all in one transaction.
- Recall-match reference edges — each new match now records a durable
  `match→inventory.vehicle` `affects` edge in the host `entity_references` graph on scan
  (replacing the fragile VIN-string cross-plugin join; new plugin-local `RecallRelation`
  vocabulary + `InventoryResolver::lookupIdByVin`).
- Matches UI view — a new ESM "Matches" screen listing recall matches with their canonical
  customer, a linked-vehicle indicator, and an inline assign-customer form.
- The match list (`GET /api/v1/recall/matches`) now returns each row's resolved `customer`
  and its reference `links` (batched via `resolveManyForSources`, no N+1).

### Changed
- Customer PII posture — customer `email`/`phone` are returned (API and UI) ONLY to callers
  holding `customer.pii.view.rooftop`; the server withholds them otherwise (fail-closed).
- Dropped the dead denormalized customer columns (`customer_name`/`customer_phone`/
  `customer_email`) from `warranty_recall_matches` + `warranty_recall_vehicles`; the
  canonical `warranty_recall_matches.customer_id` is the single customer link.

## [1.0.0] - 2026-07-15

### Added
- First-party PHP-native plugin extracted from the VCTRbase monorepo
  (`plugins/warranty-recall`), reshaped as a standalone signed release repo in the
  `Vctrs\Plugins\VbWarrantyRecall` namespace (kebab-cases to the install slug
  `vb-warranty-recall`, which the host's `RuntimeAutoloader` maps for autoloading).
- VIN lookup — NHTSA vPIC decode + recalls-by-vehicle with keyword severity
  classification, the Ford heavy-duty alias fallback, and local inventory matching
  (`NhtsaClient`, `RecallLookupController`).
- Bulk scan pipeline — `BulkScanJob` + the shared `RecallScanner`, plus the daily
  `scheduled-scan` cron (`ScheduledScanJob`, `0 3 * * *`).
- Recall funnel — match-status workflow with the per-campaign open-count guard, the
  enum-only `RecallStateMachine`, and gamification point awards (`RecallMatchController`).
- Warranty claims — create/list, the strict `ClaimStateMachine`
  (illegal transition → 422; milestone timestamps set once), stalled-claim flagging,
  claim timeline, and audited admin edit/soft-delete/restore (`ClaimController`,
  `RecallClaimAdminController`).
- Overview page and five dashboard widgets: open claims, open cases, repairs this
  month, open cases by status, recent scans.
- Single ESM `dist/entry.js` UI (overview / campaigns / claims / new-claim / lookup)
  consuming the `@vctrs/plugin-ui` client kit; release tooling (`tools/sign.php` +
  `tools/verify.php`) from the vb-prana-buzz skeleton.

### Fixed
- **Missing permission** `recall.outreach.create.rooftop` — the recall-status route
  gated on it, but the in-tree manifest never declared it. Now declared in the
  manifest `permissions`.

### Divergences from the in-monorepo plugin
- Migrations reproduce the platform's fail-closed tenant row-level-security posture
  (per-table `tenant_type`/`tenant_id`, verbatim `<t>_tenant_isolation` policy,
  `FORCE ROW LEVEL SECURITY`, guarded `app_user` grant) across all seven tables.
- `/api/v1/recall/*` returns the canonical `ApiResponse` envelope and is session-authed
  through the host `session-api` group (Sanctum SPA cookie + tenant context + RLS GUC),
  not Bearer tokens. The Inertia pages are dropped for a single ESM bundle. No public routes.
- Cross-plugin couplings (`inventory-hub` `InventoryDirectory`, `gamification`
  `GamificationService`) resolve in-process from the in-tree siblings and degrade
  gracefully (null / no-op) when a sibling is absent, via the plugin's `InventoryResolver`
  seam and a `class_exists` gamification guard.
