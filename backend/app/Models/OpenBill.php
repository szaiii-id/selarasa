<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Open bill (draft-to-order). Settles into one immutable Order.
 *
 * @property int $outlet_id
 * @property int|null $dining_table_id
 * @property int $split_group_id
 * @property int $sales_channel_id
 * @property string $bill_number
 * @property string $status
 * @property int $current_round_no
 * @property int $version
 * @property int|null $settled_order_id
 */
class OpenBill extends Model
{
    use HasFactory;

    public const STATUS_OPEN = 'open';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_MERGED = 'merged';

    protected $fillable = [
        'outlet_id',
        'dining_table_id',
        'split_group_id',
        'sales_channel_id',
        'channel_code_snapshot',
        'channel_name_snapshot',
        'channel_type_snapshot',
        'tax_percent_snapshot',
        'service_charge_percent_snapshot',
        'commission_percent_snapshot',
        'tax_inclusive_snapshot',
        'service_charge_taxable_snapshot',
        'bill_number',
        'guest_label',
        'status',
        'current_round_no',
        'bill_printed_at',
        'proforma_print_count',
        'proforma_needs_reprint',
        'opened_by_user_id',
        'opened_by_shift_id',
        'settled_order_id',
        'settled_by_user_id',
        'settled_at',
        'merged_into_bill_id',
        'cancelled_by_user_id',
        'cancelled_approved_by_user_id',
        'cancelled_reason',
        'cancelled_at',
        'version',
        'opened_at',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'dining_table_id' => 'integer',
        'split_group_id' => 'integer',
        'sales_channel_id' => 'integer',
        'tax_percent_snapshot' => 'decimal:2',
        'service_charge_percent_snapshot' => 'decimal:2',
        'commission_percent_snapshot' => 'decimal:2',
        'tax_inclusive_snapshot' => 'boolean',
        'service_charge_taxable_snapshot' => 'boolean',
        'current_round_no' => 'integer',
        'bill_printed_at' => 'datetime',
        'proforma_print_count' => 'integer',
        'proforma_needs_reprint' => 'boolean',
        'opened_by_shift_id' => 'integer',
        'settled_order_id' => 'integer',
        'settled_at' => 'datetime',
        'merged_into_bill_id' => 'integer',
        'cancelled_at' => 'datetime',
        'version' => 'integer',
        'opened_at' => 'datetime',
    ];

    /**
     * Request-scoped sibling summary attached by OpenBillService; not an
     * Eloquent attribute so it is never serialized or persisted.
     *
     * @var array{is_split_group: bool, active_siblings_count: int, sibling_bills: list<array<string, mixed>>}|null
     */
    protected ?array $splitContext = null;

    /**
     * Request-scoped active QRIS intent summary attached by OpenBillService.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $paymentIntentContext = null;

    public function setPaymentIntentContext(?array $context): void
    {
        $this->paymentIntentContext = $context;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPaymentIntentContext(): ?array
    {
        return $this->paymentIntentContext;
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /**
     * @param  array{is_split_group: bool, active_siblings_count: int, sibling_bills: list<array<string, mixed>>}  $context
     */
    public function setSplitContext(array $context): void
    {
        $this->splitContext = $context;
    }

    /**
     * @return array{is_split_group: bool, active_siblings_count: int, sibling_bills: list<array<string, mixed>>}|null
     */
    public function getSplitContext(): ?array
    {
        return $this->splitContext;
    }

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
    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    /**
     * @return BelongsTo<OpenBillGroup, $this>
     */
    public function openBillGroup(): BelongsTo
    {
        return $this->belongsTo(OpenBillGroup::class, 'split_group_id');
    }

    /**
     * @return BelongsTo<SalesChannel, $this>
     */
    public function salesChannel(): BelongsTo
    {
        return $this->belongsTo(SalesChannel::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }

    /**
     * @return BelongsTo<CashierShift, $this>
     */
    public function openedByShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'opened_by_shift_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function settledOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'settled_order_id');
    }

    /**
     * @return HasMany<OpenBillItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OpenBillItem::class);
    }

    /**
     * @return HasMany<OpenBillEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(OpenBillEvent::class);
    }
}
