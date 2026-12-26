<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Material reservation of a fired open bill line.
 *
 * @property int $open_bill_item_id
 * @property int $outlet_id
 * @property int $raw_material_id
 * @property string $reserved_qty
 * @property string|null $release_reason
 */
class OpenBillItemMaterial extends Model
{
    use HasFactory;

    public const RELEASE_ITEM_VOIDED = 'item_voided';

    public const RELEASE_BILL_CANCELLED = 'bill_cancelled';

    public const RELEASE_BILL_FORCE_CANCELLED = 'bill_force_cancelled';

    public const RELEASE_BILL_SETTLED = 'bill_settled';

    public const RELEASE_ITEM_SPLIT = 'item_split';

    protected $fillable = [
        'open_bill_item_id',
        'outlet_id',
        'raw_material_id',
        'reserved_qty',
        'released_at',
        'release_reason',
    ];

    protected $casts = [
        'open_bill_item_id' => 'integer',
        'outlet_id' => 'integer',
        'raw_material_id' => 'integer',
        'reserved_qty' => 'decimal:4',
        'released_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<OpenBillItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(OpenBillItem::class, 'open_bill_item_id');
    }

    /**
     * @return BelongsTo<RawMaterial, $this>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class);
    }
}
