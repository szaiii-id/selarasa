<?php

use App\DTOs\CloseShiftData;

it('creates from array and casts fields', function () {
    $dto = CloseShiftData::fromArray([
        'expected_balance' => '100000',
        'closing_balance' => 95000,
        'pin_code' => '654321',
        'notes' => 'selisih',
        'unknown' => true,
    ]);

    expect($dto->expectedBalance)->toBe(100000.0)
        ->and($dto->closingBalance)->toBe(95000.0)
        ->and($dto->pinCode)->toBe('654321')
        ->and($dto->notes)->toBe('selisih');
});

it('throws when required field is missing', function () {
    CloseShiftData::fromArray([
        'expected_balance' => 1000,
        'closing_balance' => 1000,
    ]);
})->throws(InvalidArgumentException::class);
