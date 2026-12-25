<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only per-item breakdown of a refund (PRD-SR-PAY-003 §4.6).
 *
 * @property int $id
 * @property int $payment_refund_id
 * @property int $order_item_id
 * @property int $quantity
 * @property string $amount
 */
class PaymentRefundItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'payment_refund_id',
        'order_item_id',
        'quantity',
        'amount',
    ];

    protected $casts = [
        'payment_refund_id' => 'integer',
        'order_item_id' => 'integer',
        'quantity' => 'integer',
        'amount' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<PaymentRefund, $this>
     */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(PaymentRefund::class, 'payment_refund_id');
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
