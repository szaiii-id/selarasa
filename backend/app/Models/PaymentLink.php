<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $outlet_id
 * @property int $order_id
 * @property string $token_hash
 * @property string $status
 * @property string $amount
 * @property list<string> $allowed_channels
 * @property string|null $customer_label
 * @property string $fulfillment_mode
 * @property Carbon $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property string $created_by
 * @property string|null $cancelled_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PaymentLink extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAID = 'paid';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const CHANNEL_VA = 'va';

    public const CHANNEL_EWALLET = 'ewallet';

    public const CHANNEL_CARD_3DS = 'card_3ds';

    public const FULFILLMENT_IMMEDIATE = 'immediate';

    public const FULFILLMENT_PREORDER = 'preorder';

    protected $hidden = [
        'token_hash',
    ];

    protected $fillable = [
        'outlet_id',
        'order_id',
        'token_hash',
        'status',
        'amount',
        'allowed_channels',
        'customer_label',
        'fulfillment_mode',
        'expires_at',
        'paid_at',
        'cancelled_at',
        'cancel_reason',
        'created_by',
        'cancelled_by',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'order_id' => 'integer',
        'amount' => 'decimal:2',
        'allowed_channels' => 'array',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<PaymentIntent, $this>
     */
    public function intents(): HasMany
    {
        return $this->hasMany(PaymentIntent::class);
    }

    /**
     * @return HasMany<PaymentChannelEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(PaymentChannelEvent::class);
    }
}
