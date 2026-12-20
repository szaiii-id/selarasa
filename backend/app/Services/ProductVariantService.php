<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ProductVariantConflictException;
use App\Models\Product;
use App\Models\ProductVariant;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Variant mutations run under a row lock on the parent product so the
 * "exactly one default variant" invariant cannot be observed half-applied.
 * PostgreSQL's partial unique index is not deferrable, so a default transfer
 * always clears the old flag before setting the new one, and any unique
 * violation that still slips through a race is mapped to a 409.
 */
class ProductVariantService
{
    public function __construct(
        protected OutletProductVariantService $outletProductVariantService
    ) {}

    /**
     * @return Collection<int, ProductVariant>
     */
    public function getVariants(int $productId): Collection
    {
        $product = $this->findProduct($productId);

        $variants = $product->variants()->with('outletSettings')->ordered()->get();

        $variants->each(fn (ProductVariant $variant) => $variant->setRelation('product', $product));

        return $variants;
    }

    public function getVariant(int $productId, int $variantId): ProductVariant
    {
        $product = $this->findProduct($productId);

        return $this->findVariant($product, $variantId);
    }

    /**
     * Find a variant by its own id, regardless of product. Used by endpoints
     * that address the variant directly (e.g. outlet settings).
     */
    public function getVariantById(int $variantId): ProductVariant
    {
        $variant = ProductVariant::query()->find($variantId);

        if (! $variant) {
            throw new ModelNotFoundException("Variant with ID {$variantId} not found.");
        }

        return $variant;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createVariant(int $productId, array $data): ProductVariant
    {
        return $this->runLocked(function () use ($productId, $data): ProductVariant {
            $product = $this->lockProduct($productId);

            $hasDefault = $product->variants()->where('is_default', true)->exists();
            $wantsDefault = (bool) ($data['is_default'] ?? false);

            if ($wantsDefault && $hasDefault) {
                throw ProductVariantConflictException::defaultAlreadyExists();
            }

            // A product always keeps exactly one default variant, so the
            // first live variant becomes the default even if not requested.
            $data['is_default'] = $wantsDefault || ! $hasDefault;
            $data['is_active'] = (bool) ($data['is_active'] ?? true);

            // An inactive variant can never be the default: it would leave the
            // product with a default that cannot be sold.
            if ($data['is_default'] && ! $data['is_active']) {
                throw ProductVariantConflictException::cannotPromoteInactiveVariant();
            }

            $variant = $product->variants()->create($data)->refresh();

            // Every variant starts with an explicit outlet price copied from
            // its template; later template edits never touch that row.
            $this->outletProductVariantService->seedForVariant($variant);

            $variant->setRelation('product', $product);
            $variant->load('outletSettings');

            return $variant;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateVariant(int $productId, int $variantId, array $data): ProductVariant
    {
        return $this->runLocked(function () use ($productId, $variantId, $data): ProductVariant {
            $product = $this->lockProduct($productId);
            $variant = $this->findVariant($product, $variantId);

            $wantsDefault = array_key_exists('is_default', $data)
                ? (bool) $data['is_default']
                : (bool) $variant->is_default;

            $resultingActive = array_key_exists('is_active', $data)
                ? (bool) $data['is_active']
                : $variant->is_active;

            $deactivates = array_key_exists('is_active', $data)
                && $variant->is_active
                && ! (bool) $data['is_active'];

            if (! $wantsDefault && $variant->is_default) {
                throw ProductVariantConflictException::cannotRemoveDefault();
            }

            if ($deactivates && $wantsDefault) {
                throw ProductVariantConflictException::cannotRemoveDefault();
            }

            // Transferring the default flag to an inactive variant would make
            // the product's default unsellable; activate it in the same request
            // or first.
            if ($wantsDefault && ! $variant->is_default && ! $resultingActive) {
                throw ProductVariantConflictException::cannotPromoteInactiveVariant();
            }

            if ($deactivates && $product->is_active
                && ! $product->variants()->where('id', '!=', $variant->id)->where('is_active', true)->exists()) {
                throw ProductVariantConflictException::cannotDeactivateLastVariant();
            }

            if ($wantsDefault && ! $variant->is_default) {
                // Clear the old default first: the partial unique index is
                // checked per statement and cannot be deferred.
                $product->variants()->where('is_default', true)->update(['is_default' => false]);
            }

            $data['is_default'] = $wantsDefault;
            $variant->update($data);
            $variant->refresh();

            $variant->setRelation('product', $product);
            $variant->load('outletSettings');

            return $variant;
        });
    }

    public function deleteVariant(int $productId, int $variantId): bool
    {
        return $this->runLocked(function () use ($productId, $variantId): bool {
            $product = $this->lockProduct($productId);
            $variant = $this->findVariant($product, $variantId);

            if ($product->is_active && $product->variants()->count() <= 1) {
                throw ProductVariantConflictException::cannotRemoveLastVariant();
            }

            // An active product must keep an active variant, even when an
            // inactive default exists.
            if ($product->is_active && $variant->is_active
                && $product->variants()->where('is_active', true)->count() <= 1) {
                throw ProductVariantConflictException::cannotDeactivateLastVariant();
            }

            if ($variant->is_default) {
                throw ProductVariantConflictException::cannotRemoveDefault();
            }

            return (bool) $variant->delete();
        });
    }

    private function findProduct(int $productId): Product
    {
        $product = Product::query()->find($productId);

        if (! $product) {
            throw new ModelNotFoundException("Product with ID {$productId} not found.");
        }

        return $product;
    }

    private function lockProduct(int $productId): Product
    {
        $product = Product::query()->lockForUpdate()->find($productId);

        if (! $product) {
            throw new ModelNotFoundException("Product with ID {$productId} not found.");
        }

        return $product;
    }

    private function findVariant(Product $product, int $variantId): ProductVariant
    {
        $variant = $product->variants()->whereKey($variantId)->first();

        if (! $variant) {
            throw new ModelNotFoundException("Variant with ID {$variantId} not found for product {$product->id}.");
        }

        return $variant;
    }

    /**
     * Run the callback inside a transaction and translate unique-index races
     * into tidy 409 domain conflicts.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function runLocked(Closure $callback): mixed
    {
        try {
            return DB::transaction($callback);
        } catch (QueryException $exception) {
            throw $this->mapQueryException($exception);
        }
    }

    private function mapQueryException(QueryException $exception): Throwable
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $detail = (string) ($exception->errorInfo[2] ?? $exception->getMessage());

        if ($sqlState !== '23505') {
            return $exception;
        }

        if (str_contains($detail, 'product_variants_default_unique')) {
            return ProductVariantConflictException::concurrentDefaultChange();
        }

        return ProductVariantConflictException::concurrentSkuChange();
    }
}
