<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

use RuntimeException;

/**
 * Thrown by RecallStateMachine when an illegal match-status transition is
 * attempted. The controller maps this to an HTTP 422 (unprocessable entity) —
 * the funnel move is well-formed input but semantically invalid.
 */
final class IllegalRecallTransitionException extends RuntimeException {}
