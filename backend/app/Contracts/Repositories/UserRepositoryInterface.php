<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

interface UserRepositoryInterface
{
    /**
     * Get paginated users with optional filters.
     * Supports filtering by multiple roles.
     */
    public function paginate(int $perPage = 15, array $filters = []): LengthAwarePaginator;

    /**
     * Find a user by their UUID.
     * Returns null if not found, delegating exception handling to the Service layer.
     */
    public function findById(string $id): ?User;

    public function findByIdForShare(string $id): ?User;

    /**
     * Find a user by their username.
     */
    public function findByUsername(string $username): ?User;

    /**
     * Get user details with aggregated statistics (Ready for future relations).
     */
    public function findWithDetails(string $id): ?User;

    /**
     * Create a new user.
     * NOTE: Password hashing must be handled by the Service layer prior to calling this method.
     */
    public function create(array $data): User;

    /**
     * Update an existing user.
     * NOTE: Password hashing must be handled by the Service layer prior to calling this method.
     */
    public function update(User $user, array $data): bool;

    /**
     * Safely deactivate a user without deleting their record.
     * Highly recommended for users with relational data (e.g., POS transactions).
     */
    public function deactivate(User $user): bool;

    /**
     * Hard delete a user.
     * WARNING: Use with caution. Prefer deactivate() if the user has relational constraints.
     */
    public function delete(User $user): bool;

    /**
     * Count active users by role.
     */
    public function countActiveByRole(string|Role $role): int;

    /**
     * Activate a deactivated user.
     */
    public function activate(User $user): bool;

    /**
     * Get all active cashiers for POS handover operations.
     */
    public function getActiveCashiers(): Collection;
}
