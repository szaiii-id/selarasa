<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

/**
 * Normalised status of one gateway charge (read-only fetch or cancel).
 */
final readonly class GatewayStatusResult
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CAPTURED = 'captured';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public const STATUS_UNKNOWN = 'unknown';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    /**
     * @param  array<string, mixed>  $sanitizedRawResponse
     */
    public function __construct(
        public string $status,
        public ?string $capturedAmount = null,
        public ?string $externalPaymentId = null,
        public array $sanitizedRawResponse = [],
        public ?string $failureReason = null,
        public ?string $fraudStatus = null,
        public ?string $maskedCard = null,
        public ?string $cardType = null,
        public ?string $cardBank = null,
        public ?string $approvalCode = null,
    ) {}
}
