<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One raw material line of a product variant's recipe.
 */
class VariantRecipe extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_variant_id',
        'raw_material_id',
        'unit_id',
        'net_qty',
        'sort_order',
    ];

    protected $casts = [
        'product_variant_id' => 'integer',
        'raw_material_id' => 'integer',
        'unit_id' => 'integer',
        'net_qty' => 'decimal:4',
        'sort_order' => 'integer',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    /**
     * @return BelongsTo<RawMaterial, $this>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
