<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Append-only audit event of a stock opname session.
 */
class StockOpnameEvent extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'stock_opname_id',
        'event_type',
        'actor_id',
        'payload',
    ];

    protected $casts = [
        'stock_opname_id' => 'integer',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    // ==========================================
    // IMMUTABILITY GUARDS
    // ==========================================

    /**
     * Events are append-only at the model level as well as the trigger.
     *
     * @throws RuntimeException
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        throw new RuntimeException('Stock opname events are append-only and cannot be updated.');
    }

    /**
     * @throws RuntimeException
     */
    public function delete(): ?bool
    {
        throw new RuntimeException('Stock opname events are append-only and cannot be deleted.');
    }

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<StockOpname, $this>
     */
    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
