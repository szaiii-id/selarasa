<?php

use App\DTOs\LoginCredentials;

it('creates from array with required fields', function () {
    $dto = LoginCredentials::fromArray([
        'username' => 'manager_selarasa',
        'password' => 'password123',
        'ignored' => 'value',
    ]);

    expect($dto->username)->toBe('manager_selarasa')
        ->and($dto->password)->toBe('password123');
});

it('throws when required field is missing', function () {
    LoginCredentials::fromArray(['username' => 'manager_selarasa']);
})->throws(InvalidArgumentException::class);
