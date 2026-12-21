<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $dimension
 * @property bool $is_active
 */
class Unit extends Model
{
    use HasFactory;

    /**
     * Whitelist of unit dimensions — single source of truth.
     * Mirrors the units_dimension_check constraint in the database.
     */
    public const DIMENSIONS = ['mass', 'volume', 'count', 'packaging'];

    protected $fillable = [
        'code',
        'name',
        'dimension',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Unit codes are stored uppercase so lookups are case-insensitive by
     * construction ("kg" and "KG" can never coexist as different units).
     */
    protected function code(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => strtoupper(trim($value)),
        );
    }

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * Conversions that use this unit as their source.
     */
    public function fromConversions(): HasMany
    {
        return $this->hasMany(UnitConversion::class, 'from_unit_id');
    }

    /**
     * Conversions that use this unit as their target.
     */
    public function toConversions(): HasMany
    {
        return $this->hasMany(UnitConversion::class, 'to_unit_id');
    }

    /**
     * Modifier recipe rules expressed in this unit.
     *
     * @return HasMany<ModifierRecipeRule, $this>
     */
    public function modifierRules(): HasMany
    {
        return $this->hasMany(ModifierRecipeRule::class, 'unit_id');
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
