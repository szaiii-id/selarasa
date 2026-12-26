<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Active material lock held by a running stock opname session.
 *
 * One row per (outlet_id, raw_material_id) while a session is active. Locks
 * are created on start, stay held when a submission is rejected, and are only
 * released when the opname is posted or cancelled.
 */
class StockOpnameActiveLock extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $primaryKey = 'outlet_id';

    protected $fillable = [
        'outlet_id',
        'raw_material_id',
        'stock_opname_id',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'raw_material_id' => 'integer',
        'stock_opname_id' => 'integer',
    ];

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<RawMaterial, $this>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class)->withTrashed();
    }

    /**
     * @return BelongsTo<StockOpname, $this>
     */
    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }
}
