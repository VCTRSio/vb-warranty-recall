<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

/**
 * Warranty-recall MATCH status guard.
 *
 * Ported from core service.ts::advanceRecallStatus (197-260). Core has NO recall
 * state machine — only claims have one, deliberately. advanceRecallStatus does
 * NOT validate the from→to ordering: it accepts any status that is a member of
 * the Zod status enum and applies ONLY one inline rule, the open-count decrement
 * guard at service.ts:243-251 (terminal set = `repair_completed`, `claim_paid`).
 *
 * We therefore accept any legal-enum target status (rejecting only an UNKNOWN /
 * garbage status, exactly as core's Zod enum does) and lift the decrement guard
 * verbatim. No funnel ordering is enforced — a forward skip such as
 * `identified → repair_completed`, which core accepts, is accepted here too.
 */
final class RecallStateMachine
{
    /**
     * Known recall-match statuses — the members of core's Zod status enum. A
     * target status outside this set is rejected (an UNKNOWN status is illegal);
     * any member is a legal target regardless of the current status.
     *
     * @var list<string>
     */
    public const KNOWN_STATUSES = [
        'identified',
        'outreach_attempted',
        'appointment_scheduled',
        'in_for_repair',
        'repair_completed',
        'claim_filed',
        'claim_paid',
    ];

    /**
     * Terminal statuses — the open-count guard treats these as "no longer open".
     * Matches the comment at core service.ts:243-251.
     *
     * @var list<string>
     */
    public const TERMINAL_STATUSES = ['repair_completed', 'claim_paid'];

    /**
     * Whether $status is a member of the known status enum. Core bounds the
     * target status with a Zod enum; anything outside it is rejected.
     */
    public static function isKnownStatus(string $status): bool
    {
        return in_array($status, self::KNOWN_STATUSES, true);
    }

    /**
     * Throws when the target status is not a member of the known status enum.
     * There is no from→to ordering check — core accepts any legal-enum target.
     */
    public static function assertValidTransition(string $from, string $to): void
    {
        if (! self::isKnownStatus($to)) {
            throw new IllegalRecallTransitionException(
                "Unknown recall status: {$to}. Valid statuses: ".implode(', ', self::KNOWN_STATUSES),
            );
        }
    }

    /**
     * Whether advancing $from → $to should decrement the campaign's
     * open_match_count. Ported verbatim from service.ts:248-251: decrement only
     * when the NEW status is terminal AND the OLD status was not already
     * terminal — so the count is never decremented twice (e.g. on
     * repair_completed → claim_paid).
     */
    public static function shouldDecrementOpenCount(string $from, string $to): bool
    {
        return in_array($to, self::TERMINAL_STATUSES, true)
            && ! in_array($from, self::TERMINAL_STATUSES, true);
    }
}
