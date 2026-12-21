<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\IndexModifierGroupRequest;
use App\Http\Requests\Catalog\StoreModifierGroupRequest;
use App\Http\Requests\Catalog\UpdateModifierGroupRequest;
use App\Http\Resources\ModifierGroupInventoryResource;
use App\Http\Resources\ModifierGroupResource;
use App\Models\ModifierGroup;
use App\Services\ModifierGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class ModifierGroupController extends Controller
{
    public function __construct(
        private readonly ModifierGroupService $groupService
    ) {}

    public function index(IndexModifierGroupRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $filters = collect($validated)
            ->only(['search', 'selection_type', 'is_active'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $isInventory = $request->user()?->roleValue() === Role::Inventory->value;

        if (filter_var($validated['all'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $groups = $this->groupService->all($filters);

            return $isInventory
                ? ModifierGroupInventoryResource::collection($groups)
                : ModifierGroupResource::collection($groups);
        }

        $perPage = (int) ($validated['per_page'] ?? 15);
        $groups = $this->groupService->paginate($perPage, $filters);

        return $isInventory
            ? ModifierGroupInventoryResource::collection($groups)
            : ModifierGroupResource::collection($groups);
    }

    public function store(StoreModifierGroupRequest $request): JsonResponse
    {
        $this->authorize('create', ModifierGroup::class);

        $group = $this->groupService->create($request->validated());

        return response()->json([
            'message' => 'Modifier group created successfully.',
            'data' => new ModifierGroupResource($group),
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, int $group): JsonResponse
    {
        $model = $this->groupService->getDetail($group);
        $this->authorize('view', $model);

        $resource = $request->user()?->roleValue() === Role::Inventory->value
            ? new ModifierGroupInventoryResource($model)
            : new ModifierGroupResource($model);

        return response()->json([
            'data' => $resource,
        ], Response::HTTP_OK);
    }

    public function update(UpdateModifierGroupRequest $request, int $group): JsonResponse
    {
        $model = $this->groupService->get($group);
        $this->authorize('update', $model);

        $updated = $this->groupService->update(
            $group,
            $request->validated(),
            (int) $request->validated('expected_version'),
        );

        return response()->json([
            'message' => 'Modifier group updated successfully.',
            'data' => new ModifierGroupResource($updated),
        ], Response::HTTP_OK);
    }

    public function destroy(int $group): JsonResponse
    {
        $model = $this->groupService->get($group);
        $this->authorize('delete', $model);

        $this->groupService->delete($group);

        return response()->json([
            'message' => 'Modifier group deleted successfully.',
        ], Response::HTTP_OK);
    }
}
