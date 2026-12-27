<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Selective restock intent for one refunded order item (PRD-SR-PAY-002 §6.2).
 */
class RefundRestockItem extends Model
{
    public const STATUS_PENDING_GATEWAY = 'pending_gateway';

    public const STATUS_POSTED = 'posted';

    public const STATUS_DEFERRED = 'deferred';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'outlet_id',
        'order_id',
        'order_item_id',
        'refund_id',
        'restock_qty',
        'status',
        'deferred_reason',
        'material_snapshots',
        'requested_by',
        'posted_at',
        'resolved_by',
        'resolved_at',
        'resolution_note',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'order_id' => 'integer',
        'order_item_id' => 'integer',
        'refund_id' => 'integer',
        'restock_qty' => 'decimal:4',
        'material_snapshots' => 'array',
        'posted_at' => 'datetime',
        'resolved_at' => 'datetime',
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
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /**
     * @return BelongsTo<PaymentRefund, $this>
     */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(PaymentRefund::class, 'refund_id');
    }

    /**
     * @return HasMany<RefundRestockEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(RefundRestockEvent::class);
    }
}
