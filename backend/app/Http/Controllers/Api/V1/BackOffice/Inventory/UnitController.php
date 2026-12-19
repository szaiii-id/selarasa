<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\IndexUnitRequest;
use App\Http\Requests\Inventory\StoreUnitRequest;
use App\Http\Requests\Inventory\UpdateUnitRequest;
use App\Http\Resources\UnitResource;
use App\Models\Unit;
use App\Services\UnitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class UnitController extends Controller
{
    public function __construct(
        protected UnitService $unitService
    ) {}

    public function index(IndexUnitRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $filters = collect($validated)
            ->except(['page', 'per_page', 'all'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        if (filter_var($validated['all'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return UnitResource::collection($this->unitService->getAllUnits($filters));
        }

        $perPage = (int) ($validated['per_page'] ?? 15);

        return UnitResource::collection($this->unitService->getPaginatedUnits($perPage, $filters));
    }

    public function store(StoreUnitRequest $request): JsonResponse
    {
        $this->authorize('create', Unit::class);

        $unit = $this->unitService->createUnit($request->validated());

        return response()->json([
            'message' => 'Unit created successfully.',
            'data' => new UnitResource($unit),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $unit = $this->unitService->getUnitById($id);
        $this->authorize('view', $unit);

        return response()->json([
            'data' => new UnitResource($unit),
        ], Response::HTTP_OK);
    }

    public function update(UpdateUnitRequest $request, int $id): JsonResponse
    {
        $unit = $this->unitService->getUnitById($id);
        $this->authorize('update', $unit);

        $unit = $this->unitService->updateUnit($id, $request->validated());

        return response()->json([
            'message' => 'Unit updated successfully.',
            'data' => new UnitResource($unit),
        ], Response::HTTP_OK);
    }

    public function destroy(int $id): JsonResponse
    {
        $unit = $this->unitService->getUnitById($id);
        $this->authorize('delete', $unit);

        $this->unitService->deleteUnit($id);

        return response()->json([
            'message' => 'Unit deleted successfully.',
        ], Response::HTTP_OK);
    }
}
