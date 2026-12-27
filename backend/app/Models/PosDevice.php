<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Registered POS browser device that owns an offline outbox
 * (PRD-SR-OFF-001).
 *
 * @property int $id
 * @property int $outlet_id
 * @property string $device_uuid
 * @property string $device_code
 * @property string $label
 * @property bool $is_active
 * @property string|null $last_catalog_version
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $last_synced_at
 * @property string $registered_by
 * @property string|null $deactivated_by
 * @property Carbon|null $deactivated_at
 */
class PosDevice extends Model
{
    use HasFactory;

    protected $fillable = [
        'outlet_id',
        'device_uuid',
        'device_code',
        'label',
        'is_active',
        'last_catalog_version',
        'last_seen_at',
        'last_synced_at',
        'registered_by',
        'deactivated_by',
        'deactivated_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'is_active' => 'boolean',
        'last_seen_at' => 'datetime',
        'last_synced_at' => 'datetime',
        'deactivated_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function deactivator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deactivated_by');
    }

    /**
     * @return HasMany<OfflineSyncIssue, $this>
     */
    public function issues(): HasMany
    {
        return $this->hasMany(OfflineSyncIssue::class);
    }
}
