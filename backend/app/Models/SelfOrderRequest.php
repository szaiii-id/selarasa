<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $outlet_id
 * @property int $dining_table_id
 * @property int $table_qr_token_id
 * @property string $request_code
 * @property string $tracking_token_hash
 * @property string $idempotency_key
 * @property string $request_payload_hash
 * @property string $status
 * @property string|null $guest_name
 * @property string|null $order_note
 * @property int $sales_channel_id
 * @property string $subtotal
 * @property string $discount_amount
 * @property string $service_charge_amount
 * @property string $tax_amount
 * @property string $estimated_total
 * @property Carbon $expires_at
 * @property int|null $open_bill_id
 * @property int|null $open_bill_round_no
 * @property string|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $reject_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Outlet $outlet
 * @property-read DiningTable|null $table
 * @property-read TableQrToken $qrToken
 * @property-read SalesChannel $salesChannel
 * @property-read User|null $reviewedBy
 * @property-read Collection<int, SelfOrderRequestItem> $items
 */
class SelfOrderRequest extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending_confirmation';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'outlet_id',
        'dining_table_id',
        'table_qr_token_id',
        'request_code',
        'tracking_token_hash',
        'idempotency_key',
        'request_payload_hash',
        'status',
        'guest_name',
        'order_note',
        'sales_channel_id',
        'subtotal',
        'discount_amount',
        'service_charge_amount',
        'tax_amount',
        'estimated_total',
        'expires_at',
        'open_bill_id',
        'open_bill_round_no',
        'reviewed_by',
        'reviewed_at',
        'reject_reason',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'dining_table_id' => 'integer',
        'table_qr_token_id' => 'integer',
        'sales_channel_id' => 'integer',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'service_charge_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'estimated_total' => 'decimal:2',
        'expires_at' => 'datetime',
        'open_bill_id' => 'integer',
        'open_bill_round_no' => 'integer',
        'reviewed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<DiningTable, $this>
     */
    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    /**
     * @return BelongsTo<TableQrToken, $this>
     */
    public function qrToken(): BelongsTo
    {
        return $this->belongsTo(TableQrToken::class, 'table_qr_token_id');
    }

    /**
     * @return BelongsTo<SalesChannel, $this>
     */
    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class, 'sales_channel_id');
    }

    /**
     * @return HasMany<SelfOrderRequestItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SelfOrderRequestItem::class);
    }

    /**
     * @return HasMany<SelfOrderEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(SelfOrderEvent::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
