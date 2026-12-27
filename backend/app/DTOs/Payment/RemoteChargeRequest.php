<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

final readonly class RemoteChargeRequest
{
    public function __construct(
        public string $merchantOrderId,
        public string $amount,
        public string $credentialProfileKey,
        public string $paymentMethod,
        public ?string $provider = null,
        public int $expirySeconds = 900,
        public ?string $returnUrl = null,
    ) {}
}
