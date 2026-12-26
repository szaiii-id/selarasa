<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTransferItem extends Model
{
    use HasFactory;

    public const DISCREPANCY_DAMAGED_IN_TRANSIT = 'damaged_in_transit';

    public const DISCREPANCY_SPOILAGE = 'spoilage';

    public const DISCREPANCY_SHORT_SHIPPED = 'short_shipped';

    public const DISCREPANCY_LOST = 'lost';

    public const DISCREPANCY_OTHER = 'other';

    public const DISCREPANCY_REASONS = [
        self::DISCREPANCY_DAMAGED_IN_TRANSIT,
        self::DISCREPANCY_SPOILAGE,
        self::DISCREPANCY_SHORT_SHIPPED,
        self::DISCREPANCY_LOST,
        self::DISCREPANCY_OTHER,
    ];

    protected $fillable = [
        'stock_transfer_id',
        'raw_material_id',
        'base_unit_id',
        'sent_qty',
        'input_unit_id',
        'input_qty',
        'received_qty',
        'shortage_qty',
        'unit_cost_snapshot',
        'line_value',
        'received_value',
        'discrepancy_value',
        'is_unvalued',
        'cost_source',
        'discrepancy_reason',
        'out_movement_id',
        'in_movement_id',
        'return_movement_id',
    ];

    protected $casts = [
        'stock_transfer_id' => 'integer',
        'raw_material_id' => 'integer',
        'base_unit_id' => 'integer',
        'sent_qty' => 'decimal:4',
        'input_unit_id' => 'integer',
        'input_qty' => 'decimal:4',
        'received_qty' => 'decimal:4',
        'shortage_qty' => 'decimal:4',
        'unit_cost_snapshot' => 'decimal:4',
        'line_value' => 'decimal:2',
        'received_value' => 'decimal:2',
        'discrepancy_value' => 'decimal:2',
        'is_unvalued' => 'boolean',
        'out_movement_id' => 'integer',
        'in_movement_id' => 'integer',
        'return_movement_id' => 'integer',
    ];

    /** @return BelongsTo<StockTransfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    /** @return BelongsTo<RawMaterial, $this> */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class)->withTrashed();
    }

    /** @return BelongsTo<Unit, $this> */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    /** @return BelongsTo<Unit, $this> */
    public function inputUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'input_unit_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function outMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'out_movement_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function inMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'in_movement_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function returnMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'return_movement_id');
    }
}
