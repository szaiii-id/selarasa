<?php

use App\DTOs\UserData;

it('creates from array and casts known fields', function () {
    $dto = UserData::fromArray([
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

it('supports partial payloads for update and ignores unknown fields', function () {
    $dto = UserData::fromArray([
        'name' => 'Nama Baru',
        'unknown' => 'ignored',
    ]);

    expect($dto->name)->toBe('Nama Baru')
        ->and($dto->username)->toBeNull()
        ->and($dto->password)->toBeNull()
        ->and($dto->pinCode)->toBeNull()
        ->and($dto->role)->toBeNull()
        ->and($dto->isActive)->toBeNull();
});

it('treats missing required creation fields as absent values (partial-safe DTO)', function () {
    $dto = UserData::fromArray([]);

    expect($dto->name)->toBeNull()
        ->and($dto->username)->toBeNull()
        ->and($dto->role)->toBeNull();
});

it('preserves an explicit null is_active instead of casting it to false', function () {
    $dto = UserData::fromArray([
        'name' => 'Budi',
        'is_active' => null,
    ]);

    expect($dto->isActive)->toBeNull()
        ->and($dto->toArray())->not->toHaveKey('is_active');
});

it('casts boolean-like is_active values to bool', function (mixed $input, bool $expected) {
    $dto = UserData::fromArray(['is_active' => $input]);

    expect($dto->isActive)->toBe($expected);
})->with([
    'true' => [true, true],
    'false' => [false, false],
    'one' => [1, true],
    'zero' => [0, false],
]);

it('exports only non-null fields from toArray', function () {
    $dto = UserData::fromArray([
        'name' => 'Budi',
        'is_active' => false,
    ]);

    expect($dto->toArray())->toBe([
        'name' => 'Budi',
        'is_active' => false,
    ]);
});
