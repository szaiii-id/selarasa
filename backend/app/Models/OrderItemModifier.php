<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable snapshot of one selected modifier on an order line.
 *
 * @property int $id
 * @property int $order_item_id
 * @property int $modifier_group_id
 * @property int $modifier_option_id
 * @property string $group_name_snapshot
 * @property string $option_name_snapshot
 * @property string $price_delta_snapshot
 */
class OrderItemModifier extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'order_item_id',
        'modifier_group_id',
        'modifier_option_id',
        'group_name_snapshot',
        'option_name_snapshot',
        'price_delta_snapshot',
    ];

    protected $casts = [
        'order_item_id' => 'integer',
        'modifier_group_id' => 'integer',
        'modifier_option_id' => 'integer',
        'price_delta_snapshot' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
