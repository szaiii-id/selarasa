<?php

use App\DTOs\CreateUserData;

it('creates from array with required and optional fields', function () {
    $dto = CreateUserData::fromArray([
        'name' => 'Budi',
        'username' => 'budi01',
        'password' => 'secret123',
        'pin_code' => '123456',
        'role' => 'cashier',
        'is_active' => 1,
        'unknown' => 'ignored',
    ]);

    expect($dto->name)->toBe('Budi')
        ->and($dto->username)->toBe('budi01')
        ->and($dto->password)->toBe('secret123')
        ->and($dto->pinCode)->toBe('123456')
        ->and($dto->role)->toBe('cashier')
        ->and($dto->isActive)->toBeTrue();
});

it('omits optional fields that were not provided from toArray', function () {
    $dto = CreateUserData::fromArray([
        'name' => 'Budi',
        'username' => 'budi01',
        'password' => 'secret123',
        'role' => 'cashier',
    ]);

    expect($dto->pinCode)->toBeNull()
        ->and($dto->isActive)->toBeNull()
        ->and($dto->toArray())->toBe([
            'name' => 'Budi',
            'username' => 'budi01',
            'password' => 'secret123',
            'role' => 'cashier',
        ]);
});

it('keeps a null password out of the payload', function () {
    $dto = CreateUserData::fromArray([
        'name' => 'Budi',
        'username' => 'budi01',
        'password' => null,
        'role' => 'cashier',
    ]);

    expect($dto->password)->toBeNull()
        ->and($dto->toArray())->not->toHaveKey('password');
});

it('casts boolean-like is_active values to bool', function (mixed $input, bool $expected) {
    $dto = CreateUserData::fromArray([
        'name' => 'Budi',
        'username' => 'budi01',
        'password' => 'secret123',
        'role' => 'cashier',
        'is_active' => $input,
    ]);

    expect($dto->isActive)->toBe($expected);
})->with([
    'true' => [true, true],
    'false' => [false, false],
    'one' => [1, true],
    'zero' => [0, false],
]);
