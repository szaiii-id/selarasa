<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $timezone
 * @property bool $is_active
 */
class Outlet extends Model
{
    use HasFactory;

    public const DEFAULT_CODE = 'OUTLET-01';

    protected $fillable = [
        'code',
        'name',
        'timezone',
        'address',
        'phone',
        'is_active',
        'version',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'version' => 'integer',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return HasMany<OutletIngredient, $this>
     */
    public function ingredients(): HasMany
    {
        return $this->hasMany(OutletIngredient::class);
    }

    /**
     * @return HasOne<InventorySetting, $this>
     */
    public function settings(): HasOne
    {
        return $this->hasOne(InventorySetting::class);
    }

    /**
     * @return HasMany<Shift, $this>
     */
    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    /**
     * @return HasMany<UserOutlet, $this>
     */
    public function userOutlets(): HasMany
    {
        return $this->hasMany(UserOutlet::class);
    }

    /**
     * Per-outlet price and availability rows of modifier options.
     *
     * @return HasMany<OutletModifierOption, $this>
     */
    public function modifierOptions(): HasMany
    {
        return $this->hasMany(OutletModifierOption::class);
    }
}
