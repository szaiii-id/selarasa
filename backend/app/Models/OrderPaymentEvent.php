<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only audit trail for mixed payment sessions (PRD-SR-PAY-002).
 *
 * @property int $id
 * @property int $outlet_id
 * @property int $order_id
 * @property string $event_type
 * @property string|null $actor_id
 * @property string|null $reason
 * @property array<string, mixed> $payload
 */
class OrderPaymentEvent extends Model
{
    public const EVENT_SESSION_OPENED = 'session_opened';

    public const EVENT_PAYMENT_ADDED = 'payment_added';

    public const EVENT_SESSION_COMPLETED = 'session_completed';

    public const EVENT_SESSION_CANCELLED = 'session_cancelled';

    public const EVENT_CAPTURED_UNSETTLED = 'captured_unsettled';

    public const UPDATED_AT = null;

    protected $fillable = [
        'outlet_id',
        'order_id',
        'event_type',
        'actor_id',
        'reason',
        'payload',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'order_id' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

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
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
