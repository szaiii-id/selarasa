<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

/**
 * Outcome of the payment processor: normalised lines plus the rounding that
 * goes into orders.rounding_amount.
 */
final readonly class ProcessedPayments
{
    /**
     * @param  list<ProcessedPaymentLine>  $lines
     */
    public function __construct(
        public array $lines,
        public string $roundingAmount,
        public string $totalPaid,
    ) {}
}
