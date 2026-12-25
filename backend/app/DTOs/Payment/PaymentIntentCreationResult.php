<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

use App\Models\PaymentIntent;

/**
 * Result of creating (or replaying) a POS payment intent.
 */
final readonly class PaymentIntentCreationResult
{
    public function __construct(
        public PaymentIntent $intent,
        public bool $replayed = false,
    ) {}
}
