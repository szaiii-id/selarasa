<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
     */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'ingredient_id');
    }

    public function fromUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'from_unit_id');
    }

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
