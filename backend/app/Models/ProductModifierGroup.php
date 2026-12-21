<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Attachment of a modifier group to a product, with optional selection
 * overrides that take precedence over the group defaults.
 *
 * @property int $id
 * @property int $product_id
 * @property int $modifier_group_id
 * @property int|null $min_select_override
 * @property int|null $max_select_override
 * @property int $sort_order
 */
class ProductModifierGroup extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'modifier_group_id',
        'min_select_override',
        'max_select_override',
        'sort_order',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'modifier_group_id' => 'integer',
        'min_select_override' => 'integer',
        'max_select_override' => 'integer',
        'sort_order' => 'integer',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ModifierGroup, $this>
     */
    public function modifierGroup(): BelongsTo
    {
        return $this->belongsTo(ModifierGroup::class);
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    /**
     * Stable display order for a product's attached modifier groups.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
