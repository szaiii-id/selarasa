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
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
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

    /**
     * Simulate a movement without writing: conversion chain, resulting
     * balance, effective cost, WAC, valuation and anomaly flags.
     */
    public function preview(StockMovementRequest $request): JsonResponse
    {
        $this->authorize('create', StockMovement::class);

        $preview = $this->inventoryService->previewStockMovement(
            StockMovementData::fromArray($request->validated())
        );

        return response()->json([
            'data' => $preview->toArray(),
        ], Response::HTTP_OK);
    }

    public function store(StockMovementRequest $request): JsonResponse
    {
        $this->authorize('create', StockMovement::class);

        $validated = $request->validated();

        $userId = $request->user()->id;
        $idempotencyKey = $this->idempotencyKey($request);

        $movement = $this->inventoryService->processStockMovement(
            StockMovementData::fromArray($validated),
            $userId,
            $idempotencyKey
        );

        $movement->load(['rawMaterial.category', 'user']);

        $response = response()->json([
            'message' => 'Stock movement recorded successfully.',
            'data' => new StockMovementResource($movement),
        ], Response::HTTP_CREATED);

        // A replayed request returns the original movement; mark it so
        // clients can tell a retry from a fresh write.
        if ($idempotencyKey !== null && ! $movement->wasRecentlyCreated) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    /**
     * Optional in this slice: when the header is sent it must be usable as a
     * unique key (1-100 characters).
     */
    private function idempotencyKey(Request $request): ?string
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null) {
            return null;
        }

        $key = trim($key);

        if ($key === '' || mb_strlen($key) > 100) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The Idempotency-Key header must be 1-100 characters.'],
            ]);
        }

        return $key;
    }
}
