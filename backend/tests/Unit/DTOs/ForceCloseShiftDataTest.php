<?php

use App\DTOs\ForceCloseShiftData;

it('creates from array with an optional bcmath closing balance', function () {
    $dto = ForceCloseShiftData::fromArray([
        'expected_version' => '2',
        'closing_balance' => '90000',
        'notes' => 'cashier unreachable',
        'extra' => true,
    ]);

    expect($dto->expectedVersion)->toBe(2)
        ->and($dto->closingBalance)->toBe('90000')
        ->and($dto->notes)->toBe('cashier unreachable');
});

it('allows nullable closing_balance and defaults to null', function () {
    $dto = ForceCloseShiftData::fromArray([
        'expected_version' => 0,
        'notes' => 'reason',
    ]);

    expect($dto->closingBalance)->toBeNull();
});

it('throws when required field is missing', function () {
    ForceCloseShiftData::fromArray(['expected_version' => 0]);
})->throws(InvalidArgumentException::class);
