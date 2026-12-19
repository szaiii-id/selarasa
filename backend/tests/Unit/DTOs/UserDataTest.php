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
