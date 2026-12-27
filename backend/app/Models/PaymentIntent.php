<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Gateway payment intent: pay first, settle later (PRD-SR-PAY-003 §4.2).
 *
 * `settled_order_id` is the one canonical link to the immutable order
 * created on settlement.
 *
 * @property int $id
 * @property string $uuid
 * @property int $outlet_id
 * @property int $cashier_shift_id
 * @property string $created_by_user_id
 * @property string $source_type
 * @property int|null $open_bill_id
 * @property int|null $open_bill_version
 * @property int|null $settled_order_id
 * @property string $provider
 * @property string $credential_profile_key
 * @property string $payment_method
 * @property string $merchant_order_id
 * @property string|null $external_payment_id
 * @property string|null $qr_string
 * @property string|null $qr_image_url
 * @property string $amount
 * @property string|null $captured_amount
 * @property int $snapshot_version
 * @property array<string, mixed> $pricing_snapshot
 * @property array<string, mixed>|null $cart_snapshot
 * @property string|null $open_bill_fingerprint
 * @property int|null $mdr_rate_id
 * @property string|null $estimated_mdr_amount
 * @property string|null $actual_mdr_amount
 * @property string $idempotency_key
 * @property string $request_fingerprint
 * @property string $status
 * @property string|null $unsettled_reason
 * @property string|null $unsettled_detail
 * @property Carbon|null $unsettled_resolved_at
 * @property string|null $unsettled_resolved_by_user_id
 * @property string|null $unsettled_resolution_note
 * @property string|null $failure_reason
 * @property bool $settled_after_shift_close
 * @property int $version
 * @property Carbon $expires_at
 * @property Carbon|null $provider_expires_at
 * @property Carbon|null $captured_at
 * @property Carbon|null $settled_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_by_user_id
 * @property Carbon|null $last_polled_at
 */
class PaymentIntent extends Model
{
    use HasFactory;

    public const UUID_PREFIX = 'payment-intent:';

    public const SOURCE_DIRECT_CHECKOUT = 'direct_checkout';

    public const SOURCE_OPEN_BILL = 'open_bill';

    public const SOURCE_ORDER_PAYMENT = 'order_payment';

    public const SOURCE_PAYMENT_LINK = 'payment_link';

    public const PROVIDER_SANDBOX = 'sandbox';

    public const PROVIDER_MIDTRANS = 'midtrans';

    public const METHOD_QRIS = 'qris';

    public const METHOD_VA = 'va';

    public const METHOD_EWALLET = 'ewallet';

    public const METHOD_CARD_3DS = 'card_3ds';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CAPTURED = 'captured';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_CAPTURED_UNSETTLED = 'captured_unsettled';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const CAPTURED_STATUSES = [
        self::STATUS_CAPTURED,
        self::STATUS_SETTLED,
        self::STATUS_CAPTURED_UNSETTLED,
    ];

    protected $fillable = [
        'uuid',
        'outlet_id',
        'cashier_shift_id',
        'created_by_user_id',
        'source_type',
        'order_id',
        'payment_link_id',
        'is_shift_bound',
        'channel_provider',
        'fraud_status',
        'dispute_status',
        'instruction_payload',
        'masked_card',
        'card_type',
        'card_bank',
        'approval_code',
        'open_bill_id',
        'open_bill_version',
        'settled_order_id',
        'provider',
        'credential_profile_key',
        'payment_method',
        'merchant_order_id',
        'external_payment_id',
        'qr_string',
        'qr_image_url',
        'amount',
        'captured_amount',
        'snapshot_version',
        'pricing_snapshot',
        'cart_snapshot',
        'open_bill_fingerprint',
        'mdr_rate_id',
        'estimated_mdr_amount',
        'actual_mdr_amount',
        'idempotency_key',
        'request_fingerprint',
        'status',
        'unsettled_reason',
        'unsettled_detail',
        'unsettled_resolved_at',
        'unsettled_resolved_by_user_id',
        'unsettled_resolution_note',
        'failure_reason',
        'settled_after_shift_close',
        'version',
        'expires_at',
        'provider_expires_at',
        'captured_at',
        'settled_at',
        'cancelled_at',
        'cancelled_by_user_id',
        'last_polled_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'cashier_shift_id' => 'integer',
        'order_id' => 'integer',
        'payment_link_id' => 'integer',
        'is_shift_bound' => 'boolean',
        'instruction_payload' => 'array',
        'open_bill_id' => 'integer',
        'open_bill_version' => 'integer',
        'settled_order_id' => 'integer',
        'amount' => 'decimal:2',
        'captured_amount' => 'decimal:2',
        'snapshot_version' => 'integer',
        'pricing_snapshot' => 'array',
        'cart_snapshot' => 'array',
        'mdr_rate_id' => 'integer',
        'estimated_mdr_amount' => 'decimal:2',
        'actual_mdr_amount' => 'decimal:2',
        'settled_after_shift_close' => 'boolean',
        'version' => 'integer',
        'expires_at' => 'datetime',
        'provider_expires_at' => 'datetime',
        'captured_at' => 'datetime',
        'settled_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'last_polled_at' => 'datetime',
        'unsettled_resolved_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<CashierShift, $this>
     */
    public function cashierShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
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
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function paymentLink(): BelongsTo
    {
        return $this->belongsTo(PaymentLink::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function settledOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'settled_order_id');
    }

    /**
     * @return HasMany<PaymentRefund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    /**
     * @return BelongsTo<PaymentMdrRate, $this>
     */
    public function mdrRate(): BelongsTo
    {
        return $this->belongsTo(PaymentMdrRate::class, 'mdr_rate_id');
    }
}
