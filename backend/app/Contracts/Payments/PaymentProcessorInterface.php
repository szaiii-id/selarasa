<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\DTOs\Payment\PaymentContext;
use App\DTOs\Payment\ProcessedPayments;

/**
 * Payment rail abstraction.
 *
 * Phase 2 has a single manual implementation; phase 3 adds a gateway
 * processor without touching OrderCheckoutService.
 */
interface PaymentProcessorInterface
{
    public function process(PaymentContext $context): ProcessedPayments;
}
