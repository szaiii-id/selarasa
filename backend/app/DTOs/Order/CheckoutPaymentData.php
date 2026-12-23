<?php

declare(strict_types=1);

namespace App\DTOs\Order;

use InvalidArgumentException;

/**
 * Payment instruction sent with a checkout request.
 */
final readonly class CheckoutPaymentData
{
    public function __construct(
        public string $method,
        public ?string $cashReceived = null,
        public ?string $externalReference = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (! array_key_exists('method', $data)) {
            throw new InvalidArgumentException('The payment method is required.');
        }

        return new self(
            method: strtolower(trim((string) $data['method'])),
            cashReceived: isset($data['cash_received']) ? trim((string) $data['cash_received']) : null,
            externalReference: isset($data['external_reference'])
                ? trim((string) $data['external_reference'])
                : null,
        );
    }
}
