<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modifier snapshot of an open bill line.
 */
class OpenBillItemModifier extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'open_bill_item_id',
        'modifier_group_id',
        'modifier_option_id',
        'group_name_snapshot',
        'option_name_snapshot',
        'price_delta_snapshot',
    ];

    protected $casts = [
        'open_bill_item_id' => 'integer',
        'modifier_group_id' => 'integer',
        'modifier_option_id' => 'integer',
        'price_delta_snapshot' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<OpenBillItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(OpenBillItem::class, 'open_bill_item_id');
    }
}
