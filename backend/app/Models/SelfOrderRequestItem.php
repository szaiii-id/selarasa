<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $self_order_request_id
 * @property int $product_id
 * @property int $product_variant_id
 * @property string $item_name_snapshot
 * @property string|null $variant_name_snapshot
 * @property string $unit_price_snapshot
 * @property int $qty
 * @property list<array<string, mixed>>|null $modifiers_snapshot
 * @property string $modifiers_total_snapshot
 * @property string $line_total
 * @property string|null $item_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SelfOrderRequest $request
 */
class SelfOrderRequestItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'self_order_request_id',
        'product_id',
        'product_variant_id',
        'item_name_snapshot',
        'variant_name_snapshot',
        'unit_price_snapshot',
        'qty',
        'modifiers_snapshot',
        'modifiers_total_snapshot',
        'line_total',
        'item_note',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'product_variant_id' => 'integer',
        'unit_price_snapshot' => 'decimal:2',
        'qty' => 'integer',
        'modifiers_snapshot' => 'array',
        'modifiers_total_snapshot' => 'decimal:2',
        'line_total' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<SelfOrderRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(SelfOrderRequest::class, 'self_order_request_id');
    }
}
