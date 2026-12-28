<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use LogicException;

/**
 * @property int $id
 * @property string $public_id
 * @property int $product_id
 * @property string $sku
 * @property string $name
 * @property string $default_price
 * @property bool $is_default
 * @property bool $is_active
 * @property int $sort_order
 * @property int $recipe_version
 */
class ProductVariant extends Model
{
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if ($model->getAttribute('public_id') === null) {
                $model->setAttribute('public_id', (string) Str::uuid());
            }
        });
    }

    protected $fillable = [
        'public_id',
        'product_id',
        'sku',
        'name',
        'default_price',
        'is_default',
        'is_active',
        'sort_order',
        'recipe_version',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'default_price' => 'decimal:2',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'recipe_version' => 'integer',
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
     * Current recipe lines of this variant.
     *
     * @return HasMany<VariantRecipe, $this>
     */
    public function recipes(): HasMany
    {
        return $this->hasMany(VariantRecipe::class);
    }

    /**
     * Outlet rows for the outlet of the current request only.
     *
     * The constraint lives on the relation so every eager load is scoped:
     * another outlet's prices can never end up in memory. For the same
     * reason this is a collection of at most one row.
     *
     * @return HasMany<OutletProductVariant, $this>
     */
    public function outletSettings(): HasMany
    {
        return $this->hasMany(OutletProductVariant::class)
            ->where('outlet_id', app(OutletContext::class)->id());
    }

    // ==========================================
    // AVAILABILITY
    // ==========================================

    /**
     * Whether this variant can be sold right now: the product and variant are
     * active and the current outlet marks it available. A missing outlet row
     * means unassigned, which is not available - never the default price.
     *
     * Requires `product` and `outletSettings` to be loaded, so callers cannot
     * accidentally turn this into an N+1.
     */
    public function effectivelyAvailable(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if (! $this->relationLoaded('product') || ! $this->relationLoaded('outletSettings')) {
            throw new LogicException(
                'effectivelyAvailable() requires the product and outletSettings relations to be loaded.'
            );
        }

        return (bool) $this->product?->is_active
            && (bool) $this->outletSettings->first()?->is_available;
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    /**
     * Stable display order for variant listings.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
