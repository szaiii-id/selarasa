<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\ProductRepositoryInterface;
use App\Exceptions\ProductVariantConflictException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Recipe\RecipeUsageGuard;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ProductService
{
    /** Column length of product_variants.sku. */
    private const VARIANT_SKU_MAX_LENGTH = 100;

    private const DEFAULT_VARIANT_SKU_SUFFIX = '-DEFAULT';

    public function __construct(
        protected ProductRepositoryInterface $productRepository,
        protected OutletProductVariantService $outletProductVariantService,
        protected RecipeUsageGuard $recipeUsageGuard,
        protected ModifierRuleUsageGuard $modifierRuleUsageGuard,
    ) {}

    public function getPaginatedProducts(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        return $this->productRepository->getAll($filters, max(1, $perPage));
    }

    public function getProductById(int $id): Product
    {
        $product = $this->productRepository->findById($id);

        if (! $product) {
            throw new ModelNotFoundException("Product with ID {$id} not found.");
        }

        return $product;
    }

    /**
     * Create a product and its default variant atomically. The variant SKU
     * is unique permanently, including soft-deleted rows.
     *
     * @param  array<string, mixed>  $data
     */
    public function createProduct(array $data): Product
    {
        return DB::transaction(function () use ($data): Product {
            $variantSku = $data['default_variant_sku'] ?? null;

            if ($variantSku === null || $variantSku === '') {
                // The derived SKU must fit product_variants.sku (varchar 100):
                // truncate the base and always keep the suffix.
                $base = Str::upper((string) $data['sku']);
                $base = Str::substr(
                    $base,
                    0,
                    self::VARIANT_SKU_MAX_LENGTH - strlen(self::DEFAULT_VARIANT_SKU_SUFFIX)
                );

                $variantSku = $base.self::DEFAULT_VARIANT_SKU_SUFFIX;
            }

            if (ProductVariant::withTrashed()->where('sku', $variantSku)->exists()) {
                throw ValidationException::withMessages([
                    'default_variant_sku' => 'The default variant SKU has already been taken.',
                ]);
            }

            $variant = [
                'name' => ($data['default_variant_name'] ?? null) ?: 'Default',
                'sku' => $variantSku,
                'default_price' => $data['default_price'],
                'is_default' => true,
                'is_active' => true,
                'sort_order' => 0,
            ];

            unset($data['default_variant_name'], $data['default_variant_sku'], $data['default_price']);

            $product = $this->productRepository->create($data);
            $defaultVariant = $product->variants()->create($variant);

            // The default variant is assigned to the current outlet in the
            // same transaction, with an explicit price from its template.
            $this->outletProductVariantService->seedForVariant($defaultVariant);

            return $product;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateProduct(int $id, array $data): Product
    {
        return DB::transaction(function () use ($id, $data): Product {
            $product = Product::query()->lockForUpdate()->find($id);

            if (! $product) {
                throw new ModelNotFoundException("Product with ID {$id} not found.");
            }

            // Reactivating a product without any sellable variant would make
            // it visible but silently unsellable.
            if (array_key_exists('is_active', $data) && (bool) $data['is_active']
                && ! $product->variants()->where('is_active', true)->exists()) {
                throw ProductVariantConflictException::cannotActivateWithoutActiveVariant();
            }

            // The stock mode decides whether the recipe is the stock source;
            // switching away from it must not orphan an active recipe.
            if (array_key_exists('stock_mode', $data)) {
                $this->recipeUsageGuard->assertStockModeCanChange($product, (string) $data['stock_mode']);
                $this->modifierRuleUsageGuard->assertStockModeCanChange($product, (string) $data['stock_mode']);
            }

            $this->productRepository->update($id, $data);

            return $product->refresh();
        });
    }

    public function deleteProduct(int $id): bool
    {
        $this->getProductById($id);

        return $this->productRepository->delete($id);
    }

    /**
     * Store a new image and point the product at it. The previous file is
     * only removed once the database update commits; the new file is removed
     * if the transaction fails.
     */
    public function updateImage(int $id, UploadedFile $image): Product
    {
        $product = $this->getProductById($id);

        $disk = (string) config('catalog.media_disk', 'public');
        $oldPath = $product->image_path;

        $newPath = $image->storeAs(
            'products',
            Str::uuid()->toString().'.'.($image->guessExtension() ?: 'jpg'),
            $disk
        );

        if ($newPath === false) {
            throw new RuntimeException('The product image could not be stored.');
        }

        try {
            DB::transaction(function () use ($product, $newPath, $oldPath, $disk): void {
                $product->update(['image_path' => $newPath]);

                if ($oldPath !== null) {
                    DB::afterCommit(function () use ($disk, $oldPath): void {
                        if (! Storage::disk($disk)->delete($oldPath)) {
                            Log::warning('Failed to delete the replaced product image.', [
                                'disk' => $disk,
                                'path' => $oldPath,
                            ]);
                        }
                    });
                }
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($newPath);

            throw $exception;
        }

        // Reload through the repository: refresh() reloads `variants` without
        // its nested outletSettings, and ProductResource needs them to compute
        // effectively_available.
        return $this->getProductById($id);
    }

    /**
     * Remove the product image. Idempotent: a product without an image is
     * returned untouched.
     */
    public function deleteImage(int $id): Product
    {
        $product = $this->getProductById($id);
        $oldPath = $product->image_path;

        if ($oldPath === null) {
            return $product;
        }

        $disk = (string) config('catalog.media_disk', 'public');

        DB::transaction(function () use ($product, $oldPath, $disk): void {
            $product->update(['image_path' => null]);

            DB::afterCommit(function () use ($disk, $oldPath): void {
                if (! Storage::disk($disk)->delete($oldPath)) {
                    Log::warning('Failed to delete the product image.', [
                        'disk' => $disk,
                        'path' => $oldPath,
                    ]);
                }
            });
        });

        // Same reason as updateImage: refresh() drops variants.outletSettings.
        return $this->getProductById($id);
    }
}
