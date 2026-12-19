<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A costed movement waiting for approval (anomalous purchase price).
 *
 * Rows are created when the inventory role submits a purchase whose unit cost
 * deviates too far from the current WAC; approving one writes the actual
 * stock movement.
 */
class StockMovementRequest extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    protected $fillable = [
        'outlet_id',
        'raw_material_id',
        'requested_by',
        'movement_type',
        'payload',
        'request_fingerprint',
        'status',
        'variance_percent',
        'unit_cost_snapshot',
        'wac_before',
        'idempotency_key',
        'reviewed_by',
        'review_note',
        'reviewed_at',
        'resulting_movement_id',
    ];

    protected $casts = [
        'payload' => 'array',
        'variance_percent' => 'decimal:2',
        'unit_cost_snapshot' => 'decimal:4',
        'wac_before' => 'decimal:4',
        'reviewed_at' => 'datetime',
    ];

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<Outlet, $this>
     */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    /**
     * @return BelongsTo<RawMaterial, $this>
     */
    public function rawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @return BelongsTo<StockMovement, $this>
     */
    public function resultingMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'resulting_movement_id');
    }
}
