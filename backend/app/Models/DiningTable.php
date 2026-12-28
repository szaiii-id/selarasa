<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dining table. Availability is derived from open_bills, never stored.
 *
 * @property int $outlet_id
 * @property int $dining_area_id
 * @property string $code
 * @property string $name
 * @property int $capacity
 * @property bool $is_active
 * @property int $version
 */
class DiningTable extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'dining_area_id',
        'code',
        'name',
        'capacity',
        'sort_order',
        'is_active',
        'version',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'dining_area_id' => 'integer',
        'capacity' => 'integer',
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
     * @return BelongsTo<DiningArea, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(DiningArea::class, 'dining_area_id');
    }

    /**
     * @return HasMany<OpenBill, $this>
     */
    public function openBills(): HasMany
    {
        return $this->hasMany(OpenBill::class, 'dining_table_id');
    }
}
