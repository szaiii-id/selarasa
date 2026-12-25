<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

use App\Models\OrderPayment;

/**
 * Provider-agnostic request to create a dynamic QRIS charge.
 */
final readonly class CreateChargeRequest
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $merchantOrderId,
        public string $amount,
        public string $credentialProfileKey,
        public string $paymentMethod = OrderPayment::METHOD_QRIS,
        public ?int $expirySeconds = null,
        public ?string $acquirer = null,
        public array $metadata = [],
    ) {}
}
