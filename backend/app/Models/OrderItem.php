<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Immutable order line with its own price, flags and HPP snapshot.
 *
 * @property int $id
 * @property int $order_id
 * @property int|null $product_id
 * @property int|null $product_variant_id
 * @property string $product_name_snapshot
 * @property string $variant_name_snapshot
 * @property string $sku_snapshot
 * @property bool $is_taxable_snapshot
 * @property bool $is_service_chargeable_snapshot
 * @property string $unit_base_price
 * @property string $unit_modifiers_total
 * @property string $unit_price
 * @property int $quantity
 * @property string $line_subtotal
 * @property string|null $unit_hpp_snapshot
 * @property string|null $line_hpp_snapshot
 * @property string $hpp_status
 * @property string|null $notes
 */
class OrderItem extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'product_id',
        'product_variant_id',
        'is_equal_split_synthetic',
        'product_name_snapshot',
        'variant_name_snapshot',
        'sku_snapshot',
        'is_taxable_snapshot',
        'is_service_chargeable_snapshot',
        'unit_base_price',
        'unit_modifiers_total',
        'unit_price',
        'quantity',
        'line_subtotal',
        'unit_hpp_snapshot',
        'line_hpp_snapshot',
        'hpp_status',
        'notes',
    ];

    protected $casts = [
        'order_id' => 'integer',
        'product_id' => 'integer',
        'product_variant_id' => 'integer',
        'is_equal_split_synthetic' => 'boolean',
        'is_taxable_snapshot' => 'boolean',
        'is_service_chargeable_snapshot' => 'boolean',
        'unit_base_price' => 'decimal:2',
        'unit_modifiers_total' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'quantity' => 'integer',
        'line_subtotal' => 'decimal:2',
        'unit_hpp_snapshot' => 'decimal:2',
        'line_hpp_snapshot' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return HasMany<OrderItemModifier, $this>
     */
    public function modifiers(): HasMany
    {
        return $this->hasMany(OrderItemModifier::class);
    }
}
