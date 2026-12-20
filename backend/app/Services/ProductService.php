<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\ProductRepositoryInterface;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProductService
{
    public function __construct(
        protected ProductRepositoryInterface $productRepository,
        protected OutletProductVariantService $outletProductVariantService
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
                $variantSku = Str::upper((string) $data['sku']).'-DEFAULT';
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
        $product = $this->getProductById($id);

        $this->productRepository->update($id, $data);

        return $product->refresh();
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

        try {
            DB::transaction(function () use ($product, $newPath, $oldPath, $disk): void {
                $product->update(['image_path' => $newPath]);

                if ($oldPath !== null) {
                    DB::afterCommit(fn () => Storage::disk($disk)->delete($oldPath));
                }
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($newPath);

            throw $exception;
        }

        return $product->refresh();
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

            DB::afterCommit(fn () => Storage::disk($disk)->delete($oldPath));
        });

        return $product->refresh();
    }
}
