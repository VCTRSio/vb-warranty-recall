<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

use App\Plugins\PluginSettings;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallVehicle;
use Vctrs\Plugins\VbWarrantyRecall\Services\NhtsaClient;

/**
 * Per-VIN recall scan — the single copy of the service.ts scanVinForRecalls
 * (service.ts:23-154) logic, shared by BulkScanJob (manual/inventory bulk scans)
 * and ScheduledScanJob (the daily cron re-scan). Decodes a VIN via NhtsaClient,
 * upserts the vehicle row, and materialises a recall match / timeline event /
 * campaign per NHTSA recall (deduped by campaign number).
 *
 * Callers are responsible for tenant context and per-VIN error handling — this
 * class throws through on a hard NHTSA failure so the caller decides whether one
 * bad VIN aborts the batch (both callers swallow it, matching inngest's per-step
 * try/catch).
 */
class RecallScanner
{
    public function __construct(private readonly NhtsaClient $nhtsa) {}

    /**
     * Scan one VIN: decode, upsert the vehicle row, then insert a recall match
     * (deduped by campaign number) per NHTSA recall. Returns the number of NEW
     * matches created.
     *
     * @param  list<string>  $highSeverityKeywords
     */
    public function scanVin(
        string $vin,
        string $tenantType,
        string $tenantId,
        array $highSeverityKeywords,
    ): int {
        $vehicle = $this->nhtsa->decodeVin($vin);
        $upperVin = strtoupper(trim($vin));

        $vehicleId = $this->upsertVehicle($vehicle, $upperVin, $tenantType, $tenantId);

        $year = (int) $vehicle['modelYear'];
        if ($vehicle['make'] === '' || $vehicle['model'] === '' || $vehicle['modelYear'] === '' || $year <= 0) {
            return 0;
        }

        $recalls = $this->nhtsa->getRecallsByVehicle($vehicle['make'], $vehicle['model'], $year);
        if ($recalls === []) {
            return 0;
        }

        $newMatches = 0;

        foreach ($recalls as $recall) {
            $campaignNumber = (string) ($recall['NHTSACampaignNumber'] ?? '');
            if ($campaignNumber === '') {
                continue;
            }

            $severity = $this->nhtsa->classifySeverity(
                (string) ($recall['Consequence'] ?? ''),
                $highSeverityKeywords,
            );

            $matchId = $this->insertMatch($recall, $vehicle, $upperVin, $campaignNumber, $severity, $vehicleId, $tenantType, $tenantId);

            if ($matchId !== null) {
                $newMatches++;
                $this->recordMatchTimeline($matchId, $campaignNumber, $upperVin, $tenantType, $tenantId);
                $this->upsertCampaign($recall, $campaignNumber, $severity, $tenantType, $tenantId);
                $this->linkInventoryVehicle($matchId, $upperVin, $tenantType, $tenantId);
            }
        }

        return $newMatches;
    }

    /**
     * Resolve the tenant's custom high-severity keywords from plugin settings and
     * split the comma-separated string into a keyword list (blanks dropped).
     *
     * @return list<string>
     */
    public function resolveHighSeverityKeywords(): array
    {
        $settings = app(PluginSettings::class)->resolve('vb-warranty-recall');
        $raw = $settings['highSeverityKeywords'] ?? '';
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $keywords = [];
        foreach (explode(',', $raw) as $keyword) {
            $keyword = trim($keyword);
            if ($keyword !== '') {
                $keywords[] = $keyword;
            }
        }

        return $keywords;
    }

    /**
     * Insert the decoded vehicle (unique on tenant+VIN); on conflict, refresh
     * last_scanned_at. Returns the vehicle row id.
     *
     * @param  array<string, mixed>  $vehicle
     */
    private function upsertVehicle(array $vehicle, string $upperVin, string $tenantType, string $tenantId): string
    {
        $existing = RecallVehicle::query()->where('vin', $upperVin)->first();

        if ($existing !== null) {
            $existing->forceFill(['last_scanned_at' => now()])->save();

            return (string) $existing->getKey();
        }

        $row = RecallVehicle::query()->create([
            'tenant_type' => $tenantType,
            'tenant_id' => $tenantId,
            'vin' => $upperVin,
            'make' => $this->nullIfBlank($vehicle['make'] ?? null),
            'model' => $this->nullIfBlank($vehicle['model'] ?? null),
            'model_year' => $this->nullIfBlank($vehicle['modelYear'] ?? null),
            'vehicle_type' => $this->nullIfBlank($vehicle['vehicleType'] ?? null),
            'body_class' => $this->nullIfBlank($vehicle['bodyClass'] ?? null),
            'raw_decode_json' => $vehicle,
            'vehicle_source' => 'manual',
            'last_scanned_at' => now(),
        ]);

        return (string) $row->getKey();
    }

    /**
     * Insert a recall match, deduped by the (tenant, vin, campaign_number)
     * unique index. Returns the new match id, or null if it already existed.
     *
     * @param  array<string, mixed>  $recall
     * @param  array<string, mixed>  $vehicle
     */
    private function insertMatch(
        array $recall,
        array $vehicle,
        string $upperVin,
        string $campaignNumber,
        string $severity,
        ?string $vehicleId,
        string $tenantType,
        string $tenantId,
    ): ?string {
        $now = now();

        $inserted = DB::table('warranty_recall_matches')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'tenant_type' => $tenantType,
            'tenant_id' => $tenantId,
            'vehicle_id' => $vehicleId,
            'vin' => $upperVin,
            'make' => $this->nullIfBlank($vehicle['make'] ?? null),
            'model' => $this->nullIfBlank($vehicle['model'] ?? null),
            'model_year' => $this->nullIfBlank($vehicle['modelYear'] ?? null),
            'campaign_number' => $campaignNumber,
            'manufacturer' => $this->nullIfBlank($recall['Manufacturer'] ?? null),
            'component' => $this->nullIfBlank($recall['Component'] ?? null),
            'summary' => $this->nullIfBlank($recall['Summary'] ?? null),
            'consequence' => $this->nullIfBlank($recall['Consequence'] ?? null),
            'remedy' => $this->nullIfBlank($recall['Remedy'] ?? null),
            'report_received_date' => $this->nullIfBlank($recall['ReportReceivedDate'] ?? null),
            'potential_units_affected' => isset($recall['PotentialNumberOfUnitsAffected'])
                ? (int) $recall['PotentialNumberOfUnitsAffected']
                : null,
            'severity' => $severity,
            'status' => 'identified',
            'status_updated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted === 0) {
            return null;
        }

        /** @var RecallMatch|null $match */
        $match = RecallMatch::query()
            ->where('vin', $upperVin)
            ->where('campaign_number', $campaignNumber)
            ->first();

        return $match !== null ? (string) $match->getKey() : null;
    }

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

    private function recordMatchTimeline(string $matchId, string $campaignNumber, string $vin, string $tenantType, string $tenantId): void
    {
        DB::table('warranty_recall_timeline')->insert([
            'id' => (string) Str::uuid(),
            'tenant_type' => $tenantType,
            'tenant_id' => $tenantId,
            'recall_match_id' => $matchId,
            'event_type' => 'recall_identified',
            'to_status' => 'identified',
            'note' => "Recall {$campaignNumber} identified for VIN {$vin}",
            'occurred_at' => now(),
            'created_at' => now(),
        ]);
    }

    /**
     * Atomic campaign upsert against the (tenant_type, tenant_id, campaign_number)
     * unique index — concurrent scans compose their counter increments (service.ts
     * upsertCampaign).
     *
     * @param  array<string, mixed>  $recall
     */
    private function upsertCampaign(array $recall, string $campaignNumber, string $severity, string $tenantType, string $tenantId): void
    {
        DB::table('warranty_recall_campaigns')->upsert(
            [[
                'id' => (string) Str::uuid(),
                'tenant_type' => $tenantType,
                'tenant_id' => $tenantId,
                'campaign_number' => $campaignNumber,
                'manufacturer' => $this->nullIfBlank($recall['Manufacturer'] ?? null),
                'component' => $this->nullIfBlank($recall['Component'] ?? null),
                'summary' => $this->nullIfBlank($recall['Summary'] ?? null),
                'severity' => $severity,
                'affected_vehicle_count' => 1,
                'open_match_count' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['tenant_type', 'tenant_id', 'campaign_number'],
            [
                'affected_vehicle_count' => DB::raw('warranty_recall_campaigns.affected_vehicle_count + 1'),
                'open_match_count' => DB::raw('warranty_recall_campaigns.open_match_count + 1'),
                'updated_at' => now(),
            ],
        );
    }

    private function nullIfBlank(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string) $value);

        return $str === '' ? null : $str;
    }
}
