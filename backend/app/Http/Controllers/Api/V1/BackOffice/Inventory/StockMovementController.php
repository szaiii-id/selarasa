<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\DTOs\StockMovementData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\IndexStockMovementRequest;
use App\Http\Requests\Inventory\StockMovementRequest;
use App\Http\Resources\StockMovementResource;
use App\Models\StockMovement;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class StockMovementController extends Controller
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    public function index(IndexStockMovementRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $perPage = (int) ($validated['per_page'] ?? 15);

        $filters = collect($validated)
            ->only([
                'raw_material_id',
                'movement_type',
                'user_id',
                'start_date',
                'end_date',
            ])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $movements = $this->inventoryService->getPaginatedMovements($perPage, $filters);

        return StockMovementResource::collection($movements);
    }

    public function store(StockMovementRequest $request): JsonResponse
    {
        $this->authorize('create', StockMovement::class);

        $validated = $request->validated();

        $userId = $request->user()->id;

        $movement = $this->inventoryService->processStockMovement(
            StockMovementData::fromArray($validated),
            $userId
        );

        $movement->load(['rawMaterial.category', 'user']);

        return response()->json([
            'message' => 'Stock movement recorded successfully.',
            'data' => new StockMovementResource($movement),
        ], Response::HTTP_CREATED);
    }
}
