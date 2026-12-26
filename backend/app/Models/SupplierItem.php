<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'supplier_id',
        'raw_material_id',
        'supplier_sku',
        'purchase_unit_id',
        'conversion_factor',
        'last_unit_price',
        'min_order_qty',
        'is_active',
    ];

    protected $casts = [
        'supplier_id' => 'integer',
        'raw_material_id' => 'integer',
        'purchase_unit_id' => 'integer',
        'conversion_factor' => 'decimal:6',
        'last_unit_price' => 'decimal:2',
        'min_order_qty' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<RawMaterial, $this>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'purchase_unit_id');
    }
}
