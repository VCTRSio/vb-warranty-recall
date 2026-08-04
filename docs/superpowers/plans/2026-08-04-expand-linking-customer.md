# vb-warranty-recall Expand — Linking + Customer Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to
> implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make warranty-recall the first genuine consumer of the Phase-3 core seams
`CustomerDirectory` and `EntityReferenceService` (`link` + `resolveManyForSources`): build a
customer-outreach capability, replace the VIN-string cross-plugin vehicle join with a durable
reference edge, full-stack incl. the `dist/entry.js` UI with PII gated behind
`customer.pii.view.rooftop`.

**Architecture:** Extracted signed plugin (`Vctrs\Plugins\VbWarrantyRecall`). PHP `/api/v1/recall/*`
JSON API + a single-bundle React 19 ESM UI. Ships **v1.1.0**. Consumes core seams via
`app(...)`; **zero edits to `vctrbase-php` core**.

**Tech Stack:** Laravel 12 (PHP 8.3), Pest; Vite + React 19 (ESM, host-injected React); Postgres
FORCE-RLS.

## Global Constraints

- **Zero core edits.** No file under the `vctrbase-php` tree is modified. Core seams
  (`App\Support\CustomerDirectory`, `App\Support\EntityReferenceService`,
  `App\Support\EntityRelation`, `App\Rbac\PermissionResolver`, `App\Support\TenantContext`) and
  the core ability `customer.pii.view.rooftop` are CONSUMED, never changed.
- **Greenfield genesis-migration edit** (owner-approved): drop dead columns by editing the
  genesis migration create-closures — no ALTER, no backfill (no live data).
- **PII gate:** customer email/phone are returned ONLY when the requester holds
  `customer.pii.view.rooftop`, checked via
  `app(PermissionResolver::class)->grants($ctx->permissions(), 'customer.pii.view.rooftop')`
  (mirrors staff-hub `EmployeeController`; NOT `$user->can()`). Server withholds PII; the UI
  never applies client-side ability logic.
- **entity_references relation strings are plugin-local** (`RecallRelation`): the core
  `EntityRelation` const set has no fitting value and `link()` does not validate against it.
- **Tenant/RLS:** every cross-tenant seam call already wraps `SystemContext::runAsTenant`
  internally; plugin reads/writes run under the request's tenant GUC. RLS policy blocks in the
  migrations are UNCHANGED.
- **Test harness:** `scripts/test-in-app.sh [path]` (mounts the throwaway `../../vctrbase-php-recall-test`
  worktree, already on core `dda744c`). NEVER run two invocations concurrently is not a concern
  here (private DB `vctrs_test_recall`), but run tasks serially anyway. Whole suite must be
  green at the end.
- **No push/tag/publish** — owner holds Touchpoint 5 (release).

**Interface facts (verified during recon — use verbatim):**
- `CustomerDirectory::upsert(string $tt, string $tid, array{display_name:string,email?:?string,phone?:?string} $contact, ?string $createdBy=null): string` — dedupe email→phone, returns customer id.
- `CustomerDirectory::lookup(string $tt, string $tid, string $id, bool $includePii=false): ?array` — SAFE_FIELDS (`id`,`display_name`); +`email`,`phone` when `$includePii`.
- `EntityReferenceService::link(string $tt,string $tid,string $sourceType,string $sourceId,string $targetType,string $targetId,string $relation,?string $createdBy=null): string` — idempotent.
- `EntityReferenceService::resolveManyForSources(string $tt,string $tid,string $sourceType,array $sourceIds): array<string,list<array{target_type:string,target_id:string,relation:string}>>` — keyed by EVERY requested source id.
- `PermissionResolver::grants(array $permissions, string $permission): bool`; `TenantContext::permissions(): array`, `activeTenantType()/activeTenantId()/userId()/traceId(): string`.
- `InventoryDirectory::lookupByVin` returns PICKER_FIELDS **WITHOUT `id`**. The ONLY id-bearing seam is `listVinsForScan(tt,tid,scope,?vehicleIds,?search): array<int,{id:string,vin:?string}>` (VIN ILIKE server-side).

---

## Task 1: Schema cleanup — drop dead customer columns

**Files:**
- Modify: `database/migrations/2026_07_15_000003_create_warranty_recall_matches_table.php:47-49`
- Modify: `database/migrations/2026_07_15_000007_create_warranty_recall_vehicles_table.php:35-38`
- Modify: `src/Models/RecallMatch.php:31-33` (docblock)
- Test: `tests/WarrantyRecallMigrationsTest.php`

**Interfaces:**
- Produces: `warranty_recall_matches.customer_id` (uuid, nullable) is the ONLY surviving customer
  column and the canonical link to core `customers.id`. All denormalized customer columns are gone
  from both tables; `warranty_recall_vehicles` has NO customer column at all.

- [ ] **Step 1: Update the migration-test assertions (write the failing expectation first)**

In `tests/WarrantyRecallMigrationsTest.php`, extend the matches/vehicles column checks. Add a
test body (adapt to the file's existing Pest `it(...)` style — it currently uses
`Schema::hasColumns(...)`):

```php
it('has canonical customer_id but no denormalized customer columns', function () {
    wrRunMigrations();

    expect(Schema::hasColumn('warranty_recall_matches', 'customer_id'))->toBeTrue()
        ->and(Schema::hasColumn('warranty_recall_matches', 'customer_name'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_matches', 'customer_phone'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_vehicles', 'customer_id'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_vehicles', 'customer_name'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_vehicles', 'customer_phone'))->toBeFalse()
        ->and(Schema::hasColumn('warranty_recall_vehicles', 'customer_email'))->toBeFalse();
});
```

Also DELETE any existing assertion in this file that expects `customer_name`/`customer_phone`/
`customer_email` (grep the file first; recon found none in tests, but verify).

- [ ] **Step 2: Run it — expect FAIL** (columns still present)

Run: `scripts/test-in-app.sh tests/Feature/Plugins/VbWarrantyRecall/WarrantyRecallMigrationsTest.php`
Expected: the new assertions FAIL (columns still exist).

- [ ] **Step 3: Edit the matches migration**

In `...000003...matches...php`, inside the `Schema::create` closure, DELETE lines 48-49 only:

```php
                $t->text('customer_name')->nullable();
                $t->text('customer_phone')->nullable();
```

KEEP line 47 (`$t->uuid('customer_id')->nullable();`) and line 50 (`outreach_task_id`). Nothing
else changes (RLS block untouched).

- [ ] **Step 4: Edit the vehicles migration**

In `...000007...vehicles...php`, inside the `Schema::create` closure, DELETE lines 35-38 (all
four customer columns):

```php
                $t->uuid('customer_id')->nullable();
                $t->text('customer_name')->nullable();
                $t->text('customer_phone')->nullable();
                $t->text('customer_email')->nullable();
```

- [ ] **Step 5: Update the RecallMatch docblock**

In `src/Models/RecallMatch.php`, DELETE docblock lines 32-33:

```php
 * @property string|null $customer_name
 * @property string|null $customer_phone
```

KEEP line 31 (`@property string|null $customer_id`). (RecallVehicle model does not reference any
customer property — verified — so no change there.)

- [ ] **Step 6: Run the migration test — expect PASS**

Run: `scripts/test-in-app.sh tests/Feature/Plugins/VbWarrantyRecall/WarrantyRecallMigrationsTest.php`
Expected: PASS (including the pre-existing assertions).

- [ ] **Step 7: Commit**

```bash
git add database/migrations/2026_07_15_000003_create_warranty_recall_matches_table.php \
        database/migrations/2026_07_15_000007_create_warranty_recall_vehicles_table.php \
        src/Models/RecallMatch.php tests/WarrantyRecallMigrationsTest.php
git commit -m "refactor(schema): drop dead denormalized customer columns; keep matches.customer_id (Expand T1)"
```

---

## Task 2: RecallRelation + match→inventory-vehicle edge on scan

**Files:**
- Create: `src/Support/RecallRelation.php`
- Modify: `src/Support/InventoryResolver.php` (add `lookupIdByVin`)
- Modify: `src/Support/RecallScanner.php` (write the edge on new match)
- Test: `tests/WarrantyRecallLinkingTest.php` (new)

**Interfaces:**
- Consumes: `App\Support\EntityReferenceService::link`, `InventoryDirectory::listVinsForScan`
  (via the resolver), `App\Support\TenantContext::SYSTEM_ACTOR`.
- Produces: `RecallRelation::AFFECTS = 'affects'`, `RecallRelation::OUTREACH_TO = 'outreach_to'`
  (the latter consumed by Task 3). On each NEW match for a VIN that resolves to an inventory
  vehicle, an `entity_references` edge
  `(source_type='vb-warranty-recall.match', source_id=matchId, target_type='inventory.vehicle', target_id=inventoryVehicleId, relation='affects')`.

- [ ] **Step 1: Write `RecallRelation`**

Create `src/Support/RecallRelation.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

/**
 * Plugin-local relation vocabulary for App\Support\EntityReferenceService edges. The core
 * App\Support\EntityRelation const set has no recall-specific value and link() does not validate
 * against it, so warranty-recall defines its own — keeping the Expand pass zero-core. Promotion
 * of these into the shared core vocabulary is a future touchpoint (once a reader plugin needs the
 * canonical string cross-plugin).
 */
final class RecallRelation
{
    /** A recall match affects an inventory-hub vehicle (source=match, target=inventory.vehicle). */
    public const AFFECTS = 'affects';

    /** A recall match's outreach targets a canonical customer (source=match, target=customer). */
    public const OUTREACH_TO = 'outreach_to';

    /** Stable source_type token for warranty-recall match edges. */
    public const MATCH_SOURCE_TYPE = 'vb-warranty-recall.match';

    /** Stable target_type tokens. */
    public const INVENTORY_VEHICLE_TARGET_TYPE = 'inventory.vehicle';

    public const CUSTOMER_TARGET_TYPE = 'customer';
}
```

- [ ] **Step 2: Write the failing linking test**

Create `tests/WarrantyRecallLinkingTest.php`. Use the plugin's feature-test harness (install +
tenant bind via `wr_bootstrap.php` helpers — mirror `WarrantyRecallScanTest.php` for how a scan
is driven and how inventory-hub is made present/absent). The test must:

```php
<?php

declare(strict_types=1);

use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallRelation;

require_once __DIR__.'/wr_bootstrap.php';

// (Follow WarrantyRecallScanTest.php's setup: signed install + boot + tenant bind, a fake
// NhtsaClient returning one vehicle + one recall, and inventory-hub present with a vehicle at
// the scanned VIN. Reuse its exact scan-driving helper.)

it('writes an affects edge from a new match to the resolved inventory vehicle', function () {
    // ... arrange: inventory-hub present, one active vehicle with VIN $vin (id $invId);
    //     fake NHTSA returns a decode + one recall for $vin.
    // ... act: run a scan of $vin under the tenant.

    $refs = app(EntityReferenceService::class)->forSource(
        $tt, $tid, RecallRelation::MATCH_SOURCE_TYPE, $matchId,
    );

    expect($refs)->toHaveCount(1)
        ->and($refs[0]['target_type'])->toBe(RecallRelation::INVENTORY_VEHICLE_TARGET_TYPE)
        ->and($refs[0]['target_id'])->toBe($invId)
        ->and($refs[0]['relation'])->toBe(RecallRelation::AFFECTS);
});

it('writes no edge and does not fatal when inventory-hub is absent', function () {
    // ... arrange: inventory-hub absent/disabled; fake NHTSA returns a recall for $vin.
    // ... act: scan $vin.
    $refs = app(EntityReferenceService::class)->forSource(
        $tt, $tid, RecallRelation::MATCH_SOURCE_TYPE, $matchId,
    );
    expect($refs)->toBe([]);
});
```

Note for the implementer: inspect `WarrantyRecallScanTest.php` for the exact fake-NHTSA binding,
the inventory-hub presence toggle, and how it retrieves the created `$matchId`; reuse those
mechanisms rather than inventing new ones.

- [ ] **Step 3: Run it — expect FAIL** (no edge written yet)

Run: `scripts/test-in-app.sh tests/Feature/Plugins/VbWarrantyRecall/WarrantyRecallLinkingTest.php`
Expected: FAIL (first test: 0 refs).

- [ ] **Step 4: Add `lookupIdByVin` to `InventoryResolver`**

In `src/Support/InventoryResolver.php`, add (keeps the id-bearing seam usage in the single seam
point; `lookupByVin` cannot be used — its projection omits `id`):

```php
    /**
     * The inventory vehicle's id for an exact VIN, or null when inventory is unavailable / no
     * match. Uses listVinsForScan (the ONLY cost-safe directory method that surfaces id; its
     * search is a server-side VIN ILIKE) and exact-matches the VIN in PHP.
     */
    public function lookupIdByVin(string $tenantType, string $tenantId, string $vin): ?string
    {
        if (! $this->available()) {
            return null;
        }

        $upper = strtoupper(trim($vin));
        foreach (app(InventoryDirectory::class)->listVinsForScan($tenantType, $tenantId, 'all', null, $upper) as $row) {
            if (strtoupper((string) ($row['vin'] ?? '')) === $upper) {
                return (string) $row['id'];
            }
        }

        return null;
    }
```

- [ ] **Step 5: Write the edge in `RecallScanner::scanVin`**

In `src/Support/RecallScanner.php`, add imports:

```php
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Vctrs\Plugins\VbWarrantyRecall\Support\InventoryResolver;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallRelation;
```

Inside the `if ($matchId !== null) { ... }` block (currently lines 73-77), AFTER
`upsertCampaign(...)`, add the edge write (resolve seams via `app(...)`, matching the existing
`app(PluginSettings::class)` style — no constructor change):

```php
                $this->linkInventoryVehicle($matchId, $upperVin, $tenantType, $tenantId);
```

And add the private method:

```php
    /**
     * When the scanned VIN resolves to an inventory-hub vehicle, record a durable
     * match→inventory.vehicle 'affects' edge in the host reference graph — replacing the
     * VIN-string join and letting inventory-hub later surface open recalls per unit. Guarded:
     * absent/disabled inventory-hub → no edge (InventoryResolver returns null). System-actor
     * write (scan is machine-driven).
     */
    private function linkInventoryVehicle(string $matchId, string $upperVin, string $tenantType, string $tenantId): void
    {
        $invId = app(InventoryResolver::class)->lookupIdByVin($tenantType, $tenantId, $upperVin);
        if ($invId === null) {
            return;
        }

        app(EntityReferenceService::class)->link(
            $tenantType,
            $tenantId,
            RecallRelation::MATCH_SOURCE_TYPE,
            $matchId,
            RecallRelation::INVENTORY_VEHICLE_TARGET_TYPE,
            $invId,
            RecallRelation::AFFECTS,
            TenantContext::SYSTEM_ACTOR,
        );
    }
```

- [ ] **Step 6: Run the linking test — expect PASS**

Run: `scripts/test-in-app.sh tests/Feature/Plugins/VbWarrantyRecall/WarrantyRecallLinkingTest.php`
Expected: PASS (both cases).

- [ ] **Step 7: Run the existing scan test to prove no regression**

Run: `scripts/test-in-app.sh tests/Feature/Plugins/VbWarrantyRecall/WarrantyRecallScanTest.php`
Expected: PASS.

- [ ] **Step 8: Commit**

```bash
git add src/Support/RecallRelation.php src/Support/InventoryResolver.php \
        src/Support/RecallScanner.php tests/WarrantyRecallLinkingTest.php
git commit -m "feat(linking): record match→inventory-vehicle 'affects' edge on scan (Expand T2)"
```

---

## Task 3: Assign-customer endpoint + PII-gated customer resolution *(security-sensitive)*

**Files:**
- Modify: `src/Http/Controllers/RecallMatchController.php` (add `assignCustomer`; enrich `index`)
- Modify: `src/routes.php` (register the POST route)
- Test: `tests/WarrantyRecallCustomerAssignTest.php` (new)

**Interfaces:**
- Consumes: `RecallRelation` (T2), `CustomerDirectory`, `EntityReferenceService`
  (`link` + `resolveManyForSources`), `PermissionResolver`, `TenantContext`.
- Produces: `POST /api/v1/recall/matches/{matchId}/customer` → sets `match.customer_id`, writes a
  `match→customer` `outreach_to` edge, appends a `customer_assigned` timeline row.
  `index` responses gain per-row `customer` (SAFE_FIELDS, +PII when authorized) and `links`
  (from `resolveManyForSources`).

- [ ] **Step 1: Write the failing assign + PII tests**

Create `tests/WarrantyRecallCustomerAssignTest.php`. Mirror `WarrantyRecallMatchWorkflowTest.php`
for install/boot/tenant setup and how it seeds a match + calls session-authed routes with a
permission set. Cover:

```php
<?php

declare(strict_types=1);

use App\Support\CustomerDirectory;
use App\Support\EntityReferenceService;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallRelation;

require_once __DIR__.'/wr_bootstrap.php';

// (Setup mirrors WarrantyRecallMatchWorkflowTest: signed install + boot + tenant bind + a seeded
// RecallMatch $match. Acting user's permission set is controlled per-test — see how that test
// grants recall.* perms; grant recall.outreach.create.rooftop for the assign, and toggle
// customer.pii.view.rooftop for the PII cases.)

it('assigns a customer: upserts, sets customer_id, writes the outreach_to edge + timeline', function () {
    // POST /api/v1/recall/matches/{id}/customer with a display_name/email/phone.
    $res = $this->postJson("/api/v1/recall/matches/{$match->id}/customer", [
        'display_name' => 'Jane Roe', 'email' => 'jane@example.com', 'phone' => '555-123-4567',
    ]);
    $res->assertOk();

    $match->refresh();
    expect($match->customer_id)->not->toBeNull();

    $custId = app(CustomerDirectory::class)->lookup($tt, $tid, $match->customer_id);
    expect($custId['display_name'])->toBe('Jane Roe');

    $refs = app(EntityReferenceService::class)->forSource($tt, $tid, RecallRelation::MATCH_SOURCE_TYPE, $match->id);
    expect($refs)->toContain(fn ($r) => $r['relation'] === RecallRelation::OUTREACH_TO
        && $r['target_type'] === RecallRelation::CUSTOMER_TARGET_TYPE
        && $r['target_id'] === $match->customer_id);

    // a customer_assigned timeline row exists for this match
    $this->assertDatabaseHas('warranty_recall_timeline', [
        'recall_match_id' => $match->id, 'event_type' => 'customer_assigned',
    ]);
});

it('dedupes on repeat assign with the same email (same customer id)', function () {
    $first = $this->postJson("/api/v1/recall/matches/{$match->id}/customer",
        ['display_name' => 'Jane Roe', 'email' => 'jane@example.com'])->json('data');
    $match->refresh();
    $firstId = $match->customer_id;

    $this->postJson("/api/v1/recall/matches/{$match->id}/customer",
        ['display_name' => 'Jane R', 'email' => 'jane@example.com'])->assertOk();
    $match->refresh();
    expect($match->customer_id)->toBe($firstId);
});

it('omits PII in the match list when the caller lacks customer.pii.view.rooftop', function () {
    // assign a customer with email+phone, then GET /matches WITHOUT customer.pii.view.rooftop
    // (but WITH recall.view.rooftop). The customer payload must have display_name but NO email/phone.
    $row = collect($this->getJson('/api/v1/recall/matches')->json('data.matches'))
        ->firstWhere('id', $match->id);
    expect($row['customer'])->toHaveKey('display_name')
        ->and($row['customer'])->not->toHaveKey('email')
        ->and($row['customer'])->not->toHaveKey('phone');
});

it('includes PII in the match list when the caller holds customer.pii.view.rooftop', function () {
    // same as above but grant customer.pii.view.rooftop → email + phone present.
    $row = collect($this->getJson('/api/v1/recall/matches')->json('data.matches'))
        ->firstWhere('id', $match->id);
    expect($row['customer'])->toHaveKey('email')->toHaveKey('phone');
});
```

Note: how the acting user's permission list is set (and thus how `TenantContext::permissions()`
returns `customer.pii.view.rooftop`) MUST follow the exact mechanism
`WarrantyRecallMatchWorkflowTest.php` uses to grant `recall.*` perms — inspect it; do not invent
a new auth path.

- [ ] **Step 2: Run it — expect FAIL** (route + behavior absent)

Run: `scripts/test-in-app.sh tests/Feature/Plugins/VbWarrantyRecall/WarrantyRecallCustomerAssignTest.php`
Expected: FAIL (404 on the route / missing keys).

- [ ] **Step 3: Register the route**

In `src/routes.php`, inside the `Route::prefix('matches')->name('matches.')->group(...)` block
(after the `updateStatus` route, ~line 87), add:

```php
        Route::post('/{matchId}/customer', [RecallMatchController::class, 'assignCustomer'])
            ->middleware('can:recall.outreach.create.rooftop')
            ->where('matchId', '[0-9a-f-]{36}')->name('assignCustomer');
```

- [ ] **Step 4: Add `assignCustomer` to `RecallMatchController`**

Add imports:

```php
use App\Rbac\PermissionResolver;
use App\Support\CustomerDirectory;
use App\Support\EntityReferenceService;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallTimelineEvent;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallRelation;
```

(`RecallTimelineEvent` is already imported — verify; don't duplicate.) Add the method:

```php
    /**
     * POST /api/v1/recall/matches/{matchId}/customer
     *
     * Assign a canonical customer to a recall match (the outreach target). Upserts through the
     * core CustomerDirectory (dedupe email→phone), stores the returned customer_id, records a
     * cross-plugin match→customer 'outreach_to' edge, and appends a customer_assigned timeline
     * row. One logical write — wrapped in a transaction so a failure rolls all of it back.
     */
    public function assignCustomer(Request $request, string $matchId): JsonResponse
    {
        $validated = $request->validate([
            'display_name' => 'required|string|max:200',
            'email' => 'sometimes|nullable|email|max:200',
            'phone' => 'sometimes|nullable|string|max:50',
        ]);

        $ctx = app(TenantContext::class);
        $tt = $ctx->activeTenantType();
        $tid = $ctx->activeTenantId();
        $uid = $ctx->userId();

        /** @var RecallMatch|null $match */
        $match = RecallMatch::query()->where('id', $matchId)->first();
        if ($match === null) {
            return ApiResponse::error('Recall match not found', 404);
        }

        $customerId = DB::transaction(function () use ($match, $matchId, $tt, $tid, $uid, $validated): string {
            $customerId = app(CustomerDirectory::class)->upsert($tt, $tid, [
                'display_name' => (string) $validated['display_name'],
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
            ], $uid !== '' ? $uid : null);

            $match->update(['customer_id' => $customerId]);

            app(EntityReferenceService::class)->link(
                $tt, $tid,
                RecallRelation::MATCH_SOURCE_TYPE, $matchId,
                RecallRelation::CUSTOMER_TARGET_TYPE, $customerId,
                RecallRelation::OUTREACH_TO,
                $uid !== '' ? $uid : null,
            );

            RecallTimelineEvent::create([
                'recall_match_id' => $matchId,
                'event_type' => 'customer_assigned',
                'actor_id' => $uid !== '' ? $uid : null,
                'note' => 'Customer assigned to recall match',
                'occurred_at' => now(),
            ]);

            return $customerId;
        });

        return ApiResponse::success(['customerId' => $customerId]);
    }
```

- [ ] **Step 5: Enrich `index` with PII-gated customer + batched links**

Replace the `$data = $matches->map(...)` block in `index()` so each row also carries its resolved
customer (PII-gated) and its reference links (batched). Insert before the map:

```php
        $canViewPii = app(PermissionResolver::class)->grants(
            $ctx->permissions(), 'customer.pii.view.rooftop',
        );

        // Batch: every match's reference edges in ONE query (kills N+1).
        $linksByMatch = app(EntityReferenceService::class)->resolveManyForSources(
            $ctx->activeTenantType(), $ctx->activeTenantId(),
            RecallRelation::MATCH_SOURCE_TYPE, $matches->pluck('id')->all(),
        );

        // Resolve distinct customer ids (per-id lookup — CustomerDirectory has no batch read yet;
        // bounded by page size ≤100. A core lookupMany is a flagged future touchpoint).
        $customersById = [];
        foreach (array_unique(array_filter($matches->pluck('customer_id')->all())) as $cid) {
            $customersById[$cid] = app(CustomerDirectory::class)->lookup(
                $ctx->activeTenantType(), $ctx->activeTenantId(), (string) $cid, $canViewPii,
            );
        }
```

Then extend the row map (keep the existing `inventoryVehicle` line):

```php
        $data = $matches->map(function (RecallMatch $match) use ($inventoryByVin, $linksByMatch, $customersById): array {
            $row = $match->toArray();
            $row['inventoryVehicle'] = $inventoryByVin[$match->vin] ?? null;
            $row['customer'] = $match->customer_id ? ($customersById[$match->customer_id] ?? null) : null;
            $row['links'] = $linksByMatch[$match->id] ?? [];

            return $row;
        })->all();
```

Add the imports used above to the controller if not present (`PermissionResolver`,
`CustomerDirectory`, `EntityReferenceService`, `RecallRelation`).

- [ ] **Step 6: Run the assign/PII test — expect PASS**

Run: `scripts/test-in-app.sh tests/Feature/Plugins/VbWarrantyRecall/WarrantyRecallCustomerAssignTest.php`
Expected: PASS (all four cases).

- [ ] **Step 7: Run the match-workflow test to prove no regression**

Run: `scripts/test-in-app.sh tests/Feature/Plugins/VbWarrantyRecall/WarrantyRecallMatchWorkflowTest.php`
Expected: PASS.

- [ ] **Step 8: pint + phpstan (plugin src)**

Run from the worktree the harness uses, or via the app container. The implementer runs the
project's `./vendor/bin/pint --dirty` + `./vendor/bin/phpstan analyse` scope that covers the
edited plugin files (the report notes the exact command used).

- [ ] **Step 9: Commit**

```bash
git add src/Http/Controllers/RecallMatchController.php src/routes.php \
        tests/WarrantyRecallCustomerAssignTest.php
git commit -m "feat(customer): assign-customer endpoint + PII-gated match customer/links in index (Expand T3)"
```

---

## Task 4: ESM UI — Matches view, assign-customer control, PII display

**Files:**
- Modify: `ui/entry.tsx` (new `matches` view + nav + assign form + customer/vehicle render)
- Modify: `ui/__tests__/entry.test.tsx` (cover the new view + assign flow)
- Build: regenerate `dist/entry.js` via `npm run build`

**Interfaces:**
- Consumes: `GET /api/v1/recall/matches` (rows now carry `customer` + `links` + `inventoryVehicle`),
  `POST /api/v1/recall/matches/{id}/customer`.
- Produces: a `matches` view reachable from Overview; PII (email/phone) rendered only when the
  server included it (present-in-response check — no client ability logic).

- [ ] **Step 1: Update the vitest test first (failing)**

In `ui/__tests__/entry.test.tsx`, add coverage mirroring the file's existing render/mock style
(inspect it for how it injects the `host` kit + mocks `apiGet`/axios). Add:
- rendering the `matches` view lists rows with the VIN, the customer `display_name` when present,
  and a "linked vehicle" indicator when a row has an `affects` link / `inventoryVehicle`.
- the assign form POSTs `/matches/{id}/customer` with the entered fields and refreshes the list.
- when a row's `customer` has no `email`/`phone` keys, no PII is shown; when present, it renders.

- [ ] **Step 2: Run vitest — expect FAIL**

Run: `npm test`
Expected: FAIL (no matches view / assign UI yet).

- [ ] **Step 3: Implement the `matches` view in `entry.tsx`**

- Extend the `View` union with `| { name: 'matches' }`.
- Add a `Matches` component: `useQuery<{ matches: any[] }>('/matches')`. For each match render a
  Card with the VIN, `[model_year, make, model]` line, a `SeverityBadge`, the customer block
  (`m.customer?.display_name ?? 'No customer'`; render `m.customer.email` / `m.customer.phone`
  ONLY if those keys are present in the object), a "Linked vehicle" `Badge` when
  `m.inventoryVehicle` or a `m.links` entry has `relation === 'affects'`, and an
  "Assign customer" `Button` that opens an inline form (fields: name / email / phone) POSTing
  `api.post('/matches/'+m.id+'/customer', form)` then re-fetching. Follow the existing
  `ClaimNew`/`Field` patterns for form + error handling (`ApiClientError`).
- Add a nav button to reach `matches` from `Overview`'s `actions` (e.g. `{ label: 'Matches' }`),
  and a case in the `App` switch: `case 'matches': return R.createElement(Matches, { nav });`.
- Reuse `PageHeader`, `ErrorBanner`, `Loading`, `Empty`, `NavButton`, `SeverityBadge`, `Badge`,
  `Card*`, `Button` — do not add new host-ui dependencies.

- [ ] **Step 4: Run vitest — expect PASS**

Run: `npm test`
Expected: PASS.

- [ ] **Step 5: Build the bundle**

Run: `npm run build`
Expected: `dist/entry.js` regenerated (no build errors). (The signed `.zip` is NOT rebuilt here —
`scripts/build-zip.sh` + re-sign is an owner release step.)

- [ ] **Step 6: Commit**

```bash
git add ui/entry.tsx ui/__tests__/entry.test.tsx dist/entry.js
git commit -m "feat(ui): recall Matches view with customer assign + PII-gated display (Expand T4)"
```

---

## Final gate (after all tasks)

- [ ] Run the WHOLE plugin suite: `scripts/test-in-app.sh` → all green.
- [ ] `npm test` (UI) green; `npm run build` clean.
- [ ] Firewall audit: `git -C ../../vctrbase-php status --porcelain` shows NOTHING (zero core
      edits); all changes confined to the plugin repo.
- [ ] Bump `manifest.json` + `package.json` version to **1.1.0**; add a CHANGELOG entry.
- [ ] Whole-branch review (Opus). Owner Touchpoint 5 for release (build-zip + sign + publish) —
      NO push/tag without explicit go.

## Deferred (flagged, NOT this pass)

1. Promote `affects`/`outreach_to` into core `EntityRelation` — once a reader plugin needs them.
2. `CustomerDirectory::lookupMany` batch read — kills the per-row customer lookup in `index`.
3. `outreach_task_id` backlink — needs a tasks-side write-back (fire-and-forget outbox).
