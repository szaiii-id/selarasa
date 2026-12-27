<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Append-only audit trail of offline sync actions (PRD-SR-OFF-001).
 *
 * @property int $id
 * @property int $outlet_id
 * @property int|null $order_id
 * @property int|null $issue_id
 * @property string $event_type
 * @property string $actor_id
 * @property array<string, mixed> $payload
 * @property Carbon $created_at
 */
class OfflineSyncEvent extends Model
{
    public const UPDATED_AT = null;

    public const EVENT_DEVICE_REGISTERED = 'device_registered';

    public const EVENT_DEVICE_DEACTIVATED = 'device_deactivated';

    public const EVENT_ORDER_SYNCED = 'order_synced';

    public const EVENT_ORDER_SYNC_REPLAYED = 'order_sync_replayed';

    public const EVENT_STOCK_DEDUCTION_DEFERRED = 'stock_deduction_deferred';

    public const EVENT_STOCK_DEDUCTION_RETRIED = 'stock_deduction_retried';

    public const EVENT_STOCK_DEDUCTION_POSTED = 'stock_deduction_posted';

    public const EVENT_ISSUE_RESOLVED = 'issue_resolved';

    public const EVENT_ADMIN_OVERRIDE_SYNCED = 'admin_override_synced';

    protected $fillable = [
        'outlet_id',
        'order_id',
        'issue_id',
        'event_type',
        'actor_id',
        'payload',
        'created_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'order_id' => 'integer',
        'issue_id' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<OfflineSyncIssue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(OfflineSyncIssue::class, 'issue_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
