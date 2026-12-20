<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\StoreProductVariantRequest;
use App\Http\Requests\Catalog\UpdateProductVariantRequest;
use App\Http\Resources\ProductVariantInventoryResource;
use App\Http\Resources\ProductVariantResource;
use App\Models\ProductVariant;
use App\Services\ProductVariantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class ProductVariantController extends Controller
{
    public function __construct(
        protected ProductVariantService $variantService
    ) {}

    public function index(Request $request, int $product): AnonymousResourceCollection
    {
        $this->authorize('viewAny', ProductVariant::class);

        $variants = $this->variantService->getVariants($product);

        if ($request->user()?->roleValue() === Role::Inventory->value) {
            return ProductVariantInventoryResource::collection($variants);
        }

        return ProductVariantResource::collection($variants);
    }

    public function store(StoreProductVariantRequest $request, int $product): JsonResponse
    {
        $this->authorize('create', ProductVariant::class);

        $variant = $this->variantService->createVariant($product, $request->validated());

        return response()->json([
            'message' => 'Product variant created successfully.',
            'data' => new ProductVariantResource($variant),
        ], Response::HTTP_CREATED);
    }

    public function update(UpdateProductVariantRequest $request, int $product, int $variant): JsonResponse
    {
        $model = $this->variantService->getVariant($product, $variant);
        $this->authorize('update', $model);

        $model = $this->variantService->updateVariant($product, $variant, $request->validated());

        return response()->json([
            'message' => 'Product variant updated successfully.',
            'data' => new ProductVariantResource($model),
        ], Response::HTTP_OK);
    }

    public function destroy(int $product, int $variant): JsonResponse
    {
        $model = $this->variantService->getVariant($product, $variant);
        $this->authorize('delete', $model);

        $this->variantService->deleteVariant($product, $variant);

        return response()->json([
            'message' => 'Product variant deleted successfully.',
        ], Response::HTTP_OK);
    }
}
