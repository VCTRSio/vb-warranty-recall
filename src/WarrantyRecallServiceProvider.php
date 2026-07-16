<?php

namespace Vctrs\Plugins\VbWarrantyRecall;

use App\Audit\AuditableRegistry;
use App\Plugins\Contracts\PluginModule;
use App\Plugins\Contracts\ProvidesScheduledTasks;
use App\Plugins\PluginManifest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbWarrantyRecall\Jobs\ScheduledScanJob;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallClaim;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallScanJob;

class WarrantyRecallServiceProvider implements PluginModule, ProvidesScheduledTasks
{
    /** Terminal match states — everything else is an open/active outreach case. */
    private const TERMINAL_STATUSES = ['repair_completed', 'claim_paid'];

    /** Repair-bucket match states (mirrors core widgets.ts REPAIR_STATUSES). */
    private const REPAIR_STATUSES = ['in_for_repair', 'repair_completed'];

    /** Severity-graded palette for status donut slices (mirrors core STATUS_COLORS). */
    private const STATUS_COLORS = [
        'identified' => '#ef4444',
        'outreach_attempted' => '#f97316',
        'appointment_scheduled' => '#f59e0b',
        'in_for_repair' => '#3b82f6',
        'repair_completed' => '#1d4ed8',
        'claim_filed' => '#0ea5e9',
        'claim_paid' => '#0369a1',
    ];

    /** Human labels for donut slices (mirrors core STATUS_LABELS). */
    private const STATUS_LABELS = [
        'identified' => 'Identified',
        'outreach_attempted' => 'Outreach Attempted',
        'appointment_scheduled' => 'Appointment Scheduled',
        'in_for_repair' => 'In for Repair',
        'repair_completed' => 'Repair Completed',
        'claim_filed' => 'Claim Filed',
        'claim_paid' => 'Claim Paid',
    ];

    public function __construct(private readonly PluginManifest $manifest, private readonly string $dir) {}

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function register(): void
    {
        Route::group([], $this->dir.'/src/routes.php');

        AuditableRegistry::register(RecallClaim::class);
    }

    public function navItems(): array
    {
        return $this->manifest->nav;
    }

    public function widgets(): array
    {
        return [
            'recall.openClaims' => [
                'recall.view.rooftop',
                fn () => [
                    'type' => 'metric',
                    'payload' => [
                        'label' => 'Open claims',
                        'value' => RecallClaim::whereNull('deleted_at')
                            ->whereNotIn('status', ['paid', 'denied'])
                            ->count(),
                    ],
                ],
            ],
            // Non-terminal recall outreach cases (core widgets.ts openCases).
            'recall.openCases' => [
                'recall.view.rooftop',
                fn () => [
                    'type' => 'metric',
                    'payload' => [
                        'label' => 'Open cases',
                        'value' => RecallMatch::query()
                            ->whereNotIn('status', self::TERMINAL_STATUSES)
                            ->count(),
                    ],
                ],
            ],
            // Current-month repair-bucket count + a 30-day daily sparkline
            // (core widgets.ts repairsThisMonth).
            'recall.repairsThisMonth' => [
                'recall.view.rooftop',
                fn () => [
                    'type' => 'metric',
                    'payload' => $this->repairsThisMonthPayload(),
                ],
            ],
            // Donut of open matches grouped by status (core widgets.ts byStatus).
            'recall.byStatus' => [
                'recall.view.rooftop',
                fn () => [
                    'type' => 'chart',
                    'payload' => [
                        'label' => 'Open cases by status',
                        'data' => $this->byStatusSlices(),
                    ],
                ],
            ],
            // Five most recent bulk-scan jobs (core widgets.ts recentScans).
            'recall.recentScans' => [
                'recall.view.rooftop',
                fn () => [
                    'type' => 'list',
                    'payload' => [
                        'label' => 'Recent scans',
                        'items' => $this->recentScanRows(),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{label: string, value: int, deltaLabel: string, sparkline: list<int>}
     */
    private function repairsThisMonthPayload(): array
    {
        $now = Carbon::now('UTC');
        $monthStart = $now->copy()->startOfMonth();

        $monthCount = RecallMatch::query()
            ->whereIn('status', self::REPAIR_STATUSES)
            ->where('status_updated_at', '>=', $monthStart)
            ->count();

        // 30-day sparkline window (UTC day buckets), oldest → newest.
        $today = $now->copy()->startOfDay();
        $windowStart = $today->copy()->subDays(29);

        $grouped = RecallMatch::query()
            ->whereIn('status', self::REPAIR_STATUSES)
            ->where('status_updated_at', '>=', $windowStart)
            ->selectRaw("to_char(date_trunc('day', status_updated_at), 'YYYY-MM-DD') as day, count(*) as value")
            ->groupByRaw("date_trunc('day', status_updated_at)")
            ->toBase()
            ->get();

        $byDay = [];
        foreach ($grouped as $row) {
            $byDay[(string) $row->day] = (int) $row->value;
        }

        $sparkline = [];
        for ($i = 0; $i < 30; $i++) {
            $key = $windowStart->copy()->addDays($i)->format('Y-m-d');
            $sparkline[] = $byDay[$key] ?? 0;
        }

        return [
            'label' => 'Repairs this month',
            'value' => $monthCount,
            'deltaLabel' => 'this month',
            'sparkline' => $sparkline,
        ];
    }

    /**
     * Open (non-terminal) matches grouped by status, as donut slices.
     *
     * @return list<array{label: string, value: int, color: string}>
     */
    private function byStatusSlices(): array
    {
        return RecallMatch::query()
            ->whereNotIn('status', self::TERMINAL_STATUSES)
            ->select('status', DB::raw('count(*) as value'))
            ->groupBy('status')
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'label' => self::STATUS_LABELS[$row->status] ?? (string) $row->status,
                'value' => (int) $row->value,
                'color' => self::STATUS_COLORS[$row->status] ?? '#64748b',
            ])
            ->all();
    }

    /**
     * Five most recent scan jobs, formatted like core widgets.ts recentScans.
     *
     * @return list<array{label: string, sublabel: string, value: string, href: string}>
     */
    private function recentScanRows(): array
    {
        return RecallScanJob::query()
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(function (RecallScanJob $job): array {
                $shortId = substr($job->id, 0, 8);
                $total = (int) $job->total_vins;
                $matches = (int) $job->matches_found;
                $sublabel = $total > 0
                    ? sprintf(
                        '%d VIN%s scanned · %d match%s',
                        $total,
                        $total === 1 ? '' : 's',
                        $matches,
                        $matches === 1 ? '' : 'es',
                    )
                    : $job->trigger_source.' scan';

                return [
                    'label' => 'Scan #'.$shortId,
                    'sublabel' => $sublabel,
                    'value' => (string) $job->status,
                    'href' => '/dashboard/plugins/vb-warranty-recall/view',
                ];
            })
            ->all();
    }

    public function permissions(): array
    {
        return [];
    }

    public function scheduledTasks(): array
    {
        return [
            ['key' => 'scheduled-scan', 'cron' => '0 3 * * *', 'perTenant' => true, 'job' => ScheduledScanJob::class],
        ];
    }
}
