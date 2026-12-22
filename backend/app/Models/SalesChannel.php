<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Global sales channel (dine in, takeaway, aggregator, ...).
 *
 * The code is a permanent identifier: rows are soft-deleted and a code is
 * never reused, so historical prices keep pointing at a meaningful name.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $channel_type
 * @property bool $is_default
 * @property int $sort_order
 * @property bool $is_active
 * @property int $version
 */
class SalesChannel extends Model
{
    use HasFactory, SoftDeletes;

    public const TYPE_DIRECT = 'direct';

    public const TYPE_AGGREGATOR = 'aggregator';

    /**
     * Whitelist of channel types - single source of truth, mirroring the
     * sales_channels_channel_type_check constraint.
     */
    public const TYPES = [self::TYPE_DIRECT, self::TYPE_AGGREGATOR];

    protected $fillable = [
        'code',
        'name',
        'channel_type',
        'is_default',
        'sort_order',
        'is_active',
        'version',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
        'version' => 'integer',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return HasMany<OutletSalesChannel, $this>
     */
    public function outletConfigs(): HasMany
    {
        return $this->hasMany(OutletSalesChannel::class);
    }

    /**
     * @return HasMany<OutletVariantChannelPrice, $this>
     */
    public function variantPrices(): HasMany
    {
        return $this->hasMany(OutletVariantChannelPrice::class);
    }

    /**
     * @return HasMany<OutletModifierChannelPrice, $this>
     */
    public function modifierPrices(): HasMany
    {
        return $this->hasMany(OutletModifierChannelPrice::class);
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Stable display order for channel listings and dropdowns.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
