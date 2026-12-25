<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

/**
 * Normalised payment row ready to be persisted.
 */
final readonly class ProcessedPaymentLine
{
    public function __construct(
        public string $paymentMethod,
        public string $provider,
        public string $paymentStatus,
        public string $amount,
        public ?string $cashReceived,
        public string $changeAmount,
        public ?string $externalReference,
        public ?string $referenceNumber,
        public ?string $issuerLabel,
        public ?string $cardLast4,
        public ?int $paymentIntentId = null,
        public ?int $mdrRateId = null,
        public ?string $mdrPercentRateSnapshot = null,
        public ?string $mdrFixedFeeSnapshot = null,
        public ?string $mdrAmount = null,
        public ?string $feeBearer = null,
        public ?string $netSettlementAmount = null,
        public ?string $externalPaymentId = null,
    ) {}
}
