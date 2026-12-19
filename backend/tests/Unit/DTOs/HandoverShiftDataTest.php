<?php

use App\DTOs\HandoverShiftData;

it('creates from array and casts fields', function () {
    $dto = HandoverShiftData::fromArray([
        'to_user_id' => 'uuid-123',
        'to_user_pin' => '111111',
        'pin_code' => '222222',
        'amount_counted' => '50000',
        'notes' => null,
        'extra' => 'x',
    ]);

    expect($dto->toUserId)->toBe('uuid-123')
        ->and($dto->toUserPin)->toBe('111111')
        ->and($dto->pinCode)->toBe('222222')
        ->and($dto->amountCounted)->toBe(50000.0)
        ->and($dto->notes)->toBeNull();
});

it('throws when required field is missing', function () {
    HandoverShiftData::fromArray([
        'to_user_id' => 'uuid-123',
        'to_user_pin' => '111111',
        'pin_code' => '222222',
    ]);
})->throws(InvalidArgumentException::class);
