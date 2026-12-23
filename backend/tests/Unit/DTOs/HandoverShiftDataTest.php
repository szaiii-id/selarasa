<?php

use App\DTOs\HandoverShiftData;

it('creates from array with a bcmath counted amount', function () {
    $dto = HandoverShiftData::fromArray([
        'to_user_id' => 'uuid-123',
        'to_user_pin' => '111111',
        'pin_code' => '222222',
        'amount_counted' => '50000.50',
        'denomination_breakdown' => [50000 => 1],
        'notes' => null,
        'extra' => 'x',
    ]);

    expect($dto->toUserId)->toBe('uuid-123')
        ->and($dto->toUserPin)->toBe('111111')
        ->and($dto->pinCode)->toBe('222222')
        ->and($dto->amountCounted)->toBe('50000.50')
        ->and($dto->denominationBreakdown)->toBe([50000 => 1])
        ->and($dto->notes)->toBeNull();
});

it('throws when required field is missing', function () {
    HandoverShiftData::fromArray([
        'to_user_id' => 'uuid-123',
        'to_user_pin' => '111111',
        'pin_code' => '222222',
    ]);
})->throws(InvalidArgumentException::class);
