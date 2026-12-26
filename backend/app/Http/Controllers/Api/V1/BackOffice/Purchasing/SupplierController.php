<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\IndexSupplierRequest;
use App\Http\Requests\Purchasing\ReplaceSupplierItemsRequest;
use App\Http\Requests\Purchasing\StoreSupplierRequest;
use App\Http\Requests\Purchasing\UpdateSupplierRequest;
use App\Http\Resources\SupplierResource;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PurchasingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class SupplierController extends Controller
{
    public function __construct(private readonly PurchasingService $service) {}

    public function index(IndexSupplierRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Supplier::class);
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 50);
        $filters = collect($validated)->except(['page', 'per_page'])->reject(
            fn ($value) => $value === null || $value === ''
        )->all();

        return SupplierResource::collection($this->service->getSuppliers($filters, $perPage));
    }

    public function store(StoreSupplierRequest $request): JsonResponse
    {
        $this->authorize('create', Supplier::class);
        /** @var User $actor */
        $actor = $request->user();
        $supplier = $this->service->createSupplier($request->validated(), $actor);

        return response()->json([
            'message' => 'Supplier created.',
            'data' => new SupplierResource($supplier),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $supplier = $this->service->findSupplier($id);
        $this->authorize('view', $supplier);

        return response()->json(['data' => new SupplierResource($supplier)]);
    }

    public function update(UpdateSupplierRequest $request, int $id): JsonResponse
    {
        $existing = $this->service->findSupplier($id);
        $this->authorize('update', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $supplier = $this->service->updateSupplier($id, [
            ...$validated,
            'expected_version' => (int) $validated['version'],
        ], $actor);

        return response()->json([
            'message' => 'Supplier updated.',
            'data' => new SupplierResource($supplier),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $existing = $this->service->findSupplier($id);
        $this->authorize('delete', $existing);
        $validated = $request->validate([
            'version' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        /** @var User $actor */
        $actor = $request->user();
        $supplier = $this->service->deactivateSupplier(
            $id,
            $actor,
            isset($validated['version']) ? (int) $validated['version'] : null,
        );

        return response()->json([
            'message' => 'Supplier deactivated.',
            'data' => new SupplierResource($supplier),
        ]);
    }

    public function updateItems(ReplaceSupplierItemsRequest $request, int $id): JsonResponse
    {
        $existing = $this->service->findSupplier($id);
        $this->authorize('manageItems', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $this->service->replaceSupplierItems($id, $request->validated()['items'], $actor);

        return response()->json([
            'message' => 'Supplier items updated.',
            'data' => new SupplierResource($this->service->findSupplier($id)),
        ]);
    }
}
