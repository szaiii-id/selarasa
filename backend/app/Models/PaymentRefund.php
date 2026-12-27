<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Append-only gateway refund ledger (PRD-SR-PAY-003 §4.6).
 *
 * `resolution_mode` stays NULL until the refund reaches terminal `succeeded`.
 *
 * @property int $id
 * @property string $uuid
 * @property int $outlet_id
 * @property int $payment_intent_id
 * @property int|null $order_id
 * @property string $provider
 * @property string $refund_type
 * @property string $amount
 * @property string $reason
 * @property string $status
 * @property string|null $resolution_mode
 * @property string $refund_key
 * @property string|null $provider_refund_id
 * @property string $idempotency_key
 * @property string $request_fingerprint
 * @property string $requested_by_user_id
 * @property string|null $approved_by_user_id
 * @property string|null $manual_reference
 * @property Carbon|null $manual_settled_at
 * @property string|null $manual_settled_by_user_id
 * @property string|null $manual_note
 * @property string|null $failure_code
 * @property string|null $failure_message
 * @property int $sync_attempts
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $succeeded_at
 */
class PaymentRefund extends Model
{
    use HasFactory;

    public const TYPE_FULL = 'full';

    public const TYPE_PARTIAL = 'partial';

    public const STATUS_REQUESTED = 'requested';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_MANUAL_REFUND_REQUIRED = 'manual_refund_required';

    public const RESOLUTION_API = 'api';

    public const RESOLUTION_MANUAL = 'manual';

    public const PROVIDER_MANUAL = 'manual';

    protected $fillable = [
        'uuid',
        'outlet_id',
        'payment_intent_id',
        'order_payment_id',
        'order_id',
        'provider',
        'refund_type',
        'amount',
        'reason',
        'status',
        'resolution_mode',
        'refund_key',
        'provider_refund_id',
        'idempotency_key',
        'request_fingerprint',
        'requested_by_user_id',
        'approved_by_user_id',
        'manual_reference',
        'manual_settled_at',
        'manual_settled_by_user_id',
        'manual_note',
        'failure_code',
        'failure_message',
        'sync_attempts',
        'last_synced_at',
        'succeeded_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'payment_intent_id' => 'integer',
        'order_payment_id' => 'integer',
        'order_id' => 'integer',
        'amount' => 'decimal:2',
        'manual_settled_at' => 'datetime',
        'sync_attempts' => 'integer',
        'last_synced_at' => 'datetime',
        'succeeded_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<PaymentIntent, $this>
     */
    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }

    /**
     * @return BelongsTo<OrderPayment, $this>
     */
    public function orderPayment(): BelongsTo
    {
        return $this->belongsTo(OrderPayment::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return HasMany<PaymentRefundItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PaymentRefundItem::class);
    }
}
