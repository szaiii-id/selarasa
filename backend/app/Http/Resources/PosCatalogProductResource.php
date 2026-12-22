<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Cashier-safe catalog product.
 *
 * The wrapped array is built by PosCatalogService and contains only selling
 * data: no cost, margin, commission or template price ever reaches it. The
 * class is the explicit whitelist boundary for the POS contract.
 */
class PosCatalogProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array{id: int, name: string, category: array<string, mixed>|null, image_url: ?string, variants: list<array<string, mixed>>} $product */
        $product = $this->resource;

        return [
            'id' => $product['id'],
            'name' => $product['name'],
            'category' => $product['category'],
            'image_url' => $product['image_url'],
            'variants' => $product['variants'],
        ];
    }
}
