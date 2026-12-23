<?php

declare(strict_types=1);

namespace App\DTOs\Order;

use InvalidArgumentException;

/**
 * One payment instruction sent with a checkout request.
 *
 * `cash_received` is the tendered amount and only applies to cash. References
 * are metadata only: the server decides `provider` and `external_payment_id`.
 */
final readonly class CheckoutPaymentData
{
    public function __construct(
        public string $paymentMethod,
        public string $amount,
        public ?string $cashReceived = null,
        public ?string $externalReference = null,
        public ?string $referenceNumber = null,
        public ?string $issuerLabel = null,
        public ?string $cardLast4 = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['payment_method', 'amount'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required payment field: {$field}.");
            }
        }

        return new self(
            paymentMethod: strtolower(trim((string) $data['payment_method'])),
            amount: trim((string) $data['amount']),
            cashReceived: isset($data['cash_received']) ? trim((string) $data['cash_received']) : null,
            externalReference: isset($data['external_reference']) ? trim((string) $data['external_reference']) : null,
            referenceNumber: isset($data['reference_number']) ? trim((string) $data['reference_number']) : null,
            issuerLabel: isset($data['issuer_label']) ? trim((string) $data['issuer_label']) : null,
            cardLast4: isset($data['card_last4']) ? trim((string) $data['card_last4']) : null,
        );
    }

    /**
     * Canonical payload for the idempotency fingerprint. Order is preserved by
     * the caller on purpose: a reordered retry must conflict.
     *
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'payment_method' => $this->paymentMethod,
            'amount' => $this->amount,
            'cash_received' => $this->cashReceived,
            'external_reference' => $this->externalReference,
            'reference_number' => $this->referenceNumber,
            'issuer_label' => $this->issuerLabel,
            'card_last4' => $this->cardLast4,
        ];
    }
}
