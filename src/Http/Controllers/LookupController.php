<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;

class LookupController extends Controller
{
    /**
     * GET /api/v1/recall/campaign-matches?campaignNumber=&severity=&status=&limit=&offset=
     *
     * Ports core router.ts listMatches (666-703): list recall matches filtered by
     * campaign number / severity / status, newest-first. Unlike listOpenRecalls
     * (RecallMatchController::index) this endpoint does NO inventory join — it is
     * the raw by-campaign match list. Gated recall.view.rooftop (core viewProcedure).
     */
    public function matches(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'campaignNumber' => 'sometimes|string|max:128',
            'severity' => 'sometimes|in:high,medium,low',
            'status' => 'sometimes|string|max:64',
            'limit' => 'sometimes|integer|min:1|max:500',
            'offset' => 'sometimes|integer|min:0',
        ]);

        $matches = RecallMatch::query()
            ->when(isset($validated['campaignNumber']), fn ($q) => $q->where('campaign_number', $validated['campaignNumber']))
            ->when(isset($validated['severity']), fn ($q) => $q->where('severity', $validated['severity']))
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->orderByDesc('created_at')
            ->limit((int) ($validated['limit'] ?? 50))
            ->offset((int) ($validated['offset'] ?? 0))
            ->get();

        return ApiResponse::success(['matches' => $matches]);
    }
}
