<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

final readonly class StartShiftData
{
    public function __construct(
        public int $shiftId,
        public string $openingBalance,
        public string $pinCode,
        public ?string $notes = null,
        public ?int $outletId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['shift_id', 'opening_balance', 'pin_code'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        return new self(
            shiftId: (int) $data['shift_id'],
            openingBalance: trim((string) $data['opening_balance']),
            pinCode: $data['pin_code'],
            notes: $data['notes'] ?? null,
            outletId: isset($data['outlet_id']) ? (int) $data['outlet_id'] : null,
        );
    }
}
