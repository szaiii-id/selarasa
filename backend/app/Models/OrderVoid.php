<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit row of one void action. `orders` is immutable, so the client
 * Idempotency-Key and its request fingerprint live here; the order row only
 * carries the voided state and version bump allowed by the trigger.
 */
class OrderVoid extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'idempotency_key',
        'request_fingerprint',
        'voided_by',
        'reason',
        'expected_version',
    ];

    protected $casts = [
        'order_id' => 'integer',
        'expected_version' => 'integer',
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
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }
}
