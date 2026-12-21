<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\Product;
use App\Models\ProductModifierGroup;
use Illuminate\Database\Eloquent\Collection;

interface ProductModifierGroupRepositoryInterface
{
    public function findProduct(int $productId): ?Product;

    public function lockProduct(int $productId): ?Product;

    /**
     * Attachments of one product with their group and option count.
     *
     * @return Collection<int, ProductModifierGroup>
     */
    public function attachmentsForProduct(int $productId): Collection;

    /**
     * Replace every attachment of the product.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function replaceForProduct(int $productId, array $rows): void;

    public function countForProduct(int $productId): int;
}
