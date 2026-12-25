<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Flat split group / table occupancy for open bills (PRD-SR-OBL-002).
 *
 * A table has at most one active group (closed_at IS NULL). A group stays
 * active until its last bill leaves the open status, even when an earlier
 * bill is settled.
 *
 * @property int $outlet_id
 * @property int|null $dining_table_id
 * @property Carbon|null $closed_at
 * @property int $version
 */
class OpenBillGroup extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'dining_table_id',
        'closed_at',
        'version',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'dining_table_id' => 'integer',
        'closed_at' => 'datetime',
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
     * @return BelongsTo<DiningTable, $this>
     */
    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    /**
     * @return HasMany<OpenBill, $this>
     */
    public function bills(): HasMany
    {
        return $this->hasMany(OpenBill::class, 'split_group_id');
    }
}
