<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Independent kitchen ticket snapshot (PRD-SR-KDS-001 v1.1).
 */
class KdsTicket extends Model
{
    use HasFactory;

    public const SOURCE_OPEN_BILL_ROUND = 'open_bill_round';

    public const SOURCE_DIRECT_ORDER = 'direct_order';

    public const STATUS_NEW = 'new';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_READY = 'ready';

    public const STATUS_BUMPED = 'bumped';

    public const STATUS_CANCELLED = 'cancelled';

    public const ACTIVE_STATUSES = [
        self::STATUS_NEW,
        self::STATUS_IN_PROGRESS,
        self::STATUS_READY,
    ];

    public const HISTORY_STATUSES = [
        self::STATUS_BUMPED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'outlet_id',
        'station_id',
        'idempotency_key',
        'source_group_key',
        'source_type',
        'is_self_order',
        'open_bill_id',
        'order_id',
        'round_no',
        'ticket_number',
        'table_label',
        'guest_label',
        'channel_name',
        'status',
        'recalled_count',
        'started_at',
        'ready_at',
        'bumped_at',
        'cancelled_at',
        'recalled_at',
        'bumped_by',
        'version',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'station_id' => 'integer',
        'is_self_order' => 'boolean',
        'open_bill_id' => 'integer',
        'order_id' => 'integer',
        'round_no' => 'integer',
        'recalled_count' => 'integer',
        'started_at' => 'datetime',
        'ready_at' => 'datetime',
        'bumped_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'recalled_at' => 'datetime',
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
     * @return BelongsTo<KdsStation, $this>
     */
    public function station(): BelongsTo
    {
        return $this->belongsTo(KdsStation::class, 'station_id');
    }

    /**
     * @return BelongsTo<OpenBill, $this>
     */
    public function openBill(): BelongsTo
    {
        return $this->belongsTo(OpenBill::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function bumpedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bumped_by');
    }

    /**
     * @return HasMany<KdsTicketItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(KdsTicketItem::class);
    }

    /**
     * @return HasMany<KdsTicketEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(KdsTicketEvent::class);
    }
}
