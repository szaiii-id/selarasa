<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable payment row (one per order in phase 1; the table already allows
 * split payments later).
 *
 * @property int $id
 * @property int $order_id
 * @property string $payment_method
 * @property string $amount
 * @property string|null $cash_received
 * @property string $change_amount
 * @property string|null $external_reference
 * @property string $provider
 * @property string $payment_status
 * @property string|null $reference_number
 * @property string|null $external_payment_id
 * @property string|null $card_last4
 * @property string|null $issuer_label
 * @property string|null $recorded_by_user_id
 * @property int|null $payment_intent_id
 * @property int|null $mdr_rate_id
 * @property string|null $mdr_percent_rate_snapshot
 * @property string|null $mdr_fixed_fee_snapshot
 * @property string|null $mdr_amount
 * @property string|null $fee_bearer
 * @property string|null $net_settlement_amount
 */
class OrderPayment extends Model
{
    use HasFactory;

    public const METHOD_CASH = 'cash';

    public const METHOD_QRIS = 'qris';

    public const METHOD_EDC_DEBIT = 'edc_debit';

    public const METHOD_EDC_CREDIT = 'edc_credit';

    public const METHOD_BANK_TRANSFER = 'bank_transfer';

    public const METHOD_VA = 'va';

    public const METHOD_EWALLET = 'ewallet';

    public const METHOD_CARD_3DS = 'card_3ds';

    public const METHOD_EXTERNAL_AGGREGATOR = 'external_aggregator';

    public const DIRECT_METHODS = [
        self::METHOD_CASH,
        self::METHOD_QRIS,
        self::METHOD_EDC_DEBIT,
        self::METHOD_EDC_CREDIT,
        self::METHOD_BANK_TRANSFER,
    ];

    public const METHODS = [...self::DIRECT_METHODS, self::METHOD_EXTERNAL_AGGREGATOR];

    public const PROVIDER_MANUAL = 'manual';

    public const PROVIDER_SANDBOX = 'sandbox';

    public const PROVIDER_MIDTRANS = 'midtrans';

    public const STATUS_CAPTURED = 'captured';

    public const STATUS_POSTED = 'posted';

    public const STATUS_VOIDED = 'voided';

    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'payment_method',
        'amount',
        'applied_amount',
        'tendered_amount',
        'status',
        'voided_by',
        'voided_at',
        'void_reason',
        'void_reference',
        'idempotency_key',
        'request_fingerprint',
        'cash_received',
        'change_amount',
        'external_reference',
        'provider',
        'payment_status',
        'reference_number',
        'external_payment_id',
        'card_last4',
        'issuer_label',
        'recorded_by_user_id',
        'paid_at',
        'payment_intent_id',
        'mdr_rate_id',
        'mdr_percent_rate_snapshot',
        'mdr_fixed_fee_snapshot',
        'mdr_amount',
        'fee_bearer',
        'net_settlement_amount',
    ];

    protected $casts = [
        'order_id' => 'integer',
        'amount' => 'decimal:2',
        'applied_amount' => 'decimal:2',
        'tendered_amount' => 'decimal:2',
        'voided_at' => 'datetime',
        'cash_received' => 'decimal:2',
        'change_amount' => 'decimal:2',
        'recorded_by_user_id' => 'string',
        'payment_intent_id' => 'integer',
        'mdr_rate_id' => 'integer',
        'mdr_percent_rate_snapshot' => 'decimal:4',
        'mdr_fixed_fee_snapshot' => 'decimal:2',
        'mdr_amount' => 'decimal:2',
        'net_settlement_amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }
}
