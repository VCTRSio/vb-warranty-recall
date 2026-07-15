<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallCampaign;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallClaim;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;

class OverviewController extends Controller
{
    /**
     * GET /api/v1/recall/overview — recall dashboard aggregates (was the Inertia
     * Recall/Index server-rendered page). Ports core router.ts getDashboard (73-142):
     *
     *  - openRecalls counted BY SEVERITY (high/medium/low) across ALL matches — core
     *    applies no status filter, it counts every warranty_recall_matches row per
     *    severity — plus a derived total.
     *  - claims.total = every active (non-soft-deleted) claim; claims.stalled = the
     *    active claims flagged is_stalled.
     *  - activeCampaigns = count of is_active campaigns.
     *
     * The nested shape mirrors core's { openRecalls: {high,medium,low,total},
     * claims: {total,stalled}, activeCampaigns } payload exactly; the extra
     * highSeverityMatches / activeCampaigns lists feed the ESM overview tables.
     */
    public function overview(): JsonResponse
    {
        $high = RecallMatch::query()->where('severity', 'high')->count();
        $medium = RecallMatch::query()->where('severity', 'medium')->count();
        $low = RecallMatch::query()->where('severity', 'low')->count();

        return ApiResponse::success([
            'stats' => [
                'openRecalls' => [
                    'high' => $high,
                    'medium' => $medium,
                    'low' => $low,
                    'total' => $high + $medium + $low,
                ],
                'claims' => [
                    'total' => RecallClaim::query()
                        ->whereNull('deleted_at')
                        ->count(),
                    'stalled' => RecallClaim::query()
                        ->whereNull('deleted_at')
                        ->where('is_stalled', true)
                        ->count(),
                ],
                'activeCampaigns' => RecallCampaign::query()->where('is_active', true)->count(),
            ],
            'highSeverityMatches' => RecallMatch::query()
                ->where('severity', 'high')
                ->orderByDesc('created_at')
                ->limit(5)
                ->get(),
            'activeCampaigns' => RecallCampaign::query()
                ->where('is_active', true)
                ->orderByDesc('open_match_count')
                ->limit(5)
                ->get(),
        ]);
    }
}
