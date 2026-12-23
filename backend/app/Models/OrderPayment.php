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
 */
class OrderPayment extends Model
{
    use HasFactory;

    public const METHOD_CASH = 'cash';

    public const METHOD_EXTERNAL_AGGREGATOR = 'external_aggregator';

    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'payment_method',
        'amount',
        'cash_received',
        'change_amount',
        'external_reference',
        'paid_at',
    ];

    protected $casts = [
        'order_id' => 'integer',
        'amount' => 'decimal:2',
        'cash_received' => 'decimal:2',
        'change_amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
