<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\IndexProductRequest;
use App\Http\Requests\Catalog\StoreProductImageRequest;
use App\Http\Requests\Catalog\StoreProductRequest;
use App\Http\Requests\Catalog\UpdateProductRequest;
use App\Http\Resources\ProductDetailInventoryResource;
use App\Http\Resources\ProductDetailResource;
use App\Http\Resources\ProductInventoryResource;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class ProductController extends Controller
{
    public function __construct(
        protected ProductService $productService
    ) {}

    /**
     * @response \Illuminate\Http\Resources\Json\AnonymousResourceCollection<\Illuminate\Pagination\LengthAwarePaginator<\App\Http\Resources\ProductResource>>
     */
    public function index(IndexProductRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $filters = collect($validated)
            ->only(['search', 'category_id', 'stock_mode', 'is_active', 'is_available'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        $perPage = (int) ($validated['per_page'] ?? 15);

        $products = $this->productService->getPaginatedProducts($perPage, $filters);

        // Inventory reads the catalog without any price field.
        if ($request->user()?->roleValue() !== Role::Inventory->value) {
            return ProductResource::collection($products);
        }

        return ProductInventoryResource::collection($products);
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $this->authorize('create', Product::class);

        $product = $this->productService->createProduct($request->validated());
        $product->load(['category', 'variants.outletSettings']);

        return response()->json([
            'message' => 'Product created successfully.',
            'data' => new ProductDetailResource($product),
        ], Response::HTTP_CREATED);
    }

    /**
     * @response \App\Http\Resources\ProductDetailResource
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $product = $this->productService->getProductById($id);
        $this->authorize('view', $product);

        $product->load(['category', 'variants.outletSettings']);

        if ($request->user()?->roleValue() !== Role::Inventory->value) {
            return response()->json([
                'data' => new ProductDetailResource($product),
            ], Response::HTTP_OK);
        }

        return response()->json([
            'data' => new ProductDetailInventoryResource($product),
        ], Response::HTTP_OK);
    }

    public function update(UpdateProductRequest $request, int $id): JsonResponse
    {
        $product = $this->productService->getProductById($id);
        $this->authorize('update', $product);

        $product = $this->productService->updateProduct($id, $request->validated());
        $product->load(['category', 'variants.outletSettings']);

        return response()->json([
            'message' => 'Product updated successfully.',
            'data' => new ProductDetailResource($product),
        ], Response::HTTP_OK);
    }

    public function destroy(int $id): JsonResponse
    {
        $product = $this->productService->getProductById($id);
        $this->authorize('delete', $product);

        $this->productService->deleteProduct($id);

        return response()->json([
            'message' => 'Product deleted successfully.',
        ], Response::HTTP_OK);
    }

    /**
     * Upload (or replace) the product image.
     */
    public function storeImage(StoreProductImageRequest $request, int $id): JsonResponse
    {
        $product = $this->productService->getProductById($id);
        $this->authorize('update', $product);

        $product = $this->productService->updateImage($id, $request->file('image'));

        return response()->json([
            'message' => 'Product image uploaded successfully.',
            'data' => new ProductResource($product),
        ], Response::HTTP_OK);
    }

    /**
     * Remove the product image. Idempotent: an empty image still answers 2xx.
     */
    public function destroyImage(int $id): JsonResponse
    {
        $product = $this->productService->getProductById($id);
        $this->authorize('update', $product);

        $product = $this->productService->deleteImage($id);

        return response()->json([
            'message' => 'Product image deleted successfully.',
            'data' => new ProductResource($product),
        ], Response::HTTP_OK);
    }
}
