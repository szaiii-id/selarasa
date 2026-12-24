<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\DTOs\StockMovementData;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\IndexStockMovementRequest;
use App\Http\Requests\Inventory\ReverseStockMovementRequest;
use App\Http\Requests\Inventory\StockMovementRequest as StoreStockMovementRequest;
use App\Http\Resources\StockMovementRequestResource;
use App\Http\Resources\StockMovementResource;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;
use App\Support\OutletContext;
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

        $filters['outlet_id'] = app(OutletContext::class)->id();
        $movements = $this->inventoryService->getPaginatedMovements($perPage, $filters);

        return StockMovementResource::collection($movements);
    }

    /**
     * Simulate a movement without writing: conversion chain, resulting
     * balance, effective cost, WAC, valuation and anomaly flags.
     */
    public function preview(StoreStockMovementRequest $request): JsonResponse
    {
        $this->authorize('create', StockMovement::class);

        $preview = $this->inventoryService->previewStockMovement(
            StockMovementData::fromArray($request->validated())
        );

        $payload = $preview->toArray();

        // DL-01: the whole cost trail (input totals, effective unit cost,
        // WAC and valuation snapshots, cost source) is admin/manager only;
        // stock, variance and approval flags stay visible to inventory.
        $role = $request->user()?->roleValue();

        if (! in_array($role, [Role::Admin->value, Role::Manager->value], true)) {
            unset(
                $payload['wac_before'],
                $payload['wac_after'],
                $payload['unit_cost'],
                $payload['gross_total_cost'],
                $payload['discount_amount'],
                $payload['allocated_extra_cost'],
                $payload['net_total_cost'],
                $payload['value_before'],
                $payload['value_delta'],
                $payload['value_after'],
                $payload['cost_source'],
            );
        }

        return response()->json([
            'data' => $payload,
        ], Response::HTTP_OK);
    }

    public function store(StoreStockMovementRequest $request): JsonResponse
    {
        $this->authorize('create', StockMovement::class);

        $validated = $request->validated();

        /** @var User $actor */
        $actor = $request->user();
        $idempotencyKey = $this->requiredIdempotencyKey($request);

        $result = $this->inventoryService->processStockMovement(
            StockMovementData::fromArray($validated),
            $actor,
            $idempotencyKey
        );

        // An anomalous purchase from the inventory role waits for approval:
        // nothing was written to the ledger or the balance.
        if ($result->isPending()) {
            $pending = $result->pendingRequest;
            $pending->load(['requestedBy', 'rawMaterial.category']);

            $response = response()->json([
                'message' => 'Stock movement requires approval by an admin or manager.',
                'data' => new StockMovementRequestResource($pending),
            ], Response::HTTP_ACCEPTED);

            if ($result->replayed) {
                $response->header('Idempotent-Replay', 'true');
            }

            return $response;
        }

        $movement = $result->movement;
        $movement->load(['rawMaterial.category', 'user']);

        $response = response()->json([
            'message' => 'Stock movement recorded successfully.',
            'data' => new StockMovementResource($movement),
        ], Response::HTTP_CREATED);

        // A replayed request returns the original movement; mark it so
        // clients can tell a retry from a fresh write.
        if (! $movement->wasRecentlyCreated) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    /**
     * Reverse a movement: writes an opposite REVERSAL row and restores the
     * balance. Admin/manager only, and the Idempotency-Key is mandatory so a
     * retry never reverses twice.
     */
    public function reverse(ReverseStockMovementRequest $request, int $id): JsonResponse
    {
        $original = $this->inventoryService->getMovementById($id);

        if ((int) $original->outlet_id !== app(OutletContext::class)->id()) {
            abort(404);
        }

        $this->authorize('reverse', $original);

        /** @var User $actor */
        $actor = $request->user();

        $result = $this->inventoryService->reverseStockMovement(
            $id,
            $actor,
            (string) $request->validated('reason'),
            $this->requiredIdempotencyKey($request)
        );

        $movement = $result->movement->load(['rawMaterial.category', 'user']);

        $response = response()->json([
            'message' => 'Stock movement reversed successfully.',
            'data' => new StockMovementResource($movement),
            'meta' => [
                'wac_recalculated' => $result->wacRecalculated,
            ],
        ], Response::HTTP_CREATED);

        if ($result->replayed) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    /**
     * Validates the header when present (1-100 characters). Callers decide
     * whether it is mandatory.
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

    /**
     * Both movement writes (commit and reversal) must never run twice on a
     * retry, so the header is required.
     */
    private function requiredIdempotencyKey(Request $request): string
    {
        $key = $this->idempotencyKey($request);

        if ($key === null) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The Idempotency-Key header is required for this request.'],
            ]);
        }

        return $key;
    }
}
