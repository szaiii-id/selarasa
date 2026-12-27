<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

use DateTimeImmutable;

final readonly class RemoteChargeResult
{
    /**
     * @param  array<string, mixed>  $instructionPayload
     * @param  array<string, mixed>  $sanitizedRawResponse
     */
    public function __construct(
        public ?string $externalPaymentId,
        public array $instructionPayload,
        public ?DateTimeImmutable $providerExpiresAt = null,
        public array $sanitizedRawResponse = [],
    ) {}
}
