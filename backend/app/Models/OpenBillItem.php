<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Open bill line. Draft lines are free to edit; fired lines are locked.
 *
 * @property int $open_bill_id
 * @property int $origin_bill_id
 * @property int $product_variant_id
 * @property int $quantity
 * @property string $unit_price_snapshot
 * @property string $line_subtotal_snapshot
 * @property string $status
 * @property int|null $round_no
 */
class OpenBillItem extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_FIRED = 'fired';

    public const STATUS_VOIDED = 'voided';

    public const STATUS_SPLIT = 'split';

    protected $fillable = [
        'open_bill_id',
        'self_order_request_id',
        'origin_bill_id',
        'split_from_item_id',
        'product_id',
        'product_variant_id',
        'product_name_snapshot',
        'variant_name_snapshot',
        'sku_snapshot',
        'quantity',
        'unit_price_snapshot',
        'modifiers_unit_total_snapshot',
        'line_subtotal_snapshot',
        'notes',
        'status',
        'round_no',
        'fired_at',
        'fired_by_user_id',
        'voided_at',
        'voided_by_user_id',
        'void_approved_by_user_id',
        'void_reason',
    ];

    protected $casts = [
        'open_bill_id' => 'integer',
        'self_order_request_id' => 'integer',
        'origin_bill_id' => 'integer',
        'split_from_item_id' => 'integer',
        'product_id' => 'integer',
        'product_variant_id' => 'integer',
        'quantity' => 'integer',
        'unit_price_snapshot' => 'decimal:2',
        'modifiers_unit_total_snapshot' => 'decimal:2',
        'line_subtotal_snapshot' => 'decimal:2',
        'round_no' => 'integer',
        'fired_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /**
     * @return BelongsTo<OpenBillItem, $this>
     */
    public function splitFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'split_from_item_id');
    }

    /**
     * @return BelongsTo<OpenBill, $this>
     */
    public function openBill(): BelongsTo
    {
        return $this->belongsTo(OpenBill::class);
    }

    /**
     * @return BelongsTo<OpenBill, $this>
     */
    public function originBill(): BelongsTo
    {
        return $this->belongsTo(OpenBill::class, 'origin_bill_id');
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * @return HasMany<OpenBillItemModifier, $this>
     */
    public function modifiers(): HasMany
    {
        return $this->hasMany(OpenBillItemModifier::class);
    }

    /**
     * @return HasMany<OpenBillItemMaterial, $this>
     */
    public function materials(): HasMany
    {
        return $this->hasMany(OpenBillItemMaterial::class);
    }
}
