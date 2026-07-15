<?php

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Controllers;

use App\Audit\AuditContext;
use App\Events\FeedEventRequested;
use App\Http\Controllers\Controller;
use App\Plugins\PluginSettings;
use App\Support\ApiResponse;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Vctrs\Plugins\VbWarrantyRecall\Http\Requests\StoreClaimRequest;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallClaim;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallTimelineEvent;
use Vctrs\Plugins\VbWarrantyRecall\Support\ClaimStateMachine;
use Vctrs\Plugins\VbWarrantyRecall\Support\IllegalClaimTransitionException;
use Vctrs\Plugins\VbWarrantyRecall\Support\InventoryResolver;

/**
 * Warranty-recall claims workflow. As an extracted plugin the whole surface is the session-authed
 * JSON API (/api/v1/recall/claims/*) consumed by the ESM UI — the former Inertia list/create/store
 * pages are dropped. Ports core router.ts listClaims / createClaim / updateClaimStatus /
 * runFlagStalledClaims / getClaimTimeline and service.ts::advanceClaimStatus / flagStalledClaims.
 *
 * Every inventory join goes through the cross-plugin InventoryResolver seam (which wraps the
 * cost-safe InventoryDirectory) so dealer cost columns invoice/msrp can never leak — and so a
 * disabled/absent inventory-hub degrades to a null inventoryVehicle instead of fataling. This
 * controller never references the InventoryHub InventoryVehicle model directly.
 */
class ClaimController extends Controller
{
    public function __construct(private readonly InventoryResolver $inventory) {}

    /**
     * POST /api/v1/recall/claims
     *
     * Create a warranty claim (was the Inertia store). Ports core createClaim
     * (router.ts:799-840): verify a linked recall match belongs to the tenant,
     * fall back to the inventory make when manufacturer is omitted, write the claim
     * + a claim_created timeline event, and emit a feed event. Gated
     * recall.claims.write.rooftop.
     */
    public function apiStore(StoreClaimRequest $request): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $uid = $ctx->userId();
        $vin = strtoupper($request->validated('vin'));
        $recallMatchId = $request->validated('recall_match_id');

        // If linking to a recall match, verify it belongs to this tenant
        // (mirrors core createClaim's cross-tenant guard, router.ts:799-815).
        if ($recallMatchId !== null && $recallMatchId !== '') {
            $ownsMatch = RecallMatch::query()->where('id', $recallMatchId)->exists();
            if (! $ownsMatch) {
                throw ValidationException::withMessages(['recall_match_id' => 'Recall match not found']);
            }
        }

        // Fall back to the inventory make when manufacturer is omitted
        // (core router.ts:825: manufacturer ?? inventoryVehicle?.make ?? null).
        $manufacturer = $request->validated('manufacturer');
        if ($manufacturer === null || $manufacturer === '') {
            $vehicle = $this->inventory->lookupByVin($ctx->activeTenantType(), $ctx->activeTenantId(), $vin);
            $manufacturer = $vehicle['make'] ?? null;
        }

        $claim = null;

        AuditContext::tag('recall.createClaim');
        DB::transaction(function () use ($request, $uid, $vin, $recallMatchId, $manufacturer, &$claim) {
            $claim = RecallClaim::create([
                'recall_match_id' => $recallMatchId ?: null,
                'vin' => $vin,
                'claim_number' => $request->validated('claim_number'),
                'manufacturer' => $manufacturer,
                'component' => $request->validated('component'),
                'description' => $request->validated('description'),
                'amount' => $request->validated('amount'),
                'status' => 'submitted',
                'status_updated_at' => now(),
                'status_updated_by' => $uid,
                'submitted_at' => now(),
            ]);

            RecallTimelineEvent::create([
                'claim_id' => $claim->id,
                'event_type' => 'claim_created',
                'to_status' => 'submitted',
                'actor_id' => $uid,
                'note' => "Warranty claim created for VIN {$vin}",
                'occurred_at' => now(),
            ]);
        });

        if ($claim !== null) {
            try {
                event(new FeedEventRequested(
                    tenantType: $claim->tenant_type,
                    tenantId: $claim->tenant_id,
                    actorType: 'user',
                    actorId: $uid,
                    sourceType: 'vb-warranty-recall',
                    sourceId: (string) $claim->id,
                    pluginNamespace: 'vb-warranty-recall',
                    eventType: 'warranty.claim.created',
                    summary: "Warranty claim created: {$claim->claim_number}",
                ));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ApiResponse::success(['id' => $claim?->id, 'claim' => $claim]);
    }

    /**
     * GET /api/v1/recall/claims?status=&stalledOnly=&limit=&offset=
     *
     * Ports core listClaims (router.ts:707): claims filtered by status/stalled,
     * each joined with its cost-safe inventory projection by VIN.
     */
    public function apiIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'sometimes|string|max:64',
            'stalledOnly' => 'sometimes|boolean',
            'limit' => 'sometimes|integer|min:1|max:100',
            'offset' => 'sometimes|integer|min:0',
        ]);

        $claims = RecallClaim::query()
            ->whereNull('deleted_at')
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->when($request->boolean('stalledOnly'), fn ($q) => $q->where('is_stalled', true))
            ->orderByDesc('updated_at')
            ->limit((int) ($validated['limit'] ?? 50))
            ->offset((int) ($validated['offset'] ?? 0))
            ->get();

        $inventoryByVin = $this->inventoryByVin($claims->pluck('vin')->all());

        $data = $claims->map(function (RecallClaim $claim) use ($inventoryByVin): array {
            $row = $claim->toArray();
            $row['inventoryVehicle'] = $inventoryByVin[$claim->vin] ?? null;

            return $row;
        })->all();

        return ApiResponse::success(['claims' => $data]);
    }

    /**
     * POST /api/v1/recall/claims/{claimId}/status
     *
     * Ports core updateClaimStatus (router.ts:863) + service.ts::advanceClaimStatus:
     * advance a claim through the ClaimStateMachine (illegal moves rejected 422),
     * set the one-time milestone timestamp, clear the stalled flag, and write a
     * timeline event. Gated recall.claims.write.rooftop.
     */
    public function updateStatus(Request $request, string $claimId): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:submitted,pending,approved,denied,reopened,paid',
            'note' => 'sometimes|nullable|string|max:2000',
        ]);

        $ctx = app(TenantContext::class);
        $uid = $ctx->userId();
        $newStatus = (string) $validated['status'];
        $note = $validated['note'] ?? null;

        /** @var RecallClaim|null $claim */
        $claim = RecallClaim::query()->whereNull('deleted_at')->where('id', $claimId)->first();

        if ($claim === null) {
            return ApiResponse::error('Claim not found', 404);
        }

        $fromStatus = (string) $claim->status;

        try {
            ClaimStateMachine::assertValidTransition($fromStatus, $newStatus);
        } catch (IllegalClaimTransitionException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        AuditContext::tag('recall.updateClaimStatus');
        DB::transaction(function () use ($claim, $claimId, $fromStatus, $newStatus, $note, $uid): void {
            $updates = [
                'status' => $newStatus,
                'status_updated_at' => now(),
                'status_updated_by' => $uid !== '' ? $uid : null,
                'is_stalled' => false,
            ];

            // Milestone timestamps are set ONCE — never rewritten on a later
            // reopen→re-approve cycle (service.ts:337-339).
            if ($newStatus === 'approved' && $claim->approved_at === null) {
                $updates['approved_at'] = now();
            }
            if ($newStatus === 'denied' && $claim->denied_at === null) {
                $updates['denied_at'] = now();
            }
            if ($newStatus === 'paid' && $claim->paid_at === null) {
                $updates['paid_at'] = now();
            }

            $claim->update($updates);

            RecallTimelineEvent::create([
                'claim_id' => $claimId,
                'event_type' => 'claim_status_changed',
                'from_status' => $fromStatus,
                'to_status' => $newStatus,
                'actor_id' => $uid !== '' ? $uid : null,
                'note' => $note,
                'occurred_at' => now(),
            ]);
        });

        return ApiResponse::success(['success' => true]);
    }

    /**
     * POST /api/v1/recall/claims/flag-stalled
     *
     * Ports core runFlagStalledClaims (router.ts:899) + service.ts::flagStalledClaims:
     * flag submitted/pending claims whose status_updated_at is older than the
     * stalledClaimDays setting. Gated recall.settings.write.rooftop.
     */
    public function flagStalled(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stalledDays' => 'sometimes|integer|min:1|max:365',
        ]);

        $stalledDays = isset($validated['stalledDays'])
            ? (int) $validated['stalledDays']
            : (int) (app(PluginSettings::class)->resolve('vb-warranty-recall')['stalledClaimDays'] ?? 15);

        $cutoff = now()->subDays($stalledDays);

        RecallClaim::query()
            ->whereNull('deleted_at')
            ->whereIn('status', ['submitted', 'pending'])
            ->where('is_stalled', false)
            ->where('status_updated_at', '<', $cutoff)
            ->update([
                'is_stalled' => true,
                'stalled_flagged_at' => now(),
                'updated_at' => now(),
            ]);

        return ApiResponse::success(['success' => true]);
    }

    /**
     * GET /api/v1/recall/claims/{claimId}/timeline
     *
     * Ports core getClaimTimeline (router.ts:909): timeline events for a claim,
     * newest-first. Gated recall.view.rooftop.
     */
    public function timeline(string $claimId): JsonResponse
    {
        $events = RecallTimelineEvent::query()
            ->where('claim_id', $claimId)
            ->orderByDesc('occurred_at')
            ->get();

        return ApiResponse::success(['events' => $events]);
    }

    /**
     * One cost-safe directory lookup per distinct non-empty VIN.
     *
     * @param  list<string|null>  $vins
     * @return array<string, array<string, mixed>|null>
     */
    private function inventoryByVin(array $vins): array
    {
        $ctx = app(TenantContext::class);
        $out = [];
        foreach (array_unique(array_filter($vins)) as $vin) {
            $out[$vin] = $this->inventory->lookupByVin(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                (string) $vin,
            );
        }

        return $out;
    }
}
