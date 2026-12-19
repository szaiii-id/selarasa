<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * Partial-safe DTO: supports both store (full payload) and update (partial payload).
 */
final readonly class UserData
{
    public function __construct(
        public ?string $name = null,
        public ?string $username = null,
        public ?string $password = null,
        public ?string $pinCode = null,
        public ?string $role = null,
        public ?bool $isActive = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'] ?? null,
            username: $data['username'] ?? null,
            password: $data['password'] ?? null,
            pinCode: $data['pin_code'] ?? null,
            role: $data['role'] ?? null,
            isActive: array_key_exists('is_active', $data) ? (bool) $data['is_active'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [];

        if ($this->name !== null) {
            $data['name'] = $this->name;
        }
        if ($this->username !== null) {
            $data['username'] = $this->username;
        }
        if ($this->password !== null) {
            $data['password'] = $this->password;
        }
        if ($this->pinCode !== null) {
            $data['pin_code'] = $this->pinCode;
        }
        if ($this->role !== null) {
            $data['role'] = $this->role;
        }
        if ($this->isActive !== null) {
            $data['is_active'] = $this->isActive;
        }

        return $data;
    }
}
