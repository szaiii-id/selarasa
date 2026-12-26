<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrder extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_PARTIALLY_RECEIVED = 'partially_received';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_SHORT_CLOSED = 'short_closed';

    public const STATUS_CANCELLED = 'cancelled';

    public const ACTIVE_RECEIVABLE_STATUSES = [
        self::STATUS_ISSUED,
        self::STATUS_PARTIALLY_RECEIVED,
    ];

    public const TERMINAL_STATUSES = [
        self::STATUS_RECEIVED,
        self::STATUS_SHORT_CLOSED,
        self::STATUS_CANCELLED,
    ];

    public const TAX_TREATMENT_NON_PKP_CAPITALIZE = 'non_pkp_capitalize';

    public const TAX_TREATMENT_PKP_EXCLUDE = 'pkp_exclude_from_cost';

    public const TAX_TREATMENTS = [
        self::TAX_TREATMENT_NON_PKP_CAPITALIZE,
        self::TAX_TREATMENT_PKP_EXCLUDE,
    ];

    protected $fillable = [
        'po_number',
        'outlet_id',
        'supplier_id',
        'status',
        'order_date',
        'expected_delivery_date',
        'payment_terms_days_snapshot',
        'tax_treatment',
        'tax_percent_snapshot',
        'is_tax_inclusive',
        'subtotal_gross',
        'discount_total',
        'dpp_total',
        'tax_total',
        'grand_total',
        'notes',
        'cancel_reason',
        'close_reason',
        'created_by',
        'issued_by',
        'issued_at',
        'closed_by',
        'closed_at',
        'cancelled_by',
        'cancelled_at',
        'version',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'supplier_id' => 'integer',
        'order_date' => 'date',
        'expected_delivery_date' => 'date',
        'payment_terms_days_snapshot' => 'integer',
        'tax_percent_snapshot' => 'decimal:2',
        'is_tax_inclusive' => 'boolean',
        'subtotal_gross' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'dpp_total' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'issued_at' => 'datetime',
        'closed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'version' => 'integer',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return HasMany<PurchaseOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * @return HasMany<GoodsReceipt, $this>
     */
    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    /**
     * @return HasMany<PurchasingEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(PurchasingEvent::class, 'entity_id')
            ->where('entity_type', PurchasingEvent::ENTITY_PURCHASE_ORDER)
            ->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
