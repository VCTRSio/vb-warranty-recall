<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallCampaign;

class CampaignController extends Controller
{
    /**
     * GET /api/v1/recall/campaigns?active= — manufacturer recall campaigns (was the
     * Inertia Recall/Campaigns page). Active-only by default; returns the campaign
     * list plus a per-severity count summary.
     */
    public function apiIndex(Request $request): JsonResponse
    {
        $activeOnly = $request->boolean('active', true);

        $query = RecallCampaign::query()
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderByDesc('open_match_count')
            ->orderBy('campaign_number');

        $all = RecallCampaign::query()
            ->when($activeOnly, fn ($q) => $q->where('is_active', true));

        return ApiResponse::success([
            'campaigns' => $query->get(),
            'stats' => [
                'high' => (clone $all)->where('severity', 'high')->count(),
                'medium' => (clone $all)->where('severity', 'medium')->count(),
                'low' => (clone $all)->where('severity', 'low')->count(),
            ],
            'filters' => ['active' => $activeOnly],
        ]);
    }
}
