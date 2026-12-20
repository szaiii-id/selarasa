<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\IndexProductCategoryRequest;
use App\Http\Requests\Catalog\StoreProductCategoryRequest;
use App\Http\Requests\Catalog\UpdateProductCategoryRequest;
use App\Http\Resources\ProductCategoryResource;
use App\Models\ProductCategory;
use App\Services\ProductCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class ProductCategoryController extends Controller
{
    public function __construct(
        protected ProductCategoryService $categoryService
    ) {}

    public function index(IndexProductCategoryRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $filters = collect($validated)
            ->only(['search', 'parent_id', 'is_active'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        // Dropdown mode: the whole (filtered) list, no pagination meta.
        if (filter_var($validated['all'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return ProductCategoryResource::collection($this->categoryService->getAllCategories($filters));
        }

        $perPage = (int) ($validated['per_page'] ?? 15);

        return ProductCategoryResource::collection($this->categoryService->getPaginatedCategories($perPage, $filters));
    }

    public function store(StoreProductCategoryRequest $request): JsonResponse
    {
        $this->authorize('create', ProductCategory::class);

        $category = $this->categoryService->createCategory($request->validated());

        return response()->json([
            'message' => 'Product category created successfully.',
            'data' => new ProductCategoryResource($category),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $category = $this->categoryService->getCategoryById($id);
        $this->authorize('view', $category);

        return response()->json([
            'data' => new ProductCategoryResource($category),
        ], Response::HTTP_OK);
    }

    public function update(UpdateProductCategoryRequest $request, int $id): JsonResponse
    {
        $category = $this->categoryService->getCategoryById($id);
        $this->authorize('update', $category);

        $category = $this->categoryService->updateCategory($id, $request->validated());

        return response()->json([
            'message' => 'Product category updated successfully.',
            'data' => new ProductCategoryResource($category),
        ], Response::HTTP_OK);
    }

    public function destroy(int $id): JsonResponse
    {
        $category = $this->categoryService->getCategoryById($id);
        $this->authorize('delete', $category);

        $this->categoryService->deleteCategory($id);

        return response()->json([
            'message' => 'Product category deleted successfully.',
        ], Response::HTTP_OK);
    }
}
