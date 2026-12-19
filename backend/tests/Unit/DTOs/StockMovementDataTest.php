<?php

use App\DTOs\StockMovementData;

it('creates from array and casts fields', function () {
    $dto = StockMovementData::fromArray([
        'raw_material_id' => '7',
        'movement_type' => 'OUT',
        'quantity' => '2.5',
        'reason' => 'Pemakaian',
        'reference_id' => 'REF-1',
        'ignored' => true,
    ]);

    expect($dto->rawMaterialId)->toBe(7)
        ->and($dto->movementType)->toBe('OUT')
        ->and($dto->quantity)->toBe(2.5)
        ->and($dto->reason)->toBe('Pemakaian')
        ->and($dto->referenceId)->toBe('REF-1');
});

it('defaults reference_id to null when missing', function () {
    $dto = StockMovementData::fromArray([
        'raw_material_id' => 1,
        'movement_type' => 'IN',
        'quantity' => 1,
        'reason' => 'Masuk',
    ]);

    expect($dto->referenceId)->toBeNull();
});

it('throws when required field is missing', function () {
    StockMovementData::fromArray([
        'raw_material_id' => 1,
        'movement_type' => 'IN',
        'quantity' => 1,
    ]);
})->throws(InvalidArgumentException::class);
