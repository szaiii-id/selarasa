<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dining area of an outlet.
 *
 * @property int $outlet_id
 * @property string $name
 * @property int $version
 */
class DiningArea extends Model
{
    use HasFactory;

    protected $fillable = ['outlet_id', 'name', 'sort_order', 'is_active', 'version'];

    protected $casts = [
        'outlet_id' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
        'version' => 'integer',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return HasMany<DiningTable, $this>
     */
    public function tables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }
}
