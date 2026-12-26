<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Stock opname session header (PRD-SR-REP-002 v1.1).
 */
class StockOpname extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_POSTED = 'posted';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_IN_PROGRESS,
        self::STATUS_SUBMITTED,
        self::STATUS_POSTED,
        self::STATUS_CANCELLED,
    ];

    /**
     * Terminal statuses freeze the header and its items forever.
     */
    public const TERMINAL_STATUSES = [
        self::STATUS_POSTED,
        self::STATUS_CANCELLED,
    ];

    public const SCOPE_FULL = 'full';

    public const SCOPE_CATEGORY = 'category';

    public const SCOPE_SELECTED = 'selected';

    public const SCOPE_TYPES = [
        self::SCOPE_FULL,
        self::SCOPE_CATEGORY,
        self::SCOPE_SELECTED,
    ];

    protected $fillable = [
        'outlet_id',
        'opname_number',
        'scope_type',
        'scope_meta',
        'status',
        'is_blind_count',
        'cutoff_at',
        'snapshot_refresh_count',
        'notes',
        'rejection_reason',
        'cancel_reason',
        'created_by',
        'submitted_by',
        'approved_by',
        'cancelled_by',
        'submitted_at',
        'posted_at',
        'cancelled_at',
        'version',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'scope_meta' => 'array',
        'is_blind_count' => 'boolean',
        'cutoff_at' => 'datetime',
        'snapshot_refresh_count' => 'integer',
        'submitted_at' => 'datetime',
        'posted_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'version' => 'integer',
    ];

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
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
     * @return HasMany<StockOpnameItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    /**
     * @return HasMany<StockOpnameEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(StockOpnameEvent::class);
    }

    /**
     * @return HasMany<StockOpnameActiveLock, $this>
     */
    public function activeLocks(): HasMany
    {
        return $this->hasMany(StockOpnameActiveLock::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
