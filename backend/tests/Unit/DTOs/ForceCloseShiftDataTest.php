<?php

use App\DTOs\ForceCloseShiftData;

it('creates from array and casts fields', function () {
    $dto = ForceCloseShiftData::fromArray([
        'expected_balance' => '100000',
        'closing_balance' => '90000',
        'notes' => 'cashier unreachable',
        'extra' => true,
    ]);

    expect($dto->expectedBalance)->toBe(100000.0)
        ->and($dto->closingBalance)->toBe(90000.0)
        ->and($dto->notes)->toBe('cashier unreachable');
});

it('allows nullable closing_balance and defaults to null', function () {
    $dto = ForceCloseShiftData::fromArray([
        'expected_balance' => 1000,
        'notes' => 'reason',
    ]);

    expect($dto->closingBalance)->toBeNull();
});

it('throws when required field is missing', function () {
    ForceCloseShiftData::fromArray(['expected_balance' => 1000]);
})->throws(InvalidArgumentException::class);
