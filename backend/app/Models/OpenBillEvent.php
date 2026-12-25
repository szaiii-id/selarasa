<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only audit event of an open bill.
 */
class OpenBillEvent extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const BILL_OPENED = 'BILL_OPENED';

    public const ROUND_FIRED = 'ROUND_FIRED';

    public const ITEM_VOIDED = 'ITEM_VOIDED';

    public const TABLE_MOVED = 'TABLE_MOVED';

    public const BILL_MERGED_OUT = 'BILL_MERGED_OUT';

    public const BILL_MERGED_IN = 'BILL_MERGED_IN';

    public const PROFORMA_PRINTED = 'PROFORMA_PRINTED';

    public const PROFORMA_REPRINTED = 'PROFORMA_REPRINTED';

    public const BILL_SETTLED = 'BILL_SETTLED';

    public const BILL_CANCELLED = 'BILL_CANCELLED';

    public const BILL_FORCE_CANCELLED = 'BILL_FORCE_CANCELLED';

    public const BILL_SPLIT_OUT = 'BILL_SPLIT_OUT';

    public const BILL_SPLIT_IN = 'BILL_SPLIT_IN';

    protected $fillable = [
        'outlet_id',
        'open_bill_id',
        'event_type',
        'actor_user_id',
        'approved_by_user_id',
        'reason',
        'metadata',
        'idempotency_key',
        'request_fingerprint',
        'occurred_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'open_bill_id' => 'integer',
        'metadata' => 'array',
        'occurred_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<OpenBill, $this>
     */
    public function openBill(): BelongsTo
    {
        return $this->belongsTo(OpenBill::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
