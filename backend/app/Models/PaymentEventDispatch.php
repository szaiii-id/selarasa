<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Mutable processing/retry state of one webhook event (PRD-SR-PAY-003 §4.7).
 *
 * @property int $id
 * @property int $payment_event_id
 * @property int|null $payment_intent_id
 * @property int|null $payment_refund_id
 * @property string $status
 * @property int $attempts
 * @property string|null $last_error_code
 * @property string|null $last_error_message
 * @property Carbon|null $next_retry_at
 * @property Carbon|null $processed_at
 */
class PaymentEventDispatch extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    public const STATUS_RETRY_SCHEDULED = 'retry_scheduled';

    public const STATUS_IGNORED = 'ignored';

    protected $fillable = [
        'payment_event_id',
        'payment_intent_id',
        'payment_refund_id',
        'status',
        'attempts',
        'last_error_code',
        'last_error_message',
        'next_retry_at',
        'processed_at',
    ];

    protected $casts = [
        'payment_event_id' => 'integer',
        'payment_intent_id' => 'integer',
        'payment_refund_id' => 'integer',
        'attempts' => 'integer',
        'next_retry_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<PaymentEvent, $this>
     */
    public function paymentEvent(): BelongsTo
    {
        return $this->belongsTo(PaymentEvent::class);
    }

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
}
