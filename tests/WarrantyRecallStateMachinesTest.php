<?php

declare(strict_types=1);

use Vctrs\Plugins\VbWarrantyRecall\Support\ClaimStateMachine;
use Vctrs\Plugins\VbWarrantyRecall\Support\IllegalClaimTransitionException;
use Vctrs\Plugins\VbWarrantyRecall\Support\IllegalRecallTransitionException;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallStateMachine;
use Vctrs\Plugins\VbWarrantyRecall\Support\RecallVinFilter;

require_once __DIR__.'/wr_bootstrap.php';

/**
 * PRESERVED support classes (pure unit — no DB): the strict ClaimStateMachine (illegal → 422 via
 * IllegalClaimTransitionException), the enum-only RecallStateMachine (unknown → 422; open-count
 * decrement guard), and the RecallVinFilter (11..17-char VINs, upper-cased + de-duped, order kept).
 */

// ── ClaimStateMachine ─────────────────────────────────────────────────────────

it('ClaimStateMachine accepts every legal transition from claim-state-machine.ts', function () {
    $legal = [
        ['submitted', 'pending'], ['submitted', 'approved'], ['submitted', 'denied'],
        ['pending', 'approved'], ['pending', 'denied'],
        ['approved', 'paid'], ['approved', 'reopened'],
        ['denied', 'reopened'],
        ['reopened', 'pending'], ['reopened', 'approved'], ['reopened', 'denied'],
        ['paid', 'reopened'],
    ];

    foreach ($legal as [$from, $to]) {
        expect(ClaimStateMachine::isValidTransition($from, $to))->toBeTrue();
    }
});

it('ClaimStateMachine rejects illegal transitions (denied→paid, reopened→paid, submitted→reopened, paid→approved)', function () {
    expect(ClaimStateMachine::isValidTransition('denied', 'paid'))->toBeFalse()
        ->and(ClaimStateMachine::isValidTransition('reopened', 'paid'))->toBeFalse()
        ->and(ClaimStateMachine::isValidTransition('submitted', 'reopened'))->toBeFalse()
        ->and(ClaimStateMachine::isValidTransition('paid', 'approved'))->toBeFalse();
});

it('ClaimStateMachine rejects self-transitions (no-op writes are not progress)', function () {
    expect(ClaimStateMachine::isValidTransition('approved', 'approved'))->toBeFalse()
        ->and(ClaimStateMachine::isValidTransition('submitted', 'submitted'))->toBeFalse();
});

it('ClaimStateMachine assertValidTransition throws on an illegal move', function () {
    expect(fn () => ClaimStateMachine::assertValidTransition('denied', 'paid'))
        ->toThrow(IllegalClaimTransitionException::class)
        ->and(fn () => ClaimStateMachine::assertValidTransition('submitted', 'approved'))
        ->not->toThrow(Exception::class);
});

// ── RecallStateMachine ────────────────────────────────────────────────────────

it('RecallStateMachine accepts any known-enum target status (no from→to ordering, matches core)', function () {
    expect(fn () => RecallStateMachine::assertValidTransition('identified', 'repair_completed'))->not->toThrow(Exception::class)
        ->and(fn () => RecallStateMachine::assertValidTransition('repair_completed', 'identified'))->not->toThrow(Exception::class)
        ->and(RecallStateMachine::isKnownStatus('outreach_attempted'))->toBeTrue();
});

it('RecallStateMachine rejects an unknown / garbage target status', function () {
    expect(RecallStateMachine::isKnownStatus('not_a_status'))->toBeFalse()
        ->and(fn () => RecallStateMachine::assertValidTransition('identified', 'not_a_status'))
        ->toThrow(IllegalRecallTransitionException::class);
});

it('RecallStateMachine flags repair_completed and claim_paid as terminal (open-count guard)', function () {
    expect(RecallStateMachine::shouldDecrementOpenCount('in_for_repair', 'repair_completed'))->toBeTrue()
        ->and(RecallStateMachine::shouldDecrementOpenCount('repair_completed', 'claim_paid'))->toBeFalse()
        ->and(RecallStateMachine::shouldDecrementOpenCount('claim_paid', 'claim_paid'))->toBeFalse()
        ->and(RecallStateMachine::shouldDecrementOpenCount('identified', 'outreach_attempted'))->toBeFalse();
});

// ── RecallVinFilter ───────────────────────────────────────────────────────────

it('RecallVinFilter keeps 11..17-char VINs, upper-cases + de-dupes, preserving first-seen order', function () {
    $out = RecallVinFilter::build([
        ' 1hgcv1f34la999888 ', // valid (17) → upper
        'SHORT',               // 5 chars → dropped
        '1HGCV1F34LA999888',   // dup → dropped
        '12345678901',         // 11 chars → kept
        '123456789012345678',  // 18 chars → dropped
    ]);

    expect($out)->toBe(['1HGCV1F34LA999888', '12345678901']);
});
