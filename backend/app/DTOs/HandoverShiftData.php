<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

final readonly class HandoverShiftData
{
    public function __construct(
        public string $toUserId,
        public string $toUserPin,
        public string $pinCode,
        public float $amountCounted,
        public ?string $notes = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['to_user_id', 'to_user_pin', 'pin_code', 'amount_counted'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        return new self(
            toUserId: $data['to_user_id'],
            toUserPin: $data['to_user_pin'],
            pinCode: $data['pin_code'],
            amountCounted: (float) $data['amount_counted'],
            notes: $data['notes'] ?? null,
        );
    }
}
