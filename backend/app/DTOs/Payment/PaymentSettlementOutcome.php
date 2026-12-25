<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

/**
 * Outcome of one settlement attempt (TX 2).
 */
final readonly class PaymentSettlementOutcome
{
    public const OUTCOME_SETTLED = 'settled';

    public const OUTCOME_UNSETTLED = 'captured_unsettled';

    public const OUTCOME_SKIPPED = 'skipped';

    public function __construct(
        public string $outcome,
        public ?int $orderId = null,
        public ?string $reason = null,
    ) {}

    public function isSettled(): bool
    {
        return $this->outcome === self::OUTCOME_SETTLED;
    }
}
