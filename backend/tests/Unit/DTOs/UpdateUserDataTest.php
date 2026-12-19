<?php

use App\DTOs\UpdateUserData;

it('supports partial payloads for update and ignores unknown fields', function () {
    $dto = UpdateUserData::fromArray([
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

it('treats an empty payload as a no-op update', function () {
    $dto = UpdateUserData::fromArray([]);

    expect($dto->toArray())->toBe([]);
});

it('preserves an explicit null is_active instead of casting it to false', function () {
    $dto = UpdateUserData::fromArray([
        'name' => 'Budi',
        'is_active' => null,
    ]);

    expect($dto->isActive)->toBeNull()
        ->and($dto->toArray())->not->toHaveKey('is_active');
});

it('casts boolean-like is_active values to bool', function (mixed $input, bool $expected) {
    $dto = UpdateUserData::fromArray(['is_active' => $input]);

    expect($dto->isActive)->toBe($expected);
})->with([
    'true' => [true, true],
    'false' => [false, false],
    'one' => [1, true],
    'zero' => [0, false],
]);

it('exports only non-null fields from toArray', function () {
    $dto = UpdateUserData::fromArray([
        'name' => 'Budi',
        'is_active' => false,
    ]);

    expect($dto->toArray())->toBe([
        'name' => 'Budi',
        'is_active' => false,
    ]);
});
