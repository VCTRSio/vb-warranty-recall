<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

/**
 * Warranty-recall CLAIM status state machine.
 *
 * Ported VERBATIM from core claim-state-machine.ts (T2A-21, 2026-05-04 audit).
 * Unlike recall matches — whose ordering core deliberately leaves unvalidated —
 * claims DO get a strict state machine because core ships this map on purpose:
 * before it, advanceClaimStatus accepted any Zod-enum member, so illegal moves
 * like denied → paid were silently written and the milestone timestamps
 * (approvedAt / paidAt / deniedAt) were rewritten on every call, destroying the
 * original event time.
 *
 * The transitions encoded below match the OEM workflow:
 *
 *   submitted → pending    — claim acknowledged
 *   submitted → approved   — auto-approved
 *   submitted → denied     — rejected outright
 *   pending   → approved
 *   pending   → denied
 *   approved  → paid       — happy path
 *   approved  → reopened   — rollback after error
 *   denied    → reopened   — re-submit
 *   reopened  → pending / approved / denied  — back into the funnel
 *   paid      → reopened   — payment dispute
 *
 * Self-transitions are rejected (no-op writes are not real progress and would
 * clobber statusUpdatedAt for nothing). `paid` and `denied` are the only
 * terminal-ish states; both have `reopened` as the escape hatch.
 */
final class ClaimStateMachine
{
    /**
     * Legal next states keyed by current status. Ported verbatim from
     * claim-state-machine.ts:33-40 (VALID_TRANSITIONS).
     *
     * @var array<string, list<string>>
     */
    public const VALID_TRANSITIONS = [
        'submitted' => ['pending', 'approved', 'denied'],
        'pending' => ['approved', 'denied'],
        'approved' => ['paid', 'reopened'],
        'denied' => ['reopened'],
        'reopened' => ['pending', 'approved', 'denied'],
        'paid' => ['reopened'],
    ];

    /**
     * Terminal-ish statuses. Both escape only via `reopened`. Ported from
     * claim-state-machine.ts:47 (CLAIM_TERMINAL_STATUSES).
     *
     * @var list<string>
     */
    public const TERMINAL_STATUSES = ['paid', 'denied'];

    /**
     * Whether $from → $to is a legal transition. Self-transitions are always
     * illegal (claim-state-machine.ts:42-45).
     */
    public static function isValidTransition(string $from, string $to): bool
    {
        if ($from === $to) {
            return false;
        }

        return in_array($to, self::VALID_TRANSITIONS[$from] ?? [], true);
    }

    /**
     * Throws when the proposed transition is illegal (claim-state-machine.ts:53-60).
     * The controller maps the exception to HTTP 422.
     */
    public static function assertValidTransition(string $from, string $to): void
    {
        if (! self::isValidTransition($from, $to)) {
            $valid = self::VALID_TRANSITIONS[$from] ?? [];

            throw new IllegalClaimTransitionException(
                "Illegal claim transition: {$from} → {$to}. Valid next states from {$from}: "
                .($valid === [] ? '(none)' : implode(', ', $valid)),
            );
        }
    }
}
