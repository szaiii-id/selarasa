<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\CreateUserData;
use App\DTOs\UpdateUserData;
use App\Enums\Role;
use App\Exceptions\LastAdminException;
use App\Models\CashierShift;
use App\Models\User;
use App\Models\UserOutlet;
use App\Support\OutletContext;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class UserService
{
    /**
     * Define the cache Time-To-Live (TTL) in seconds.
     * 3600 seconds = 1 hour.
     */
    protected const CACHE_TTL = 3600;

    /**
     * Inject the UserRepositoryInterface.
     */
    public function __construct(
        protected UserRepositoryInterface $userRepository,
        protected ?OutletContext $outletContext = null,
        protected ?OutletAccessService $outletAccess = null,
    ) {}

    /**
     * Get a paginated list of users based on provided filters.
     */
    protected function activeOutletId(): ?int
    {
        $context = $this->outletContext;

        if ($context !== null) {
            try {
                return $context->id();
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    public function getPaginatedUsers(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $currentUser = auth()->user();

        if ($currentUser !== null && $currentUser->roleValue() === 'manager') {
            $outletId = $this->activeOutletId();

            if ($outletId !== null) {
                $assignedUserIds = UserOutlet::query()
                    ->where('outlet_id', $outletId)
                    ->pluck('user_id')
                    ->all();

                // Manager only sees cashier/inventory assigned to the active outlet.
                $filters['id_in'] = $assignedUserIds;
                $filters['role_in'] = ['cashier', 'inventory', 'kitchen'];
            }
        }

        return $this->userRepository->paginate($perPage, $filters);
    }

    /**
     * Retrieve a user by their UUID with enterprise-grade caching.
     *
     * SECURITY: Sensitive fields are stripped before caching.
     * PERFORMANCE: Redis caching to reduce database load.
     * RELIABILITY: Array caching prevents serialization issues.
     *
     * @throws ModelNotFoundException
     */
    public function getUserById(string $id): User
    {
        $cacheKey = "users:profile:{$id}";

        /** @var array<string, mixed> $cachedUserData */
        $cachedUserData = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($id): array {
            $user = $this->userRepository->findById($id);

            // Throw exception inside closure to prevent caching null values
            if (! $user) {
                throw new ModelNotFoundException("User with ID {$id} not found.");
            }

            // SECURITY: Strip sensitive fields before caching
            // Return plain array to prevent Eloquent serialization issues
            return $user->makeHidden([
                'password',
                'remember_token',
            ])->toArray();
        });

        // Rehydrate Eloquent Model from cached array data
        $rehydratedUser = new User;
        $rehydratedUser->setRawAttributes($cachedUserData, true);
        $rehydratedUser->exists = true;
        $rehydratedUser->wasRecentlyCreated = false;

        return $rehydratedUser;
    }

    /**
     * Retrieve a fresh user instance directly from the database.
     * CRITICAL: Used specifically for mutations and security guards
     * to completely prevent cache staleness and race conditions.
     *
     * @throws ModelNotFoundException
     */
    protected function getFreshUser(string $id): User
    {
        $user = $this->userRepository->findById($id);

        if (! $user) {
            throw new ModelNotFoundException("User with ID {$id} not found.");
        }

        return $user;
    }

    /**
     * Retrieve real-time user details for the Dashboard/View Modal.
     *
     * @throws ModelNotFoundException
     */
    public function getUserDetailsForDashboard(string $id): User
    {
        $user = $this->userRepository->findWithDetails($id);

        if (! $user) {
            throw new ModelNotFoundException("User with ID {$id} not found.");
        }

        return $user;
    }

    /**
     * Create a new user with proper password hashing.
     *
     * @throws Exception
     */
    public function createUser(CreateUserData $data): User
    {
        $payload = $data->toArray();
        $currentUser = auth()->user();

        if ($currentUser !== null && $currentUser->roleValue() === 'manager') {
            $role = $payload['role'] ?? null;
            if (! in_array($role, ['cashier', 'inventory', 'kitchen'], true)) {
                throw new AuthorizationException('Managers may only create cashier, inventory or kitchen users.');
            }

            $outletId = $this->activeOutletId();
            if ($outletId === null) {
                throw new HttpException(403, 'no_assigned_outlet');
            }
        }

        if (isset($payload['password'])) {
            $payload['password'] = Hash::make($payload['password']);
        }

        $rawPin = empty($payload['pin_code'])
            ? str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT)
            : $payload['pin_code'];

        $payload['pin_code'] = Hash::make($rawPin);

        try {
            $user = DB::transaction(function () use ($payload, $currentUser) {
                $user = $this->userRepository->create($payload);

                if ($currentUser !== null && $currentUser->roleValue() === 'manager') {
                    $outletId = $this->activeOutletId();
                    if ($outletId !== null) {
                        UserOutlet::query()->firstOrCreate(
                            ['user_id' => $user->id, 'outlet_id' => $outletId],
                            ['is_primary' => true, 'assigned_by' => $currentUser->id]
                        );
                    }
                }

                return $user;
            });

            $user->pin_code = $rawPin;

            return $user;
        } catch (Exception $e) {
            Log::error('Failed to create user: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Update an existing user.
     * Handles password hashing conditionally and prevents role escalation.
     * Cache invalidation is handled automatically by UserObserver.
     *
     * @throws Exception
     */
    public function updateUser(string $id, UpdateUserData $data): User
    {
        $user = $this->getFreshUser($id);
        $currentUser = auth()->user();

        if ($currentUser && $currentUser->role !== Role::Admin && $user->role === Role::Admin) {
            throw new AuthorizationException('Unauthorized action: You do not have permission to modify an administrator account.');
        }

        $payload = $data->toArray();

        if (isset($payload['role']) && $payload['role'] === Role::Admin->value && $currentUser?->role !== Role::Admin) {
            throw new AuthorizationException('Unauthorized action: Only administrators can assign the admin role.');
        }

        if ($currentUser !== null && $currentUser->roleValue() === 'manager') {
            $this->assertManagerCanManageTarget($user, $currentUser);

            if (isset($payload['role']) && ! in_array($payload['role'], ['cashier', 'inventory', 'kitchen'], true)) {
                throw new AuthorizationException('Managers may only assign cashier, inventory or kitchen roles.');
            }

            $this->assertManagerNotMutatingMultiOutletUser($user);
        }

        if (! empty($payload['password'])) {
            $payload['password'] = Hash::make($payload['password']);
        } else {
            unset($payload['password']);
        }

        $rawPin = null;
        if (! empty($payload['pin_code'])) {
            $rawPin = $payload['pin_code'];
            $payload['pin_code'] = Hash::make($rawPin);
        } else {
            unset($payload['pin_code']);
        }

        try {
            $updatedUser = DB::transaction(function () use ($user, $payload) {
                $this->userRepository->update($user, $payload);

                return $this->userRepository->findById($user->id);
            });

            if ($rawPin) {
                $updatedUser->pin_code = $rawPin;
            }

            return $updatedUser;
        } catch (Exception $e) {
            Log::error("Failed to update user ID {$id}: ".$e->getMessage());
            throw $e;
        }
    }

    /**
     * Safely deactivate a user to preserve relational data (e.g., POS transactions).
     *
     * Includes safety guards to prevent an admin from locking themselves out
     * of the system, either by deactivating their own account or by removing
     * the last remaining active administrator.
     *
     * @throws AuthorizationException
     */
    public function deactivateUser(string $id): bool
    {
        $user = $this->getFreshUser($id);
        $currentUser = auth()->user();

        // Guard 1: Prevent a user from deactivating their own account.
        if ($currentUser && $user->id === $currentUser->id) {
            throw new AuthorizationException('You cannot deactivate your own account.');
        }

        if ($currentUser && $currentUser->role !== Role::Admin && $user->role === Role::Admin) {
            throw new AuthorizationException('Unauthorized action: You do not have permission to modify an administrator account.');
        }

        if ($currentUser !== null && $currentUser->roleValue() === 'manager') {
            $this->assertManagerCanManageTarget($user, $currentUser);
            $this->assertManagerNotMutatingMultiOutletUser($user);
        }

        if ($user->role === Role::Admin) {
            $activeAdminCount = $this->userRepository->countActiveByRole(Role::Admin);

            if ($activeAdminCount <= 1) {
                throw LastAdminException::cannotDeactivate();
            }
        }

        try {
            return $this->userRepository->deactivate($user);
        } catch (Exception $e) {
            Log::error("Failed to deactivate user ID {$id}: ".$e->getMessage());
            throw $e;
        }
    }

    /**
     * Activate a previously deactivated user.
     *
     * @throws Exception
     */
    public function replaceUserOutlets(string $userId, array $outletIds, ?int $primaryOutletId, User $actor): void
    {
        if ($actor->roleValue() !== 'admin') {
            throw new AuthorizationException('Only administrators can manage outlet assignments.');
        }

        $user = $this->getFreshUser($userId);

        if ($primaryOutletId !== null && ! in_array($primaryOutletId, $outletIds, true)) {
            throw new \InvalidArgumentException('primary_outlet_id must be a member of outlet_ids.');
        }

        DB::transaction(function () use ($user, $outletIds, $primaryOutletId, $actor): void {
            // Lock the user row to serialize with handover.
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            // Guard: cannot remove an outlet where the user holds an open shift.
            $currentOutletIds = UserOutlet::query()
                ->where('user_id', $locked->id)
                ->pluck('outlet_id')
                ->all();

            $removed = array_diff($currentOutletIds, $outletIds);

            if ($removed !== []) {
                $hasOpen = CashierShift::query()
                    ->where('user_id', $locked->id)
                    ->where('status', CashierShift::STATUS_OPEN)
                    ->whereIn('outlet_id', $removed)
                    ->exists();

                if ($hasOpen) {
                    throw new ConflictHttpException('user_has_open_shift_in_outlet');
                }
            }

            // Guard: if user is assigned to multiple outlets, only admin may mutate (already enforced by role).
            // Replace assignments.
            UserOutlet::query()->where('user_id', $locked->id)->delete();

            foreach ($outletIds as $oid) {
                UserOutlet::query()->create([
                    'user_id' => $locked->id,
                    'outlet_id' => $oid,
                    'is_primary' => $primaryOutletId !== null ? $oid === $primaryOutletId : false,
                    'assigned_by' => $actor->id,
                ]);
            }

            if ($primaryOutletId === null && count($outletIds) === 1) {
                UserOutlet::query()
                    ->where('user_id', $locked->id)
                    ->where('outlet_id', $outletIds[0])
                    ->update(['is_primary' => true]);
            }
        });
    }

    public function assertManagerCanManageTargetPublic(User $target, User $manager): void
    {
        $this->assertManagerCanManageTarget($target, $manager);
    }

    private function assertManagerCanManageTarget(User $target, User $manager): void
    {
        if (! in_array($target->roleValue(), ['cashier', 'inventory', 'kitchen'], true)) {
            throw new AuthorizationException('Managers may only manage cashier, inventory or kitchen users.');
        }

        $outletId = $this->activeOutletId();
        if ($outletId === null) {
            throw new HttpException(403, 'no_assigned_outlet');
        }

        $assigned = UserOutlet::query()->where('user_id', $target->id)->where('outlet_id', $outletId)->exists();
        if (! $assigned) {
            throw (new ModelNotFoundException)->setModel(User::class, [$target->id]);
        }
    }

    private function assertManagerNotMutatingMultiOutletUser(User $target): void
    {
        $count = UserOutlet::query()->where('user_id', $target->id)->count();
        if ($count > 1) {
            throw new ConflictHttpException('user_assigned_to_multiple_outlets');
        }
    }

    public function activateUser(string $id): bool
    {
        $user = $this->getFreshUser($id);
        $currentUser = auth()->user();

        if ($currentUser && $currentUser->role !== Role::Admin && $user->role === Role::Admin) {
            throw new AuthorizationException('Unauthorized action: You do not have permission to modify an administrator account.');
        }

        if ($currentUser !== null && $currentUser->roleValue() === 'manager') {
            $this->assertManagerCanManageTarget($user, $currentUser);
            $this->assertManagerNotMutatingMultiOutletUser($user);
        }

        try {
            return $this->userRepository->activate($user);
        } catch (Exception $e) {
            Log::error("Failed to activate user ID {$id}: ".$e->getMessage());
            throw $e;
        }
    }

    /**
     * Hard delete a user.
     * Proactively guards against FK constraints and handles PostgreSQL violations gracefully.
     *
     * @throws Exception
     */
    public function deleteUser(string $id): bool
    {
        $user = $this->getFreshUser($id);
        $currentUser = auth()->user();

        if ($currentUser && $user->id === $currentUser->id) {
            throw new AuthorizationException('You cannot delete your own account.');
        }
        // Guard: Non-admin tidak boleh menghapus akun Administrator
        if ($currentUser && $currentUser->role !== Role::Admin && $user->role === Role::Admin) {
            throw new AuthorizationException('Unauthorized action: You do not have permission to delete an administrator account.');
        }

        if ($user->role === Role::Admin) {
            $activeAdminCount = $this->userRepository->countActiveByRole(Role::Admin);
            if ($activeAdminCount <= 1) {
                throw LastAdminException::cannotDelete();
            }
        }

        try {
            return DB::transaction(function () use ($user) {
                if (Str::isUuid((string) $user->id)) {
                    UserOutlet::query()->where('user_id', $user->id)->delete();
                }

                return $this->userRepository->delete($user);
            });
        } catch (QueryException $e) {
            Log::error("Database error while deleting user ID {$id}: ".$e->getMessage());

            // Catch PostgreSQL Foreign Key Violation (SQLSTATE 23503)
            if ($e->getCode() === '23503') {
                // Uses Symfony's built-in ConflictHttpException (Translates to HTTP 409 Conflict)
                throw new ConflictHttpException('Cannot delete this user because they have related transaction records. Consider deactivating instead.');
            }

            throw $e;
        } catch (Exception $e) {
            Log::error("Failed to hard delete user ID {$id}: ".$e->getMessage());
            throw $e;
        }
    }

    /**
     * Get all active cashiers for POS handover operations.
     */
    public function getActiveCashiers(): Collection
    {
        return $this->userRepository->getActiveCashiers();
    }
}
