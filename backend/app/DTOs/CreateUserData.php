<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * Payload for creating a user: name, username, password and role are required.
 */
final readonly class CreateUserData
{
    public function __construct(
        public string $name,
        public string $username,
        public ?string $password,
        public string $role,
        public ?string $pinCode = null,
        public ?bool $isActive = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: (string) $data['name'],
            username: (string) $data['username'],
            password: isset($data['password']) ? (string) $data['password'] : null,
            role: (string) $data['role'],
            pinCode: $data['pin_code'] ?? null,
            isActive: isset($data['is_active']) ? (bool) $data['is_active'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'name' => $this->name,
            'username' => $this->username,
        ];

        if ($this->password !== null) {
            $data['password'] = $this->password;
        }

        $data['role'] = $this->role;

        if ($this->pinCode !== null) {
            $data['pin_code'] = $this->pinCode;
        }
        if ($this->isActive !== null) {
            $data['is_active'] = $this->isActive;
        }

        return $data;
    }
}
