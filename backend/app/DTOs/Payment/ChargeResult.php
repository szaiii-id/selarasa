<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

use DateTimeImmutable;

/**
 * Normalised dynamic QRIS charge returned by a gateway adapter.
 */
final readonly class ChargeResult
{
    /**
     * @param  array<string, mixed>  $sanitizedRawResponse
     */
    public function __construct(
        public string $externalPaymentId,
        public string $qrString,
        public ?string $qrImageUrl,
        public ?DateTimeImmutable $providerExpiresAt,
        public array $sanitizedRawResponse = [],
    ) {}
}
