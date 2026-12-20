<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Balance and Moving WAC state of one raw material at one outlet.
 */
class OutletIngredient extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'raw_material_id',
        'stock_qty',
        'minimum_stock',
        'wac_unit_cost',
        'inventory_value',
        'needs_cost_baseline',
    ];

    protected $casts = [
        'stock_qty' => 'decimal:4',
        'minimum_stock' => 'decimal:4',
        'wac_unit_cost' => 'decimal:4',
        'inventory_value' => 'decimal:4',
        'needs_cost_baseline' => 'boolean',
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
     * @return BelongsTo<RawMaterial, $this>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class);
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    public function scopeForOutlet(Builder $query, int $outletId): Builder
    {
        return $query->where('outlet_id', $outletId);
    }
}
