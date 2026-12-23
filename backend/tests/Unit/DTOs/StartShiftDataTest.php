<?php

use App\DTOs\StartShiftData;

it('creates from array and keeps money as a string', function () {
    $dto = StartShiftData::fromArray([
        'shift_id' => '2',
        'opening_balance' => '150000.50',
        'pin_code' => '123456',
        'notes' => '  catatan  ',
        'extra' => 'ignored',
    ]);

    expect($dto->shiftId)->toBe(2)
        ->and($dto->openingBalance)->toBe('150000.50')
        ->and($dto->pinCode)->toBe('123456')
        ->and($dto->notes)->toBe('  catatan  ');
});

it('defaults notes to null when missing', function () {
    $dto = StartShiftData::fromArray([
        'shift_id' => 1,
        'opening_balance' => 0,
        'pin_code' => '000000',
    ]);

    expect($dto->openingBalance)->toBe('0')
        ->and($dto->notes)->toBeNull();
});

it('throws when required field is missing', function () {
    StartShiftData::fromArray([
        'shift_id' => 1,
        'opening_balance' => 0,
    ]);
})->throws(InvalidArgumentException::class);
