<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Immutable sales order: every price, name, channel rate and HPP is
 * snapshotted at checkout (PRD-SR-ORD-001, ADR 0004).
 *
 * @property int $id
 * @property int $outlet_id
 * @property int|null $cashier_shift_id
 * @property string $cashier_user_id
 * @property int $sales_channel_id
 * @property string $order_number
 * @property string $status
 * @property string $idempotency_key
 * @property string $request_fingerprint
 * @property bool $is_grace_period_order
 * @property bool $has_stock_warning
 * @property string $subtotal_amount
 * @property string $service_charge_amount
 * @property string $item_tax_amount
 * @property string $service_charge_tax_amount
 * @property string $tax_amount
 * @property string $rounding_amount
 * @property string $grand_total
 * @property string $commission_amount
 * @property string $net_proceeds
 * @property string $merchant_payout_estimate
 * @property string|null $total_hpp_snapshot
 * @property string $hpp_status
 * @property bool $settled_after_shift_close
 * @property int $version
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $kds_released_at
 */
class Order extends Model
{
    use HasFactory;

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_VOIDED = 'voided';

    public const STATUS_PARTIALLY_PAID = 'partially_paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_AWAITING_REMOTE_PAYMENT = 'awaiting_remote_payment';

    protected $fillable = [
        'outlet_id',
        'cashier_shift_id',
        'cashier_user_id',
        'is_remote_order',
        'suppress_kds',
        'kds_released_at',
        'sales_channel_id',
        'equal_split_parent_bill_id',
        'open_bill_id',
        'stock_plan',
        'order_number',
        'status',
        'idempotency_key',
        'request_fingerprint',
        'is_grace_period_order',
        'has_stock_warning',
        'channel_code_snapshot',
        'channel_name_snapshot',
        'channel_type_snapshot',
        'commission_percent_snapshot',
        'tax_rate_percent_snapshot',
        'service_charge_rate_percent_snapshot',
        'tax_inclusive_snapshot',
        'service_charge_taxable_snapshot',
        'subtotal_amount',
        'service_charge_amount',
        'item_tax_amount',
        'service_charge_tax_amount',
        'tax_amount',
        'rounding_amount',
        'grand_total',
        'paid_amount',
        'remaining_amount',
        'commission_amount',
        'net_proceeds',
        'merchant_payout_estimate',
        'total_hpp_snapshot',
        'hpp_status',
        'settled_after_shift_close',
        'customer_note',
        'voided_at',
        'voided_by',
        'void_reason',
        'cancelled_at',
        'cancel_reason',
        'version',
        'completed_at',
        'client_order_uuid',
        'pos_device_id',
        'offline_ref_number',
        'is_offline_order',
        'device_occurred_at',
        'offline_occurred_at',
        'synced_at',
        'catalog_version_snapshot',
        'inventory_deduction_status',
        'sync_review_status',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'cashier_shift_id' => 'integer',
        'sales_channel_id' => 'integer',
        'equal_split_parent_bill_id' => 'integer',
        'open_bill_id' => 'integer',
        'pos_device_id' => 'integer',
        'is_offline_order' => 'boolean',
        'is_remote_order' => 'boolean',
        'suppress_kds' => 'boolean',
        'kds_released_at' => 'datetime',
        'device_occurred_at' => 'datetime',
        'offline_occurred_at' => 'datetime',
        'synced_at' => 'datetime',
        'is_grace_period_order' => 'boolean',
        'has_stock_warning' => 'boolean',
        'commission_percent_snapshot' => 'decimal:2',
        'tax_rate_percent_snapshot' => 'decimal:2',
        'service_charge_rate_percent_snapshot' => 'decimal:2',
        'tax_inclusive_snapshot' => 'boolean',
        'service_charge_taxable_snapshot' => 'boolean',
        'subtotal_amount' => 'decimal:2',
        'service_charge_amount' => 'decimal:2',
        'item_tax_amount' => 'decimal:2',
        'service_charge_tax_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'rounding_amount' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'remaining_amount' => 'decimal:2',
        'stock_plan' => 'array',
        'commission_amount' => 'decimal:2',
        'net_proceeds' => 'decimal:2',
        'merchant_payout_estimate' => 'decimal:2',
        'total_hpp_snapshot' => 'decimal:2',
        'settled_after_shift_close' => 'boolean',
        'version' => 'integer',
        'voided_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<CashierShift, $this>
     */
    public function cashierShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_user_id');
    }

    /**
     * @return BelongsTo<SalesChannel, $this>
     */
    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class);
    }

    /**
     * The open bill this order was settled from, if any.
     *
     * @return HasOne<OpenBill, $this>
     */
    public function openBill(): HasOne
    {
        return $this->hasOne(OpenBill::class, 'settled_order_id');
    }

    /**
     * @return BelongsTo<OpenBill, $this>
     */
    public function linkedOpenBill(): BelongsTo
    {
        return $this->belongsTo(OpenBill::class, 'open_bill_id');
    }

    /**
     * @return HasMany<OrderPaymentEvent, $this>
     */
    public function paymentEvents(): HasMany
    {
        return $this->hasMany(OrderPaymentEvent::class);
    }

    /**
     * @return HasMany<PaymentIntent, $this>
     */
    public function paymentIntents(): HasMany
    {
        return $this->hasMany(PaymentIntent::class, 'order_id');
    }

    public function paymentLinks(): HasMany
    {
        return $this->hasMany(PaymentLink::class, 'order_id');
    }

    public function latestPaymentLink(): HasOne
    {
        return $this->hasOne(PaymentLink::class, 'order_id')->latestOfMany();
    }

    /**
     * Latest pending QRIS intent of a partially paid order.
     *
     * @return HasOne<PaymentIntent, $this>
     */
    public function activePaymentIntent(): HasOne
    {
        return $this->hasOne(PaymentIntent::class, 'order_id')
            ->where('status', PaymentIntent::STATUS_PENDING)
            ->latestOfMany();
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<OrderPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    /**
     * @return BelongsTo<PosDevice, $this>
     */
    public function posDevice(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class);
    }

    /**
     * @return HasMany<OfflineSyncIssue, $this>
     */
    public function offlineSyncIssues(): HasMany
    {
        return $this->hasMany(OfflineSyncIssue::class);
    }
}
