<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class RawMaterial extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'category_id',
        'sku',
        'name',
        'unit',
        'base_unit_id',
        'default_purchase_unit_id',
        'default_recipe_unit_id',
        'yield_percent',
        // Deprecated transition mirror of outlet_ingredients.stock_qty.
        // Never read back; use currentOutletIngredient().
        'current_stock',
        // Deprecated transition mirror of outlet_ingredients.minimum_stock.
        'minimum_stock',
        'is_active',
    ];

    protected $casts = [
        'current_stock' => 'decimal:4',
        'minimum_stock' => 'decimal:4',
        'yield_percent' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * Get the category that owns the raw material.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(RawMaterialCategory::class, 'category_id');
    }

    /**
     * Get the stock movements for the raw material.
     */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * The unit stock is kept in.
     *
     * @return BelongsTo<Unit, $this>
     */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function defaultPurchaseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'default_purchase_unit_id');
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function defaultRecipeUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'default_recipe_unit_id');
    }

    /**
     * Conversion rules scoped to this ingredient.
     *
     * @return HasMany<UnitConversion, $this>
     */
    public function unitConversions(): HasMany
    {
        return $this->hasMany(UnitConversion::class, 'ingredient_id');
    }

    /**
     * Per-outlet balances (stock, WAC and valuation) of this material.
     *
     * @return HasMany<OutletIngredient, $this>
     */
    public function outletIngredients(): HasMany
    {
        return $this->hasMany(OutletIngredient::class);
    }

    /**
     * Balance of this material at the outlet the current request operates on.
     *
     * Single source of truth for stock, minimum stock and low-stock state:
     * the legacy raw_materials.current_stock / minimum_stock columns are a
     * deprecated transition mirror and are never read back.
     *
     * @return HasOne<OutletIngredient, $this>
     */
    public function currentOutletIngredient(): HasOne
    {
        return $this->hasOne(OutletIngredient::class)
            ->where('outlet_id', app(OutletContext::class)->id());
    }

    /**
     * Modifier recipe rules that target this material.
     *
     * @return HasMany<ModifierRecipeRule, $this>
     */
    public function targetModifierRules(): HasMany
    {
        return $this->hasMany(ModifierRecipeRule::class, 'target_raw_material_id');
    }

    /**
     * Modifier recipe rules that use this material as a replacement.
     *
     * @return HasMany<ModifierRecipeRule, $this>
     */
    public function replacementModifierRules(): HasMany
    {
        return $this->hasMany(ModifierRecipeRule::class, 'replacement_raw_material_id');
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    /**
     * Scope a query to only include active raw materials.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope a query to only include raw materials that need restocking,
     * judged from the balance of the outlet the request operates on.
     */
    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereHas(
            'currentOutletIngredient',
            fn (Builder $balance) => $balance->whereColumn('stock_qty', '<=', 'minimum_stock')
        );
    }
}
