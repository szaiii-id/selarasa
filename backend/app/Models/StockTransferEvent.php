<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class StockTransferEvent extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const EVENT_CREATED = 'created';

    public const EVENT_UPDATED = 'updated';

    public const EVENT_DISPATCHED = 'dispatched';

    public const EVENT_RECEIVED = 'received';

    public const EVENT_CANCELLED = 'cancelled';

    protected $fillable = [
        'stock_transfer_id',
        'event_type',
        'actor_id',
        'payload',
    ];

    protected $casts = [
        'stock_transfer_id' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    public function update(array $attributes = [], array $options = []): bool
    {
        throw new RuntimeException('Stock transfer events are append-only.');
    }

    public function delete(): ?bool
    {
        throw new RuntimeException('Stock transfer events are append-only.');
    }

    /** @return BelongsTo<StockTransfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
