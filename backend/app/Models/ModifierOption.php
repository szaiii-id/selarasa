<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $modifier_group_id
 * @property string $name
 * @property string $default_price_delta
 * @property int $sort_order
 * @property bool $is_active
 * @property int $version
 */
class ModifierOption extends Model
{
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if ($model->getAttribute('public_id') === null) {
                $model->setAttribute('public_id', (string) Str::uuid());
            }
        });
    }

    protected $fillable = [
        'public_id',
        'modifier_group_id',
        'name',
        'default_price_delta',
        'sort_order',
        'is_active',
        'version',
    ];

    protected $casts = [
        'modifier_group_id' => 'integer',
        'default_price_delta' => 'decimal:2',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
        'version' => 'integer',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<ModifierGroup, $this>
     */
    public function modifierGroup(): BelongsTo
    {
        return $this->belongsTo(ModifierGroup::class);
    }

    /**
     * @return HasMany<ModifierRecipeRule, $this>
     */
    public function rules(): HasMany
    {
        return $this->hasMany(ModifierRecipeRule::class);
    }

    /**
     * Outlet rows for the outlet of the current request only.
     *
     * The constraint lives on the relation so every eager load is scoped:
     * another outlet's price delta can never end up in memory. For the same
     * reason this is a collection of at most one row.
     *
     * @return HasMany<OutletModifierOption, $this>
     */
    public function outletSettings(): HasMany
    {
        return $this->hasMany(OutletModifierOption::class)
            ->where('outlet_id', app(OutletContext::class)->id());
    }

    // ==========================================
    // LOCAL SCOPES
    // ==========================================

    /**
     * Stable display order for modifier option listings.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
