<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Idempotent record of one voided portion of a KDS ticket item.
 */
class KdsTicketItemVoid extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'kds_ticket_item_id',
        'source_key',
        'voided_qty',
        'reason',
        'voided_by_name',
    ];

    protected $casts = [
        'kds_ticket_item_id' => 'integer',
        'voided_qty' => 'integer',
        'created_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<KdsTicketItem, $this>
     */
    public function ticketItem(): BelongsTo
    {
        return $this->belongsTo(KdsTicketItem::class, 'kds_ticket_item_id');
    }
}
