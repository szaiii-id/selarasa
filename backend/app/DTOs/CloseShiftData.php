<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

final readonly class CloseShiftData
{
    public function __construct(
        public float $expectedBalance,
        public float $closingBalance,
        public string $pinCode,
        public ?string $notes = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['expected_balance', 'closing_balance', 'pin_code'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        return new self(
            expectedBalance: (float) $data['expected_balance'],
            closingBalance: (float) $data['closing_balance'],
            pinCode: $data['pin_code'],
            notes: $data['notes'] ?? null,
        );
    }
}
