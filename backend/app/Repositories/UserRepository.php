<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\UserRepositoryInterface;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class UserRepository implements UserRepositoryInterface
{
    /**
     * Get paginated users with optional filters.
     */
    public function paginate(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $query = User::query();

        if (! empty($filters['search'])) {
            $query->where(function (Builder $q) use ($filters) {
                $q->where('name', 'ilike', '%'.$filters['search'].'%')
                    ->orWhere('username', 'ilike', '%'.$filters['search'].'%');
            });
        }

        if (! empty($filters['role'])) {
            if (is_array($filters['role'])) {
                $query->whereIn('role', $filters['role']);
            } else {
                $query->where('role', $filters['role']);
            }
        }

        if (! empty($filters['role_in']) && is_array($filters['role_in'])) {
            $query->whereIn('role', $filters['role_in']);
        }

        if (! empty($filters['id_in']) && is_array($filters['id_in'])) {
            $query->whereIn('id', $filters['id_in']);
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $isActiveBool = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN);
            $query->where('is_active', $isActiveBool);
        }

        return $query->latest()->paginate($perPage);
    }

    /**
     * Find a user by their UUID.
     */
    public function findById(string $id): ?User
    {
        return User::find($id);
    }

    public function findByIdForShare(string $id): ?User
    {
        return User::query()->whereKey($id)->lockForUpdate()->first();
    }

    /**
     * Find a user by their username.
     */
    public function findByUsername(string $username): ?User
    {
        return User::where('username', $username)->first();
    }

    /**
     * Get user details with aggregated statistics (Ready for future relations).
     */
    public function findWithDetails(string $id): ?User
    {
        $query = User::query();

        return $query->find($id);
    }

    /**
     * Create a new user.
     */
    public function create(array $data): User
    {
        return User::create($data);
    }

    /**
     * Update an existing user.
     */
    public function update(User $user, array $data): bool
    {
        return $user->update($data);
    }

    /**
     * Safely deactivate a user.
     */
    public function deactivate(User $user): bool
    {
        return $user->update(['is_active' => false]);
    }

    /**
     * Activate a deactivated user.
     */
    public function activate(User $user): bool
    {
        return $user->update(['is_active' => true]);
    }

    /**
     * Hard delete a user.
     */
    public function delete(User $user): bool
    {
        return $user->delete();
    }

    /**
     * Count active users by role.
     */
    public function countActiveByRole(string|Role $role): int
    {
        $roleValue = $role instanceof Role ? $role->value : $role;

        return User::where('role', $roleValue)->where('is_active', true)->count();
    }

    /**
     * Get all active cashiers for POS handover operations.
     */
    public function getActiveCashiers(): Collection
    {
        return User::query()
            ->where('role', Role::Cashier->value)
            ->where('is_active', true)
            ->select(['id', 'name', 'username', 'role', 'is_active', 'created_at'])
            ->orderBy('name', 'asc')
            ->get();
    }
}
