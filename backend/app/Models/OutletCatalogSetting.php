<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catalogue policy of one outlet, such as the target food cost percentage.
 */
class OutletCatalogSetting extends Model
{
    use HasFactory;

    public const DEFAULT_TARGET_FOOD_COST_PERCENT = '35.00';

    protected $fillable = [
        'outlet_id',
        'target_food_cost_percent',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'target_food_cost_percent' => 'decimal:2',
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
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
