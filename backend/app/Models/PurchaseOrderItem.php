<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'purchase_order_id',
        'raw_material_id',
        'supplier_sku_snapshot',
        'purchase_unit_id',
        'base_unit_id',
        'conversion_factor_snapshot',
        'ordered_input_qty',
        'ordered_base_qty',
        'received_input_qty',
        'received_base_qty',
        'rejected_input_qty',
        'invoiced_input_qty',
        'posted_inventory_cost_total',
        'unit_price_gross',
        'line_discount_total',
        'line_net_before_tax',
        'line_tax_amount',
        'line_total_gross',
        'line_capitalizable_cost_total',
        'notes',
    ];

    protected $casts = [
        'purchase_order_id' => 'integer',
        'raw_material_id' => 'integer',
        'purchase_unit_id' => 'integer',
        'base_unit_id' => 'integer',
        'conversion_factor_snapshot' => 'decimal:6',
        'ordered_input_qty' => 'decimal:4',
        'ordered_base_qty' => 'decimal:4',
        'received_input_qty' => 'decimal:4',
        'received_base_qty' => 'decimal:4',
        'rejected_input_qty' => 'decimal:4',
        'invoiced_input_qty' => 'decimal:4',
        'posted_inventory_cost_total' => 'decimal:2',
        'unit_price_gross' => 'decimal:2',
        'line_discount_total' => 'decimal:2',
        'line_net_before_tax' => 'decimal:2',
        'line_tax_amount' => 'decimal:2',
        'line_total_gross' => 'decimal:2',
        'line_capitalizable_cost_total' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<RawMaterial, $this>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'purchase_unit_id');
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }
}
