<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

use App\Plugins\PluginManager;
use Vctrs\Plugins\InventoryHub\InventoryDirectory;

/**
 * The single seam between warranty-recall and the in-tree inventory-hub plugin. Every read of
 * InventoryDirectory — the cost-safe cross-plugin vehicle read surface (dealer cost columns
 * invoice/msrp can never leak through its picker projection) — goes through here, so the
 * optional-dependency guard lives in exactly one place.
 *
 * inventory-hub STAYS in the core monorepo, so at runtime this resolves in-process (shared
 * container + RuntimeAutoloader) — identical to the spreadsheets→vault seam
 * (plugins/spreadsheets/src/Services/VaultDocumentResolver.php). When inventory-hub is absent
 * (e.g. the standalone test harness) or disabled for the active tenant, VIN-matching degrades
 * gracefully (null / empty list) instead of fataling on an unresolvable ctor-injected class.
 */
class InventoryResolver
{
    /**
     * Whether the cost-safe inventory directory can be resolved for the active tenant.
     * class_exists proves inventory-hub's code is present (prevents a container fatal on the
     * otherwise-unresolvable InventoryDirectory); isEnabled is the tenant-scoped, DB-backed
     * on-signal (mirrors VaultDocumentResolver::available()).
     */
    public function available(): bool
    {
        return class_exists(InventoryDirectory::class)
            && app(PluginManager::class)->isEnabled('inventory-hub');
    }

    /**
     * Cost-safe single-vehicle lookup by VIN, or null when inventory is unavailable / no match.
     *
     * @return array<string, mixed>|null
     */
    public function lookupByVin(string $tenantType, string $tenantId, string $vin): ?array
    {
        if (! $this->available()) {
            return null;
        }

        return app(InventoryDirectory::class)->lookupByVin($tenantType, $tenantId, $vin);
    }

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

    /**
     * Cost-safe active-inventory search projection, or [] when inventory is unavailable.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $tenantType, string $tenantId, ?string $query = null, ?string $status = 'active', int $limit = 20): array
    {
        if (! $this->available()) {
            return [];
        }

        return app(InventoryDirectory::class)->search($tenantType, $tenantId, $query, $status, $limit);
    }

    /**
     * Cost-safe VIN list for a bulk scan, or [] when inventory is unavailable.
     *
     * @param  list<string>|null  $vehicleIds
     * @return array<int, array<string, mixed>>
     */
    public function listVinsForScan(string $tenantType, string $tenantId, string $scope = 'active', ?array $vehicleIds = null, ?string $search = null): array
    {
        if (! $this->available()) {
            return [];
        }

        return app(InventoryDirectory::class)->listVinsForScan($tenantType, $tenantId, $scope, $vehicleIds, $search);
    }
}
