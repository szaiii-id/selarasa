<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\IndexUnitConversionRequest;
use App\Http\Requests\Inventory\StoreUnitConversionRequest;
use App\Http\Requests\Inventory\UpdateUnitConversionRequest;
use App\Http\Resources\UnitConversionResource;
use App\Models\UnitConversion;
use App\Services\UnitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class UnitConversionController extends Controller
{
    public function __construct(
        protected UnitService $unitService
    ) {}

    public function index(IndexUnitConversionRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $filters = collect($validated)
            ->except(['page', 'per_page', 'all'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        if (filter_var($validated['all'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return UnitConversionResource::collection($this->unitService->getAllConversions($filters));
        }

        $perPage = (int) ($validated['per_page'] ?? 15);

        return UnitConversionResource::collection(
            $this->unitService->getPaginatedConversions($perPage, $filters)
        );
    }

    public function store(StoreUnitConversionRequest $request): JsonResponse
    {
        $this->authorize('create', UnitConversion::class);

        $conversion = $this->unitService->createConversion($request->validated());

        return response()->json([
            'message' => 'Unit conversion created successfully.',
            'data' => new UnitConversionResource($conversion),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $conversion = $this->unitService->getConversionById($id);
        $this->authorize('view', $conversion);

        return response()->json([
            'data' => new UnitConversionResource($conversion),
        ], Response::HTTP_OK);
    }

    public function update(UpdateUnitConversionRequest $request, int $id): JsonResponse
    {
        $conversion = $this->unitService->getConversionById($id);
        $this->authorize('update', $conversion);

        $conversion = $this->unitService->updateConversion($id, $request->validated());

        return response()->json([
            'message' => 'Unit conversion updated successfully.',
            'data' => new UnitConversionResource($conversion),
        ], Response::HTTP_OK);
    }

    public function destroy(int $id): JsonResponse
    {
        $conversion = $this->unitService->getConversionById($id);
        $this->authorize('delete', $conversion);

        $this->unitService->deleteConversion($id);

        return response()->json([
            'message' => 'Unit conversion deleted successfully.',
        ], Response::HTTP_OK);
    }
}
