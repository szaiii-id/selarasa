<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * Everything the movement form needs to show before committing: conversion
 * chain, resulting balance, effective cost, WAC, valuation and anomaly flags.
 */
final readonly class StockMovementPreview
{
    /**
     * @param  list<array<string, mixed>>  $conversionPath
     */
    public function __construct(
        public int $rawMaterialId,
        public int $outletId,
        public string $movementType,
        public ?int $inputUnitId,
        public ?string $inputUnitCode,
        public string $inputQty,
        public ?int $baseUnitId,
        public ?string $baseUnitCode,
        public string $conversionFactor,
        public array $conversionPath,
        public string $qtyDelta,
        public string $stockBefore,
        public string $stockAfter,
        public string $wacBefore,
        public string $wacAfter,
        public ?string $unitCost,
        public ?string $grossTotalCost,
        public ?string $discountAmount,
        public ?string $allocatedExtraCost,
        public ?string $netTotalCost,
        public ?string $costSource,
        public string $valueBefore,
        public string $valueDelta,
        public string $valueAfter,
        public bool $requiresApproval,
        public ?string $variancePercent,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'raw_material_id' => $this->rawMaterialId,
            'outlet_id' => $this->outletId,
            'movement_type' => $this->movementType,
            'input_unit_id' => $this->inputUnitId,
            'input_unit_code' => $this->inputUnitCode,
            'input_qty' => $this->inputQty,
            'base_unit_id' => $this->baseUnitId,
            'base_unit_code' => $this->baseUnitCode,
            'conversion_factor' => $this->conversionFactor,
            'conversion_path' => $this->conversionPath,
            'qty_delta' => $this->qtyDelta,
            'stock_before' => $this->stockBefore,
            'stock_after' => $this->stockAfter,
            'wac_before' => $this->wacBefore,
            'wac_after' => $this->wacAfter,
            'unit_cost' => $this->unitCost,
            'gross_total_cost' => $this->grossTotalCost,
            'discount_amount' => $this->discountAmount,
            'allocated_extra_cost' => $this->allocatedExtraCost,
            'net_total_cost' => $this->netTotalCost,
            'cost_source' => $this->costSource,
            'value_before' => $this->valueBefore,
            'value_delta' => $this->valueDelta,
            'value_after' => $this->valueAfter,
            'requires_approval' => $this->requiresApproval,
            'variance_percent' => $this->variancePercent,
        ];
    }
}
