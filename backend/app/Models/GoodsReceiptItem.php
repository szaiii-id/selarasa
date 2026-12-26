<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoodsReceiptItem extends Model
{
    use HasFactory;

    public const REJECT_REASONS = ['damaged', 'expired', 'wrong_spec', 'short_weight', 'other'];

    protected $fillable = [
        'goods_receipt_id',
        'purchase_order_item_id',
        'raw_material_id',
        'purchase_unit_id',
        'base_unit_id',
        'conversion_factor_snapshot',
        'received_input_qty',
        'received_base_qty',
        'rejected_input_qty',
        'reject_reason',
        'reject_notes',
        'capitalized_line_cost',
        'unit_cost_base_snapshot',
        'stock_movement_id',
    ];

    protected $casts = [
        'goods_receipt_id' => 'integer',
        'purchase_order_item_id' => 'integer',
        'raw_material_id' => 'integer',
        'purchase_unit_id' => 'integer',
        'base_unit_id' => 'integer',
        'conversion_factor_snapshot' => 'decimal:6',
        'received_input_qty' => 'decimal:4',
        'received_base_qty' => 'decimal:4',
        'rejected_input_qty' => 'decimal:4',
        'capitalized_line_cost' => 'decimal:2',
        'unit_cost_base_snapshot' => 'decimal:6',
        'stock_movement_id' => 'integer',
    ];

    /**
     * @return BelongsTo<GoodsReceipt, $this>
     */
    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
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

    /**
     * @return BelongsTo<StockMovement, $this>
     */
    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
