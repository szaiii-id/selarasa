<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $outlet_id
 * @property int $dining_table_id
 * @property string $token_hash
 * @property string $status
 * @property string|null $revoked_reason
 * @property Carbon|null $last_scanned_at
 * @property string $created_by
 * @property string|null $revoked_by
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Outlet|null $outlet
 * @property-read DiningTable|null $diningTable
 */
class TableQrToken extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'outlet_id',
        'dining_table_id',
        'token_hash',
        'status',
        'revoked_reason',
        'last_scanned_at',
        'created_by',
        'revoked_by',
        'revoked_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'dining_table_id' => 'integer',
        'last_scanned_at' => 'datetime',
        'revoked_at' => 'datetime',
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
     * @return HasMany<SelfOrderRequest, $this>
     */
    public function requests(): HasMany
    {
        return $this->hasMany(SelfOrderRequest::class);
    }
}
