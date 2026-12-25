<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

use App\Models\PaymentRefund;

/**
 * Result of creating a gateway refund request, including idempotent replays.
 */
final readonly class PaymentRefundCreationResult
{
    public function __construct(
        public PaymentRefund $refund,
        public bool $replayed = false,
    ) {}
}
