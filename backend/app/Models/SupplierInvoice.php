<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierInvoice extends Model
{
    use HasFactory;

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PARTIALLY_PAID = 'partially_paid';

    public const STATUS_PAID = 'paid';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [
        self::STATUS_UNPAID,
        self::STATUS_PARTIALLY_PAID,
        self::STATUS_PAID,
        self::STATUS_VOIDED,
    ];

    public const OPEN_PAYABLE_STATUSES = [
        self::STATUS_UNPAID,
        self::STATUS_PARTIALLY_PAID,
    ];

    protected $fillable = [
        'invoice_number',
        'normalized_invoice_number',
        'outlet_id',
        'supplier_id',
        'purchase_order_id',
        'status',
        'invoice_date',
        'due_date',
        'payment_terms_days_snapshot',
        'tax_treatment',
        'tax_percent_snapshot',
        'is_tax_inclusive',
        'subtotal_gross',
        'discount_total',
        'dpp_total',
        'tax_total',
        'grand_total',
        'price_variance_total',
        'paid_amount',
        'variance_reason',
        'void_reason',
        'notes',
        'created_by',
        'voided_by',
        'voided_at',
        'version',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'supplier_id' => 'integer',
        'purchase_order_id' => 'integer',
        'invoice_date' => 'date',
        'due_date' => 'date',
        'payment_terms_days_snapshot' => 'integer',
        'tax_percent_snapshot' => 'decimal:2',
        'is_tax_inclusive' => 'boolean',
        'subtotal_gross' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'dpp_total' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'price_variance_total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'voided_at' => 'datetime',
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
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return HasMany<SupplierInvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<SupplierPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class)->orderBy('id');
    }

    /**
     * @return HasMany<PurchasingEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(PurchasingEvent::class, 'entity_id')
            ->where('entity_type', PurchasingEvent::ENTITY_SUPPLIER_INVOICE)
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
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }
}
