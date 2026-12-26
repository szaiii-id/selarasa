<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPayment extends Model
{
    use HasFactory;

    public const STATUS_POSTED = 'posted';

    public const STATUS_VOIDED = 'voided';

    public const STATUSES = [self::STATUS_POSTED, self::STATUS_VOIDED];

    public const METHODS = ['cash', 'bank_transfer', 'transfer', 'giro', 'cheque', 'other'];

    protected $fillable = [
        'outlet_id',
        'supplier_id',
        'supplier_invoice_id',
        'amount',
        'payment_method',
        'payment_date',
        'reference_number',
        'notes',
        'status',
        'idempotency_key',
        'request_fingerprint',
        'void_reason',
        'created_by',
        'voided_by',
        'voided_at',
        'version',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'supplier_id' => 'integer',
        'supplier_invoice_id' => 'integer',
        'amount' => 'decimal:2',
        'payment_date' => 'date',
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
     * @return BelongsTo<SupplierInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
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
