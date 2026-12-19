<?php

declare(strict_types=1);

namespace App\DTOs;

use InvalidArgumentException;

final readonly class LoginCredentials
{
    public function __construct(
        public string $username,
        public string $password,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['username', 'password'] as $field) {
            if (! array_key_exists($field, $data)) {
                throw new InvalidArgumentException("Missing required field: {$field}.");
            }
        }

        return new self(
            username: $data['username'],
            password: $data['password'],
        );
    }
}
