<?php

use App\DTOs\CloseShiftData;

it('creates from array with a bcmath closing balance', function () {
    $dto = CloseShiftData::fromArray([
        'expected_version' => '4',
        'closing_balance' => '95000.50',
        'pin_code' => '654321',
        'denomination_breakdown' => [100000 => 1],
        'closing_note' => 'selisih',
        'idempotency_key' => '9b2f7e40-8a15-4c0f-9a21-6c4d5b012345',
        'unknown' => true,
    ]);

    expect($dto->expectedVersion)->toBe(4)
        ->and($dto->closingBalance)->toBe('95000.50')
        ->and($dto->pinCode)->toBe('654321')
        ->and($dto->denominationBreakdown)->toBe([100000 => 1])
        ->and($dto->closingNote)->toBe('selisih')
        ->and($dto->idempotencyKey)->toBe('9b2f7e40-8a15-4c0f-9a21-6c4d5b012345');
});

it('accepts a zero closing balance', function () {
    $dto = CloseShiftData::fromArray([
        'expected_version' => 0,
        'closing_balance' => '0',
        'pin_code' => '123456',
    ]);

    expect($dto->closingBalance)->toBe('0')
        ->and($dto->denominationBreakdown)->toBeNull()
        ->and($dto->closingNote)->toBeNull();
});

it('throws when required field is missing', function () {
    CloseShiftData::fromArray([
        'expected_version' => 0,
        'pin_code' => '123456',
    ]);
})->throws(InvalidArgumentException::class);

it('throws on a malformed money value', function (string $value) {
    CloseShiftData::fromArray([
        'expected_version' => 0,
        'closing_balance' => $value,
        'pin_code' => '123456',
    ]);
})->with(['-1', '1e5', '10.999'])->throws(InvalidArgumentException::class);
