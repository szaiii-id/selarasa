<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** @property Carbon $created_at */
class PaymentChannelEvent extends Model
{
    public const UPDATED_AT = null;

    public const TYPE_LINK_CREATED = 'link_created';

    public const TYPE_LINK_REISSUED = 'link_reissued';

    public const TYPE_LINK_CANCELLED = 'link_cancelled';

    public const TYPE_LINK_EXPIRED = 'link_expired';

    public const TYPE_CHANNEL_SELECTED = 'channel_selected';

    public const TYPE_FDS_CHALLENGE = 'fds_challenge';

    public const TYPE_FDS_ACCEPTED = 'fds_accepted';

    public const TYPE_FDS_DENIED = 'fds_denied';

    public const TYPE_CHARGEBACK_RECEIVED = 'chargeback_received';

    public const TYPE_LATE_SETTLEMENT_CAPTURED = 'late_settlement_captured';

    public const TYPE_MANUAL_REFUND_ROUTED = 'manual_refund_routed';

    public const TYPE_STOCK_DEFERRED = 'stock_deferred';

    public const TYPE_STOCK_DEDUCTION_POSTED = 'stock_deduction_posted';

    public const TYPE_DISPUTE_ACKNOWLEDGED = 'dispute_acknowledged';

    public const TYPE_KDS_RELEASED = 'kds_released';

    protected $fillable = [
        'outlet_id',
        'payment_intent_id',
        'payment_link_id',
        'order_id',
        'event_type',
        'actor_id',
        'payload',
        'created_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'payment_intent_id' => 'integer',
        'payment_link_id' => 'integer',
        'order_id' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];
}
