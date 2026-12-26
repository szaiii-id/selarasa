<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierInvoiceItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'supplier_invoice_id',
        'purchase_order_item_id',
        'raw_material_id',
        'billed_input_qty',
        'po_unit_price_gross_snapshot',
        'billed_unit_price_gross',
        'line_discount_total',
        'line_net_before_tax',
        'line_tax_amount',
        'line_total_gross',
        'line_capitalizable_cost_total',
        'price_variance',
        'notes',
    ];

    protected $casts = [
        'supplier_invoice_id' => 'integer',
        'purchase_order_item_id' => 'integer',
        'raw_material_id' => 'integer',
        'billed_input_qty' => 'decimal:4',
        'po_unit_price_gross_snapshot' => 'decimal:2',
        'billed_unit_price_gross' => 'decimal:2',
        'line_discount_total' => 'decimal:2',
        'line_net_before_tax' => 'decimal:2',
        'line_tax_amount' => 'decimal:2',
        'line_total_gross' => 'decimal:2',
        'line_capitalizable_cost_total' => 'decimal:2',
        'price_variance' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<SupplierInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    /**
     * @return BelongsTo<PurchaseOrderItem, $this>
     */
    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    /**
     * @return BelongsTo<RawMaterial, $this>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class)->withTrashed();
    }
}
