<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Explicit variant price on one sales channel at one outlet.
 *
 * A missing row means "no price on this channel" - reads never fall back to
 * outlet_product_variants.price or the variant template.
 *
 * @property int $id
 * @property int $outlet_id
 * @property int $product_variant_id
 * @property int $sales_channel_id
 * @property string $price
 * @property bool $is_available_on_channel
 * @property string|null $unavailable_reason
 * @property int $version
 */
class OutletVariantChannelPrice extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'product_variant_id',
        'sales_channel_id',
        'price',
        'is_available_on_channel',
        'unavailable_reason',
        'version',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'product_variant_id' => 'integer',
        'sales_channel_id' => 'integer',
        'price' => 'decimal:2',
        'is_available_on_channel' => 'boolean',
        'version' => 'integer',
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

    /**
     * @return BelongsTo<SalesChannel, $this>
     */
    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
