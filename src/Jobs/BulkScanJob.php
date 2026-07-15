<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Jobs;

use App\Plugins\Scheduling\PluginScheduledJob;
use App\Support\SystemContext;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallScanJob;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallScanner;

/**
 * Bulk VIN recall scan — ports the warranty-recall/bulk-scan inngest function
 * (inngest.ts:9-88). Delegates the per-VIN scan to the shared RecallScanner
 * (service.ts scanVinForRecalls), the single copy shared with ScheduledScanJob.
 *
 * Marks the scan_job `running`, iterates its VINs (each decoded via NhtsaClient
 * and materialised into warranty_recall_vehicles / _matches / _campaigns),
 * updates progress every ~10 VINs, and marks the job `completed`. A per-VIN scan
 * error is swallowed so one bad VIN never aborts the batch (mirrors inngest's
 * per-step try/catch); a hard framework failure surfaces through failed(), which
 * stamps the row `failed`.
 *
 * Extends PluginScheduledJob so handle() re-establishes system tenant context on
 * the queue before any tenant-scoped write (matches inventory-hub FeedPollJob).
 *
 * The scan path applies the tenant's custom highSeverityKeywords setting when
 * classifying severity — unlike the lookup path, which uses built-ins only.
 */
class BulkScanJob extends PluginScheduledJob
{
    /**
     * @param  list<string>  $vins
     */
    public function __construct(
        ?string $tenantType,
        ?string $tenantId,
        public readonly string $jobId,
        public readonly array $vins,
    ) {
        parent::__construct($tenantType, $tenantId);
    }

    protected function run(): void
    {
        $now = now();

        RecallScanJob::query()
            ->whereKey($this->jobId)
            ->update(['status' => 'running', 'started_at' => $now, 'updated_at' => $now]);

        $scanner = app(RecallScanner::class);
        $highSeverityKeywords = $scanner->resolveHighSeverityKeywords();

        $tenantType = (string) $this->tenantType;
        $tenantId = (string) $this->tenantId;

        $matchesFound = 0;
        $total = count($this->vins);

        foreach ($this->vins as $i => $vin) {
            try {
                $matchesFound += $scanner->scanVin($vin, $tenantType, $tenantId, $highSeverityKeywords);
            } catch (\Throwable $e) {
                // One bad VIN must not abort the batch (inngest per-step catch).
                report($e);
            }

            // Update progress every 10 VINs (and on the last VIN).
            if ($i % 10 === 0 || $i === $total - 1) {
                RecallScanJob::query()
                    ->whereKey($this->jobId)
                    ->update(['scanned_vins' => $i + 1, 'matches_found' => $matchesFound, 'updated_at' => now()]);
            }
        }

        RecallScanJob::query()
            ->whereKey($this->jobId)
            ->update([
                'status' => 'completed',
                'scanned_vins' => $total,
                'matches_found' => $matchesFound,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Hard-failure hook: if the queue worker gives up on this job, stamp the
     * scan_job row `failed` with the error message (mirrors inngest's mark-failed
     * path). Best-effort — re-establishes tenant context to write the row.
     */
    public function failed(?\Throwable $e): void
    {
        $write = function () use ($e): void {
            RecallScanJob::query()->whereKey($this->jobId)->update([
                'status' => 'failed',
                'error_message' => $e?->getMessage(),
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
        };

        if ($this->tenantType !== null && $this->tenantId !== null) {
            SystemContext::runAsTenant($this->tenantType, $this->tenantId, $write);

            return;
        }

        $write();
    }
}
