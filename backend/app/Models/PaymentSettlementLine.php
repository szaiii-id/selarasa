<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One matched/mismatched provider settlement row (PRD-SR-PAY-003 §4.8).
 *
 * @property int $id
 * @property int $batch_id
 * @property string $merchant_order_id
 * @property string|null $external_payment_id
 * @property int|null $payment_intent_id
 * @property string $provider_gross_amount
 * @property string $provider_mdr_amount
 * @property string $provider_net_amount
 * @property Carbon|null $provider_settled_at
 * @property string $match_status
 * @property Carbon|null $resolved_at
 * @property string|null $resolved_by_user_id
 * @property string|null $resolution_note
 */
class PaymentSettlementLine extends Model
{
    use HasFactory;

    public const MATCH_MATCHED = 'matched';

    public const MATCH_AMOUNT_MISMATCH = 'amount_mismatch';

    public const MATCH_MDR_MISMATCH = 'mdr_mismatch';

    public const MATCH_MISSING_IN_POS = 'missing_in_pos';

    public const MATCH_MISSING_IN_PROVIDER = 'missing_in_provider';

    protected $fillable = [
        'batch_id',
        'merchant_order_id',
        'external_payment_id',
        'payment_intent_id',
        'provider_gross_amount',
        'provider_mdr_amount',
        'provider_net_amount',
        'provider_settled_at',
        'match_status',
        'resolved_at',
        'resolved_by_user_id',
        'resolution_note',
    ];

    protected $casts = [
        'batch_id' => 'integer',
        'payment_intent_id' => 'integer',
        'provider_gross_amount' => 'decimal:2',
        'provider_mdr_amount' => 'decimal:2',
        'provider_net_amount' => 'decimal:2',
        'provider_settled_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<PaymentSettlementBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(PaymentSettlementBatch::class, 'batch_id');
    }

    /**
     * @return BelongsTo<PaymentIntent, $this>
     */
    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }
}
