<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Append-only audit event of a KDS ticket.
 */
class KdsTicketEvent extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const EVENT_TICKET_CREATED = 'ticket_created';

    public const EVENT_ITEM_STARTED = 'item_started';

    public const EVENT_ITEM_READY = 'item_ready';

    public const EVENT_TICKET_STARTED = 'ticket_started';

    public const EVENT_TICKET_READY = 'ticket_ready';

    public const EVENT_TICKET_BUMPED = 'ticket_bumped';

    public const EVENT_TICKET_RECALLED = 'ticket_recalled';

    public const EVENT_VOID_NOTIFIED = 'void_notified';

    public const EVENT_VOID_ACKED = 'void_acked';

    public const EVENT_TABLE_UPDATED = 'table_updated';

    public const EVENT_TICKET_CANCELLED = 'ticket_cancelled';

    protected $fillable = [
        'kds_ticket_id',
        'event_type',
        'actor_id',
        'payload',
    ];

    protected $casts = [
        'kds_ticket_id' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    public function update(array $attributes = [], array $options = []): bool
    {
        throw new RuntimeException('KDS ticket events are append-only and cannot be updated.');
    }

    public function delete(): ?bool
    {
        throw new RuntimeException('KDS ticket events are append-only and cannot be deleted.');
    }

    /**
     * @return BelongsTo<KdsTicket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(KdsTicket::class, 'kds_ticket_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
