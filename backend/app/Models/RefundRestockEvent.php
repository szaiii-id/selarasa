<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only audit trail of refund restock items (PRD-SR-PAY-002 §6.2).
 */
class RefundRestockEvent extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const EVENT_REQUESTED = 'requested';

    public const EVENT_POSTED = 'posted';

    public const EVENT_DEFERRED = 'deferred';

    public const EVENT_RETRIED = 'retried';

    public const EVENT_CANCELLED = 'cancelled';

    public const EVENT_DISMISSED = 'dismissed';

    protected $fillable = [
        'outlet_id',
        'refund_restock_item_id',
        'event_type',
        'actor_id',
        'payload',
        'created_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'refund_restock_item_id' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<RefundRestockItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(RefundRestockItem::class, 'refund_restock_item_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
