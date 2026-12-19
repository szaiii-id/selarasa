<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

final readonly class StockMovementData
{
    public function __construct(
        public int $rawMaterialId,
        public string $movementType,
        public ?float $quantity,
        public string $reason,
        public ?string $referenceId = null,
        public ?string $inputQty = null,
        public ?int $inputUnitId = null,
        public ?string $costInputMode = null,
        public ?string $grossTotalCost = null,
        public ?string $unitCost = null,
        public ?string $discountAmount = null,
        public ?string $allocatedExtraCost = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['raw_material_id', 'movement_type', 'reason'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        if (! array_key_exists('quantity', $data) && ! array_key_exists('input_qty', $data)) {
            throw new InvalidArgumentException('Missing required field: quantity or input_qty.');
        }

        return new self(
            rawMaterialId: (int) $data['raw_material_id'],
            movementType: $data['movement_type'],
            quantity: isset($data['quantity']) ? (float) $data['quantity'] : null,
            reason: $data['reason'],
            referenceId: $data['reference_id'] ?? null,
            inputQty: isset($data['input_qty']) ? (string) $data['input_qty'] : null,
            inputUnitId: isset($data['input_unit_id']) ? (int) $data['input_unit_id'] : null,
            costInputMode: $data['cost_input_mode'] ?? null,
            grossTotalCost: isset($data['gross_total_cost']) ? (string) $data['gross_total_cost'] : null,
            unitCost: isset($data['unit_cost']) ? (string) $data['unit_cost'] : null,
            discountAmount: isset($data['discount_amount']) ? (string) $data['discount_amount'] : null,
            allocatedExtraCost: isset($data['allocated_extra_cost']) ? (string) $data['allocated_extra_cost'] : null,
        );
    }
}
