<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\User;

use App\DTOs\CreateUserData;
use App\DTOs\UpdateUserData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Outlet\UpdateUserOutletsRequest;
use App\Http\Requests\User\IndexUserRequest;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserDetailResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Models\UserOutlet;
use App\Services\UserService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class UserController extends Controller
{
    /**
     * Inject the UserService.
     */
    public function __construct(
        protected UserService $userService
    ) {}

    /**
     * Display a paginated listing of the users.
     */
    public function index(IndexUserRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $perPage = (int) ($validated['per_page'] ?? 15);

        $filters = collect($validated)
            ->except(['page', 'per_page'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $users = $this->userService->getPaginatedUsers($perPage, $filters);

        return UserResource::collection($users);
    }

    /**
     * Store a newly created user in storage.
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        $this->authorize('create', User::class);

        $user = $this->userService->createUser(CreateUserData::fromArray($request->validated()));

        $user->makeVisible('pin_code');

        return response()->json([
            'message' => 'User created successfully.',
            'data' => UserResource::make($user),
        ], Response::HTTP_CREATED);
    }

    /**
     * Display the specified user.
     */
    public function show(string $id): JsonResponse
    {
        $user = $this->userService->getUserDetailsForDashboard($id);
        $this->authorize('view', $user);

        $current = request()->user();
        if ($current !== null && $current->roleValue() === 'manager') {
            $this->userService->assertManagerCanManageTargetPublic($user, $current);
        }

        return response()->json([
            'message' => 'User retrieved successfully.',
            'data' => UserDetailResource::make($user),
        ], Response::HTTP_OK);
    }

    /**
     * Update the specified user in storage.
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     */
    public function update(UpdateUserRequest $request, string $id): JsonResponse
    {
        // UpdateUserRequest already authorized 'update' for the resolved target.
        $user = $this->userService->updateUser($id, UpdateUserData::fromArray($request->validated()));

        return response()->json([
            'message' => 'User updated successfully.',
            'data' => UserResource::make($user),
        ], Response::HTTP_OK);
    }

    /**
     * Deactivate the specified user.
     */
    public function deactivate(string $id): JsonResponse
    {
        $this->authorize('deactivate', User::query()->findOrFail($id));

        $this->userService->deactivateUser($id);

        return response()->json([
            'message' => 'User has been deactivated successfully.',
        ], Response::HTTP_OK);
    }

    /**
     * Activate the specified user.
     */
    public function activate(string $id): JsonResponse
    {
        $this->authorize('activate', User::query()->findOrFail($id));

        $this->userService->activateUser($id);

        return response()->json([
            'message' => 'User has been activated successfully.',
        ], Response::HTTP_OK);
    }

    /**
     * Remove the specified user from storage.
     */
    public function destroy(string $id): JsonResponse
    {
        $user = User::query()->findOrFail($id);
        $this->authorize('delete', $user);

        $current = request()->user();
        if ($current !== null && $current->roleValue() === 'manager') {
            $this->userService->assertManagerCanManageTargetPublic($user, $current);
        }

        $this->userService->deleteUser($id);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Get the outlet assignments of a user.
     */
    public function showOutlets(string $id): JsonResponse
    {
        $this->authorize('view', User::query()->findOrFail($id));

        $user = $this->userService->getUserDetailsForDashboard($id);

        /** @var Collection<int, UserOutlet> $assignments */
        $assignments = $user->userOutlets()->with('outlet')->get();

        $outlets = $assignments->map(function (UserOutlet $assignment) {
            return [
                'outlet_id' => $assignment->outlet_id,
                'is_primary' => $assignment->is_primary,
                'outlet' => $assignment->outlet,
            ];
        });

        return response()->json([
            'message' => 'User outlets retrieved successfully.',
            'data' => $outlets,
        ], Response::HTTP_OK);
    }

    /**
     * Replace the outlet assignments of a user.
     */
    public function updateOutlets(UpdateUserOutletsRequest $request, string $id): JsonResponse
    {
        $this->userService->replaceUserOutlets(
            $id,
            $request->validated('outlet_ids'),
            $request->validated('primary_outlet_id'),
            $request->user(),
        );

        return response()->json([
            'message' => 'User outlets updated successfully.',
        ], Response::HTTP_OK);
    }

    /**
     * Get active cashiers list for POS shift handover dropdown.
     */
    public function getActiveCashiers(): AnonymousResourceCollection
    {
        $cashiers = $this->userService->getActiveCashiers();

        return UserResource::collection($cashiers);
    }
}
