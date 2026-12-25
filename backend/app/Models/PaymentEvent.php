<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Append-only webhook ledger row (PRD-SR-PAY-003 §4.7).
 *
 * `sanitized_payload` never contains signature keys, tokens or QR strings.
 *
 * @property int $id
 * @property string $provider
 * @property string $provider_event_id
 * @property string $event_type
 * @property int|null $payment_intent_id
 * @property int|null $payment_refund_id
 * @property string|null $merchant_order_id
 * @property string|null $external_payment_id
 * @property string|null $gross_amount
 * @property string $payload_sha256
 * @property array<string, mixed> $sanitized_payload
 * @property Carbon $received_at
 */
class PaymentEvent extends Model
{
    use HasFactory;

    public $timestamps = false;

    public const TYPE_PAYMENT_PENDING = 'payment.pending';

    public const TYPE_PAYMENT_CAPTURE_REVIEW = 'payment.capture_review';

    public const TYPE_PAYMENT_CAPTURED = 'payment.captured';

    public const TYPE_PAYMENT_FAILED = 'payment.failed';

    public const TYPE_PAYMENT_EXPIRED = 'payment.expired';

    public const TYPE_PAYMENT_CANCELLED = 'payment.cancelled';

    public const TYPE_PAYMENT_CHARGEBACK = 'payment.chargeback';

    public const TYPE_REFUND_SUCCEEDED = 'refund.succeeded';

    public const TYPE_REFUND_FAILED = 'refund.failed';

    public const TYPE_UNKNOWN = 'unknown';

    public const EVENT_TYPES = [
        self::TYPE_PAYMENT_PENDING,
        self::TYPE_PAYMENT_CAPTURE_REVIEW,
        self::TYPE_PAYMENT_CAPTURED,
        self::TYPE_PAYMENT_FAILED,
        self::TYPE_PAYMENT_EXPIRED,
        self::TYPE_PAYMENT_CANCELLED,
        self::TYPE_PAYMENT_CHARGEBACK,
        self::TYPE_REFUND_SUCCEEDED,
        self::TYPE_REFUND_FAILED,
        self::TYPE_UNKNOWN,
    ];

    protected $fillable = [
        'provider',
        'provider_event_id',
        'event_type',
        'payment_intent_id',
        'payment_refund_id',
        'merchant_order_id',
        'external_payment_id',
        'gross_amount',
        'payload_sha256',
        'sanitized_payload',
        'received_at',
    ];

    protected $casts = [
        'payment_intent_id' => 'integer',
        'payment_refund_id' => 'integer',
        'gross_amount' => 'decimal:2',
        'sanitized_payload' => 'array',
        'received_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<PaymentIntent, $this>
     */
    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }

    /**
     * @return BelongsTo<PaymentRefund, $this>
     */
    public function paymentRefund(): BelongsTo
    {
        return $this->belongsTo(PaymentRefund::class);
    }

    /**
     * @return HasOne<PaymentEventDispatch, $this>
     */
    public function dispatch(): HasOne
    {
        return $this->hasOne(PaymentEventDispatch::class);
    }
}
