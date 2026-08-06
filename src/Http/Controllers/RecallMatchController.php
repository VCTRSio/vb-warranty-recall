<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Http\Controllers;

use App\Events\TaskRequested;
use App\Http\Controllers\Controller;
use App\Plugins\PluginSettings;
use App\Rbac\PermissionResolver;
use App\Support\ApiResponse;
use App\Support\CustomerDirectory;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\Gamification\GamificationService;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallCampaign;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallMatch;
use Vctrs\Plugins\VbWarrantyRecall\Models\RecallTimelineEvent;
use Vctrs\Plugins\VbWarrantyRecall\Support\IllegalRecallTransitionException;
use Vctrs\Plugins\VbWarrantyRecall\Support\InventoryResolver;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallRelation;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallStateMachine;

/**
 * Session-authed /api/v1/recall/matches/* recall-MATCH workflow endpoints.
 * Ports core router.ts listOpenRecalls / updateRecallStatus / getRecallTimeline
 * and service.ts::advanceRecallStatus.
 *
 * Reads (list / timeline) are gated recall.view.rooftop; updateRecallStatus is
 * gated recall.outreach.create.rooftop — enforced by the route middleware.
 *
 * The inventory join goes through the cost-safe cross-plugin InventoryResolver seam
 * (wrapping InventoryDirectory) so dealer cost columns invoice/msrp can never leak
 * and an absent/disabled inventory-hub degrades to a null inventoryVehicle rather
 * than fataling. This controller never references the InventoryHub InventoryVehicle
 * model directly. Gamification is optional too — points are awarded only when the
 * gamification plugin's service class is present (guarded no-op otherwise).
 */
class RecallMatchController extends Controller
{
    /**
     * Reward points per milestone. Lifted verbatim from core router.ts:382-387 —
     * strongest reward for completing a repair so reps push the funnel through.
     *
     * @var array<string, int>
     */
    private const REWARD_POINTS = [
        'outreach_attempted' => 2,
        'appointment_scheduled' => 5,
        'in_for_repair' => 8,
        'repair_completed' => 15,
    ];

    public function __construct(private readonly InventoryResolver $inventory) {}

    /**
     * GET /api/v1/recall/matches?severity=&status=&limit=&offset=
     *
     * List recall matches filtered by severity/status, each joined with its
     * cost-safe inventory projection by VIN. Mirrors core listOpenRecalls.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'severity' => 'sometimes|in:high,medium,low',
            'status' => 'sometimes|string|max:64',
            'limit' => 'sometimes|integer|min:1|max:100',
            'offset' => 'sometimes|integer|min:0',
        ]);

        $ctx = app(TenantContext::class);

        $matches = RecallMatch::query()
            ->when(isset($validated['severity']), fn ($q) => $q->where('severity', $validated['severity']))
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->orderByDesc('created_at')
            ->limit((int) ($validated['limit'] ?? 50))
            ->offset((int) ($validated['offset'] ?? 0))
            ->get();

        // Cost-safe inventory join: one directory lookup per distinct VIN.
        $inventoryByVin = [];
        foreach (array_unique(array_filter($matches->pluck('vin')->all())) as $vin) {
            $inventoryByVin[$vin] = $this->inventory->lookupByVin(
                $ctx->activeTenantType(),
                $ctx->activeTenantId(),
                (string) $vin,
            );
        }

        // PII gate — the SERVER decides. CustomerDirectory returns id+display_name always, and
        // email+phone ONLY when $canViewPii === true (mirrors staff-hub's EmployeeController split).
        // Import App\Rbac\PermissionResolver (NOT App\Support) and read TenantContext::permissions()
        // — this is NOT $user->can().
        $canViewPii = app(PermissionResolver::class)->grants(
            $ctx->permissions(), 'customer.pii.view.rooftop',
        );

        // Batch: every match's reference edges in ONE query (kills N+1).
        $linksByMatch = app(EntityReferenceService::class)->resolveManyForSources(
            $ctx->activeTenantType(), $ctx->activeTenantId(),
            RecallRelation::MATCH_SOURCE_TYPE, $matches->pluck('id')->all(),
        );

        // Resolve every distinct customer in ONE batch read (core CustomerDirectory::lookupMany —
        // returns a map keyed by customer id, PII-gated by the 4th arg; unknown/soft-deleted/
        // cross-tenant ids are omitted, so the downstream `?? null` still holds). Kills the N+1.
        $customerIds = array_values(array_unique(array_filter($matches->pluck('customer_id')->all())));
        $customersById = app(CustomerDirectory::class)->lookupMany(
            $ctx->activeTenantType(), $ctx->activeTenantId(), $customerIds, $canViewPii,
        );

        $data = $matches->map(function (RecallMatch $match) use ($inventoryByVin, $linksByMatch, $customersById): array {
            $row = $match->toArray();
            $row['inventoryVehicle'] = $inventoryByVin[$match->vin] ?? null;
            $row['customer'] = $match->customer_id ? ($customersById[$match->customer_id] ?? null) : null;
            $row['links'] = $linksByMatch[$match->id] ?? [];

            return $row;
        })->all();

        return ApiResponse::success(['matches' => $data]);
    }

    /**
     * POST /api/v1/recall/matches/{matchId}/status
     *
     * Advance a match through the recall funnel. Ports core updateRecallStatus +
     * service.ts::advanceRecallStatus: accepts any legal-enum target status,
     * writes a status_changed timeline event, decrements the campaign
     * open_match_count on first leaving an open status, and awards gamification
     * points.
     *
     * QOL DIVERGENCE (intentional break from strict 1:1 — wiring incomplete core):
     * core declares the `autoCreateOutreachTasks` setting (manifest default true)
     * and its README documents "auto-create outreach tasks via plugin/task.requested",
     * but core NEVER fires a task at runtime (the feature was outlined, not wired).
     * This port completes it: when the setting is on, an outreach TaskRequested is
     * emitted. See docs/superpowers/qol-divergences.md.
     */
    public function updateStatus(Request $request, string $matchId): JsonResponse
    {
        $validated = $request->validate([
            'status' => [
                'required',
                'in:identified,outreach_attempted,appointment_scheduled,in_for_repair,repair_completed,claim_filed,claim_paid',
            ],
            'note' => 'sometimes|nullable|string|max:2000',
        ]);

        $ctx = app(TenantContext::class);
        $uid = $ctx->userId();
        $newStatus = (string) $validated['status'];
        $note = $validated['note'] ?? null;

        /** @var RecallMatch|null $match */
        $match = RecallMatch::query()->where('id', $matchId)->first();

        if ($match === null) {
            return ApiResponse::error('Recall match not found', 404);
        }

        $fromStatus = (string) $match->status;

        try {
            RecallStateMachine::assertValidTransition($fromStatus, $newStatus);
        } catch (IllegalRecallTransitionException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        DB::transaction(function () use ($match, $matchId, $fromStatus, $newStatus, $note, $uid): void {
            $match->update([
                'status' => $newStatus,
                'status_updated_at' => now(),
                'status_updated_by' => $uid !== '' ? $uid : null,
            ]);

            RecallTimelineEvent::create([
                'recall_match_id' => $matchId,
                'event_type' => 'status_changed',
                'from_status' => $fromStatus,
                'to_status' => $newStatus,
                'actor_id' => $uid !== '' ? $uid : null,
                'note' => $note,
                'occurred_at' => now(),
            ]);

            // Open-count decrement guard — only when first leaving an open status.
            // Atomic GREATEST(... - 1, 0) matches core service.ts:255.
            if (RecallStateMachine::shouldDecrementOpenCount($fromStatus, $newStatus)) {
                RecallCampaign::query()
                    ->where('campaign_number', $match->campaign_number)
                    ->update([
                        'open_match_count' => DB::raw('GREATEST(open_match_count - 1, 0)'),
                        'updated_at' => now(),
                    ]);
            }
        });

        // Gamification: award points for outreach milestones (core router.ts:382-402).
        // Guarded — the gamification plugin STAYS in-tree and resolves in-process when present,
        // but an absent/uninstalled gamification is a no-op (class_exists prevents a container fatal).
        $points = self::REWARD_POINTS[$newStatus] ?? null;
        if ($points !== null && $uid !== '' && class_exists(GamificationService::class)) {
            try {
                app(GamificationService::class)->award(
                    userId: $uid,
                    tenantType: $ctx->activeTenantType(),
                    tenantId: $ctx->activeTenantId(),
                    eventKey: "recall.{$newStatus}",
                    sourcePlugin: 'vb-warranty-recall',
                    sourceRef: $matchId,
                    reason: 'Recall status → '.str_replace('_', ' ', $newStatus),
                    defaultPoints: $points,
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // QOL DIVERGENCE (see method docblock): core outlines autoCreateOutreachTasks
        // but never fires a task. We complete it — a tasks-plugin listener inserts the
        // row (a system user backs system-actor requests). Report-and-continue so a
        // tasks failure can't roll back the status write.
        if ($this->autoCreateOutreachTasks()) {
            try {
                event(new TaskRequested(
                    pluginNamespace: 'vb-warranty-recall',
                    tenantType: (string) $match->tenant_type,
                    tenantId: (string) $match->tenant_id,
                    requestedBy: $uid !== '' ? $uid : TenantContext::SYSTEM_ACTOR,
                    title: "Recall outreach: VIN {$match->vin}",
                    description: "Recall {$match->campaign_number} moved to ".str_replace('_', ' ', $newStatus).'.',
                    traceId: $ctx->traceId(),
                ));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ApiResponse::success(['success' => true]);
    }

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

    /**
     * The `autoCreateOutreachTasks` plugin setting (manifest default true). Gates the
     * QOL outreach-task emission above. Core declares this key but never reads it.
     */
    private function autoCreateOutreachTasks(): bool
    {
        $settings = app(PluginSettings::class)->resolve('vb-warranty-recall');

        return (bool) ($settings['autoCreateOutreachTasks'] ?? true);
    }

    /**
     * GET /api/v1/recall/matches/{matchId}/timeline
     *
     * Timeline events for a match, newest-first. Mirrors core getRecallTimeline.
     */
    public function timeline(string $matchId): JsonResponse
    {
        $events = RecallTimelineEvent::query()
            ->where('recall_match_id', $matchId)
            ->orderByDesc('occurred_at')
            ->get();

        return ApiResponse::success(['events' => $events]);
    }
}
