<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\ProductCategoryRepositoryInterface;
use App\Exceptions\ProductCategoryInUseException;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductCategoryService
{
    /**
     * Safety net for walks over the parent chain: the API caps the tree at
     * two levels, so a real chain is never longer than this.
     */
    private const MAX_HIERARCHY_WALK = 100;

    public function __construct(
        protected ProductCategoryRepositoryInterface $categoryRepository
    ) {}

    public function getPaginatedCategories(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        return $this->categoryRepository->getAll($filters, max(1, $perPage));
    }

    /**
     * @return Collection<int, ProductCategory>
     */
    public function getAllCategories(array $filters = []): Collection
    {
        return $this->categoryRepository->getAll($filters);
    }

    public function getCategoryById(int $id): ProductCategory
    {
        $category = $this->categoryRepository->findById($id);

        if (! $category) {
            throw new ModelNotFoundException("Product category with ID {$id} not found.");
        }

        return $category;
    }

    public function createCategory(array $data): ProductCategory
    {
        return DB::transaction(function () use ($data): ProductCategory {
            $parentId = isset($data['parent_id']) ? (int) $data['parent_id'] : null;

            if ($parentId !== null) {
                $locked = $this->lockHierarchy(null, $parentId);
                $this->assertParentIsAllowed($locked, $parentId, null);
            }

            $data['slug'] = $this->generateUniqueSlug((string) $data['name']);

            return $this->categoryRepository->create($data);
        });
    }

    public function updateCategory(int $id, array $data): ProductCategory
    {
        return DB::transaction(function () use ($id, $data): ProductCategory {
            $category = $this->getCategoryById($id);

            $parentId = array_key_exists('parent_id', $data)
                ? ($data['parent_id'] !== null ? (int) $data['parent_id'] : null)
                : $category->parent_id;

            // Lock every row the depth/cycle check reads, always in
            // ascending id order, so concurrent moves cannot interleave.
            $locked = $this->lockHierarchy($id, $parentId);

            $lockedCategory = $locked->get($id);

            if (! $lockedCategory instanceof ProductCategory) {
                throw new ModelNotFoundException("Product category with ID {$id} not found.");
            }

            if ($parentId !== null && $parentId !== $lockedCategory->parent_id) {
                // A category with children would push them to level 3.
                if ($this->categoryRepository->hasChildren($id)) {
                    throw ValidationException::withMessages([
                        'parent_id' => 'This category has subcategories and cannot be moved under another category.',
                    ]);
                }

                $this->assertParentIsAllowed($locked, $parentId, $id);
            }

            $this->categoryRepository->update($id, $data);

            return $this->getCategoryById($id);
        });
    }

    public function deleteCategory(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $category = $this->getCategoryById($id);

            if ($this->categoryRepository->hasChildren($id)) {
                throw ProductCategoryInUseException::hasChildren($category->name);
            }

            // The products table arrives in a later task of this slice; the
            // guard activates as soon as the table exists.
            if (Schema::hasTable('products') && DB::table('products')
                ->where('category_id', $id)
                ->whereNull('deleted_at')
                ->exists()) {
                throw ProductCategoryInUseException::hasProducts($category->name);
            }

            return $this->categoryRepository->delete($id);
        });
    }

    /**
     * Lock the category itself plus the ancestor chain of the target parent,
     * in ascending id order, and return the locked rows keyed by id.
     *
     * @return Collection<int, ProductCategory>
     */
    private function lockHierarchy(?int $categoryId, ?int $parentId): Collection
    {
        $ids = $categoryId !== null ? [$categoryId] : [];

        $cursor = $parentId;
        $guard = 0;

        while ($cursor !== null && $guard++ < self::MAX_HIERARCHY_WALK) {
            $ids[] = $cursor;
            $nextParentId = ProductCategory::query()->whereKey($cursor)->value('parent_id');
            $cursor = $nextParentId !== null ? (int) $nextParentId : null;
        }

        $ids = collect($ids)->unique()->sort()->values()->all();

        if ($ids === []) {
            return (new ProductCategory)->newCollection();
        }

        return ProductCategory::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * Validate the target parent against the locked hierarchy snapshot:
     * it must exist, must not create a cycle, and must be a root so the
     * tree never exceeds two levels.
     *
     * @param  Collection<int, ProductCategory>  $locked
     *
     * @throws ValidationException
     */
    private function assertParentIsAllowed(Collection $locked, int $parentId, ?int $categoryId): void
    {
        $parent = $locked->get($parentId);

        if (! $parent instanceof ProductCategory) {
            throw ValidationException::withMessages([
                'parent_id' => 'The selected parent category is invalid.',
            ]);
        }

        if ($categoryId !== null && $parent->id === $categoryId) {
            throw ValidationException::withMessages([
                'parent_id' => 'A category cannot be its own parent.',
            ]);
        }

        $ancestor = $parent;
        $guard = 0;

        while ($ancestor->parent_id !== null && $guard++ < self::MAX_HIERARCHY_WALK) {
            if ($categoryId !== null && $ancestor->parent_id === $categoryId) {
                throw ValidationException::withMessages([
                    'parent_id' => 'A category cannot be moved under one of its own subcategories.',
                ]);
            }

            $next = $locked->get($ancestor->parent_id);

            if (! $next instanceof ProductCategory) {
                break;
            }

            $ancestor = $next;
        }

        if ($parent->parent_id !== null) {
            throw ValidationException::withMessages([
                'parent_id' => 'Categories can only be nested two levels deep.',
            ]);
        }
    }

    /**
     * Build a URL-friendly slug from the name. Uniqueness is permanent: it
     * also counts soft-deleted rows, so a retired slug is never reused.
     */
    private function generateUniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base !== '' ? $base : 'category';

        $slug = $base;
        $suffix = 2;

        while (ProductCategory::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
