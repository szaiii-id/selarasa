<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class PurchasingEvent extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const ENTITY_PURCHASE_ORDER = 'purchase_order';

    public const ENTITY_GOODS_RECEIPT = 'goods_receipt';

    public const ENTITY_SUPPLIER_INVOICE = 'supplier_invoice';

    public const ENTITY_SUPPLIER_PAYMENT = 'supplier_payment';

    public const EVENT_CREATED = 'created';

    public const EVENT_UPDATED = 'updated';

    public const EVENT_ISSUED = 'issued';

    public const EVENT_POSTED = 'posted';

    public const EVENT_SHORT_CLOSED = 'short_closed';

    public const EVENT_CANCELLED = 'cancelled';

    public const EVENT_VOIDED = 'voided';

    public const EVENT_PAYMENT_RECORDED = 'payment_recorded';

    public const EVENT_PAYMENT_VOIDED = 'payment_voided';

    protected $fillable = [
        'outlet_id',
        'entity_type',
        'entity_id',
        'event_type',
        'actor_id',
        'payload',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'entity_id' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    public function update(array $attributes = [], array $options = []): bool
    {
        throw new RuntimeException('Purchasing events are append-only and cannot be updated.');
    }

    public function delete(): ?bool
    {
        throw new RuntimeException('Purchasing events are append-only and cannot be deleted.');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
