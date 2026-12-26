<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One counted raw material line of a stock opname session.
 */
class StockOpnameItem extends Model
{
    use HasFactory;

    public const REASON_SPOILAGE = 'spoilage';

    public const REASON_SHRINKAGE = 'shrinkage';

    public const REASON_MEASUREMENT_ERROR = 'measurement_error';

    public const REASON_UNRECORDED_WASTE = 'unrecorded_waste';

    public const REASON_FOUND_STOCK = 'found_stock';

    public const REASON_OTHER = 'other';

    public const REASON_CODES = [
        self::REASON_SPOILAGE,
        self::REASON_SHRINKAGE,
        self::REASON_MEASUREMENT_ERROR,
        self::REASON_UNRECORDED_WASTE,
        self::REASON_FOUND_STOCK,
        self::REASON_OTHER,
    ];

    protected $fillable = [
        'stock_opname_id',
        'raw_material_id',
        'base_unit_id',
        'system_qty_snapshot',
        'wac_snapshot',
        'counted_qty',
        'input_unit_id',
        'input_qty',
        'variance_qty',
        'variance_value',
        'reason_code',
        'notes',
        'stock_movement_id',
        'counted_by',
        'counted_at',
        'is_recount_flagged',
    ];

    protected $casts = [
        'stock_opname_id' => 'integer',
        'raw_material_id' => 'integer',
        'base_unit_id' => 'integer',
        'system_qty_snapshot' => 'decimal:4',
        'wac_snapshot' => 'decimal:4',
        'counted_qty' => 'decimal:4',
        'input_unit_id' => 'integer',
        'input_qty' => 'decimal:4',
        'variance_qty' => 'decimal:4',
        'variance_value' => 'decimal:2',
        'stock_movement_id' => 'integer',
        'counted_at' => 'datetime',
        'is_recount_flagged' => 'boolean',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<StockOpname, $this>
     */
    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }

    /**
     * Soft-deleted materials stay resolvable in historical sessions.
     *
     * @return BelongsTo<RawMaterial, $this>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function inputUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'input_unit_id');
    }

    /**
     * @return BelongsTo<StockMovement, $this>
     */
    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function countedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }
}
