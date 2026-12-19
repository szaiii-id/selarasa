<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

final readonly class StockMovementData
{
    public function __construct(
        public int $rawMaterialId,
        public string $movementType,
        public float $quantity,
        public string $reason,
        public ?string $referenceId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['raw_material_id', 'movement_type', 'quantity', 'reason'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        return new self(
            rawMaterialId: (int) $data['raw_material_id'],
            movementType: $data['movement_type'],
            quantity: (float) $data['quantity'],
            reason: $data['reason'],
            referenceId: $data['reference_id'] ?? null,
        );
    }
}
