<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

use RuntimeException;

/**
 * Thrown by ClaimStateMachine when an illegal claim-status transition is
 * attempted. The controller maps this to an HTTP 422 (unprocessable entity) —
 * the status move is well-formed input but semantically invalid.
 */
final class IllegalClaimTransitionException extends RuntimeException {}
