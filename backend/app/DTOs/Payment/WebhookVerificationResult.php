<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

/**
 * Verified, normalised webhook payload (PRD-SR-PAY-003 §5.1 & §6).
 */
final readonly class WebhookVerificationResult
{
    /**
     * @param  array<string, mixed>  $sanitizedPayload
     */
    public function __construct(
        public string $providerEventId,
        public string $eventType,
        public ?string $merchantOrderId,
        public ?string $externalPaymentId,
        public ?string $refundKey,
        public ?string $providerRefundId,
        public ?string $grossAmount,
        public array $sanitizedPayload,
    ) {}
}
