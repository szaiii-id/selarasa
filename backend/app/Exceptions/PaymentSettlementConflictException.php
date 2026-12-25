<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Deterministic business conflict during gateway settlement (TX 2). The
 * payment is safely recorded as `captured_unsettled` with this reason; it is
 * never returned as an HTTP 5xx to the provider.
 */
final class PaymentSettlementConflictException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($detail ?? $reason);
    }
}
