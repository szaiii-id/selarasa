<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Price delta and availability of one modifier option at one outlet.
 *
 * The price delta is always stored explicitly; it is seeded from the option's
 * default on creation but never read as a fallback.
 *
 * @property int $id
 * @property int $outlet_id
 * @property int $modifier_option_id
 * @property string $price_delta
 * @property bool $is_available
 * @property string|null $unavailable_reason
 */
class OutletModifierOption extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'modifier_option_id',
        'price_delta',
        'is_available',
        'unavailable_reason',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'modifier_option_id' => 'integer',
        'price_delta' => 'decimal:2',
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
     * @return BelongsTo<ModifierOption, $this>
     */
    public function modifierOption(): BelongsTo
    {
        return $this->belongsTo(ModifierOption::class);
    }
}
