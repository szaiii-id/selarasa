<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use LogicException;

/**
 * @property int $id
 * @property string $public_id
 * @property int $category_id
 * @property string $name
 * @property string $sku
 * @property string $stock_mode
 * @property bool $is_taxable
 * @property bool $is_service_chargeable
 * @property bool $is_active
 * @property int $sort_order
 * @property string|null $description
 * @property string|null $image_path
 */
class Product extends Model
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

    public const STOCK_MODES = ['recipe', 'direct', 'none'];

    protected $fillable = [
        'public_id',
        'category_id',
        'name',
        'sku',
        'stock_mode',
        'is_taxable',
        'is_service_chargeable',
        'is_active',
        'allow_restock_on_refund',
        'sort_order',
        'description',
        'image_path',
    ];

    protected $casts = [
        'category_id' => 'integer',
        'is_taxable' => 'boolean',
        'is_service_chargeable' => 'boolean',
        'is_active' => 'boolean',
        'allow_restock_on_refund' => 'boolean',
        'sort_order' => 'integer',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<ProductCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /**
     * Modifier groups attached to this product, with per-product selection
     * overrides exposed through the pivot.
     *
     * @return BelongsToMany<ModifierGroup, $this>
     */
    public function modifierGroups(): BelongsToMany
    {
        return $this->belongsToMany(ModifierGroup::class, 'product_modifier_groups')
            ->withPivot(['min_select_override', 'max_select_override', 'sort_order'])
            ->withTimestamps();
    }

    // ==========================================
    // AVAILABILITY
    // ==========================================

    /**
     * Whether at least one variant is sellable right now at the current
     * outlet. Requires the `variants.outletSettings` relations to be loaded
     * (and each variant wired to this product).
     */
    public function effectivelyAvailable(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if (! $this->relationLoaded('variants')) {
            throw new LogicException('effectivelyAvailable() requires the variants relation to be loaded.');
        }

        return $this->variants->contains(
            fn (ProductVariant $variant): bool => $variant->effectivelyAvailable()
        );
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    /**
     * Stable display order for product listings.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
