<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One line on a KDS ticket. The initial fired quantity is never split; only
 * voided_qty/acked_void_qty move monotonically.
 */
class KdsTicketItem extends Model
{
    use HasFactory;

    public const STATUS_NEW = 'new';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_READY = 'ready';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_NEW,
        self::STATUS_IN_PROGRESS,
        self::STATUS_READY,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'kds_ticket_id',
        'open_bill_item_id',
        'order_item_id',
        'product_name_snapshot',
        'variant_snapshot',
        'modifiers_snapshot',
        'quantity',
        'voided_qty',
        'acked_void_qty',
        'notes',
        'status',
        'started_at',
        'ready_at',
        'last_void_reason',
        'last_void_by_name',
        'last_void_at',
    ];

    protected $casts = [
        'kds_ticket_id' => 'integer',
        'open_bill_item_id' => 'integer',
        'order_item_id' => 'integer',
        'modifiers_snapshot' => 'array',
        'quantity' => 'integer',
        'voided_qty' => 'integer',
        'acked_void_qty' => 'integer',
        'started_at' => 'datetime',
        'ready_at' => 'datetime',
        'last_void_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<KdsTicket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(KdsTicket::class, 'kds_ticket_id');
    }

    /**
     * @return BelongsTo<OpenBillItem, $this>
     */
    public function openBillItem(): BelongsTo
    {
        return $this->belongsTo(OpenBillItem::class, 'open_bill_item_id');
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    /**
     * @return HasMany<KdsTicketItemVoid, $this>
     */
    public function voids(): HasMany
    {
        return $this->hasMany(KdsTicketItemVoid::class, 'kds_ticket_item_id');
    }

    public function activeQty(): int
    {
        return max(0, $this->quantity - $this->voided_qty);
    }

    public function hasPendingVoid(): bool
    {
        return $this->voided_qty > $this->acked_void_qty;
    }
}
