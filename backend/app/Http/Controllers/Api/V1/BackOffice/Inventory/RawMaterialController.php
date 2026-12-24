<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\IndexCostHistoryRequest;
use App\Http\Requests\Inventory\IndexRawMaterialRequest;
use App\Http\Requests\Inventory\RawMaterialRequest;
use App\Http\Resources\RawMaterialResource;
use App\Http\Resources\StockMovementResource;
use App\Models\RawMaterial;
use App\Services\InventoryService;
use App\Services\UnitService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class RawMaterialController extends Controller
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected UnitService $unitService
    ) {}

    public function index(IndexRawMaterialRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $perPage = (int) ($validated['per_page'] ?? 15);

        $filters = collect($validated)
            ->except(['page', 'per_page'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $materials = $this->inventoryService->getPaginatedMaterials($perPage, $filters);

        return RawMaterialResource::collection($materials);
    }

    public function store(RawMaterialRequest $request): JsonResponse
    {
        $this->authorize('create', RawMaterial::class);

        $material = $this->inventoryService->createMaterial($request->validated());
        $material->load(['category', 'baseUnit', 'defaultPurchaseUnit', 'defaultRecipeUnit']);

        return response()->json([
            'message' => 'Raw material registered successfully. Current stock is 0.',
            'data' => new RawMaterialResource($material),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $material = $this->inventoryService->getMaterialById($id);
        $this->authorize('view', $material);

        $material->load(['category', 'baseUnit', 'defaultPurchaseUnit', 'defaultRecipeUnit']);

        return response()->json([
            'data' => new RawMaterialResource($material),
        ], Response::HTTP_OK);
    }

    public function update(RawMaterialRequest $request, int $id): JsonResponse
    {
        $material = $this->inventoryService->getMaterialById($id);
        $this->authorize('update', $material);

        $material = $this->inventoryService->updateMaterial($id, $request->validated());
        $material->load(['category', 'baseUnit', 'defaultPurchaseUnit', 'defaultRecipeUnit']);

        return response()->json([
            'message' => 'Raw material profile updated successfully.',
            'data' => new RawMaterialResource($material),
        ], Response::HTTP_OK);
    }

    public function destroy(int $id): JsonResponse
    {
        $material = $this->inventoryService->getMaterialById($id);
        $this->authorize('delete', $material);

        $this->inventoryService->deleteMaterial($id);

        return response()->json([
            'message' => 'Raw material deleted successfully.',
        ], Response::HTTP_OK);
    }

    /**
     * Units usable for a material, with factor-to-base for the UI.
     */
    public function units(int $id): JsonResponse
    {
        $material = $this->inventoryService->getMaterialById($id);
        $this->authorize('view', $material);

        return response()->json([
            'data' => $this->unitService->getValidUnitsForMaterial($material),
        ], Response::HTTP_OK);
    }

    /**
     * Cost trail of one material (admin/manager only, enforced by the request
     * policy): paginated movements with their WAC and valuation snapshots.
     */
    public function costHistory(IndexCostHistoryRequest $request, int $id): AnonymousResourceCollection
    {
        $material = $this->inventoryService->getMaterialById($id);

        $validated = $request->validated();

        $perPage = (int) ($validated['per_page'] ?? 15);

        $filters = collect($validated)
            ->except(['page', 'per_page'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $filters['outlet_id'] = app(OutletContext::class)->id();

        return StockMovementResource::collection(
            $this->inventoryService->getMaterialCostHistory($material->id, $perPage, $filters)
        );
    }

    /**
     * Total valuation of the default outlet (admin/manager only).
     */
    public function valuationSummary(): JsonResponse
    {
        $this->authorize('viewValuationSummary', RawMaterial::class);

        return response()->json([
            'data' => $this->inventoryService->getValuationSummary(),
        ], Response::HTTP_OK);
    }
}
