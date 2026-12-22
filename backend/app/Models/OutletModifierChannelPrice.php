<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Explicit modifier option delta on one sales channel at one outlet.
 *
 * A missing row means "no price on this channel" - reads never fall back to
 * outlet_modifier_options.price_delta or the option template.
 *
 * @property int $id
 * @property int $outlet_id
 * @property int $modifier_option_id
 * @property int $sales_channel_id
 * @property string $price_delta
 * @property bool $is_available_on_channel
 * @property string|null $unavailable_reason
 * @property int $version
 */
class OutletModifierChannelPrice extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'modifier_option_id',
        'sales_channel_id',
        'price_delta',
        'is_available_on_channel',
        'unavailable_reason',
        'version',
        'updated_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'modifier_option_id' => 'integer',
        'sales_channel_id' => 'integer',
        'price_delta' => 'decimal:2',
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
     * @return BelongsTo<ModifierOption, $this>
     */
    public function modifierOption(): BelongsTo
    {
        return $this->belongsTo(ModifierOption::class);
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
