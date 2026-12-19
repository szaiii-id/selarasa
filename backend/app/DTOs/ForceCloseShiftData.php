<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

final readonly class ForceCloseShiftData
{
    public function __construct(
        public float $expectedBalance,
        public ?float $closingBalance,
        public string $notes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['expected_balance', 'notes'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        return new self(
            expectedBalance: (float) $data['expected_balance'],
            closingBalance: array_key_exists('closing_balance', $data) && $data['closing_balance'] !== null
                ? (float) $data['closing_balance']
                : null,
            notes: $data['notes'],
        );
    }
}
