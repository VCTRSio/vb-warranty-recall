# Changelog

All notable changes to Recall & Warranty Intelligence are documented here.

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
