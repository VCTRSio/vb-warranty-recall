<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Jobs;

use App\Plugins\Scheduling\PluginScheduledJob;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallVehicle;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallScanner;

/**
 * Daily scheduled recall re-scan — ports the warranty-recall/scheduled-scan
 * inngest function (inngest.ts:92-135, cron `0 3 * * *`). Re-runs the same
 * per-VIN scan (the shared RecallScanner) over up to 500 vehicles whose
 * last_scanned_at is null or older than 24h, refreshing last_scanned_at and
 * materialising any new matches.
 *
 * Per-VIN errors are swallowed so one bad VIN never aborts the run (mirrors
 * inngest's per-step try/catch). Extends PluginScheduledJob so handle()
 * re-establishes system tenant context: the vehicle query is auto-scoped to the
 * run tenant, so another tenant's stale vehicles are never touched.
 */
class ScheduledScanJob extends PluginScheduledJob
{
    /** Re-scan cadence: vehicles not scanned in the last 24h are due. */
    private const STALE_HOURS = 24;

    /** Cap per run (inngest scheduled-scan processes up to 500 vehicles). */
    private const BATCH_LIMIT = 500;

    protected function run(): void
    {
        $cutoff = now()->subHours(self::STALE_HOURS);

        $tenantType = (string) $this->tenantType;
        $tenantId = (string) $this->tenantId;

        $scanner = app(RecallScanner::class);
        $highSeverityKeywords = $scanner->resolveHighSeverityKeywords();

        /** @var list<string> $vins */
        $vins = RecallVehicle::query()
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('last_scanned_at')
                    ->orWhere('last_scanned_at', '<', $cutoff);
            })
            ->orderBy('last_scanned_at')
            ->limit(self::BATCH_LIMIT)
            ->pluck('vin')
            ->all();

        foreach ($vins as $vin) {
            try {
                $scanner->scanVin($vin, $tenantType, $tenantId, $highSeverityKeywords);
            } catch (\Throwable $e) {
                // One bad VIN must not abort the run (inngest per-step catch).
                report($e);
            }
        }
    }
}
