<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

/**
 * Result of rounding the cash portion (bcmath, 2 decimals).
 */
final readonly class CashRoundingResult
{
    public function __construct(
        public string $roundedAmount,
        public string $roundingAmount,
    ) {}
}
