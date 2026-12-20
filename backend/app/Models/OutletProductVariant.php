<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Price and availability of one variant at one outlet.
 *
 * The price is always stored explicitly; it is seeded from the variant's
 * default price on assignment but never read as a fallback.
 *
 * @property int $id
 * @property int $outlet_id
 * @property int $product_variant_id
 * @property string $price
 * @property bool $is_available
 * @property string|null $unavailable_reason
 */
class OutletProductVariant extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'product_variant_id',
        'price',
        'is_available',
        'unavailable_reason',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'product_variant_id' => 'integer',
        'price' => 'decimal:2',
        'is_available' => 'boolean',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
