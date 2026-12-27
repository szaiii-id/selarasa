<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/** @mixin Product */
class ProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Wire nested variants back to their parent so availability needs no
        // extra query per variant.
        if ($this->relationLoaded('variants')) {
            $this->variants->each->setRelation('product', $this->resource);
        }

        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'category' => ProductCategoryResource::make($this->whenLoaded('category')),
            'name' => $this->name,
            'sku' => $this->sku,
            'stock_mode' => $this->stock_mode,
            'is_taxable' => $this->is_taxable,
            'is_service_chargeable' => $this->is_service_chargeable,
            'is_active' => $this->is_active,
            'allow_restock_on_refund' => (bool) $this->allow_restock_on_refund,
            'effectively_available' => $this->effectivelyAvailable(),
            'sort_order' => $this->sort_order,
            'description' => $this->description,
            'image_url' => $this->imageUrl(),
            // Money-free summary for pickers (e.g. the modifier simulator
            // variant select); detail views serialize the full variant row.
            'variants' => $this->whenLoaded('variants', fn (): array => $this->variants
                ->map(static fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'sku' => $variant->sku,
                    'is_active' => (bool) $variant->is_active,
                ])
                ->values()
                ->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Public URL of the stored image, computed from the configured disk.
     */
    protected function imageUrl(): ?string
    {
        if ($this->image_path === null) {
            return null;
        }

        return Storage::disk((string) config('catalog.media_disk', 'public'))->url($this->image_path);
    }
}
