<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $ingredient_id
 * @property int $from_unit_id
 * @property int $to_unit_id
 * @property string $multiplier
 * @property bool $is_active
 */
class UnitConversion extends Model
{
    use HasFactory;

    protected $fillable = [
        'ingredient_id',
        'from_unit_id',
        'to_unit_id',
        'multiplier',
        'is_active',
    ];

    protected $casts = [
        'multiplier' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * The raw material this rule is scoped to (null = global rule).
     *
     * @return BelongsTo<RawMaterial, $this>
     */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'ingredient_id');
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function fromUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'from_unit_id');
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function toUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'to_unit_id');
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeGlobal(Builder $query): Builder
    {
        return $query->whereNull('ingredient_id');
    }

    public function scopeForIngredient(Builder $query, int $ingredientId): Builder
    {
        return $query->where('ingredient_id', $ingredientId);
    }
}
